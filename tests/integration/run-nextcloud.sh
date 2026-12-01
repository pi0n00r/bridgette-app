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

repo=$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)
app_root=$(cd "${BRIDGETTE_APP_ROOT:-$repo}" && pwd)
app_version=$(php -r '$xml=simplexml_load_file($argv[1]); if ($xml === false) { exit(2); } echo (string)$xml->version;' "$app_root/appinfo/info.xml")
nextcloud_major=${NEXTCLOUD_MAJOR:-34}
case "$nextcloud_major" in
	34|35)
		;;
	*)
		printf 'Unsupported NEXTCLOUD_MAJOR: %s\n' "$nextcloud_major" >&2
		exit 2
		;;
esac
image=${NEXTCLOUD_IMAGE:-nextcloud:${nextcloud_major}-apache}
database=${NEXTCLOUD_DATABASE:-sqlite}
database_image=${NEXTCLOUD_DATABASE_IMAGE:-postgres:17-alpine}
encryption=${NEXTCLOUD_ENCRYPTION:-0}
suffix="$$-${RANDOM}"
container="bridgette-nc${nextcloud_major}-$suffix"
database_container=""
volume="bridgette-nc${nextcloud_major}-$suffix"
network="bridgette-nc${nextcloud_major}-$suffix"
password=$(openssl rand -hex 18)
database_password=$(openssl rand -hex 18)
viewer_commit=e4e46e9233b3e2e840bd01e7b645fac3cf9523fa
viewer_tmp=''

cleanup() {
	status=$?
	if [[ "$status" -ne 0 ]] && docker inspect "$container" >/dev/null 2>&1; then
		printf '\n--- Nextcloud integration failure diagnostics ---\n' >&2
		docker exec "$container" sh -c \
			'test ! -f /var/www/html/data/nextcloud.log || tail -n 80 /var/www/html/data/nextcloud.log | cut -c1-4096' >&2 || true
		docker logs --tail 80 "$container" >&2 || true
	fi
	if [[ "$status" -ne 0 && -n "$database_container" ]] \
		&& docker inspect "$database_container" >/dev/null 2>&1; then
		printf '\n--- Database integration failure diagnostics ---\n' >&2
		docker logs --tail 80 "$database_container" >&2 || true
	fi
	docker rm -f "$container" >/dev/null 2>&1 || true
	if [[ -n "$database_container" ]]; then
		docker rm -f "$database_container" >/dev/null 2>&1 || true
	fi
	docker volume rm "$volume" >/dev/null 2>&1 || true
	docker network rm "$network" >/dev/null 2>&1 || true
	if [[ -n "$viewer_tmp" && "$viewer_tmp" == /tmp/bridgette-ocs-viewer.* ]]; then
		find "$viewer_tmp" -depth -delete >/dev/null 2>&1 || true
	fi
	return "$status"
}
trap cleanup EXIT

docker pull "$image" >/dev/null
docker volume create "$volume" >/dev/null
docker network create "$network" >/dev/null

install_args=(--database "$database" --admin-user admin --admin-pass "$password")
case "$database" in
	sqlite)
		;;
	pgsql)
		database_container="bridgette-pg-$suffix"
		docker pull "$database_image" >/dev/null
		docker run -d --name "$database_container" \
			--network "$network" \
			--network-alias database.test \
			--tmpfs /var/lib/postgresql/data:rw,size=1g \
			-e POSTGRES_DB=nextcloud \
			-e POSTGRES_USER=nextcloud \
			-e POSTGRES_PASSWORD="$database_password" \
			"$database_image" >/dev/null
		for _ in $(seq 1 60); do
			if docker exec "$database_container" pg_isready -q -U nextcloud -d nextcloud; then
				break
			fi
			sleep 1
		done
		docker exec "$database_container" pg_isready -q -U nextcloud -d nextcloud
		install_args+=(
			--database-host database.test
			--database-name nextcloud
			--database-user nextcloud
			--database-pass "$database_password"
		)
		;;
	*)
		printf 'Unsupported NEXTCLOUD_DATABASE: %s\n' "$database" >&2
		exit 2
		;;
esac

docker run -d --name "$container" \
	--network "$network" \
	--network-alias nextcloud.test \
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

docker exec -u www-data "$container" php occ maintenance:install "${install_args[@]}"
docker exec -u www-data "$container" php occ config:system:set appcodechecker \
	--type=boolean --value=true >/dev/null
docker exec -u www-data "$container" php occ config:system:set trusted_domains 1 \
	--value=nextcloud.test >/dev/null
