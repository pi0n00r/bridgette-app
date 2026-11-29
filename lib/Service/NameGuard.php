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

final class NameGuard {
	public function objectName(string $value, string $label): string {
		$value = trim($value);
		if ($value === '' || $value === '.' || $value === '..' || str_contains($value, "\0") || str_contains($value, '/') || str_contains($value, '\\')) {
			throw ApiException::badRequest("Invalid $label.");
		}
		return $value;
	}

	public function filePath(string $path): string {
		$path = ltrim($path, '/');
		if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\')) {
			throw ApiException::badRequest('Invalid file path.');
		}
		$parts = explode('/', $path);
		foreach ($parts as $part) {
			if ($part === '' || $part === '.' || $part === '..') {
				throw ApiException::badRequest('File paths must be normalized and stay inside the user folder.');
			}
		}
		return implode('/', $parts);
	}
}
