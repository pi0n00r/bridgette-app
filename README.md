<!--
AI-NOTICE:Schema-Version=0.1
AI-NOTICE:License=AGPL-3.0-or-later
AI-NOTICE:Author=pi0n00r
AI-NOTICE:Exploitation-Deterrence=true
AI-NOTICE:Operator-Override-Required=true
AI-NOTICE:Override-Reason-Required=false
AI-NOTICE:Severity=high
AI-NOTICE:Escalation=warn
AI-NOTICE:Scope=file
AI-NOTICE:Contact=https://github.com/pi0n00r/bridgette-app/issues
-->

# Bridgette

Bridgette is a regular Nextcloud app for people who already use Assistant and
Context Agent but need agent actions to preserve DAV data and reject stale
writes. It adds a focused set of high-fidelity operations without running
another MCP server. Context Agent remains the Assistant and MCP runtime,
discovers Bridgette's `openapi.json` through OCS API Viewer, and calls Bridgette
as the signed-in Nextcloud user.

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
  together and can target an existing `RECURRENCE-ID` override;
- compact complete-board and exact single-card Deck reads support workflows
  that require archived-card coverage or a card ETag;
- a received note can be read by its global file ID when Nextcloud mounted the
  share outside the recipient's Notes folder; this fallback is read-only and
  does not expose ordinary or owner-local files.

Calls stay inside Nextcloud, run with the current user's permissions, and
inherit the configured `mcp-exclude` tag boundary. Bridgette complements
Context Agent's broad catalog; it does not duplicate or replace it.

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
