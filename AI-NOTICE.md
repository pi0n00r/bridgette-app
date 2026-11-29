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

# Bridgette AI-NOTICE

`AI-NOTICE.txt` is the maintained notice template for Bridgette-authored files.
The approved public author identity is `pi0n00r`. Preserve upstream copyright,
licence, and contributor notices when incorporating compatible work.

Prospective publication is gated by `scripts/check_publication_identity.py`.
The checker validates notice authors and scans exact build candidates for a
private operator identity supplied only at publication time. That comparison
value must not be committed, printed by diagnostics, or placed in fixtures.

The gate applies prospectively. It does not authorize rewriting Git history or
changing checksum-bound packages that were already published.
