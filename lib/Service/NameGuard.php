<?php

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
		$path = ltrim(trim($path), '/');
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
