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
use OCA\Deck\Service\BoardService;
use OCA\Deck\Service\CardService;
use OCA\Deck\Service\StackService;
use OCP\App\IAppManager;
use OCP\Server;

final class DeckService {
	public function __construct(private readonly IAppManager $appManager) {
	}

	/** @return array<string, mixed> */
	public function boardOverview(
		int $boardId,
		string $status = 'open',
		?string $label = null,
		?string $assignedTo = null,
		int $descriptionPreviewLength = 140,
	): array {
		$this->assertDeckEnabled();
		$boards = Server::get(BoardService::class);
		$stacks = Server::get(StackService::class);
		$status = strtolower(trim($status));
		if (!in_array($status, ['open', 'done', 'archived', 'all'], true)) {
			throw ApiException::badRequest('Deck status must be open, done, archived, or all.');
		}
		if ($descriptionPreviewLength < 1 || $descriptionPreviewLength > 1000) {
			throw ApiException::badRequest('Description preview length must be between 1 and 1000.');
		}
		$board = $this->arrayValue($boards->find($boardId, true));
		$activeStacks = $status === 'archived' ? [] : $stacks->findAll($boardId);
		$archivedStacks = in_array($status, ['archived', 'all'], true) ? $stacks->findAllArchived($boardId) : [];
		$stackObjects = $this->mergeStacks($activeStacks, $archivedStacks);
		$resultStacks = [];
		$totalCards = 0;
		foreach ($stackObjects as $stackObject) {
			$stack = $this->arrayValue($stackObject);
			$cards = [];
			foreach (($stack['cards'] ?? []) as $cardValue) {
				$card = $this->arrayValue($cardValue);
				if (!$this->includeCard($card, $status, $label, $assignedTo)) {
					continue;
				}
				$summary = $this->cardSummary($card, (int)$stack['id'], $descriptionPreviewLength);
				$cards[] = $summary;
			}
			usort($cards, static fn (array $left, array $right): int => ($left['order'] ?? 0) <=> ($right['order'] ?? 0));
			$totalCards += count($cards);
			$resultStacks[] = [
				'id' => (int)$stack['id'],
				'title' => (string)$stack['title'],
				'order' => isset($stack['order']) ? (int)$stack['order'] : null,
				'card_count' => count($cards),
				'cards' => $cards,
			];
		}
		usort($resultStacks, static fn (array $left, array $right): int => ($left['order'] ?? 0) <=> ($right['order'] ?? 0));
		return [
			'board_id' => $boardId,
			'title' => (string)($board['title'] ?? ''),
			'labels' => array_values(array_map(
				static fn (array $label): string => (string)($label['title'] ?? ''),
				array_filter($board['labels'] ?? [], 'is_array'),
			)),
			'stacks' => $resultStacks,
			'total_cards' => $totalCards,
		];
	}

