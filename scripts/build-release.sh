#!/usr/bin/env bash

set -euo pipefail

repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
cd "$repo"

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
if grep -qE '(^|/)(vendor|tests|\.github|docs|scripts)/|(^|/)composer\.(json|lock)$|(^|/)PROVENANCE\.md$' <<<"$listing"; then
	echo "Development-only paths leaked into the package." >&2
	exit 3
fi

printf '%s\n' "$output"
