<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Gary Bajaj
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Bridgette\Service;

use OCA\Bridgette\Exception\ApiException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

final class FileService {
	private const MAX_CONTENT_BYTES = 67108864;

	public function __construct(
		private readonly CurrentUser $currentUser,
		private readonly IRootFolder $rootFolder,
		private readonly NameGuard $nameGuard,
		private readonly ExcludedTagGuard $excludedTagGuard,
		private readonly EtagGuard $etagGuard,
		private readonly FileMutationContext $mutationContext,
	) {
	}

	/** @return array<string, mixed> */
	public function read(string $path): array {
		$path = $this->nameGuard->filePath($path);
		$userFolder = $this->userFolder();
		if (!$userFolder->nodeExists($path)) {
			throw ApiException::notFound('The file does not exist.');
		}
		$node = $userFolder->get($path);
		if (!$node instanceof File) {
			throw ApiException::badRequest('The path does not identify a file.');
		}
		$this->excludedTagGuard->assertVisible($node, $userFolder);
		try {
			$node->lock(ILockingProvider::LOCK_SHARED);
		} catch (LockedException) {
			throw ApiException::conflict('The file changed concurrently; read it again before retrying.');
		}
		try {
			$fresh = $userFolder->get($path);
			if (!$fresh instanceof File) {
				throw ApiException::badRequest('The path does not identify a file.');
			}
			$content = $fresh->getContent();
			return $this->fileResult($path, $fresh, $content);
		} finally {
			$node->unlock(ILockingProvider::LOCK_SHARED);
		}
	}

	/** @return array<string, mixed> */
	public function write(string $path, string $contentBase64, ?string $etag = null, bool $create = false): array {
		$path = $this->nameGuard->filePath($path);
		$content = base64_decode($contentBase64, true);
		if ($content === false) {
			throw ApiException::badRequest('content_base64 is not valid base64.');
		}
		if (strlen($content) > self::MAX_CONTENT_BYTES) {
			throw ApiException::tooLarge('File content exceeds the 64 MiB operation limit.');
		}

		$userFolder = $this->userFolder();
		if ($userFolder->nodeExists($path)) {
			if ($create) {
				throw ApiException::conflict('The file already exists.');
			}
			$node = $userFolder->get($path);
			if (!$node instanceof File) {
				throw ApiException::badRequest('The path does not identify a file.');
			}
			$this->excludedTagGuard->assertVisible($node, $userFolder);
			if ($etag === null) {
				throw ApiException::precondition('An ETag from a fresh read is required to replace a file.');
			}
			// The storage wrapper validates the supplied ETag after Nextcloud has
			// acquired the file's native write lock. Hashing here would race an
			// encrypted concurrent writer before that lock boundary.
			$this->mutationContext->beginReplace($node->getStorage()->getId(), $node->getInternalPath(), $etag);
			try {
				$node->putContent($content);
			} catch (LockedException) {
				throw ApiException::conflict('The file changed concurrently; read it again before retrying.');
			} finally {
				$this->mutationContext->clear();
			}
		} else {
			if (!$create) {
				throw ApiException::notFound('The file does not exist; set create=true to create it.');
			}
			$parentPath = dirname($path);
			$parentPath = $parentPath === '.' ? '' : $parentPath;
			if ($parentPath !== '' && !$userFolder->nodeExists($parentPath)) {
				throw ApiException::notFound('The parent folder does not exist.');
			}
			$parent = $parentPath === '' ? $userFolder : $userFolder->get($parentPath);
			if (!$parent instanceof Folder) {
				throw ApiException::badRequest('The parent path is not a folder.');
			}
			$this->excludedTagGuard->assertVisible($parent, $userFolder);
			$internalPath = rtrim($parent->getInternalPath(), '/') . '/' . basename($path);
			$this->mutationContext->beginCreate($parent->getStorage()->getId(), $internalPath);
			try {
				$parent->newFile(basename($path), $content);
			} catch (LockedException) {
				throw ApiException::conflict('The file changed concurrently; read it again before retrying.');
			} finally {
				$this->mutationContext->clear();
			}
		}

		return $this->snapshotAfterWrite($path, $content);
	}

	private function userFolder(): Folder {
		return $this->rootFolder->getUserFolder($this->currentUser->id());
	}

	/** @return array<string, mixed> */
	private function snapshotAfterWrite(string $path, string $expectedContent): array {
		$userFolder = $this->userFolder();
		if (!$userFolder->nodeExists($path)) {
			throw ApiException::conflict('The file changed immediately after the write; read it again before retrying.');
		}
		$node = $userFolder->get($path);
		if (!$node instanceof File) {
			throw ApiException::conflict('The path changed immediately after the write; read it again before retrying.');
		}

		try {
			$node->lock(ILockingProvider::LOCK_SHARED);
		} catch (LockedException) {
			throw ApiException::conflict('The file changed concurrently; read it again before retrying.');
		}
		try {
			$fresh = $userFolder->get($path);
			if (!$fresh instanceof File) {
				throw ApiException::conflict('The path changed immediately after the write; read it again before retrying.');
			}
			$content = $fresh->getContent();
			$result = $this->fileResult($path, $fresh, $content);
		} finally {
			$node->unlock(ILockingProvider::LOCK_SHARED);
		}

		if (!hash_equals(hash('sha256', $expectedContent), (string)$result['sha256'])) {
			throw ApiException::conflict('The file changed immediately after the write; read it again before retrying.');
		}
		return $result;
	}

	/** @return array<string, mixed> */
	private function fileResult(string $path, File $file, string $content): array {
		$sha256 = hash('sha256', $content);
		return [
			'path' => $path,
			'etag' => $this->etagGuard->strongContent($content),
			'size' => strlen($content),
			'mimetype' => $file->getMimeType(),
			'sha256' => $sha256,
			'content_base64' => base64_encode($content),
		];
	}
}
