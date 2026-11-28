<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Gary Bajaj
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Bridgette\Controller;

use OCA\Bridgette\Service\FileService;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\DataResponse;
use OCP\IRequest;
use Psr\Log\LoggerInterface;

final class FilesController extends ApiController {
	public function __construct(
		string $appName,
		IRequest $request,
		LoggerInterface $logger,
		private readonly FileService $files,
	) {
		parent::__construct($appName, $request, $logger);
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function read(string $path): DataResponse {
		return $this->respond(fn (): array => $this->files->read($path));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function index(string $path = ''): DataResponse {
		return $this->respond(fn (): array => $this->files->listing($path));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function search(string $scope = '', ?string $namePattern = null, ?string $mimeType = null, int $limit = 250): DataResponse {
		return $this->respond(fn (): array => $this->files->search($scope, $namePattern, $mimeType, $limit));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function createDirectory(string $path): DataResponse {
		return $this->respondMutation(fn (): array => $this->files->createDirectory($path));
	}

	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function write(string $path, string $contentBase64, ?string $etag = null, bool $create = false): DataResponse {
		return $this->respondMutation(
			fn (): array => $this->files->write($path, $contentBase64, $etag, $create),
			$create ? 201 : 200,
		);
	}
}
