<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Gary Bajaj
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Bridgette\Tests\Unit;

use OCA\Bridgette\Exception\ApiException;
use OCA\Bridgette\Service\EtagGuard;
use PHPUnit\Framework\TestCase;

final class EtagGuardTest extends TestCase {
	public function testQuotedAndBareEtagsMatch(): void {
		(new EtagGuard())->assertMatches('"abc"', 'abc');
		$this->addToAssertionCount(1);
	}

	public function testStaleEtagFailsClosed(): void {
		$this->expectException(ApiException::class);
		$this->expectExceptionCode(0);
		(new EtagGuard())->assertMatches('old', 'new');
	}

	public function testWeakEtagIsRejected(): void {
		$this->expectException(ApiException::class);
		(new EtagGuard())->assertMatches('W/"abc"', 'abc');
	}
}
