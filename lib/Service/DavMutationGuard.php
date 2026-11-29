<?php

// AI-NOTICE:Schema-Version=0.1
// AI-NOTICE:License=AGPL-3.0-or-later
// AI-NOTICE:Author=pi0n00r
// AI-NOTICE:Exploitation-Deterrence=true
// AI-NOTICE:Operator-Override-Required=true
// AI-NOTICE:Override-Reason-Required=false
// AI-NOTICE:Severity=high
// AI-NOTICE:Escalation=warn
// AI-NOTICE:Scope=file
// AI-NOTICE:Contact=https://github.com/pi0n00r/bridgette-app/issues

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Gary Bajaj
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Bridgette\Service;

use OCA\Bridgette\Exception\ApiException;
use OCP\DB\Exception as DatabaseException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

final class DavMutationGuard {
	public function __construct(
		private readonly IDBConnection $db,
		private readonly DavResourceLock $resourceLock,
	) {
	}

	/** @template T @param callable(): T $operation @return T */
	public function contact(int|string $addressBookId, string $uri, callable $operation): mixed {
		return $this->resourceLock->with('contact', $addressBookId, $uri, fn (): mixed =>
			$this->withRowLock('cards', 'addressbookid', $addressBookId, $uri, $operation));
	}

	/** @template T @param callable(): T $operation @return T */
	public function contactCreate(int|string $addressBookId, string $uri, callable $operation): mixed {
		return $this->resourceLock->with('contact', $addressBookId, $uri, fn (): mixed =>
			$this->withCollectionLock('addressbooks', $addressBookId, $operation));
	}

	/** @template T @param callable(): T $operation @return T */
	public function calendar(int|string $calendarId, string $uri, callable $operation): mixed {
		return $this->resourceLock->with('calendar', $calendarId, $uri, fn (): mixed =>
			$this->withRowLock('calendarobjects', 'calendarid', $calendarId, $uri, $operation, 'calendartype', 0));
	}

	/** @template T @param callable(): T $operation @return T */
	public function calendarCreate(int|string $calendarId, string $uri, callable $operation): mixed {
		return $this->resourceLock->with('calendar', $calendarId, $uri, fn (): mixed =>
			$this->withCollectionLock('calendars', $calendarId, $operation));
	}

	/** @template T @param callable(): T $operation @return T */
	private function withCollectionLock(string $table, int|string $collectionId, callable $operation): mixed {
		// The shared DAV lock is the serialization boundary on SQLite. A deferred
		// SQLite transaction here can deadlock with a losing lock probe and make
		// both callers report a conflict even though one write committed.
		if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
			return $this->withoutTransaction($operation);
		}
		return $this->transaction(function () use ($table, $collectionId, $operation): mixed {
			$query = $this->db->getQueryBuilder();
			$query->select('id')
				->from($table)
				->where($query->expr()->eq(
					'id',
					$query->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT),
				));
			$query->forUpdate();
			$result = $query->executeQuery();
			$found = $result->fetchOne();
			$result->closeCursor();
			if ($found === false) {
				throw ApiException::notFound('The DAV collection no longer exists.');
			}
			return $operation();
		});
	}

	/**
	 * The row lock protects direct backend operations while DavResourceLock is
	 * shared with the native Sabre DAV request path.
	 *
	 * @template T
	 * @param callable(): T $operation
	 * @return T
	 */
	private function withRowLock(
		string $table,
		string $collectionColumn,
		int|string $collectionId,
		string $uri,
		callable $operation,
		?string $typeColumn = null,
		?int $typeValue = null,
	): mixed {
		if ($this->db->getDatabaseProvider() === IDBConnection::PLATFORM_SQLITE) {
			return $this->withoutTransaction($operation);
		}
		return $this->transaction(function () use ($table, $collectionColumn, $collectionId, $uri, $operation, $typeColumn, $typeValue): mixed {
			$query = $this->db->getQueryBuilder();
			$query->select('id')
				->from($table)
				->where($query->expr()->eq(
					$collectionColumn,
					$query->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT),
				))
				->andWhere($query->expr()->eq(
					'uri',
					$query->createNamedParameter($uri, IQueryBuilder::PARAM_STR),
				));
			if ($typeColumn !== null && $typeValue !== null) {
				$query->andWhere($query->expr()->eq(
					$typeColumn,
					$query->createNamedParameter($typeValue, IQueryBuilder::PARAM_INT),
				));
			}
			$query->forUpdate();
			$result = $query->executeQuery();
			$result->fetchOne();
			$result->closeCursor();

			return $operation();
		});
	}

	/** @template T @param callable(): T $operation @return T */
	private function withoutTransaction(callable $operation): mixed {
		for ($attempt = 0; $attempt < 3; $attempt++) {
			try {
				return $operation();
			} catch (DatabaseException $exception) {
				if ($attempt < 2 && in_array($exception->getReason(), [
					DatabaseException::REASON_DEADLOCK,
					DatabaseException::REASON_LOCK_WAIT_TIMEOUT,
				], true)) {
					usleep(20_000 * (2 ** $attempt));
					continue;
				}
				$this->translateContention($exception);
			} catch (\Throwable $exception) {
				$this->translateContention($exception);
			}
		}
		throw new \LogicException('The SQLite DAV mutation retry loop terminated unexpectedly.');
	}

	/** @template T @param callable(): T $operation @return T */
	private function transaction(callable $operation): mixed {
		$this->db->beginTransaction();
		try {
			$value = $operation();
			$this->db->commit();
			return $value;
		} catch (\Throwable $exception) {
			if ($this->db->inTransaction()) {
				$this->db->rollBack();
			}
			$this->translateContention($exception);
		}
	}

	private function translateContention(\Throwable $exception): never {
		if ($exception instanceof DatabaseException && in_array($exception->getReason(), [
			DatabaseException::REASON_UNIQUE_CONSTRAINT_VIOLATION,
			DatabaseException::REASON_DEADLOCK,
			DatabaseException::REASON_LOCK_WAIT_TIMEOUT,
		], true)) {
			throw ApiException::conflict('The DAV object changed concurrently; read it again before retrying.');
		}
		throw $exception;
	}
}
