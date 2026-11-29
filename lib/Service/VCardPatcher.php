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
use Sabre\VObject\Reader;

/**
 * A line-oriented vCard patcher. Untouched logical lines retain their exact
 * original bytes, including line folding, property case, and line endings.
 */
final class VCardPatcher {
	private const FOLD_LIMIT = 75;
	private const LIST_PARAMETERS = ['PID' => true, 'SORT-AS' => true, 'TYPE' => true];

	/**
	 * @param array<string, string> $set
	 * @param list<string> $remove
	 * @param list<array{name:string,value:string,params?:array<string,string>}> $add
	 */
	public function patch(string $raw, array $set, array $remove, array $add): string {
		$this->validate($raw);
		$ending = substr_count($raw, "\r\n") >= substr_count(str_replace("\r\n", '', $raw), "\n") ? "\r\n" : "\n";
		$lines = $this->parse($raw);

		foreach ($set as $selector => $value) {
			if (!is_string($selector) || !is_string($value)) {
				throw ApiException::badRequest('Every set entry must map a property selector to a string value.');
			}
			$this->assertSingleLine($value, 'vCard property value');
			$found = false;
			foreach ($lines as &$line) {
				if (!$line['removed'] && $this->matches($line, $selector)) {
					$line['value'] = $value;
					$line['modified'] = true;
					$found = true;
					break;
				}
			}
			unset($line);
			if (!$found) {
				throw ApiException::badRequest("No vCard property matches selector $selector.");
			}
		}

		foreach ($remove as $selector) {
			if (!is_string($selector)) {
				throw ApiException::badRequest('Every remove entry must be a property selector.');
			}
			foreach ($lines as &$line) {
				if ($this->matches($line, $selector)) {
					$line['removed'] = true;
				}
			}
			unset($line);
		}

		foreach ($add as $property) {
			if (!isset($property['name'], $property['value']) || !is_string($property['name']) || !is_string($property['value'])) {
				throw ApiException::badRequest('Every add entry requires string name and value fields.');
			}
			$name = strtoupper(trim($property['name']));
			if (!preg_match('/^[A-Z0-9-]+$/', $name)) {
				throw ApiException::badRequest('Invalid vCard property name.');
			}
			$this->assertSingleLine($property['value'], 'vCard property value');
			$params = [];
			foreach (($property['params'] ?? []) as $key => $value) {
				if (!is_string($key) || !is_string($value) || !preg_match('/^[A-Za-z0-9-]+$/', $key)) {
					throw ApiException::badRequest('Invalid vCard property parameter.');
				}
				$this->assertSingleLine($value, 'vCard property parameter');
				$params[] = [$key, $value];
			}
			$newLine = [
				'name' => $name,
				'params' => $params,
				'head' => $this->renderHead($name, $params),
				'value' => $property['value'],
				'original' => '',
				'modified' => true,
				'removed' => false,
			];
			$insertAt = count($lines);
			foreach ($lines as $index => $line) {
				if ($line['name'] === 'END') {
					$insertAt = $index;
					break;
				}
			}
			array_splice($lines, $insertAt, 0, [$newLine]);
		}

		$out = '';
		foreach ($lines as $line) {
			if ($line['removed']) {
				continue;
			}
			if (!$line['modified']) {
				$out .= $line['original'];
				continue;
			}
			$out .= $this->fold($line['head'] . ':' . $line['value'], $ending);
		}
		$this->validate($out);
		return $out;
	}

	/** @return list<array{name:string,params:list<array{string,string}>,head:string,value:string,original:string,modified:bool,removed:bool}> */
	private function parse(string $raw): array {
		$parts = preg_split('/(\r\n|\n)/', $raw, -1, PREG_SPLIT_DELIM_CAPTURE);
		$physical = [];
		for ($i = 0; $i < count($parts); $i += 2) {
			$content = $parts[$i] ?? '';
			$ending = $parts[$i + 1] ?? '';
			if ($content === '' && $ending === '') {
				continue;
			}
			$physical[] = [$content, $ending];
		}

		$logical = [];
		foreach ($physical as [$content, $ending]) {
			if ($logical !== [] && $content !== '' && ($content[0] === ' ' || $content[0] === "\t")) {
				$index = array_key_last($logical);
				$logical[$index]['unfolded'] .= substr($content, 1);
				$logical[$index]['original'] .= $content . $ending;
				continue;
			}
			if ($logical !== [] && trim($content) === '') {
				$index = array_key_last($logical);
				$logical[$index]['original'] .= $content . $ending;
				continue;
			}
			$logical[] = ['unfolded' => $content, 'original' => $content . $ending];
		}

		$result = [];
		foreach ($logical as $item) {
			$colon = $this->findDelimiter($item['unfolded'], ':');
			if ($colon === false) {
				throw ApiException::badRequest('Malformed vCard property line.');
			}
			$head = substr($item['unfolded'], 0, $colon);
			$value = substr($item['unfolded'], $colon + 1);
			$chunks = $this->splitOutsideQuotes($head, ';');
			$name = strtoupper((string)array_shift($chunks));
			$params = [];
			foreach ($chunks as $chunk) {
				[$key, $parameterValue] = array_pad(explode('=', $chunk, 2), 2, '');
				$params[] = [$key, $parameterValue];
			}
			$result[] = [
				'name' => $name,
				'params' => $params,
				'head' => $head,
				'value' => $value,
				'original' => $item['original'],
				'modified' => false,
				'removed' => false,
			];
		}
		return $result;
	}

