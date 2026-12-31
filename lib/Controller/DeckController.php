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

namespace OCA\Bridgette\Controller;

use OCA\Bridgette\Service\DeckService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

final class DeckController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		LoggerInterface $logger,
		private readonly DeckService $deck,
	) {
		parent::__construct($appName, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function overview(
		int $boardId,
		string $status = 'open',
		?string $label = null,
		?string $assignedTo = null,
		int $descriptionPreviewLength = 140,
	): DataResponse {
		return $this->respond(fn (): array => $this->deck->boardOverview(
			$boardId,
			$status,
			$label,
			$assignedTo,
			$descriptionPreviewLength,
		));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function dueDateCards(
		?string $dueBefore = null,
		?string $dueAfter = null,
		?string $assignedTo = null,
		int $limit = 25,
		?int $boardId = null,
	): DataResponse {
		return $this->respond(fn (): array => $this->deck->dueDateCards($dueBefore, $dueAfter, $assignedTo, $limit, $boardId));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function readCard(int $boardId, int $stackId, int $cardId): DataResponse {
		return $this->respond(fn (): array => $this->deck->readCard($boardId, $stackId, $cardId));
	}
}
