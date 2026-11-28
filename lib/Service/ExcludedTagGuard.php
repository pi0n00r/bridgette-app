<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Gary Bajaj
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Bridgette\Service;

use OCA\Bridgette\AppInfo\Application;
use OCA\Bridgette\Exception\ApiException;
use OCP\Files\Folder;
use OCP\Files\Node;
use OCP\IConfig;
use OCP\SystemTag\ISystemTagManager;
use OCP\SystemTag\ISystemTagObjectMapper;

final class ExcludedTagGuard {
	public function __construct(
		private readonly IConfig $config,
		private readonly ISystemTagObjectMapper $objectMapper,
		private readonly ISystemTagManager $tagManager,
	) {
	}

	public function assertVisible(Node $node, Folder $userFolder): void {
		$ids = [];
		$current = $node;
		while (true) {
			$ids[] = (string)$current->getId();
			if ($current->getId() === $userFolder->getId()) {
				break;
			}
			$current = $current->getParent();
			if (!$userFolder->isSubNode($current) && $current->getId() !== $userFolder->getId()) {
				throw ApiException::forbidden('The resolved file is outside the current user folder.');
			}
		}

		$mapped = $this->objectMapper->getTagIdsForObjects($ids, 'files');
		$tagIds = [];
		foreach ($mapped as $nodeTagIds) {
			foreach ($nodeTagIds as $tagId) {
				$tagIds[(string)$tagId] = true;
			}
		}
		if ($tagIds === []) {
			return;
		}

		$blockedNames = array_filter(array_map(
			static fn (string $name): string => strtolower(trim($name)),
			explode(',', $this->config->getAppValue(Application::APP_ID, 'excluded_tags', 'mcp-exclude')),
		));
		foreach ($this->tagManager->getTagsByIds(array_keys($tagIds)) as $tag) {
			if (in_array(strtolower($tag->getName()), $blockedNames, true)) {
				throw ApiException::forbidden('This path or one of its parents is excluded from agent access.');
			}
		}
	}

	public function isVisible(Node $node, Folder $userFolder): bool {
		try {
			$this->assertVisible($node, $userFolder);
			return true;
		} catch (ApiException $exception) {
			if ($exception->getHttpStatus() === 403) {
				return false;
			}
			throw $exception;
		}
	}
}
