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

namespace OCA\Bridgette\Tests\Unit;

use OCA\Bridgette\Exception\ApiException;
use OCA\Bridgette\Service\NameGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NameGuardTest extends TestCase {
	public function testNormalizesLeadingSlash(): void {
		self::assertSame('Documents/report.txt', (new NameGuard())->filePath('/Documents/report.txt'));
	}

	public function testPreservesFilenameWhitespace(): void {
		self::assertSame('Documents/ report.txt ', (new NameGuard())->filePath('Documents/ report.txt '));
	}

	#[DataProvider('invalidPaths')]
	public function testRejectsTraversalAndAmbiguousPaths(string $path): void {
		$this->expectException(ApiException::class);
		(new NameGuard())->filePath($path);
	}

	/** @return list<array{string}> */
	public static function invalidPaths(): array {
		return [[''], ['../secret'], ['Documents//report'], ['Documents/./report'], ['Documents\\report']];
	}
}
