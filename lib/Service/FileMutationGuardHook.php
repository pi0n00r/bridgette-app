<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Gary Bajaj
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Bridgette\Service;

use OCA\Bridgette\Exception\ApiException;
use OCP\Files\File;
use OCP\Files\IRootFolder;
use OCP\Util;

final class FileMutationGuardHook {
	private bool $registered = false;

	public function __construct(
		private readonly CurrentUser $currentUser,
		private readonly IRootFolder $rootFolder,
		private readonly FileMutationContext $context,
		private readonly EtagGuard $etagGuard,
	) {
	}

	public function register(): void {
		if ($this->registered) {
			return;
		}
		Util::connectHook('OC_Filesystem', 'create', $this, 'create');
		Util::connectHook('OC_Filesystem', 'write', $this, 'write');
		$this->registered = true;
	}

	/** @param array{run:bool,path:string} $arguments */
	public function create(array $arguments): void {
		if (!$this->context->isActiveFor($arguments['path'])) {
			return;
		}

		if (!$this->context->isCreate()) {
			$this->reject($arguments, ApiException::precondition('The file changed; read it again before retrying.'));
			return;
		}

		if ($this->nodeExists($arguments['path'])) {
			$this->reject($arguments, ApiException::conflict('The file already exists.'));
			return;
		}
		$this->context->markCreateObserved();
	}

	/** @param array{run:bool,path:string} $arguments */
	public function write(array $arguments): void {
		if (!$this->context->isActiveFor($arguments['path'])) {
			return;
		}

		if ($this->context->isCreate()) {
			if (!$this->context->wasCreateObserved() || $this->nodeExists($arguments['path'])) {
				$this->reject($arguments, ApiException::conflict('The file already exists.'));
			}
			return;
		}

		$expectedEtag = $this->context->expectedEtag();
		if ($expectedEtag === null) {
			$this->reject($arguments, ApiException::precondition('The file changed; read it again before retrying.'));
			return;
		}

		try {
			$userFolder = $this->rootFolder->getUserFolder($this->currentUser->id());
			$relativePath = ltrim($arguments['path'], '/');
			if (!$userFolder->nodeExists($relativePath)) {
				throw ApiException::precondition('The file changed; read it again before retrying.');
			}
			$node = $userFolder->get($relativePath);
			if (!$node instanceof File) {
				throw ApiException::precondition('The file changed; read it again before retrying.');
			}
			$this->etagGuard->assertMatches($expectedEtag, $node->getEtag());
		} catch (ApiException $exception) {
			$this->reject($arguments, $exception);
		}
	}

	private function nodeExists(string $path): bool {
		return $this->rootFolder
			->getUserFolder($this->currentUser->id())
			->nodeExists(ltrim($path, '/'));
	}

	/** @param array{run:bool,path:string} $arguments */
	private function reject(array $arguments, ApiException $exception): void {
		$this->context->reject($exception);
		$arguments['run'] = false;
	}
}
