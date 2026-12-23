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

use OCA\Bridgette\Exception\ApiException;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

abstract class ApiController extends Controller {
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct($appName, $request);
	}

	/** @param callable(): array<string, mixed>|list<mixed> $operation */
	protected function respond(callable $operation, int $successStatus = 200): DataResponse {
		try {
			return new DataResponse($operation(), $successStatus);
		} catch (ApiException $exception) {
			return new DataResponse([
				'error' => $exception->getErrorCode(),
				'message' => $exception->getMessage(),
			], $exception->getHttpStatus());
		} catch (\Throwable $exception) {
			$this->logger->error('Bridgette request failed', ['exception_class' => $exception::class]);
			return new DataResponse([
				'error' => 'internal_error',
				'message' => 'The operation could not be completed.',
			], 500);
		}
	}

	/** @param callable(): array<string, mixed>|list<mixed> $operation */
	protected function respondMutation(callable $operation, int $successStatus = 200): DataResponse {
		return $this->respond(function () use ($operation): array {
			if (trim($this->request->getHeader('Cookie')) !== '') {
				throw ApiException::forbidden('Mutating API requests do not accept browser session cookies.');
			}
			return $operation();
		}, $successStatus);
	}
}
