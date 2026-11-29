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

namespace OCA\Bridgette\Dav;

use OCA\Bridgette\Service\DavResourceLock;
use OCA\DAV\CalDAV\Calendar;
use OCA\DAV\CalDAV\CalendarObject;
use OCA\DAV\CardDAV\AddressBook;
use OCA\DAV\CardDAV\Card;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;
use OCP\Lock\LockedException as NextcloudLockedException;
use Sabre\DAV\Exception\Conflict;
use Sabre\DAV\Exception\Locked;
use Sabre\DAV\Exception\NotFound;
use Sabre\DAV\Exception\PreconditionFailed;
use Sabre\DAV\ICollection;
use Sabre\DAV\IFile;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;

final class MutationLockPlugin extends ServerPlugin {
	private Server $server;
	private ?string $heldKey = null;

	public function __construct(
		private readonly DavResourceLock $resourceLock,
		private readonly IDBConnection $db,
	) {
	}

	#[\Override]
	public function initialize(Server $server): void {
		$this->server = $server;
		$server->on('beforeWriteContent', [$this, 'beforeWriteContent'], 250);
		$server->on('afterWriteContent', [$this, 'release'], -250);
		$server->on('beforeCreateFile', [$this, 'beforeCreateFile'], 250);
		$server->on('afterCreateFile', [$this, 'release'], -250);
		$server->on('beforeMethod:DELETE', [$this, 'beforeDelete'], 250);
		$server->on('afterMethod:DELETE', [$this, 'release'], -250);
		$server->on('exception', [$this, 'release'], -250);
		$server->on('afterResponse', [$this, 'release'], -250);
	}

	public function beforeWriteContent(string $path, IFile $node, mixed &$data, bool &$modified): void {
		$resource = $this->existingResource($node);
		if ($resource === null) {
			return;
		}
		[$kind, $collectionId, $uri] = $resource;
		$this->acquire($kind, $collectionId, $uri);
		$currentEtag = $this->currentEtag($kind, $collectionId, $uri);
		if ($currentEtag === null) {
			throw new NotFound('The DAV object no longer exists.');
		}
		$this->assertMutationPreconditions($currentEtag);
	}

	public function beforeCreateFile(string $path, mixed &$data, ICollection $parent, bool &$modified): void {
		$resource = $this->newResource($path, $parent);
		if ($resource === null) {
			return;
		}
		[$kind, $collectionId, $uri] = $resource;
		$this->acquire($kind, $collectionId, $uri);
		$currentEtag = $this->currentEtag($kind, $collectionId, $uri);
		if ($currentEtag !== null) {
			if ($this->server->httpRequest->getHeader('If-None-Match') !== null) {
				$this->assertMutationPreconditions($currentEtag);
			}
			throw new Conflict('The DAV object was created concurrently.');
		}
		if ($this->server->httpRequest->getHeader('If-Match') !== null) {
			throw new PreconditionFailed('An If-Match header was specified and the resource did not exist.', 'If-Match');
		}
	}

	public function beforeDelete(mixed ...$unused): void {
		$path = $this->server->httpRequest->getPath();
		try {
			$node = $this->server->tree->getNodeForPath($path);
		} catch (NotFound) {
			return;
		}
		$resource = $node instanceof IFile ? $this->existingResource($node) : null;
		if ($resource === null) {
			return;
		}
		[$kind, $collectionId, $uri] = $resource;
		$this->acquire($kind, $collectionId, $uri);
		$currentEtag = $this->currentEtag($kind, $collectionId, $uri);
		if ($currentEtag === null) {
			throw new NotFound('The DAV object no longer exists.');
		}
		$this->assertMutationPreconditions($currentEtag);
		$this->server->tree->markDirty($path);
	}

	public function release(mixed ...$unused): void {
		if ($this->heldKey === null) {
			return;
		}
		$key = $this->heldKey;
		$this->heldKey = null;
		$this->resourceLock->release($key);
	}

	#[\Override]
	public function getPluginName(): string {
		return 'bridgette-mutation-lock';
	}

	/** @return array{string,int,string}|null */
	private function existingResource(IFile $node): ?array {
		return match (true) {
			$node instanceof Card => ['contact', $node->getAddressbookId(), $node->getUri()],
			$node instanceof CalendarObject => ['calendar', $node->getCalendarId(), $node->getName()],
			default => null,
		};
	}

	/** @return array{string,int,string}|null */
	private function newResource(string $path, ICollection $parent): ?array {
		$uri = basename($path);
		return match (true) {
			$parent instanceof AddressBook => ['contact', $parent->getResourceId(), $uri],
			$parent instanceof Calendar => ['calendar', $parent->getResourceId(), $uri],
			default => null,
		};
	}

	private function acquire(string $kind, int $collectionId, string $uri): void {
		if ($this->heldKey !== null) {
			throw new \LogicException('A Bridgette native DAV mutation lock is already active.');
		}
		$key = $this->resourceLock->key($kind, $collectionId, $uri);
		try {
			$this->resourceLock->acquire($key);
		} catch (NextcloudLockedException) {
			throw new Locked();
		}
		$this->heldKey = $key;
	}

	private function currentEtag(string $kind, int $collectionId, string $uri): ?string {
		$query = $this->db->getQueryBuilder();
		$table = $kind === 'contact' ? 'cards' : 'calendarobjects';
		$collectionColumn = $kind === 'contact' ? 'addressbookid' : 'calendarid';
		$query->select('etag')
			->from($table)
			->where($query->expr()->eq($collectionColumn, $query->createNamedParameter($collectionId, IQueryBuilder::PARAM_INT)))
			->andWhere($query->expr()->eq('uri', $query->createNamedParameter($uri)))
			->setMaxResults(1);
		if ($kind === 'calendar') {
			$query->andWhere($query->expr()->eq('calendartype', $query->createNamedParameter(0, IQueryBuilder::PARAM_INT)))
				->andWhere($query->expr()->isNull('deleted_at'));
		}
		$result = $query->executeQuery();
		$etag = $result->fetchOne();
		$result->closeCursor();
		return $etag === false ? null : '"' . (string)$etag . '"';
	}

	private function assertMutationPreconditions(string $currentEtag): void {
		$ifMatch = $this->server->httpRequest->getHeader('If-Match');
		if ($ifMatch !== null && $ifMatch !== '*') {
			$matches = array_map(static fn (string $value): string => trim($value), explode(',', $ifMatch));
			if (!in_array($currentEtag, $matches, true)) {
				throw new PreconditionFailed('The DAV object changed after the original precondition check.', 'If-Match');
			}
		}

		$ifNoneMatch = $this->server->httpRequest->getHeader('If-None-Match');
		if ($ifNoneMatch === null) {
			return;
		}
		$matches = $ifNoneMatch === '*'
			? ['*']
			: array_map(static fn (string $value): string => trim($value), explode(',', $ifNoneMatch));
		if (in_array('*', $matches, true) || in_array($currentEtag, $matches, true)) {
			throw new PreconditionFailed('The DAV object changed after the original precondition check.', 'If-None-Match');
		}
	}
}
