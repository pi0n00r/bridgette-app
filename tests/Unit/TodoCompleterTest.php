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

use OCA\Bridgette\Service\TodoCompleter;
use PHPUnit\Framework\TestCase;
use Sabre\VObject\Reader;

final class TodoCompleterTest extends TestCase {
	private const RECURRING = "BEGIN:VCALENDAR\r\n"
		. "VERSION:2.0\r\n"
		. "PRODID:-//Bridgette test//EN\r\n"
		. "BEGIN:VTODO\r\nUID:monthly\r\nSUMMARY:Monthly reconciliation\r\nDTSTART:20261128T130000\r\nRRULE:FREQ=MONTHLY\r\nEND:VTODO\r\n"
		. "BEGIN:VTODO\r\nUID:monthly\r\nRECURRENCE-ID:20261028T130000\r\nSTATUS:COMPLETED\r\nPERCENT-COMPLETE:100\r\nCOMPLETED:20261029T010203Z\r\nEND:VTODO\r\n"
		. "BEGIN:VTODO\r\nUID:monthly\r\nRECURRENCE-ID:20261128T130000\r\nSTATUS:NEEDS-ACTION\r\nEND:VTODO\r\n"
		. "END:VCALENDAR\r\n";

	public function testMasterCompletionWritesAllThreeProperties(): void {
		$result = (new TodoCompleter())->complete(self::RECURRING, null, '2026-11-28T18:30:00-05:00');
		$calendar = Reader::read($result['data']);
		$master = array_values(array_filter($calendar->select('VTODO'), static fn ($todo): bool => !isset($todo->{'RECURRENCE-ID'})))[0];

		self::assertSame('COMPLETED', (string)$master->STATUS);
		self::assertSame('100', (string)$master->{'PERCENT-COMPLETE'});
		self::assertSame('20261128T233000Z', (string)$master->COMPLETED);
		self::assertCount(3, $calendar->select('VTODO'));
	}

	public function testMaterializedOccurrenceCompletionDoesNotTouchSiblings(): void {
		$result = (new TodoCompleter())->complete(self::RECURRING, '20261128T130000', '2026-11-28T20:00:00Z');
		$calendar = Reader::read($result['data']);
		$byRecurrence = [];
		foreach ($calendar->select('VTODO') as $todo) {
			if (isset($todo->{'RECURRENCE-ID'})) {
				$byRecurrence[(string)$todo->{'RECURRENCE-ID'}] = $todo;
			}
		}

		self::assertSame('20261029T010203Z', (string)$byRecurrence['20261028T130000']->COMPLETED);
		self::assertSame('COMPLETED', (string)$byRecurrence['20261128T130000']->STATUS);
		self::assertSame('100', (string)$byRecurrence['20261128T130000']->{'PERCENT-COMPLETE'});
	}

	public function testRetryWithoutTimestampPreservesExistingCompletedValue(): void {
		$first = (new TodoCompleter())->complete(self::RECURRING, '20261128T130000', '2026-11-28T20:00:00Z');
		$second = (new TodoCompleter())->complete($first['data'], '20261128T130000');

		self::assertSame('20261128T200000Z', $second['completed']);
	}
}
