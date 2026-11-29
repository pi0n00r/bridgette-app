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

namespace OCA\Bridgette\AppInfo;

use OC\Files\Filesystem;
use OCA\Bridgette\Service\EtagGuard;
use OCA\Bridgette\Service\FileMutationContext;
use OCA\Bridgette\Storage\FileMutationStorageWrapper;
use OCA\Bridgette\Listener\SabrePluginAddListener;
use OCA\DAV\Events\SabrePluginAddEvent;
use OCP\AppFramework\App;
use OCP\AppFramework\Bootstrap\IBootContext;
use OCP\AppFramework\Bootstrap\IBootstrap;
use OCP\AppFramework\Bootstrap\IRegistrationContext;
use OCP\Files\Storage\IStorage;
use OCP\Util;

final class Application extends App implements IBootstrap {
	public const APP_ID = 'bridgette';

	public function __construct(array $urlParams = []) {
		parent::__construct(self::APP_ID, $urlParams);
	}

	public function register(IRegistrationContext $context): void {
		Util::connectHook('OC_Filesystem', 'preSetup', $this, 'addStorageWrapper');
		$context->registerEventListener(SabrePluginAddEvent::class, SabrePluginAddListener::class);
	}

	public function boot(IBootContext $context): void {
	}

	/** @internal Nextcloud storage-wrapper registration has no public bootstrap API. */
	public function addStorageWrapper(): void {
		$mutationContext = $this->getContainer()->get(FileMutationContext::class);
		$etagGuard = $this->getContainer()->get(EtagGuard::class);
		Filesystem::addStorageWrapper(
			'bridgette',
			static fn (string $mountPoint, IStorage $storage): FileMutationStorageWrapper => new FileMutationStorageWrapper([
				'storage' => $storage,
				'context' => $mutationContext,
				'etag_guard' => $etagGuard,
			]),
			// Encryption uses priority 2 and translates file_put_contents() into
			// stream writes. Priority 1 keeps this plaintext guard outside it.
			1,
		);
	}
}
