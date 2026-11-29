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
use OCP\Files\File;
use OCP\Files\Folder;
use OCP\Files\IRootFolder;
use OCP\Files\Node;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;

final class FileService {
	private const MAX_CONTENT_BYTES = 67108864;
	private const NOTE_EXTENSIONS = ['md', 'txt', 'org', 'markdown', 'note'];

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
	public function readSharedNote(int $fileId): array {
		if ($fileId < 1) {
			throw ApiException::badRequest('The shared note file ID must be positive.');
		}

		$userFolder = $this->userFolder();
		$candidates = [];
		foreach ($userFolder->getById($fileId) as $node) {
			if (!$node instanceof File) {
				continue;
			}
			$extension = strtolower(pathinfo($node->getName(), PATHINFO_EXTENSION));
			if (!in_array($extension, self::NOTE_EXTENSIONS, true)) {
				continue;
			}
			if ($node->getMountPoint()->getMountType() !== 'shared') {
				continue;
			}
			try {
				$path = $this->relativePath($node, $userFolder);
				$parentPath = dirname($path);
				$recipientParent = $parentPath === '.' ? $userFolder : $userFolder->get($parentPath);
				if (!$recipientParent instanceof Folder) {
					continue;
				}
				$this->excludedTagGuard->assertVisible($recipientParent, $userFolder);

				$owner = $node->getOwner();
				if ($owner === null) {
					continue;
				}
				$ownerFolder = $this->rootFolder->getUserFolder($owner->getUID());
				$sourceNodes = array_values(array_filter(
					$ownerFolder->getById($fileId),
					static fn (Node $source): bool => $source instanceof File,
				));
				if ($sourceNodes === []) {
					continue;
				}
				foreach ($sourceNodes as $sourceNode) {
					$this->excludedTagGuard->assertVisible($sourceNode, $ownerFolder);
				}
			} catch (ApiException $exception) {
				if ($exception->getHttpStatus() === 403) {
					continue;
				}
				throw $exception;
			}
			$candidates[] = $node;
		}

		usort($candidates, static fn (File $left, File $right): int => strcmp($left->getPath(), $right->getPath()));
		$node = $candidates[0] ?? null;
		if (!$node instanceof File) {
			throw ApiException::notFound('The shared note is not available to the current user.');
		}

		try {
			$node->lock(ILockingProvider::LOCK_SHARED);
		} catch (LockedException) {
			throw ApiException::conflict('The shared note changed concurrently; read it again before retrying.');
		}
		try {
			$content = $node->getContent();
			$path = $this->relativePath($node, $userFolder);
			$result = $this->fileResult($path, $node, $content);
		} finally {
			$node->unlock(ILockingProvider::LOCK_SHARED);
		}

		return $result + [
			'id' => $fileId,
			'title' => pathinfo($node->getName(), PATHINFO_FILENAME),
			'content' => mb_scrub($content, 'UTF-8'),
			'modified' => $node->getMTime(),
			'readonly' => true,
		];
	}

	/** @return array<string, mixed> */
	public function listing(string $path = ''): array {
		$userFolder = $this->userFolder();
		$folder = $this->folder($path, $userFolder);
		$this->excludedTagGuard->assertVisible($folder, $userFolder);
		$items = [];
		foreach ($folder->getDirectoryListing() as $node) {
			if ($this->excludedTagGuard->isVisible($node, $userFolder)) {
				$items[] = $this->nodeResult($this->joinPath($path, $node->getName()), $node);
			}
		}
		usort($items, static fn (array $left, array $right): int => strcmp($left['path'], $right['path']));
		$directoryCount = count(array_filter($items, static fn (array $item): bool => $item['is_directory']));
		return [
			'path' => ltrim($path, '/'),
			'files' => $items,
			'total_count' => count($items),
			'directories_count' => $directoryCount,
			'files_count' => count($items) - $directoryCount,
			'total_size' => array_sum(array_map(
				static fn (array $item): int => $item['is_directory'] ? 0 : $item['size'],
				$items,
			)),
		];
	}