	/** @param array{name:string,params:list<array{string,string}>} $line */
	private function matches(array $line, string $selector): bool {
		$parts = explode(';', strtoupper(trim($selector)));
		if (array_shift($parts) !== $line['name']) {
			return false;
		}
		foreach ($parts as $wanted) {
			[$wantedKey, $wantedValue] = array_pad(explode('=', $wanted, 2), 2, '');
			$matched = false;
			foreach ($line['params'] as [$key, $value]) {
				$values = $this->parameterValues($key, $value);
				if (strtoupper($key) === $wantedKey && in_array($wantedValue, array_map('strtoupper', $values), true)) {
					$matched = true;
					break;
				}
			}
			if (!$matched) {
				return false;
			}
		}
		return true;
	}

	/** @param list<array{string,string}> $params */
	private function renderHead(string $name, array $params): string {
		$head = $name;
		foreach ($params as [$key, $value]) {
			$head .= ';' . $key . '=' . $this->encodeParameter($key, $value);
		}
		return $head;
	}

	private function encodeParameter(string $key, string $value): string {
		if (str_contains($value, '"')) {
			throw ApiException::badRequest('vCard property parameters must not contain double quotes.');
		}
		if (isset(self::LIST_PARAMETERS[strtoupper($key)])) {
			return implode(',', array_map($this->encodeParameterValue(...), $this->splitOutsideQuotes($value, ',')));
		}
		return $this->encodeParameterValue($value);
	}

	/** @return list<string> */
	private function parameterValues(string $key, string $value): array {
		$values = [];
		foreach ($this->splitOutsideQuotes($value, ',') as $part) {
			$unquoted = $this->unquoteParameter($part);
			if (isset(self::LIST_PARAMETERS[strtoupper($key)])) {
				array_push($values, ...explode(',', $unquoted));
			} else {
				$values[] = $unquoted;
			}
		}
		return $values;
	}

	private function encodeParameterValue(string $value): string {
		return preg_match('/[,:;]/', $value) === 1 ? '"' . $value . '"' : $value;
	}

	private function unquoteParameter(string $value): string {
		$value = trim($value);
		if (strlen($value) >= 2 && $value[0] === '"' && $value[strlen($value) - 1] === '"') {
			return substr($value, 1, -1);
		}
		return $value;
	}

	private function findDelimiter(string $value, string $delimiter): int|false {
		$quoted = false;
		for ($index = 0, $length = strlen($value); $index < $length; $index++) {
			if ($value[$index] === '"') {
				$quoted = !$quoted;
			} elseif (!$quoted && $value[$index] === $delimiter) {
				return $index;
			}
		}
		return false;
	}

	/** @return list<string> */
	private function splitOutsideQuotes(string $value, string $delimiter): array {
		$parts = [];
		$start = 0;
		$quoted = false;
		for ($index = 0, $length = strlen($value); $index < $length; $index++) {
			if ($value[$index] === '"') {
				$quoted = !$quoted;
			} elseif (!$quoted && $value[$index] === $delimiter) {
				$parts[] = substr($value, $start, $index - $start);
				$start = $index + 1;
			}
		}
		$parts[] = substr($value, $start);
		return $parts;
	}

	private function fold(string $line, string $ending): string {
		$out = '';
		$remaining = $line;
		$first = true;
		while (strlen($remaining) > ($first ? self::FOLD_LIMIT : self::FOLD_LIMIT - 1)) {
			$limit = $first ? self::FOLD_LIMIT : self::FOLD_LIMIT - 1;
			$chunk = mb_strcut($remaining, 0, $limit, 'UTF-8');
			$out .= ($first ? '' : ' ') . $chunk . $ending;
			$remaining = substr($remaining, strlen($chunk));
			$first = false;
		}
		return $out . ($first ? '' : ' ') . $remaining . $ending;
	}

	private function assertSingleLine(string $value, string $label): void {
		if (str_contains($value, "\r") || str_contains($value, "\n")) {
			throw ApiException::badRequest("The $label must not contain raw line breaks.");
		}
	}

	private function validate(string $raw): void {
		try {
			$card = Reader::read($raw, Reader::OPTION_FORGIVING);
			if (strtoupper($card->name) !== 'VCARD') {
				throw new \InvalidArgumentException('Not a vCard.');
			}
		} catch (\Throwable $exception) {
			throw ApiException::badRequest('Invalid vCard: ' . $exception->getMessage());
		}
	}
}