	/** @return array<string, mixed> */
	public function dueDateCards(
		?string $dueBefore = null,
		?string $dueAfter = null,
		?string $assignedTo = null,
		int $limit = 25,
		?int $boardId = null,
	): array {
		$this->assertDeckEnabled();
		if ($limit < 1 || $limit > 50) {
			throw ApiException::badRequest('Limit must be between 1 and 50.');
		}
		$before = $this->dueDateBound($dueBefore, 'dueBefore') ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
		$after = $this->dueDateBound($dueAfter, 'dueAfter');
		if ($after !== null && $after >= $before) {
			throw ApiException::badRequest('dueAfter must be earlier than dueBefore.');
		}
		// BoardService is scoped to the authenticated Nextcloud user.
		$boards = $this->selectDueDateBoards(Server::get(BoardService::class)->findAll(-1, false, false), $boardId);
		if (count($boards) > 100) {
			throw ApiException::tooLarge('More than 100 accessible boards; supply boardId to narrow the due-date listing.');
		}
		$stackService = Server::get(StackService::class);
		$rows = [];
		$failedBoardIds = [];
		$scanned = 0;
		foreach ($boards as $boardObject) {
			$board = $this->arrayValue($boardObject);
			$boardId = (int)($board['id'] ?? 0);
			if ($boardId < 1 || (bool)($board['archived'] ?? false) || (int)($board['deletedAt'] ?? 0) > 0) {
				continue;
			}
			try {
				// Recheck permission through Deck before reading this board's cards.
				Server::get(BoardService::class)->find($boardId, false);
				$stacks = $stackService->findAll($boardId);
			} catch (\Throwable) {
				$failedBoardIds[] = $boardId;
				continue;
			}
			foreach ($stacks as $stackObject) {
				$stack = $this->arrayValue($stackObject);
				foreach ($stack['cards'] ?? [] as $cardObject) {
					if (++$scanned > 10000) {
						throw ApiException::tooLarge('More than 10000 cards scanned; a bounded due-date listing is unavailable.');
					}
					$card = $this->arrayValue($cardObject);
					if ((bool)($card['archived'] ?? false) || (int)($card['deletedAt'] ?? 0) > 0 || ($card['done'] ?? null) !== null) {
						continue;
					}
					if ($assignedTo !== null && $assignedTo !== '' && !in_array($assignedTo, $this->assignedUsers($card), true)) {
						continue;
					}
					$due = $this->cardDueDate($card['duedate'] ?? null);
					if ($due === null || $due >= $before || ($after !== null && $due < $after)) {
						continue;
					}
					$rows[] = [
						'doc_type' => 'deck_card',
						'id' => (int)($card['id'] ?? 0),
						'title' => mb_substr((string)($card['title'] ?? ''), 0, 100),
						'boardId' => $boardId,
						'boardTitle' => mb_substr((string)($board['title'] ?? ''), 0, 40),
						'stackId' => (int)($stack['id'] ?? 0),
						'stackTitle' => mb_substr((string)($stack['title'] ?? ''), 0, 40),
						'duedate' => $due->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
						'overdue' => $due < new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
					];
				}
			}
		}
		usort($rows, static fn (array $left, array $right): int =>
			[$left['duedate'], $left['boardId'], $left['id']] <=> [$right['duedate'], $right['boardId'], $right['id']]);
		$total = count($rows);
		$rows = array_slice($rows, 0, $limit);
		$result = [
			'due_before' => $before->format(\DateTimeInterface::ATOM),
			'due_after' => $after?->format(\DateTimeInterface::ATOM),
			'total' => $total,
			'returned' => count($rows),
			'omitted' => $total - count($rows),
			'failed_board_ids' => $failedBoardIds,
			'cards' => $rows,
		];
		if ($result['omitted'] > 0) {
			$result['note'] = 'Narrow the date range or use a smaller limit.';
		}
		while ($result['cards'] !== [] && strlen(json_encode($result, JSON_THROW_ON_ERROR)) > 7500) {
			array_pop($result['cards']);
			$result['returned']--;
			$result['omitted']++;
			$result['note'] = 'Narrow the date range or use a smaller limit.';
		}
		if (strlen(json_encode($result, JSON_THROW_ON_ERROR)) > 7500) {
			throw ApiException::tooLarge('Due-date response exceeds the size limit.');
		}
		return $result;
	}

	/**
	 * @param list<object|array<string, mixed>> $boards
	 * @return list<object|array<string, mixed>>
	 */
	private function selectDueDateBoards(array $boards, ?int $boardId): array {
		if ($boardId === null) {
			return $boards;
		}
		if ($boardId < 1) {
			throw ApiException::badRequest('boardId must be a positive integer.');
		}
		return array_values(array_filter($boards, fn (mixed $board): bool =>
			(int)($this->arrayValue($board)['id'] ?? 0) === $boardId));
	}

	private function dueDateBound(?string $value, string $name): ?\DateTimeImmutable {
		if ($value === null) {
			return null;
		}
		if (!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/', $value)) {
			throw ApiException::badRequest("$name must be an ISO 8601 datetime with a UTC offset.");
		}
		try {
			return new \DateTimeImmutable($value);
		} catch (\Exception) {
			throw ApiException::badRequest("$name must be a valid datetime.");
		}
	}

	private function cardDueDate(mixed $value): ?\DateTimeImmutable {
		if (!is_string($value) || $value === '') {
			return null;
		}
		try {
			return new \DateTimeImmutable($value);
		} catch (\Exception) {
			return null;
		}
	}

	/** @return array<string, mixed> */
	public function readCard(int $boardId, int $stackId, int $cardId): array {
		$this->assertDeckEnabled();
		$stacks = Server::get(StackService::class);
		$cards = Server::get(CardService::class);
		$stack = $this->arrayValue($stacks->find($stackId));
		if ((int)($stack['boardId'] ?? 0) !== $boardId) {
			throw ApiException::notFound('The Deck stack does not belong to this board.');
		}
		$cardObject = $cards->find($cardId);
		$card = $this->arrayValue($cardObject);
		if ((int)($card['stackId'] ?? 0) !== $stackId) {
			throw ApiException::notFound('The Deck card does not belong to this stack.');
		}
		$card['boardId'] = $boardId;
		$card['ETag'] = $cardObject->getETag();
		return $card;
	}

