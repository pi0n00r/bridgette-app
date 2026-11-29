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
use OCA\DAV\CardDAV\CardDavBackend;
use Sabre\VObject\Component\VCard;
use Sabre\VObject\Reader;

final class ContactService {
	public function __construct(
		private readonly CardDavBackend $backend,
		private readonly CurrentUser $currentUser,
		private readonly NameGuard $nameGuard,
		private readonly EtagGuard $etagGuard,
		private readonly VCardPatcher $patcher,
		private readonly DavMutationGuard $mutationGuard,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function addressBooks(): array {
		$principal = $this->currentUser->principal();
		$result = [];
		foreach ($this->backend->getUsersOwnAddressBooks($principal) as $book) {
			$result[] = [
				'uri' => $book['uri'],
				'display_name' => $book['{DAV:}displayname'] ?? $book['uri'],
				'sync_token' => (string)($book['{http://sabredav.org/ns}sync-token'] ?? '0'),
			];
		}
		return $result;
	}

	/** @return array<string, mixed> */
	public function index(string $book, string $query = '', int $limit = 100, int $offset = 0): array {
		$bookData = $this->ownedBook($book);
		$limit = max(1, min(200, $limit));
		$offset = max(0, $offset);
		$query = mb_strtolower(trim($query));
		$matches = [];
		foreach ($this->backend->getCards($bookData['id']) as $card) {
			if ($query !== '' && !str_contains(mb_strtolower($card['carddata']), $query)) {
				continue;
			}
			$matches[] = $this->summary($card);
		}
		$total = count($matches);
		return [
			'contacts' => array_slice($matches, $offset, $limit),
			'total' => $total,
			'offset' => $offset,
			'limit' => $limit,
		];
	}

	/** @return array<string, mixed> */
	public function read(string $book, string $uri): array {
		$bookData = $this->ownedBook($book);
		$uri = $this->nameGuard->objectName($uri, 'contact URI');
		$card = $this->backend->getCard($bookData['id'], $uri);
		if ($card === false) {
			throw ApiException::notFound('The contact does not exist.');
		}
		return $this->cardResult($bookData['uri'], $card);
	}

	/** @return array<string, mixed> */
	public function create(string $book, string $uri, string $vcardBase64): array {
		$bookData = $this->ownedBook($book);
		$uri = $this->nameGuard->objectName($uri, 'contact URI');
		$vcard = $this->decodeAndValidate($vcardBase64);
		$this->mutationGuard->contactCreate($bookData['id'], $uri, function () use ($bookData, $uri, $vcard): void {
			if ($this->backend->getCard($bookData['id'], $uri) !== false) {
				throw ApiException::conflict('A contact with this URI already exists.');
			}
			$this->backend->createCard($bookData['id'], $uri, $vcard);
		});
		return $this->verifiedResult($bookData['uri'], $uri, $vcard);
	}

	/** @return array<string, mixed> */
	public function replace(string $book, string $uri, string $vcardBase64, string $etag): array {
		$bookData = $this->ownedBook($book);
		$uri = $this->nameGuard->objectName($uri, 'contact URI');
		$vcard = $this->decodeAndValidate($vcardBase64);
		$this->mutationGuard->contact($bookData['id'], $uri, function () use ($bookData, $uri, $vcard, $etag): void {
			$current = $this->requiredCard($bookData['id'], $uri);
			$this->etagGuard->assertMatches($etag, $current['etag']);
			$this->backend->updateCard($bookData['id'], $uri, $vcard);
		});
		return $this->verifiedResult($bookData['uri'], $uri, $vcard);
	}

	/**
	 * @param array<string, string> $set
	 * @param list<string> $remove
	 * @param list<array{name:string,value:string,params?:array<string,string>}> $add
	 * @return array<string, mixed>
	 */
	public function patch(string $book, string $uri, string $etag, array $set, array $remove, array $add): array {
		$bookData = $this->ownedBook($book);
		$uri = $this->nameGuard->objectName($uri, 'contact URI');
		$updated = $this->mutationGuard->contact($bookData['id'], $uri, function () use ($bookData, $uri, $etag, $set, $remove, $add): string {
			$current = $this->requiredCard($bookData['id'], $uri);
			$this->etagGuard->assertMatches($etag, $current['etag']);
			$updated = $this->patcher->patch($current['carddata'], $set, $remove, $add);
			$this->backend->updateCard($bookData['id'], $uri, $updated);
			return $updated;
		});
		$result = $this->read($bookData['uri'], $uri);
		if (!hash_equals(hash('sha256', $updated), $result['sha256'])) {
			throw new \RuntimeException('Contact verification failed after write.');
		}
		return $result;
	}

	/** @return array<string, mixed> */
	public function delete(string $book, string $uri, string $etag): array {
		$bookData = $this->ownedBook($book);
		$uri = $this->nameGuard->objectName($uri, 'contact URI');
		$this->mutationGuard->contact($bookData['id'], $uri, function () use ($bookData, $uri, $etag): void {
			$current = $this->requiredCard($bookData['id'], $uri);
			$this->etagGuard->assertMatches($etag, $current['etag']);
			if (!$this->backend->deleteCard($bookData['id'], $uri)) {
				throw new \RuntimeException('Contact deletion was not acknowledged.');
			}
		});
		return ['deleted' => true, 'book' => $bookData['uri'], 'uri' => $uri];
	}

	/** @return array<string, mixed> */
	private function ownedBook(string $uri): array {
		$uri = $this->nameGuard->objectName($uri, 'address book URI');
		$principal = $this->currentUser->principal();
		foreach ($this->backend->getUsersOwnAddressBooks($principal) as $book) {
			if (($book['uri'] ?? null) === $uri) {
				return $book;
			}
		}
		throw ApiException::notFound('The owned address book does not exist.');
	}

	/** @return array<string, mixed> */
	private function requiredCard(int|string $bookId, string $uri): array {
		$card = $this->backend->getCard($bookId, $uri);
		if ($card === false) {
			throw ApiException::notFound('The contact does not exist.');
		}
		return $card;
	}

	private function decodeAndValidate(string $encoded): string {
		$raw = base64_decode($encoded, true);
		if ($raw === false) {
			throw ApiException::badRequest('vcard_base64 is not valid base64.');
		}
		try {
			$card = Reader::read($raw, Reader::OPTION_FORGIVING);
			if (!$card instanceof VCard || !isset($card->UID)) {
				throw new \InvalidArgumentException('A VCARD with UID is required.');
			}
		} catch (\Throwable $exception) {
			throw ApiException::badRequest('Invalid vCard: ' . $exception->getMessage());
		}
		return $raw;
	}

	/** @param array<string, mixed> $card @return array<string, mixed> */
	private function summary(array $card): array {
		$result = [
			'uri' => $card['uri'],
			'etag' => $card['etag'],
			'uid' => $card['uid'] ?? null,
			'size' => (int)$card['size'],
			'sha256' => hash('sha256', $card['carddata']),
		];
		try {
			/** @var VCard $parsed */
			$parsed = Reader::read($card['carddata'], Reader::OPTION_FORGIVING);
			$result['full_name'] = isset($parsed->FN) ? (string)$parsed->FN : null;
			$result['emails'] = array_values(array_map(static fn ($property): string => (string)$property, iterator_to_array($parsed->select('EMAIL'))));
			$result['phones'] = array_values(array_map(static fn ($property): string => (string)$property, iterator_to_array($parsed->select('TEL'))));
			$result['has_photo'] = isset($parsed->PHOTO);
		} catch (\Throwable) {
			$result['parse_error'] = true;
		}
		return $result;
	}

	/** @param array<string, mixed> $card @return array<string, mixed> */
	private function cardResult(string $book, array $card): array {
		return $this->summary($card) + [
			'book' => $book,
			'vcard_base64' => base64_encode($card['carddata']),
		];
	}

	/** @return array<string, mixed> */
	private function verifiedResult(string $book, string $uri, string $expected): array {
		$result = $this->read($book, $uri);
		if (!hash_equals(hash('sha256', $expected), $result['sha256'])) {
			throw new \RuntimeException('Contact verification failed after write.');
		}
		return $result;
	}
}
