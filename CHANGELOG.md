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

# Changelog

## 0.6.2 - 2026-12-31

- Align Deck card summaries and due-date rows with the standalone 0.313.0
  linkable-result contract by adding the stable `doc_type: "deck_card"` field.
  Current-user scope and response bounds stay in place.

## 0.6.1 - 2026-12-31

- Let the bounded due-date endpoint select one accessible Deck board with
  `boardId`. A user with more than 100 accessible boards can now narrow the
  scan as the 0.6.0 error message advised. Invalid and inaccessible IDs do not
  widen the current-user scope.

## 0.6.0 - 2026-12-30

- Add a current-user Deck due-date endpoint across accessible active boards.
  Accept offset-aware ISO 8601 bounds, sort earliest first, and cap the board
  scan, card scan, returned rows, and serialized response.
- Verify the new route on Nextcloud 34 and 35 with cross-board and
  inaccessible-board cases.
- Keep Lance in the standalone server. Mail attachments require a separate
  native Mail integration and are outside this App release.

## 0.5.3 - 2026-12-23

- Keep unexpected exception messages, file paths, and URLs out of Bridgette's
  error log while preserving a stable error response for callers.

## 0.5.2 - 2026-12-03

- Report a VTODO without an explicit `STATUS` as `NEEDS-ACTION`, matching the
  unfinished state represented by CalDAV clients and preventing complete task
  inventories from being rejected as an unknown lifecycle state.

## 0.5.1 - 2026-12-03

- Prove that calendar URIs containing a literal percent sign round-trip through
  the packaged App without being decoded twice.
- Retain the native Nextcloud calendar backend and exact stored URI matching;
  no production behavior changes from 0.5.0.

## 0.5.0 - 2026-12-01

- Support Nextcloud 35 while retaining Nextcloud 34 compatibility.
- Exercise packaged releases on both supported Nextcloud majors with SQLite,
  encrypted SQLite, and PostgreSQL.
- Keep public compatibility documentation focused on product behavior and
  reproducible release gates.
- Explain that the App replaces a full-blown standalone MCP server for
  Nextcloud-only deployments, while Personal and Multi-user editions remain
  available when a separate MCP endpoint is needed.

## 0.4.2 - 2026-11-30

- Rewrite the App Store summary and description in operator-facing language.
- Explain what Bridgette does, where it fits beside Assistant and Context
  Agent, and how Context Agent discovers and exposes its operations.
- Add concrete use cases for contacts, recurring tasks, guarded file changes,
  complete file and Deck reviews, and received shared notes.
- No runtime behavior changed from 0.4.1.

## 0.4.1 - 2026-11-30

- Publish the first Nextcloud App Store release with the issued Bridgette code
  signing certificate.
- Correct the public technical contact route to the project's GitHub issue tracker.
- Extend the compatibility gate through PHP 8.5, matching Nextcloud 34's
  supported PHP range.
- No runtime behavior changed from 0.4.0; the 0.4.0 GitHub package was not
  published through the Nextcloud App Store.

## 0.4.0 - 2026-11-28

- Read notes received through Nextcloud shares even when the Notes API cannot
  see their mount path, using the global file ID as a read-only fallback.
- Restrict that fallback to current-user-visible received-share mounts and the
  Notes app's standard text extensions; ordinary files and the user's own
  files remain inaccessible through the note route.
- Preserve exact note bytes, a strong content ETag, SHA-256, and
  `mcp-exclude` inheritance while also returning a UTF-8 text view.
- Expand the fresh Nextcloud 34 gate with owner/recipient share coverage and
  negative tests for own files, non-note shares, and unknown IDs.
- Keep SQLite DAV writes outside a deferred outer transaction so a losing
  lock probe cannot force both contenders to report a conflict; retain the
  same 409 contention contract and repeat the create-race regression.

## 0.3.0 - 2026-11-28

- Add complete, untruncated directory listings and bounded recursive file
  search while inheriting mcp-exclude on both scopes and returned nodes.
- Add idempotent directory creation below visible parents.
- Add a compact, complete Deck board overview with Personal Edition-compatible
  status, label, assignee, archived-card, and description-preview behavior.
- Add exact Deck card reads that verify board and stack identity and retain the
  card ETag.
- Expand the fresh Nextcloud 34 gate to prove listings beyond Context Agent's
  ten-item tree preview, exact search totals, excluded-result omission, and
  Bridgette-backed Deck reads.

## 0.2.0 - 2026-11-28

- Require Nextcloud-verified, cookie-free API or AppAPI authentication for
  every mutating operation.
- Make file creation and replacement conditional inside Nextcloud's locked
  native write path using collision-resistant content ETags, and return a
  coherent locked snapshot after each write.
- Reject browser-cookie mutations even when a caller supplies an API-looking
  header; mutating routes accept only Nextcloud-verified API or AppAPI users.
- Serialize Bridgette and native CardDAV/CalDAV writers around the same
  resource lock, then recheck native DAV preconditions under that lock.
- Keep the guarded file wrapper outside Nextcloud's encryption wrapper so
  encrypted file replacements retain the same atomic ETag contract.
- Restrict contacts and calendars to collections owned by the current user.
- Preserve exact file-name whitespace, quoted vCard parameters, and
  multi-valued vCard parameter semantics.
- Expand the Nextcloud 34 package gate with SQLite, encrypted SQLite,
  PostgreSQL, native DAV races, large-file, stale-ETag, Deck,
  application-code-checker, and failure-diagnostic coverage.

## 0.1.0 - 2026-11-28

- Add a Nextcloud-native OpenAPI app for Context Agent discovery.
- Add guarded file reads and writes with strong ETags, byte verification, and
  inherited `mcp-exclude` enforcement.
- Add current-user CardDAV operations with byte-preserving property patches.
- Add current-user CalDAV operations and materialized recurring-task
  completion semantics.
- Add reproducible packaging and fresh Nextcloud 34, OCS API Viewer, Context
  Agent OpenAPI, and Deck contract gates.
