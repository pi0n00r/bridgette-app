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
use OCA\DAV\CalDAV\CalDavBackend;
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Reader;

final class CalendarService {
	public function __construct(
		private readonly CalDavBackend $backend,
		private readonly CurrentUser $currentUser,
		private readonly NameGuard $nameGuard,
		private readonly EtagGuard $etagGuard,
		private readonly TodoCompleter $todoCompleter,
		private readonly DavMutationGuard $mutationGuard,
	) {
	}

	/** @return list<array<string, mixed>> */
	public function index(): array {
		$principal = $this->currentUser->principal();
		$result = [];
		foreach ($this->backend->getUsersOwnCalendars($principal) as $calendar) {
			$result[] = [
				'uri' => $calendar['uri'],
				'display_name' => (string)($calendar['{DAV:}displayname'] ?? $calendar['uri']),
				'sync_token' => (string)($calendar['{http://sabredav.org/ns}sync-token'] ?? '0'),
			];
		}
		return $result;
	}

	/** @return array<string, mixed> */
	public function objects(string $calendar, string $component = '', int $limit = 100, int $offset = 0): array {
		$calendarData = $this->ownedCalendar($calendar);
		$limit = max(1, min(200, $limit));
		$offset = max(0, $offset);
		$component = strtolower(trim($component));
		$rows = array_values(array_filter(
			$this->backend->getCalendarObjects($calendarData['id']),
			static fn (array $row): bool => $component === '' || ($row['component'] ?? '') === $component,
		));
		usort($rows, static fn (array $left, array $right): int => strcmp($left['uri'], $right['uri']));
		$total = count($rows);
		$result = [];
		foreach (array_slice($rows, $offset, $limit) as $row) {
			$full = $this->backend->getCalendarObject($calendarData['id'], $row['uri']);
			if ($full !== null) {
				$result[] = $this->summary($full);
			}
		}
		return [
			'objects' => $result,
			'total' => $total,
			'offset' => $offset,
			'limit' => $limit,
		];
	}

	/** @return array<string, mixed> */
	public function read(string $calendar, string $uri): array {
		$calendarData = $this->ownedCalendar($calendar);
		$uri = $this->nameGuard->objectName($uri, 'calendar object URI');
		$object = $this->backend->getCalendarObject($calendarData['id'], $uri);
		if ($object === null || ($object['{http://nextcloud.com/ns}deleted-at'] ?? null) !== null) {
			throw ApiException::notFound('The calendar object does not exist.');
		}
		return $this->objectResult($calendarData['uri'], $object);
	}

	/** @return array<string, mixed> */
	public function create(string $calendar, string $uri, string $icalendarBase64): array {
		$calendarData = $this->ownedCalendar($calendar);
		$uri = $this->nameGuard->objectName($uri, 'calendar object URI');
		$data = $this->decodeAndValidate($icalendarBase64);
		$this->mutationGuard->calendarCreate($calendarData['id'], $uri, function () use ($calendarData, $uri, $data): void {
			if ($this->backend->getCalendarObject($calendarData['id'], $uri) !== null) {
				throw ApiException::conflict('A calendar object with this URI already exists.');
			}
			$this->backend->createCalendarObject($calendarData['id'], $uri, $data);
		});
		return $this->verifiedResult($calendarData['uri'], $uri, $data);
	}

	/** @return array<string, mixed> */
	public function replace(string $calendar, string $uri, string $icalendarBase64, string $etag): array {
		$calendarData = $this->ownedCalendar($calendar);
		$uri = $this->nameGuard->objectName($uri, 'calendar object URI');
		$data = $this->decodeAndValidate($icalendarBase64);
		$this->mutationGuard->calendar($calendarData['id'], $uri, function () use ($calendarData, $uri, $data, $etag): void {
			$current = $this->requiredObject($calendarData['id'], $uri);
			$this->etagGuard->assertMatches($etag, $current['etag']);
			$this->backend->updateCalendarObject($calendarData['id'], $uri, $data);
		});
		return $this->verifiedResult($calendarData['uri'], $uri, $data);
	}

	/** @return array<string, mixed> */
	public function completeTodo(string $calendar, string $uri, string $etag, ?string $recurrenceId = null, ?string $completed = null): array {
		$calendarData = $this->ownedCalendar($calendar);
		$uri = $this->nameGuard->objectName($uri, 'calendar object URI');
		$completion = $this->mutationGuard->calendar($calendarData['id'], $uri, function () use ($calendarData, $uri, $etag, $recurrenceId, $completed): array {
			$current = $this->requiredObject($calendarData['id'], $uri);
			$this->etagGuard->assertMatches($etag, $current['etag']);
			$completion = $this->todoCompleter->complete($current['calendardata'], $recurrenceId, $completed);
			$this->backend->updateCalendarObject($calendarData['id'], $uri, $completion['data']);
			return $completion;
		});
		$result = $this->read($calendarData['uri'], $uri);
		$result['completion'] = [
			'status' => 'COMPLETED',
			'percent_complete' => 100,
			'completed' => $completion['completed'],
			'recurrence_id' => $completion['recurrence_id'],
		];
		return $result;
	}

