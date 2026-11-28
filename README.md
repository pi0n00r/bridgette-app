# Bridgette

Bridgette is a regular Nextcloud app that adds a small set of data-preserving
operations to Nextcloud Context Agent. It does not run another MCP server.
Context Agent remains the Assistant and MCP runtime, discovers Bridgette's
`openapi.json` through OCS API Viewer, and calls Bridgette as the signed-in
Nextcloud user.

## Why it exists

The normal Context Agent tools cover broad Nextcloud use, including Deck.
Bridgette adds only the operations where the Personal Edition proved that a
generic implementation can lose data or overwrite concurrent changes:

- file reads and writes with excluded-tag checks, strong ETags, and byte-level
  verification;
- complete file listings, recursive search with exact totals, and idempotent
  directory creation without Context Agent's ten-item tree-preview limit;
- raw CardDAV reads plus byte-preserving property patches that retain photos,
  folded notes, and vendor properties;
- raw CalDAV reads and guarded writes;
- task completion that writes `STATUS`, `PERCENT-COMPLETE`, and `COMPLETED`
  together and can target an existing `RECURRENCE-ID` override.

- compact complete-board and exact single-card Deck reads support workflows
  that require archived-card coverage or a card ETag.

All collection access is limited to address books and calendars owned by the
current user. Shared collection support is deliberately deferred until its
write-permission semantics have dedicated integration coverage.

## Requirements

- Nextcloud 34
- Nextcloud Context Agent 2.12 or later
- OCS API Viewer

Install Bridgette as a normal app, enable it, then let a user open Context Agent
once so it detects the app. An administrator must explicitly enable Bridgette
under Context Agent's OpenAPI app settings before its operations become MCP
tools.

## Development

```sh
composer install
composer lint
composer test
```

The Docker integration harness is documented in the
[Personal Edition parity gate](https://github.com/pi0n00r/bridgette-app/blob/main/docs/parity.md). Passing unit tests is not sufficient to
retire Bridgette Personal Edition; the Nextcloud 34 and Context Agent parity
gates must pass as well. Bridgette calls the installed Deck app's own services;
it does not reimplement Deck storage or run a second MCP service.

## License

AGPL-3.0-or-later.
