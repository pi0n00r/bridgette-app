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

namespace OCA\Bridgette\Storage;

use OC\Files\Storage\Wrapper\Wrapper;
use OCA\Bridgette\Exception\ApiException;
use OCA\Bridgette\Service\EtagGuard;
use OCA\Bridgette\Service\FileMutationContext;

final class FileMutationStorageWrapper extends Wrapper {
	private readonly FileMutationContext $context;
	private readonly EtagGuard $etagGuard;

	/** @param array{storage:mixed,context:FileMutationContext,etag_guard:EtagGuard} $arguments */
	public function __construct(array $arguments) {
		parent::__construct($arguments);
		$this->context = $arguments['context'];
		$this->etagGuard = $arguments['etag_guard'];
	}

	#[\Override]
	public function file_put_contents(string $path, mixed $data): int|float|false {
		$storage = $this->getWrapperStorage();
		if ($this->context->isActiveFor($storage->getId(), $path)) {
			if ($this->context->isCreate()) {
				if ($storage->file_exists($path)) {
					throw ApiException::conflict('The file already exists.');
				}
			} else {
				$expectedEtag = $this->context->expectedEtag();
				if ($expectedEtag === null || !$storage->file_exists($path)) {
					throw ApiException::precondition('The file changed; read it again before retrying.');
				}
				$this->etagGuard->assertMatches($expectedEtag, $this->etagGuard->strongFile($storage, $path));
			}
		}

		return parent::file_put_contents($path, $data);
	}
}
