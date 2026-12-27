<?php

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

	private function invoke(string $method, mixed ...$arguments): mixed {
		$service = (new \ReflectionClass(DeckService::class))->newInstanceWithoutConstructor();

		return (new \ReflectionMethod(DeckService::class, $method))->invoke($service, ...$arguments);
	}
}