	/** @return array<string, mixed> */
	public function delete(string $calendar, string $uri, string $etag): array {
		$calendarData = $this->ownedCalendar($calendar);
		$uri = $this->nameGuard->objectName($uri, 'calendar object URI');
		$this->mutationGuard->calendar($calendarData['id'], $uri, function () use ($calendarData, $uri, $etag): void {
			$current = $this->requiredObject($calendarData['id'], $uri);
			$this->etagGuard->assertMatches($etag, $current['etag']);
			$this->backend->deleteCalendarObject($calendarData['id'], $uri);
		});
		return ['deleted' => true, 'calendar' => $calendarData['uri'], 'uri' => $uri];
	}

	/** @return array<string, mixed> */
	private function ownedCalendar(string $uri): array {
		$uri = $this->nameGuard->objectName($uri, 'calendar URI');
		$principal = $this->currentUser->principal();
		foreach ($this->backend->getUsersOwnCalendars($principal) as $calendar) {
			if (($calendar['uri'] ?? null) === $uri) {
				return $calendar;
			}
		}
		throw ApiException::notFound('The owned calendar does not exist.');
	}

	/** @return array<string, mixed> */
	private function requiredObject(int|string $calendarId, string $uri): array {
		$object = $this->backend->getCalendarObject($calendarId, $uri);
		if ($object === null || ($object['{http://nextcloud.com/ns}deleted-at'] ?? null) !== null) {
			throw ApiException::notFound('The calendar object does not exist.');
		}
		return $object;
	}

	private function decodeAndValidate(string $encoded): string {
		$data = base64_decode($encoded, true);
		if ($data === false) {
			throw ApiException::badRequest('icalendar_base64 is not valid base64.');
		}
		try {
			$calendar = Reader::read($data);
			if (!$calendar instanceof VCalendar || ($calendar->select('VEVENT') === [] && $calendar->select('VTODO') === [])) {
				throw new \InvalidArgumentException('A VCALENDAR with VEVENT or VTODO is required.');
			}
		} catch (\Throwable $exception) {
			throw ApiException::badRequest('Invalid iCalendar data: ' . $exception->getMessage());
		}
		return $data;
	}

	/** @param array<string, mixed> $object @return array<string, mixed> */
	private function summary(array $object): array {
		$result = [
			'uri' => $object['uri'],
			'etag' => $object['etag'],
			'uid' => $object['uid'] ?? null,
			'component' => $object['component'] ?? null,
			'size' => (int)$object['size'],
			'sha256' => hash('sha256', $object['calendardata']),
		];
		try {
			/** @var VCalendar $parsed */
			$parsed = Reader::read($object['calendardata']);
			$components = array_merge($parsed->select('VTODO'), $parsed->select('VEVENT'));
			$primary = null;
			foreach ($components as $candidate) {
				if (!isset($candidate->{'RECURRENCE-ID'})) {
					$primary = $candidate;
					break;
				}
			}
			$primary ??= $components[0] ?? null;
			if ($primary !== null) {
				$result['summary'] = isset($primary->SUMMARY) ? (string)$primary->SUMMARY : null;
				$result['dtstart'] = isset($primary->DTSTART) ? (string)$primary->DTSTART : null;
				$result['due'] = isset($primary->DUE) ? (string)$primary->DUE : null;
				$result['status'] = isset($primary->STATUS)
					? (string)$primary->STATUS
					: ($primary->name === 'VTODO' ? 'NEEDS-ACTION' : null);
				$result['percent_complete'] = isset($primary->{'PERCENT-COMPLETE'}) ? (int)(string)$primary->{'PERCENT-COMPLETE'} : null;
				$result['recurring'] = isset($primary->RRULE);
				$result['override_count'] = count(array_filter($components, static fn ($candidate): bool => isset($candidate->{'RECURRENCE-ID'})));
			}
		} catch (\Throwable) {
			$result['parse_error'] = true;
		}
		return $result;
	}

	/** @param array<string, mixed> $object @return array<string, mixed> */
	private function objectResult(string $calendar, array $object): array {
		return $this->summary($object) + [
			'calendar' => $calendar,
			'icalendar_base64' => base64_encode($object['calendardata']),
		];
	}

	/** @return array<string, mixed> */
	private function verifiedResult(string $calendar, string $uri, string $expected): array {
		$result = $this->read($calendar, $uri);
		if (!hash_equals(hash('sha256', $expected), $result['sha256'])) {
			throw new \RuntimeException('Calendar verification failed after write.');
		}
		return $result;
	}
}
