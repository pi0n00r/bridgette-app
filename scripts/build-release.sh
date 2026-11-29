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

repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
cd "$repo"

# stdout is the machine-readable artifact path consumed by release automation.
scripts/lint-ai-notice.sh >&2

if ! git diff --quiet --exit-code || ! git diff --cached --quiet --exit-code; then
	echo "Refusing to package a dirty working tree." >&2
	exit 2
fi

version=$(php -r '$xml=simplexml_load_file("appinfo/info.xml"); if ($xml === false) { exit(2); } echo (string)$xml->version;')
epoch=${SOURCE_DATE_EPOCH:-$(git show -s --format=%ct HEAD)}
output="$repo/build/bridgette-$version.tar.gz"
mkdir -p "$repo/build"
rm -f "$output" "$output.sha256"

git archive --format=tar --prefix=bridgette/ HEAD \
	| gzip -n > "$output"
touch -d "@$epoch" "$output"
output_directory=$(dirname "$output")
output_name=$(basename "$output")
(
	cd "$output_directory"
	sha256sum "$output_name" > "$output_name.sha256"
)

listing=$(tar -tzf "$output")
grep -qx 'bridgette/appinfo/info.xml' <<<"$listing"
grep -qx 'bridgette/openapi.json' <<<"$listing"
grep -qx 'bridgette/AI-NOTICE.txt' <<<"$listing"
if grep -qE '(^|/)(vendor|tests|\.github|docs|scripts)/|(^|/)composer\.(json|lock)$|(^|/)PROVENANCE\.md$' <<<"$listing"; then
	echo "Development-only paths leaked into the package." >&2
	exit 3
fi

printf '%s\n' "$output"
