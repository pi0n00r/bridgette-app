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

Bridgette lets Nextcloud Assistant find and edit files, update contacts without
losing photos or custom fields, manage calendars and recurring tasks, read
shared notes, and review entire Deck boards.

Bridgette fits beside Assistant and Context Agent. It does not run another MCP
server or replace Context Agent's broad tool catalog. Context Agent discovers
Bridgette through OCS API Viewer, then makes its operations available to
Assistant and external AI clients through the existing MCP connection. Every
call runs as the signed-in Nextcloud user and stays inside Nextcloud.

For Nextcloud-only deployments, the App replaces running a separate, full MCP
server. The standalone Bridgette MCP server remains available in Personal and
Multi-user editions when a separate endpoint is needed.

## What you can ask it to do

Use Bridgette when an agent needs to:

- change a contact while retaining its photo, folded notes, and vendor-specific
  fields;
- complete one occurrence of a repeating task without damaging the remaining
  series;
- update a file only if no person or other client changed it after the agent
  read it;
- enumerate a complete folder or search result instead of relying on a short
  preview;
- review a complete Deck board, including archived cards, or read one exact
  card with its current version marker;
- read a received shared note even when Nextcloud mounted it outside the user's
  Notes folder.

## The problem it solves

Context Agent connects Assistant and external AI clients to Nextcloud and
covers broad everyday use, including Deck. Some housekeeping jobs need more:
a folder or board may otherwise be shown only in part, saving a contact may
drop details, and editing a file or task may undo a newer change. Bridgette
gives Assistant purpose-built actions for those jobs:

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

- Nextcloud 34 or 35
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
[compatibility and regression gates](https://github.com/pi0n00r/bridgette-app/blob/main/docs/parity.md).
Release acceptance covers supported Nextcloud versions and Context Agent
integration in addition to unit tests. Bridgette calls the installed Deck
app's own services; it does not reimplement Deck storage or run a second MCP
service.

## License

AGPL-3.0-or-later.
