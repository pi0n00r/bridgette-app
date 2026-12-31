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

namespace OCA\Bridgette\Tests\Unit;

use OCA\Bridgette\Service\DeckService;
use PHPUnit\Framework\TestCase;

final class DeckServiceCompatibilityTest extends TestCase {
	public function testUnresolvedBoardSharesAndOwnerSurviveSerialization(): void {
		$board = [
			'id' => 1,
			'owner' => 'former-owner',
			'acl' => [
				['participant' => 'former-group', 'type' => 1],
				['participant' => ['uid' => 'alice', 'displayname' => null], 'type' => 0],
			],
		];
		$object = new class($board) implements \JsonSerializable {
			public function __construct(private array $board) {
			}

			public function jsonSerialize(): array {
				return $this->board;
			}
		};

		self::assertSame($board, $this->invoke('arrayValue', $object));
	}

	public function testCompletedCardSummaryPreservesCompletion(): void {
		$card = ['id' => 7, 'title' => 'Finished', 'done' => '2026-12-26T12:00:00Z'];

		$summary = $this->invoke('cardSummary', $card, 2, 140);

		self::assertSame('deck_card', $summary['doc_type']);
		self::assertSame($card['done'], $summary['done']);
		self::assertTrue($this->invoke('includeCard', $card, 'done', null, null));
		self::assertFalse($this->invoke('includeCard', $card, 'open', null, null));
	}

	public function testOpenCardSummaryKeepsNullCompletion(): void {
		$card = ['id' => 8, 'title' => 'Unfinished', 'done' => null];

		self::assertNull($this->invoke('cardSummary', $card, 2, 140)['done']);
		self::assertTrue($this->invoke('includeCard', $card, 'open', null, null));
		self::assertFalse($this->invoke('includeCard', $card, 'done', null, null));
	}

	public function testDueDateBoundsRequireOffsetsAndCompareExactInstants(): void {
		$after = $this->invoke('dueDateBound', '2027-01-04T10:00:00+02:00', 'dueAfter');
		$before = $this->invoke('dueDateBound', '2027-01-04T09:00:00Z', 'dueBefore');
		self::assertLessThan($before, $after);
		$this->expectException(\OCA\Bridgette\Exception\ApiException::class);
		$this->invoke('dueDateBound', '2027-01-04T09:00:00', 'dueBefore');
	}

	public function testDueDateBoardFilterCanNarrowLargeAccessibleSet(): void {
		$boards = array_map(static fn (int $id): array => ['id' => $id], range(1, 101));

		self::assertCount(101, $this->invoke('selectDueDateBoards', $boards, null));
		self::assertSame([['id' => 73]], $this->invoke('selectDueDateBoards', $boards, 73));
		self::assertSame([], $this->invoke('selectDueDateBoards', $boards, 999));
		$this->expectException(\OCA\Bridgette\Exception\ApiException::class);
		$this->invoke('selectDueDateBoards', $boards, 0);
	}

	public function testInvalidCardDateIsIgnored(): void {
		self::assertNull($this->invoke('cardDueDate', 'not-a-date'));
		self::assertNull($this->invoke('cardDueDate', null));
	}

	private function invoke(string $method, mixed ...$arguments): mixed {
		$service = (new \ReflectionClass(DeckService::class))->newInstanceWithoutConstructor();

		return (new \ReflectionMethod(DeckService::class, $method))->invoke($service, ...$arguments);
	}
}
