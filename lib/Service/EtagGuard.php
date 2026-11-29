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
use OCP\Files\Storage\IStorage;

final class EtagGuard {
	public function assertMatches(string $expected, string $current): void {
		if (str_starts_with(trim($expected), 'W/')) {
			throw ApiException::precondition('A strong ETag is required; weak ETags are not accepted.');
		}
		$normalizedExpected = $this->normalize($expected);
		$normalizedCurrent = $this->normalize($current);
		if ($normalizedExpected === '' || !hash_equals($normalizedCurrent, $normalizedExpected)) {
			throw ApiException::precondition('The resource changed after it was read. Read it again before writing.');
		}
	}

	public function normalize(string $etag): string {
		$etag = trim($etag);
		if (strlen($etag) >= 2 && $etag[0] === '"' && $etag[-1] === '"') {
			return substr($etag, 1, -1);
		}
		return $etag;
	}

	public function strongContent(string $content): string {
		return '"sha256:' . hash('sha256', $content) . '"';
	}

	public function strongFile(IStorage $storage, string $path): string {
		$hash = $storage->hash('sha256', $path, false);
		if (is_string($hash) && $hash !== '') {
			return '"sha256:' . strtolower($hash) . '"';
		}

		$stream = $storage->fopen($path, 'rb');
		if (!is_resource($stream)) {
			throw ApiException::conflict('The file could not be fingerprinted; read it again before retrying.');
		}
		try {
			$context = hash_init('sha256');
			if (hash_update_stream($context, $stream) === false) {
				throw ApiException::conflict('The file could not be fingerprinted; read it again before retrying.');
			}
			return '"sha256:' . hash_final($context) . '"';
		} finally {
			fclose($stream);
		}
	}
}
