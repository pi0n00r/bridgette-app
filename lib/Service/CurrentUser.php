<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: 2026 Gary Bajaj
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Bridgette\Service;

use OCA\Bridgette\Exception\ApiException;
use OCP\IUserSession;

final class CurrentUser {
	public function __construct(private readonly IUserSession $userSession) {
	}

	public function id(): string {
		$user = $this->userSession->getUser();
		if ($user === null) {
			throw ApiException::unauthenticated();
		}
		return $user->getUID();
	}

	public function principal(): string {
		return 'principals/users/' . $this->id();
	}
}