	/** @return array<string, mixed> */
	public function search(string $scope = '', ?string $namePattern = null, ?string $mimeType = null, int $limit = 250): array {
		$userFolder = $this->userFolder();
		$folder = $this->folder($scope, $userFolder);
		$this->excludedTagGuard->assertVisible($folder, $userFolder);
		$limit = max(1, min(1000, $limit));
		$pattern = $namePattern === null || $namePattern === '' ? null : $this->likePattern($namePattern);
		$matches = [];
		$stack = [[$folder, ltrim($scope, '/')]];
		while ($stack !== []) {
			[$current, $currentPath] = array_pop($stack);
			foreach ($current->getDirectoryListing() as $node) {
				if (!$this->excludedTagGuard->isVisible($node, $userFolder)) {
					continue;
				}
				$path = $this->joinPath($currentPath, $node->getName());
				if ($node instanceof Folder) {
					$stack[] = [$node, $path];
				}
				if ($pattern !== null && preg_match($pattern, $node->getName()) !== 1) {
					continue;
				}
				if ($mimeType !== null && $mimeType !== '' && $node->getMimeType() !== $mimeType) {
					continue;
				}
				$matches[] = $this->nodeResult($path, $node);
			}
		}
		usort($matches, static fn (array $left, array $right): int => strcmp($left['path'], $right['path']));
		return [
			'results' => array_slice($matches, 0, $limit),
			'total_found' => count($matches),
			'scope' => ltrim($scope, '/'),
			'filters_applied' => [
				'name_pattern' => $namePattern,
				'mime_type' => $mimeType,
				'limit' => $limit,
			],
		];
	}

	/** @return array<string, mixed> */
	public function createDirectory(string $path): array {
		$path = $this->nameGuard->filePath($path);
		$userFolder = $this->userFolder();
		if ($userFolder->nodeExists($path)) {
			$existing = $userFolder->get($path);
			if (!$existing instanceof Folder) {
				throw ApiException::conflict('The path exists and is not a folder.');
			}
			$this->excludedTagGuard->assertVisible($existing, $userFolder);
			return ['path' => $path, 'created' => false, 'status_code' => 405];
		}
		$parentPath = dirname($path);
		$parentPath = $parentPath === '.' ? '' : $parentPath;
		$parent = $this->folder($parentPath, $userFolder);
		$this->excludedTagGuard->assertVisible($parent, $userFolder);
		try {
			$parent->newFolder(basename($path));
		} catch (LockedException) {
			throw ApiException::conflict('The folder changed concurrently; inspect it before retrying.');
		}
		return ['path' => $path, 'created' => true, 'status_code' => 201];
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

	private function folder(string $path, Folder $userFolder): Folder {
		$normalized = ltrim($path, '/');
		if ($normalized === '') {
			return $userFolder;
		}
		$normalized = $this->nameGuard->filePath($normalized);
		if (!$userFolder->nodeExists($normalized)) {
			throw ApiException::notFound('The folder does not exist.');
		}
		$node = $userFolder->get($normalized);
		if (!$node instanceof Folder) {
			throw ApiException::badRequest('The path does not identify a folder.');
		}
		return $node;
	}

	/** @return array<string, mixed> */
	private function nodeResult(string $path, Node $node): array {
		$isDirectory = $node instanceof Folder;
		return [
			'name' => $node->getName(),
			'path' => ltrim($path, '/'),
			'is_directory' => $isDirectory,
			'size' => $isDirectory ? null : (int)$node->getSize(),
			'content_type' => $node->getMimeType(),
			'etag' => $node->getEtag(),
			'last_modified' => gmdate('c', $node->getMTime()),
			'file_id' => (int)$node->getId(),
		];
	}

	private function joinPath(string $parent, string $name): string {
		$parent = trim($parent, '/');
		return $parent === '' ? $name : $parent . '/' . $name;
	}

	private function relativePath(Node $node, Folder $userFolder): string {
		$prefix = rtrim($userFolder->getPath(), '/') . '/';
		$path = $node->getPath();
		if (!str_starts_with($path, $prefix)) {
			throw ApiException::forbidden('The resolved file is outside the current user folder.');
		}
		return substr($path, strlen($prefix));
	}

	private function likePattern(string $pattern): string {
		$expression = '';
		foreach (mb_str_split($pattern) as $character) {
			$expression .= match ($character) {
				'%' => '.*',
				'_' => '.',
				default => preg_quote($character, '/'),
			};
		}
		return '/^' . $expression . '$/iu';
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
