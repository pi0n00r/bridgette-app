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

use OCA\Bridgette\Service\CalendarService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

final class CalendarsController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		LoggerInterface $logger,
		private readonly CalendarService $calendars,
	) {
		parent::__construct($appName, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(): DataResponse {
		return $this->respond(fn (): array => $this->calendars->index());
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function objects(string $calendar, string $component = '', int $limit = 100, int $offset = 0): DataResponse {
		return $this->respond(fn (): array => $this->calendars->objects($calendar, $component, $limit, $offset));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function read(string $calendar, string $uri): DataResponse {
		return $this->respond(fn (): array => $this->calendars->read($calendar, $uri));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function create(string $calendar, string $uri, string $icalendarBase64): DataResponse {
		return $this->respondMutation(fn (): array => $this->calendars->create($calendar, $uri, $icalendarBase64), 201);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function replace(string $calendar, string $uri, string $icalendarBase64, string $etag): DataResponse {
		return $this->respondMutation(fn (): array => $this->calendars->replace($calendar, $uri, $icalendarBase64, $etag));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function delete(string $calendar, string $uri, string $etag): DataResponse {
		return $this->respondMutation(fn (): array => $this->calendars->delete($calendar, $uri, $etag));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function completeTodo(string $calendar, string $uri, string $etag, ?string $recurrenceId = null, ?string $completed = null): DataResponse {
		return $this->respondMutation(fn (): array => $this->calendars->completeTodo($calendar, $uri, $etag, $recurrenceId, $completed));
	}
}
