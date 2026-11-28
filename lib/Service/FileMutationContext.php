<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Gary Bajaj
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Bridgette\Service;

use OCA\Bridgette\Exception\ApiException;

final class FileMutationContext {
	private const CREATE = 'create';
	private const REPLACE = 'replace';

	private ?string $path = null;
	private ?string $expectedEtag = null;
	private ?string $mode = null;
	private bool $createObserved = false;
	private ?ApiException $rejection = null;

	public function beginCreate(string $path): void {
		$this->begin($path, self::CREATE, null);
	}

	public function beginReplace(string $path, string $expectedEtag): void {
		$this->begin($path, self::REPLACE, $expectedEtag);
	}

	public function isActiveFor(string $path): bool {
		return $this->path !== null && hash_equals($this->path, $path);
	}

	public function isCreate(): bool {
		return $this->mode === self::CREATE;
	}

	public function expectedEtag(): ?string {
		return $this->expectedEtag;
	}

	public function markCreateObserved(): void {
		$this->createObserved = true;
	}

	public function wasCreateObserved(): bool {
		return $this->createObserved;
	}

	public function reject(ApiException $exception): void {
		$this->rejection = $exception;
	}

	public function rejection(): ?ApiException {
		return $this->rejection;
	}

	public function clear(): void {
		$this->path = null;
		$this->expectedEtag = null;
		$this->mode = null;
		$this->createObserved = false;
		$this->rejection = null;
	}

	private function begin(string $path, string $mode, ?string $expectedEtag): void {
		if ($this->path !== null) {
			throw new \LogicException('A Bridgette file mutation is already active.');
		}
		$this->path = $path;
		$this->mode = $mode;
		$this->expectedEtag = $expectedEtag;
		$this->rejection = null;
	}
}
