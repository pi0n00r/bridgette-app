<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Gary Bajaj
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Bridgette\Tests\Contract;

use PHPUnit\Framework\TestCase;

final class OpenApiContractTest extends TestCase {
	public function testContextAgentReceivesTheCuratedToolSet(): void {
		$spec = json_decode((string)file_get_contents(__DIR__ . '/../../openapi.json'), true, flags: JSON_THROW_ON_ERROR);
		$operations = [];
		foreach ($spec['paths'] as $path => $pathItem) {
			self::assertStringStartsWith('/index.php/apps/bridgette/api/v1/', $path);
			foreach (['get', 'post', 'put', 'patch', 'delete'] as $method) {
				if (isset($pathItem[$method])) {
					$operations[] = $pathItem[$method]['operationId'];
				}
			}
		}

		self::assertSame([
			'listFiles', 'searchFiles', 'createDirectory', 'readFile', 'writeFile',
			'deckBoardOverview', 'readDeckCard', 'listAddressBooks', 'listContacts',
			'readContact', 'createContact', 'replaceContact', 'patchContact', 'deleteContact',
			'listCalendars', 'listCalendarObjects', 'readCalendarObject',
			'createCalendarObject', 'replaceCalendarObject', 'deleteCalendarObject', 'completeTodo',
		], $operations);
		self::assertCount(count(array_unique($operations)), $operations);
		foreach ($operations as $operation) {
			self::assertLessThanOrEqual(64, strlen('bridgette_' . $operation));
		}
	}
}
