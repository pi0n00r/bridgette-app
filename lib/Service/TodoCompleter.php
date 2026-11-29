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
use Sabre\VObject\Component\VCalendar;
use Sabre\VObject\Component\VTodo;
use Sabre\VObject\Reader;

final class TodoCompleter {
	/** @return array{data:string,completed:string,recurrence_id:?string} */
	public function complete(string $raw, ?string $recurrenceId = null, ?string $completed = null): array {
		try {
			$calendar = Reader::read($raw);
			if (!$calendar instanceof VCalendar) {
				throw new \InvalidArgumentException('A VCALENDAR resource is required.');
			}
		} catch (\Throwable $exception) {
			throw ApiException::badRequest('Invalid iCalendar data: ' . $exception->getMessage());
		}

		$target = $this->selectTodo($calendar, $recurrenceId);
		$this->setProperty($target, 'STATUS', 'COMPLETED');
		$this->setProperty($target, 'PERCENT-COMPLETE', '100');

		if ($completed === null && isset($target->COMPLETED) && (string)$target->COMPLETED !== '') {
			$completedValue = (string)$target->COMPLETED;
		} else {
			$completedValue = $this->completedValue($completed);
			$this->setProperty($target, 'COMPLETED', $completedValue);
		}

		$serialized = $calendar->serialize();
		Reader::read($serialized);
		return [
			'data' => $serialized,
			'completed' => $completedValue,
			'recurrence_id' => isset($target->{'RECURRENCE-ID'}) ? (string)$target->{'RECURRENCE-ID'} : null,
		];
	}

	private function selectTodo(VCalendar $calendar, ?string $recurrenceId): VTodo {
		$todos = array_values(array_filter(
			iterator_to_array($calendar->children()),
			static fn ($component): bool => $component instanceof VTodo,
		));
		foreach ($todos as $todo) {
			$current = isset($todo->{'RECURRENCE-ID'}) ? (string)$todo->{'RECURRENCE-ID'} : null;
			if ($recurrenceId !== null && $current === $recurrenceId) {
				return $todo;
			}
			if ($recurrenceId === null && $current === null) {
				return $todo;
			}
		}
		if ($recurrenceId === null && count($todos) === 1) {
			return $todos[0];
		}
		throw ApiException::notFound($recurrenceId === null
			? 'No master VTODO exists in this resource.'
			: 'No VTODO matches the requested recurrence_id.');
	}

	private function completedValue(?string $completed): string {
		try {
			$instant = $completed === null || trim($completed) === ''
				? new \DateTimeImmutable('now', new \DateTimeZone('UTC'))
				: new \DateTimeImmutable($completed);
		} catch (\Throwable $exception) {
			throw ApiException::badRequest('completed must be an ISO-8601 timestamp.');
		}
		return $instant->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
	}

	private function setProperty(VTodo $todo, string $name, string $value): void {
		if (isset($todo->{$name})) {
			$todo->{$name}->setValue($value);
			return;
		}
		$todo->add($name, $value);
	}
}
