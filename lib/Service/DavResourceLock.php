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
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

final class DavResourceLock {
	public function __construct(private readonly ILockingProvider $lockingProvider) {
	}

	/** @template T @param callable(): T $operation @return T */
	public function with(string $kind, int|string $collectionId, string $uri, callable $operation): mixed {
		$key = $this->key($kind, $collectionId, $uri);
		try {
			$this->acquire($key);
		} catch (LockedException) {
			throw ApiException::conflict('The DAV object changed concurrently; read it again before retrying.');
		}
		try {
			return $operation();
		} finally {
			$this->release($key);
		}
	}

	public function key(string $kind, int|string $collectionId, string $uri): string {
		$uri = \Normalizer::normalize($uri) ?: $uri;
		$digest = hash('sha256', $kind . "\0" . (string)$collectionId . "\0" . $uri);
		return 'bridgette::dav::' . substr($digest, 0, 48);
	}

	/** @throws LockedException */
	public function acquire(string $key): void {
		$this->lockingProvider->acquireLock($key, ILockingProvider::LOCK_EXCLUSIVE, 'Bridgette DAV mutation');
	}

	public function release(string $key): void {
		$this->lockingProvider->releaseLock($key, ILockingProvider::LOCK_EXCLUSIVE);
	}
}
