<?php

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
			$this->logger->error('Bridgette request failed', ['exception' => $exception]);
			return new DataResponse([
				'error' => 'internal_error',
				'message' => 'The operation could not be completed.',
			], 500);
		}
	}

	/** @param callable(): array<string, mixed>|list<mixed> $operation */
	protected function respondMutation(callable $operation, int $successStatus = 200): DataResponse {
		return $this->respond(function () use ($operation): array {
			$authorization = trim($this->request->getHeader('Authorization'));
			$appApiAuthorization = trim($this->request->getHeader('AUTHORIZATION-APP-API'));
			if ($authorization === '' && $appApiAuthorization === '') {
				throw ApiException::forbidden('Mutating API requests require explicit API or AppAPI authentication.');
			}
			if (trim($this->request->getHeader('Cookie')) !== '') {
				throw ApiException::forbidden('Mutating API requests do not accept browser session cookies.');
			}
			return $operation();
		}, $successStatus);
	}
}
