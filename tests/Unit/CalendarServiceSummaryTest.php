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

use OCA\Bridgette\Service\CalendarService;
use PHPUnit\Framework\TestCase;

final class CalendarServiceSummaryTest extends TestCase {
	public function testTodoWithoutStatusIsReportedAsNeedsAction(): void {
		$result = $this->summarize(
			"BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VTODO\r\n"
			. "UID:missing-status\r\nSUMMARY:Unfinished task\r\nEND:VTODO\r\nEND:VCALENDAR\r\n",
			'vtodo',
		);

		self::assertSame('NEEDS-ACTION', $result['status']);
	}

	public function testEventWithoutStatusRemainsUnspecified(): void {
		$result = $this->summarize(
			"BEGIN:VCALENDAR\r\nVERSION:2.0\r\nBEGIN:VEVENT\r\n"
			. "UID:event\r\nSUMMARY:Ordinary event\r\nDTSTART:20261203T170000Z\r\n"
			. "END:VEVENT\r\nEND:VCALENDAR\r\n",
			'vevent',
		);

		self::assertNull($result['status']);
	}

	/** @return array<string, mixed> */
	private function summarize(string $data, string $component): array {
		$service = (new \ReflectionClass(CalendarService::class))->newInstanceWithoutConstructor();
		$summary = new \ReflectionMethod(CalendarService::class, 'summary');

		return $summary->invoke($service, [
			'uri' => 'item.ics',
			'etag' => 'etag',
			'uid' => 'uid',
			'component' => $component,
			'size' => strlen($data),
			'calendardata' => $data,
		]);
	}
}