docker exec "$container" php -r '
	$document = new DOMDocument();
	if (!$document->load("/var/www/html/custom_apps/bridgette/appinfo/info.xml")
		|| !$document->schemaValidate("/var/www/html/resources/app-info.xsd")) {
		exit(1);
	}
'
docker exec -u www-data "$container" php occ app:enable bridgette >/dev/null
if [[ "$encryption" == 1 ]]; then
	docker exec -u www-data "$container" php occ app:enable encryption >/dev/null
	docker exec -u www-data "$container" php occ encryption:enable >/dev/null
	docker exec -u www-data "$container" php occ encryption:status | grep -q 'enabled: true'
elif [[ "$encryption" != 0 ]]; then
	printf 'Unsupported NEXTCLOUD_ENCRYPTION value: %s\n' "$encryption" >&2
	exit 2
fi
docker exec "$container" chown www-data:www-data /var/www/html/custom_apps
docker exec -u www-data "$container" php occ app:install deck >/dev/null
deck_version=$(docker exec -u www-data "$container" php occ app:list --output=json \
	| python3 -c 'import json,sys; print(json.load(sys.stdin)["enabled"].get("deck", ""))')
[[ -n "$deck_version" ]]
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
BRIDGETTE_TEST_HOST="nextcloud.test" \
	BRIDGETTE_TEST_DATABASE="$database" \
	BRIDGETTE_TEST_VERSION="$app_version" \
	python3 "$repo/tests/integration/verify.py"
BRIDGETTE_TEST_URL="http://127.0.0.1:$port" \
BRIDGETTE_TEST_PASSWORD="$password" \
BRIDGETTE_TEST_DECK_VERSION="$deck_version" \
	BRIDGETTE_TEST_HOST="nextcloud.test" \
	python3 "$repo/tests/integration/verify_deck.py"

docker exec -u www-data "$container" php occ tag:add mcp-exclude invisible >/dev/null
docker exec -u www-data "$container" php occ tag:files:add \
	/admin/files/Documents/bridgette-integration.txt mcp-exclude invisible >/dev/null
docker exec -u www-data "$container" php occ tag:files:add \
	/reviewer/files/Notes/bridgette-excluded-shared mcp-exclude invisible >/dev/null

excluded_shared_id=$(curl --fail --silent --show-error \
	-u "admin:$password" \
	-X PROPFIND \
	-H 'Depth: 0' \
	-H 'Content-Type: application/xml' \
	--data '<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>' \
	"http://127.0.0.1:$port/remote.php/dav/files/admin/bridgette-excluded-shared/source-note.md" \
	| python3 -c 'import sys, xml.etree.ElementTree as ET; value = ET.fromstring(sys.stdin.buffer.read()).findtext(".//{http://owncloud.org/ns}fileid"); assert value and value.isdigit(); print(value)')
status=$(curl --silent --output /tmp/bridgette-excluded-shared-"$suffix".json --write-out '%{http_code}' \
	-u "admin:$password" \
	"http://127.0.0.1:$port/index.php/apps/bridgette/api/v1/notes/shared/$excluded_shared_id")
test "$status" = 404
grep -q 'not available to the current user' /tmp/bridgette-excluded-shared-"$suffix".json
rm -f /tmp/bridgette-excluded-shared-"$suffix".json

status=$(curl --silent --output /tmp/bridgette-excluded-"$suffix".json --write-out '%{http_code}' \
	-u "admin:$password" \
	"http://127.0.0.1:$port/index.php/apps/bridgette/api/v1/files/content?path=Documents%2Fbridgette-integration.txt")
test "$status" = 403
grep -q 'excluded from agent access' /tmp/bridgette-excluded-"$suffix".json
rm -f /tmp/bridgette-excluded-"$suffix".json

curl --fail --silent --show-error \
	-u "admin:$password" \
	--get \
	--data-urlencode 'path=Documents' \
	"http://127.0.0.1:$port/index.php/apps/bridgette/api/v1/files" \
	| jq -e 'all(.files[]; .path != "Documents/bridgette-integration.txt")' >/dev/null

curl --fail --silent --show-error \
	-u "admin:$password" \
	--get \
	--data-urlencode 'scope=Documents' \
	--data-urlencode 'namePattern=bridgette-integration.txt' \
	"http://127.0.0.1:$port/index.php/apps/bridgette/api/v1/files/search" \
	| jq -e '.total_found == 0 and (.results | length) == 0' >/dev/null

printf 'Nextcloud %s integration passed (%s, encryption=%s, deck=%s)\n' \
	"$nextcloud_major" "$database" "$encryption" "$deck_version"
