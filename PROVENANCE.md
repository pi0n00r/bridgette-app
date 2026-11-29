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

# Provenance

Bridgette App is a clean Nextcloud-app implementation of behavior previously
qualified in Bridgette Personal Edition. It is not a Git fork of the Python MCP
server and carries no Rello source code.

Behavioral source references:

- Bridgette Personal Edition `v1.12.9`, commit
  `6c07802cd27a897cf860ce9991ec9adfac2ba2dd`
- `pi0n00r/nextcloud-mcp-server` head when the spinout began, commit
  `f63361520be8`
- Nextcloud Context Agent 2.12.0 OpenAPI discovery contract
- DAVx5/JTX Board materialized recurrence behavior, represented by the
  Personal Edition regression fixtures

The byte-preserving vCard algorithm and parity fixtures are compatible-code
ports from the AGPL-licensed Personal Edition lineage. Nextcloud and Sabre DAV
APIs remain under their respective upstream licenses.
