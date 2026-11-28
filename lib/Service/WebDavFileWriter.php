<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Gary Bajaj
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Bridgette\Service;

use OCA\Bridgette\Exception\ApiException;
use OCP\Http\Client\IClientService;
use OCP\IRequest;
use OCP\IURLGenerator;

final class WebDavFileWriter {
	private const FORWARDED_APP_API_HEADERS = [
		'AA-VERSION',
		'EX-APP-ID',
		'EX-APP-VERSION',
		'AUTHORIZATION-APP-API',
		'AA-REQUEST-ID',
	];

	public function __construct(
		private readonly CurrentUser $currentUser,
		private readonly IClientService $clientService,
		private readonly IURLGenerator $urlGenerator,
		private readonly IRequest $request,
	) {
	}

	public function put(string $path, string $content, ?string $etag, bool $create): ?string {
		$headers = $this->authenticationHeaders();
		$headers['Content-Type'] = 'application/octet-stream';
		if ($create) {
			$headers['If-None-Match'] = '*';
		} else {
			if ($etag === null) {
				throw ApiException::precondition('An ETag from a fresh read is required to replace a file.');
			}
			$headers['If-Match'] = $this->quoteEtag($etag);
		}

		$url = rtrim($this->urlGenerator->linkToRemote('dav'), '/')
			. '/files/' . rawurlencode($this->currentUser->id())
			. '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
		$response = $this->clientService->newClient()->put($url, [
			'allow_redirects' => false,
			'body' => $content,
			'headers' => $headers,
			'http_errors' => false,
			'nextcloud' => ['allow_local_address' => true],
			'timeout' => 120,
		]);

		$status = $response->getStatusCode();
		if (!in_array($status, [200, 201, 204], true)) {
			$this->throwForStatus($status, $create);
		}
		return $this->normalizeEtag($response->getHeader('ETag'));
	}

	/** @return array<string, string> */
	private function authenticationHeaders(): array {
		$authorization = trim($this->request->getHeader('Authorization'));
		if ($authorization !== '') {
			return ['Authorization' => $authorization];
		}

		$headers = [];
		foreach (self::FORWARDED_APP_API_HEADERS as $name) {
			$value = trim($this->request->getHeader($name));
			if ($value !== '') {
				$headers[$name] = $value;
			}
		}
		if (!isset($headers['AUTHORIZATION-APP-API'], $headers['EX-APP-ID'])) {
			throw ApiException::forbidden('Mutating API requests require explicit API or AppAPI authentication.');
		}
		return $headers;
	}

	private function quoteEtag(string $etag): string {
		$etag = trim($etag);
		if (str_starts_with($etag, '"') || str_starts_with($etag, 'W/"')) {
			return $etag;
		}
		return '"' . addcslashes($etag, "\\\"") . '"';
	}

	private function normalizeEtag(string $etag): ?string {
		$etag = trim($etag);
		if ($etag === '') {
			return null;
		}
		if (str_starts_with($etag, 'W/')) {
			$etag = substr($etag, 2);
		}
		return trim($etag, '"');
	}

	private function throwForStatus(int $status, bool $create): never {
		if ($status === 412) {
			throw $create
				? ApiException::conflict('The file already exists.')
				: ApiException::precondition('The file changed; read it again before retrying.');
		}
		if (in_array($status, [409, 423], true)) {
			throw ApiException::conflict('The file changed concurrently; read it again before retrying.');
		}
		if ($status === 404) {
			throw ApiException::notFound('The file or parent folder does not exist.');
		}
		if (in_array($status, [401, 403], true)) {
			throw ApiException::forbidden('Nextcloud refused the authenticated file write.');
		}
		throw new \RuntimeException('Nextcloud WebDAV returned HTTP ' . $status . ' for the file write.');
	}
}
