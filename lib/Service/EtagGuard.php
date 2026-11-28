<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Gary Bajaj
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Bridgette\Service;

use OCA\Bridgette\Exception\ApiException;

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
}
