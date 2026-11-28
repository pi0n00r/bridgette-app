<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Gary Bajaj
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Bridgette\Service;

use OCA\Bridgette\Exception\ApiException;
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;

final class FileService {
	private const MAX_CONTENT_BYTES = 67108864;

	public function __construct(
		private readonly CurrentUser $currentUser,
		private readonly IRootFolder $rootFolder,
		private readonly NameGuard $nameGuard,
		private readonly EtagGuard $etagGuard,
		private readonly ExcludedTagGuard $excludedTagGuard,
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
		$content = $node->getContent();
		return $this->fileResult($path, $node, $content);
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
			$this->etagGuard->assertMatches($etag, $node->getEtag());
			$node->putContent($content);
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
			$node = $parent->newFile(basename($path), $content);
		}

		$stored = $node->getContent();
		if (!hash_equals(hash('sha256', $content), hash('sha256', $stored))) {
			throw new \RuntimeException('File verification failed after write.');
		}
		return $this->fileResult($path, $node, $stored);
	}

	private function userFolder(): Folder {
		return $this->rootFolder->getUserFolder($this->currentUser->id());
	}

	/** @return array<string, mixed> */
	private function fileResult(string $path, File $file, string $content): array {
		return [
			'path' => $path,
			'etag' => $file->getEtag(),
			'size' => strlen($content),
			'mimetype' => $file->getMimeType(),
			'sha256' => hash('sha256', $content),
			'content_base64' => base64_encode($content),
		];
	}
}
