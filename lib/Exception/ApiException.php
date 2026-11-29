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

namespace OCA\Bridgette\Exception;

final class ApiException extends \RuntimeException {
	public function __construct(
		string $message,
		private readonly int $httpStatus,
		private readonly string $errorCode,
	) {
		parent::__construct($message);
	}

	public function getHttpStatus(): int {
		return $this->httpStatus;
	}

	public function getErrorCode(): string {
		return $this->errorCode;
	}

	public static function badRequest(string $message): self {
		return new self($message, 400, 'bad_request');
	}

	public static function unauthenticated(): self {
		return new self('Authentication is required.', 401, 'unauthenticated');
	}

	public static function forbidden(string $message): self {
		return new self($message, 403, 'forbidden');
	}

	public static function notFound(string $message): self {
		return new self($message, 404, 'not_found');
	}

	public static function conflict(string $message): self {
		return new self($message, 409, 'conflict');
	}

	public static function precondition(string $message): self {
		return new self($message, 412, 'precondition_failed');
	}

	public static function tooLarge(string $message): self {
		return new self($message, 413, 'payload_too_large');
	}
}
