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

final class FileMutationContext {
	private const CREATE = 'create';
	private const REPLACE = 'replace';

	private ?string $storageId = null;
	private ?string $path = null;
	private ?string $expectedEtag = null;
	private ?string $mode = null;

	public function beginCreate(string $storageId, string $path): void {
		$this->begin($storageId, $path, self::CREATE, null);
	}

	public function beginReplace(string $storageId, string $path, string $expectedEtag): void {
		$this->begin($storageId, $path, self::REPLACE, $expectedEtag);
	}

	public function isActiveFor(string $storageId, string $path): bool {
		return $this->storageId !== null
			&& $this->path !== null
			&& hash_equals($this->storageId, $storageId)
			&& hash_equals($this->path, $this->normalizePath($path));
	}

	public function isCreate(): bool {
		return $this->mode === self::CREATE;
	}

	public function expectedEtag(): ?string {
		return $this->expectedEtag;
	}

	public function clear(): void {
		$this->storageId = null;
		$this->path = null;
		$this->expectedEtag = null;
		$this->mode = null;
	}

	private function begin(string $storageId, string $path, string $mode, ?string $expectedEtag): void {
		if ($this->path !== null) {
			throw new \LogicException('A Bridgette file mutation is already active.');
		}
		$this->storageId = $storageId;
		$this->path = $this->normalizePath($path);
		$this->mode = $mode;
		$this->expectedEtag = $expectedEtag;
	}

	private function normalizePath(string $path): string {
		$path = \Normalizer::normalize($path) ?: $path;
		$path = str_replace([chr(0), '\\'], ['', '/'], $path);
		$path = '/' . ltrim($path, '/');
		while (str_contains($path, '//')) {
			$path = str_replace('//', '/', $path);
		}
		return $path === '/' ? $path : rtrim($path, '/');
	}
}