	private function assertDeckEnabled(): void {
		if (!$this->appManager->isEnabledForUser('deck')) {
			throw ApiException::notFound('Nextcloud Deck is not enabled for this user.');
		}
	}

	/**
	 * @param list<object> $active
	 * @param list<object> $archived
	 * @return list<array<string, mixed>>
	 */
	private function mergeStacks(array $active, array $archived): array {
		$result = [];
		foreach (array_merge($active, $archived) as $stackObject) {
			$stack = $this->arrayValue($stackObject);
			$id = (int)($stack['id'] ?? 0);
			if (!isset($result[$id])) {
				$result[$id] = $stack;
				$result[$id]['cards'] = [];
			}
			$result[$id]['cards'] = array_merge($result[$id]['cards'], $stack['cards'] ?? []);
		}
		return array_values($result);
	}

	/** @return array<string, mixed> */
	private function arrayValue(mixed $value): array {
		if (is_array($value)) {
			return $value;
		}
		try {
			$decoded = json_decode(json_encode($value, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
		} catch (\JsonException $exception) {
			throw new \RuntimeException('Deck returned an invalid object.', 0, $exception);
		}
		if (!is_array($decoded)) {
			throw new \RuntimeException('Deck returned an invalid object.');
		}
		return $decoded;
	}

	/** @param array<string, mixed> $card */
	private function includeCard(array $card, string $status, ?string $label, ?string $assignedTo): bool {
		if ($status === 'archived') {
			$included = (bool)($card['archived'] ?? false);
		} elseif ($status === 'done') {
			$included = !($card['archived'] ?? false) && ($card['done'] ?? null) !== null;
		} elseif ($status === 'open') {
			$included = !($card['archived'] ?? false) && ($card['done'] ?? null) === null;
		} else {
			$included = true;
		}
		if (!$included) {
			return false;
		}
		if ($label !== null && $label !== '') {
			$titles = array_map(
				static fn (array $item): string => (string)($item['title'] ?? ''),
				array_filter($card['labels'] ?? [], 'is_array'),
			);
			if (!in_array($label, $titles, true)) {
				return false;
			}
		}
		if ($assignedTo !== null && $assignedTo !== '' && !in_array($assignedTo, $this->assignedUsers($card), true)) {
			return false;
		}
		return true;
	}

	/** @param array<string, mixed> $card @return array<string, mixed> */
	private function cardSummary(array $card, int $stackId, int $descriptionPreviewLength): array {
		$description = (string)($card['description'] ?? '');
		$hasDescription = trim($description) !== '';
		$preview = null;
		if ($hasDescription) {
			$preview = mb_substr($description, 0, $descriptionPreviewLength);
			if (mb_strlen($description) > $descriptionPreviewLength) {
				$preview .= '…';
			}
		}
		return [
			'doc_type' => 'deck_card',
			'id' => (int)$card['id'],
			'title' => (string)($card['title'] ?? ''),
			'stackId' => $stackId,
			'archived' => (bool)($card['archived'] ?? false),
			'duedate' => $card['duedate'] ?? null,
			'startdate' => $card['startdate'] ?? null,
			'done' => $card['done'] ?? null,
			'color' => $card['color'] ?? null,
			'labels' => array_values(array_map(
				static fn (array $item): string => (string)($item['title'] ?? ''),
				array_filter($card['labels'] ?? [], 'is_array'),
			)),
			'assignedUsers' => $this->assignedUsers($card),
			'attachmentCount' => isset($card['attachmentCount']) ? (int)$card['attachmentCount'] : null,
			'commentsUnread' => isset($card['commentsUnread']) ? (int)$card['commentsUnread'] : null,
			'commentsCount' => isset($card['commentsCount']) ? (int)$card['commentsCount'] : null,
			'hasDescription' => $hasDescription,
			'descriptionPreview' => $preview,
			'url' => null,
		];
	}

	/** @param array<string, mixed> $card @return list<string> */
	private function assignedUsers(array $card): array {
		$result = [];
		foreach ($card['assignedUsers'] ?? [] as $assigned) {
			if (!is_array($assigned)) {
				continue;
			}
			$uid = $assigned['uid'] ?? ($assigned['participant']['uid'] ?? null);
			if (is_string($uid) && $uid !== '') {
				$result[] = $uid;
			}
		}
		return array_values(array_unique($result));
	}
}
