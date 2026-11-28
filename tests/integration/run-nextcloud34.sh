#!/usr/bin/env bash

set -euo pipefail

repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
app_root=${BRIDGETTE_APP_ROOT:-$repo}
image=${NEXTCLOUD_IMAGE:-nextcloud:34-apache}
suffix="$$-${RANDOM}"
container="bridgette-nc34-$suffix"
volume="bridgette-nc34-$suffix"
password=$(openssl rand -hex 18)
viewer_commit=e4e46e9233b3e2e840bd01e7b645fac3cf9523fa
viewer_tmp=''

cleanup() {
	docker rm -f "$container" >/dev/null 2>&1 || true
	docker volume rm "$volume" >/dev/null 2>&1 || true
	if [[ -n "$viewer_tmp" && "$viewer_tmp" == /tmp/bridgette-ocs-viewer.* ]]; then
		find "$viewer_tmp" -depth -delete >/dev/null 2>&1 || true
	fi
}
trap cleanup EXIT

docker pull "$image" >/dev/null
docker volume create "$volume" >/dev/null
docker run -d --name "$container" \
	-p 127.0.0.1::80 \
	-v "$volume:/var/www/html" \
	-v "$app_root:/var/www/html/custom_apps/bridgette:ro" \
	"$image" >/dev/null

for _ in $(seq 1 90); do
	if docker exec "$container" test -f /var/www/html/occ >/dev/null 2>&1 \
		&& docker exec "$container" pgrep -x apache2 >/dev/null 2>&1; then
		break
	fi
	sleep 1
done

docker exec -u www-data "$container" php occ maintenance:install \
	--database sqlite --admin-user admin --admin-pass "$password"
docker exec "$container" php -r '
	$document = new DOMDocument();
	if (!$document->load("/var/www/html/custom_apps/bridgette/appinfo/info.xml")
		|| !$document->schemaValidate("/var/www/html/resources/app-info.xsd")) {
		exit(1);
	}
'
docker exec -u www-data "$container" php occ app:enable bridgette >/dev/null
docker exec "$container" chown www-data:www-data /var/www/html/custom_apps
docker exec -u www-data "$container" php occ app:install deck >/dev/null
deck_version=$(docker exec -u www-data "$container" php occ app:list --output=json \
	| python3 -c 'import json,sys; print(json.load(sys.stdin)["enabled"].get("deck", ""))')
[[ "$deck_version" == 1.18.* ]]
docker exec -e OC_PASS="$password" -u www-data "$container" php occ user:add \
	--password-from-env --display-name 'Deck parity reviewer' reviewer >/dev/null
viewer_tmp=$(mktemp -d /tmp/bridgette-ocs-viewer.XXXXXXXX)
git -C "$viewer_tmp" init -q
git -C "$viewer_tmp" remote add origin https://github.com/nextcloud/ocs_api_viewer.git
git -C "$viewer_tmp" fetch -q --depth=1 origin "$viewer_commit"
git -C "$viewer_tmp" checkout -q --detach FETCH_HEAD
test "$(git -C "$viewer_tmp" rev-parse HEAD)" = "$viewer_commit"
docker cp "$viewer_tmp/." "$container:/var/www/html/custom_apps/ocs_api_viewer"
docker exec "$container" chown -R www-data:www-data /var/www/html/custom_apps/ocs_api_viewer
docker exec -u www-data "$container" php occ app:enable ocs_api_viewer >/dev/null

port=$(docker port "$container" 80/tcp | sed -E 's/.*:([0-9]+)$/\1/')
BRIDGETTE_TEST_URL="http://127.0.0.1:$port" \
BRIDGETTE_TEST_PASSWORD="$password" \
	python3 "$repo/tests/integration/verify.py"
BRIDGETTE_TEST_URL="http://127.0.0.1:$port" \
BRIDGETTE_TEST_PASSWORD="$password" \
BRIDGETTE_TEST_DECK_VERSION="$deck_version" \
	python3 "$repo/tests/integration/verify_deck.py"

docker exec -u www-data "$container" php occ tag:add mcp-exclude invisible >/dev/null
docker exec -u www-data "$container" php occ tag:files:add \
	/admin/files/Documents/bridgette-integration.txt mcp-exclude invisible >/dev/null

status=$(curl --silent --output /tmp/bridgette-excluded-"$suffix".json --write-out '%{http_code}' \
	-u "admin:$password" \
	"http://127.0.0.1:$port/index.php/apps/bridgette/api/v1/files/content?path=Documents%2Fbridgette-integration.txt")
test "$status" = 403
grep -q 'excluded from agent access' /tmp/bridgette-excluded-"$suffix".json
rm -f /tmp/bridgette-excluded-"$suffix".json

printf 'Nextcloud 34 integration passed\n'
