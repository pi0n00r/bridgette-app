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
use OCA\Bridgette\Service\VCardPatcher;
use PHPUnit\Framework\TestCase;

final class VCardPatcherTest extends TestCase {
	private const CARD = "BEGIN:VCARD\r\n"
		. "VERSION:3.0\r\n"
		. "UID:contact-1\r\n"
		. "FN:Kosta Barber\r\n"
		. "TEL;TYPE=CELL:+14165550100\r\n"
		. "PHOTO;ENCODING=b;TYPE=JPEG:abc\r\n def\r\n"
		. "NOTE:This folded note stays exactly as it was before the edit and\r\n continues here\r\n"
		. "X-BARBER-NAME:Kosta\r\n"
		. "END:VCARD\r\n";

	public function testNoopIsByteExact(): void {
		self::assertSame(self::CARD, (new VCardPatcher())->patch(self::CARD, [], [], []));
	}

	public function testBlankPhysicalLineIsPreserved(): void {
		$card = str_replace("X-BARBER-NAME:Kosta\r\n", "X-BARBER-NAME:Kosta\r\n\r\n", self::CARD);
		$updated = (new VCardPatcher())->patch($card, ['FN' => 'Kosta'], [], []);

		self::assertStringContainsString("X-BARBER-NAME:Kosta\r\n\r\nEND:VCARD", $updated);
	}

	public function testChangingCellPreservesPhotoNoteAndExtensionBytes(): void {
		$updated = (new VCardPatcher())->patch(self::CARD, ['TEL;TYPE=CELL' => '+14165550200'], [], []);

		self::assertStringContainsString("TEL;TYPE=CELL:+14165550200\r\n", $updated);
		self::assertStringContainsString("PHOTO;ENCODING=b;TYPE=JPEG:abc\r\n def\r\n", $updated);
		self::assertStringContainsString("NOTE:This folded note stays exactly as it was before the edit and\r\n continues here\r\n", $updated);
		self::assertStringContainsString("X-BARBER-NAME:Kosta\r\n", $updated);
	}

	public function testAddAndRemoveDoNotRewriteOtherLines(): void {
		$updated = (new VCardPatcher())->patch(
			self::CARD,
			[],
			['X-BARBER-NAME'],
			[['name' => 'EMAIL', 'value' => 'kosta@example.test', 'params' => ['TYPE' => 'WORK']]],
		);

		self::assertStringNotContainsString('X-BARBER-NAME', $updated);
		self::assertStringContainsString("EMAIL;TYPE=WORK:kosta@example.test\r\nEND:VCARD", $updated);
		self::assertStringContainsString("PHOTO;ENCODING=b;TYPE=JPEG:abc\r\n def\r\n", $updated);
	}

	public function testRejectsRawLineBreaksInPatchValuesAndParameters(): void {
		$patcher = new VCardPatcher();
		$operations = [
			fn () => $patcher->patch(self::CARD, ['FN' => "Gary\r\nX-INJECTED:true"], [], []),
			fn () => $patcher->patch(self::CARD, [], [], [['name' => 'EMAIL', 'value' => "a@example.test\nX-INJECTED:true"]]),
			fn () => $patcher->patch(self::CARD, [], [], [[
				'name' => 'EMAIL',
				'value' => 'a@example.test',
				'params' => ['TYPE' => "HOME\r\nX:1"],
			]]),
		];

		foreach ($operations as $operation) {
			try {
				$operation();
				self::fail('Expected a bad-request exception.');
			} catch (ApiException $exception) {
				self::assertSame(400, $exception->getHttpStatus());
			}
		}
	}

	public function testQuotedParameterDelimitersArePreservedAndMatched(): void {
		$card = str_replace('TEL;TYPE=CELL:', 'TEL;TYPE="CELL";X-LABEL="Desk:west;phone":', self::CARD);
		$updated = (new VCardPatcher())->patch($card, ['TEL;TYPE=CELL' => '+14165550300'], [], []);

		self::assertStringContainsString("TEL;TYPE=\"CELL\";X-LABEL=\"Desk:west;phone\":+14165550300\r\n", $updated);
	}

	public function testQuotedTypeListMatchesIndividualMembers(): void {
		$card = str_replace('TEL;TYPE=CELL:', 'TEL;TYPE="work,cell,voice":', self::CARD);
		$updated = (new VCardPatcher())->patch($card, ['TEL;TYPE=CELL' => '+14165550310'], [], []);

		self::assertStringContainsString("TEL;TYPE=\"work,cell,voice\":+14165550310\r\n", $updated);
	}

	public function testAddedDelimiterParameterIsQuoted(): void {
		$updated = (new VCardPatcher())->patch(self::CARD, [], [], [[
			'name' => 'EMAIL',
			'value' => 'gary@example.test',
			'params' => ['X-LABEL' => 'Desk:west'],
		]]);

		self::assertStringContainsString("EMAIL;X-LABEL=\"Desk:west\":gary@example.test\r\n", $updated);
	}

	public function testQuotedCommaDoesNotBecomeAParameterList(): void {
		$card = str_replace('TEL;TYPE=CELL:', 'TEL;TYPE=CELL;X-LABEL="ACME,Inc":', self::CARD);
		$updated = (new VCardPatcher())->patch($card, [], ['TEL;X-LABEL=ACME'], []);

		self::assertStringContainsString("TEL;TYPE=CELL;X-LABEL=\"ACME,Inc\":+14165550100\r\n", $updated);
		$removed = (new VCardPatcher())->patch($card, [], ['TEL;X-LABEL=ACME,Inc'], []);
		self::assertStringNotContainsString('TEL;TYPE=CELL;X-LABEL', $removed);
	}

	public function testUnquotedExtensionParameterListMatchesIndividualMembers(): void {
		$card = str_replace('TEL;TYPE=CELL:', 'TEL;TYPE=CELL;X-TAGS=red,blue:', self::CARD);
		$updated = (new VCardPatcher())->patch($card, ['TEL;X-TAGS=blue' => '+14165550320'], [], []);

		self::assertStringContainsString("TEL;TYPE=CELL;X-TAGS=red,blue:+14165550320\r\n", $updated);
	}

	public function testAddedListParameterKeepsSeparateValues(): void {
		$updated = (new VCardPatcher())->patch(self::CARD, [], [], [[
			'name' => 'TEL',
			'value' => '+14165550400',
			'params' => ['TYPE' => 'HOME,VOICE'],
		]]);

		self::assertStringContainsString("TEL;TYPE=HOME,VOICE:+14165550400\r\n", $updated);
	}

	public function testAddedScalarCommaParameterIsQuoted(): void {
		$updated = (new VCardPatcher())->patch(self::CARD, [], [], [[
			'name' => 'EMAIL',
			'value' => 'gary@example.test',
			'params' => ['X-LABEL' => 'ACME, Inc'],
		]]);

		self::assertStringContainsString("EMAIL;X-LABEL=\"ACME, Inc\":gary@example.test\r\n", $updated);
	}
}
