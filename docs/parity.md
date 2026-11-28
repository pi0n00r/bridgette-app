# Personal Edition parity gate

The original Personal Edition stays available until all gates below pass on the
same candidate release.

## Bridgette-owned behavior

1. **Files**
   - Reads return exact bytes, a strong SHA-256 content ETag, size, MIME type,
     and SHA-256.
   - Existing writes require a fresh strong ETag and verify stored bytes.
   - New writes are explicit and never silently replace an existing path.
   - A file or ancestor tagged `mcp-exclude` is rejected.
   - Payloads larger than the old 1 MiB WebDAV threshold pass without
     truncation.
2. **Contacts**
   - Reads return exact vCard bytes and ETag.
   - Property patches preserve untouched PHOTO, X-properties, folded NOTE
     lines, property parameters, and line endings byte-for-byte.
   - Replace, patch, and delete reject stale or weak ETags.
   - Only current-user-owned address books are exposed.
3. **Calendar and Tasks**
   - Reads retain the complete VCALENDAR resource, including VTIMEZONE and
     recurrence overrides.
   - Replace and delete reject stale or weak ETags.
   - Completing a task writes `STATUS:COMPLETED`,
     `PERCENT-COMPLETE:100`, and a UTC `COMPLETED` value together.
   - A supplied recurrence ID updates only that existing materialized VTODO
     override; all sibling overrides remain present.
   - Only current-user-owned calendars are exposed.

## Context Agent-owned behavior

Context Agent remains responsible for MCP v2 transport, authentication,
per-user execution, Assistant chat, action confirmation, and its curated Deck
tools. Bridgette App does not duplicate them. The fresh-stack contract gate
installs the Deck release for Nextcloud 34 and exercises board sharing, stack
management, card create/edit/move/archive, labels, assignment, and comments
through the same HTTP contracts Context Agent uses.

## Release acceptance

- PHP lint and unit suite pass.
- `openapi.json` generates exactly the expected unique Context Agent tools.
- Fresh Nextcloud 34 installs and enables the packaged app.
- The compatible Deck 1.18 release passes the Context Agent-owned contract
  workflow on that same fresh Nextcloud instance.
- Authenticated API integration exercises all read/write/delete paths and stale
  ETag refusals.
- Concurrent Bridgette and native CardDAV/CalDAV replacements never produce
  two winners or a lost update.
- SQLite, PostgreSQL, and an encryption-enabled SQLite installation pass the
  packaged-app integration workflow.
- OCS API Viewer exposes Bridgette's default spec.
- Context Agent detects Bridgette, an administrator enables it, and all 16 tools
  execute as the signed-in user.
- The Personal Edition regression corpus passes against the combined Context
  Agent plus Bridgette App stack.
- A release tarball is reproducible and passes the Nextcloud app checker.

The fresh-install application gate can be repeated with:

```sh
tests/integration/run-nextcloud34.sh
NEXTCLOUD_ENCRYPTION=1 tests/integration/run-nextcloud34.sh
NEXTCLOUD_DATABASE=pgsql tests/integration/run-nextcloud34.sh
```

To verify the release archive instead of the working tree, extract it and set
`BRIDGETTE_APP_ROOT` to the extracted `bridgette` directory. CI uses that path,
so its Nextcloud 34 job tests the distributable package rather than untracked
development files.

Only after those checks may the Personal Edition source be archived. The
multi-user edition is a separate retirement decision.
