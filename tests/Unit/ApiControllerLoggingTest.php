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

namespace OCP {
	interface IRequest {
	}
}

namespace Psr\Log {
	interface LoggerInterface {
		public function error(string|\Stringable $message, array $context = []): void;
	}
}

namespace OCP\AppFramework {
	class Controller {
		public function __construct(string $appName, \OCP\IRequest $request) {
		}
	}
}

namespace OCP\AppFramework\Http {
	class DataResponse {
		public function __construct(private readonly array $data, private readonly int $status = 200) {
		}

		public function getStatus(): int {
			return $this->status;
		}

		public function getData(): array {
			return $this->data;
		}
	}
}

namespace OCA\Bridgette\Tests\Unit {
	use OCA\Bridgette\Controller\ApiController;
	use OCP\IRequest;
	use PHPUnit\Framework\TestCase;
	use Psr\Log\LoggerInterface;

	final class ApiControllerLoggingTest extends TestCase {
	public function testUnexpectedExceptionDoesNotExposeTenantDataToLogs(): void {
		$request = $this->createMock(IRequest::class);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects(self::once())
			->method('error')
			->with('Bridgette request failed', ['exception_class' => \RuntimeException::class]);
		$controller = new class('bridgette', $request, $logger) extends ApiController {
			public function invoke(callable $operation): \OCP\AppFramework\Http\DataResponse {
				return $this->respond($operation);
			}
		};

		$response = $controller->invoke(static function (): never {
			throw new \RuntimeException('Private Documents/secret.txt at https://tenant.example/private');
		});

		self::assertSame(500, $response->getStatus());
		self::assertSame('internal_error', $response->getData()['error']);
	}
}
}
