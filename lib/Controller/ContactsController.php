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

use OCA\Bridgette\Service\ContactService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

final class ContactsController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		LoggerInterface $logger,
		private readonly ContactService $contacts,
	) {
		parent::__construct($appName, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function addressBooks(): DataResponse {
		return $this->respond(fn (): array => $this->contacts->addressBooks());
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(string $book, string $query = '', int $limit = 100, int $offset = 0): DataResponse {
		return $this->respond(fn (): array => $this->contacts->index($book, $query, $limit, $offset));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function read(string $book, string $uri): DataResponse {
		return $this->respond(fn (): array => $this->contacts->read($book, $uri));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function create(string $book, string $uri, string $vcardBase64): DataResponse {
		return $this->respondMutation(fn (): array => $this->contacts->create($book, $uri, $vcardBase64), 201);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function replace(string $book, string $uri, string $vcardBase64, string $etag): DataResponse {
		return $this->respondMutation(fn (): array => $this->contacts->replace($book, $uri, $vcardBase64, $etag));
	}

	/**
	 * @param array<string, string> $set
	 * @param list<string> $remove
	 * @param list<array{name:string,value:string,params?:array<string,string>}> $add
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function patch(string $book, string $uri, string $etag, array $set = [], array $remove = [], array $add = []): DataResponse {
		return $this->respondMutation(fn (): array => $this->contacts->patch($book, $uri, $etag, $set, $remove, $add));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function delete(string $book, string $uri, string $etag): DataResponse {
		return $this->respondMutation(fn (): array => $this->contacts->delete($book, $uri, $etag));
	}
}
