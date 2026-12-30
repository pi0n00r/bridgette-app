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

return [
	'routes' => [
		['name' => 'files#index', 'url' => '/api/v1/files', 'verb' => 'GET'],
		['name' => 'files#search', 'url' => '/api/v1/files/search', 'verb' => 'GET'],
		['name' => 'files#createDirectory', 'url' => '/api/v1/files/directory', 'verb' => 'POST'],
		['name' => 'files#read', 'url' => '/api/v1/files/content', 'verb' => 'GET'],
		['name' => 'files#write', 'url' => '/api/v1/files/content', 'verb' => 'PUT'],
		['name' => 'deck#dueDateCards', 'url' => '/api/v1/deck/due-dates', 'verb' => 'GET'],
		['name' => 'deck#overview', 'url' => '/api/v1/deck/{boardId}', 'verb' => 'GET'],
		['name' => 'deck#readCard', 'url' => '/api/v1/deck/{boardId}/stacks/{stackId}/cards/{cardId}', 'verb' => 'GET'],
		['name' => 'files#readSharedNote', 'url' => '/api/v1/notes/shared/{fileId}', 'verb' => 'GET'],
		['name' => 'contacts#addressBooks', 'url' => '/api/v1/contacts/addressbooks', 'verb' => 'GET'],
		['name' => 'contacts#index', 'url' => '/api/v1/contacts', 'verb' => 'GET'],
		['name' => 'contacts#read', 'url' => '/api/v1/contacts/{book}/{uri}', 'verb' => 'GET'],
		['name' => 'contacts#create', 'url' => '/api/v1/contacts/{book}/{uri}', 'verb' => 'POST'],
		['name' => 'contacts#replace', 'url' => '/api/v1/contacts/{book}/{uri}', 'verb' => 'PUT'],
		['name' => 'contacts#patch', 'url' => '/api/v1/contacts/{book}/{uri}', 'verb' => 'PATCH'],
		['name' => 'contacts#delete', 'url' => '/api/v1/contacts/{book}/{uri}', 'verb' => 'DELETE'],
		['name' => 'calendars#index', 'url' => '/api/v1/calendars', 'verb' => 'GET'],
		['name' => 'calendars#objects', 'url' => '/api/v1/calendars/{calendar}/objects', 'verb' => 'GET'],
		['name' => 'calendars#read', 'url' => '/api/v1/calendars/{calendar}/objects/{uri}', 'verb' => 'GET'],
		['name' => 'calendars#create', 'url' => '/api/v1/calendars/{calendar}/objects/{uri}', 'verb' => 'POST'],
		['name' => 'calendars#replace', 'url' => '/api/v1/calendars/{calendar}/objects/{uri}', 'verb' => 'PUT'],
		['name' => 'calendars#delete', 'url' => '/api/v1/calendars/{calendar}/objects/{uri}', 'verb' => 'DELETE'],
		['name' => 'calendars#completeTodo', 'url' => '/api/v1/calendars/{calendar}/objects/{uri}/complete-todo', 'verb' => 'POST'],
	],
];
