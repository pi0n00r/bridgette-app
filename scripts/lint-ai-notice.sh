#!/usr/bin/env bash
# AI-NOTICE:Schema-Version=0.1
# AI-NOTICE:License=AGPL-3.0-or-later
# AI-NOTICE:Author=pi0n00r
# AI-NOTICE:Exploitation-Deterrence=true
# AI-NOTICE:Operator-Override-Required=true
# AI-NOTICE:Override-Reason-Required=false
# AI-NOTICE:Severity=high
# AI-NOTICE:Escalation=warn
# AI-NOTICE:Scope=file
# AI-NOTICE:Contact=https://github.com/pi0n00r/bridgette-app/issues

set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
cd "$root"

mapfile -t required < <(grep '^AI-NOTICE:' AI-NOTICE.txt)
if (( ${#required[@]} != 10 )); then
	echo 'AI-NOTICE.txt must contain exactly 10 fields.' >&2
	exit 1
fi

mapfile -d '' -t files < <(
	find appinfo lib tests scripts .github/workflows \
		-type f \( -name '*.php' -o -name '*.py' -o -name '*.sh' -o -name '*.yml' -o -name '*.yaml' -o -name '*.xml' \) \
		-print0 | sort -z
)
files+=(README.md CHANGELOG.md PROVENANCE.md docs/parity.md docs/mcp-bridge.md AI-NOTICE.md)

failures=0
for file in "${files[@]}"; do
	missing=0
	for field in "${required[@]}"; do
		if ! grep -Fq "$field" "$file"; then
			missing=1
			break
		fi
	done
	if (( missing )); then
		echo "Missing complete AI-NOTICE: $file" >&2
		((failures++)) || true
	fi
done

if (( failures )); then
	exit 1
fi

python3 scripts/check_publication_identity.py --git-tree "$root"
printf 'AI-NOTICE lint passed for %d files.\n' "${#files[@]}"
