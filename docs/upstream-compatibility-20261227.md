# Standalone catch-up applicability

Reviewed standalone upstream through 57dbe4fcad3e91e0c8d01442a073869a8b4cda3c.

| Upstream change | Bridgette App |
| --- | --- |
| Retry failed remote CalDAV discovery and reject failed HTTP listings | Uses the native Nextcloud calendar backend instead of remote CalDAV discovery. |
| Preserve completion during Deck card updates | Exposes read-only Deck tools; completion is retained in summaries. |
| Accept unresolved Deck shares and owners | Native Deck serialization already retains string identities and nullable display names without the Python model restriction. |
| Card-ID-only lookup | A feature, not a maintenance backport; the App retains its board/stack-scoped read contract. |

Added regression coverage for unresolved identities and open/completed card summaries.
These changes require no App runtime patch or version bump.
