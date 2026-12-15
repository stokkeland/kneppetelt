#!/usr/bin/env bash
# CI only: installs into an empty database with the real commands, serves the
# site with PHP's own web server, and runs `check`, including the web exposure
# test. Needs DB_PASSWORD and a MariaDB on 127.0.0.1 that may be written to.
set -euo pipefail
cd "$(dirname "$0")/.."

export KNEPPETELT_CONFIG="${RUNNER_TEMP:?}/installed.php"
url=http://localhost:8098

php -r '
    $db = new PDO("mysql:host=127.0.0.1", "root", getenv("DB_PASSWORD"));
    $db->exec("CREATE DATABASE kneppetelt_install CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
'

# install and upgrade end with their own checks, which fail here because there
# is no virus scanner. The checks at the end of this script decide.
php bin/kneppetelt install --base-url="$url" --db-host=127.0.0.1 --db-port=3306 \
    --db-name=kneppetelt_install --db-user=root --db-password="$DB_PASSWORD" \
    --admin-email=admin@example.test --admin-name='CI Admin' --skip-http < /dev/null || true

php -S localhost:8098 index.php > "$RUNNER_TEMP/server.log" 2>&1 &
server=$!
trap 'kill "$server"' EXIT
for _ in $(seq 1 30); do
    curl -fs -o /dev/null "$url/login" && break
    sleep 1
done

php bin/kneppetelt upgrade || true
php bin/kneppetelt user:list --json | jq -e 'length == 1' > /dev/null
php bin/kneppetelt check --json > "$RUNNER_TEMP/check.json" || true
jq -r '.results[] | "\(.status)\t\(.check)\t\(.message)"' "$RUNNER_TEMP/check.json"

# The web exposure test must have run, and only the virus scanner may fail.
jq -e '
    any(.results[]; .check == "Web exposure test" and .status == "ok")
    and all(.results[]; .status != "fail" or .check == "Virus scanner (clamd)")
' "$RUNNER_TEMP/check.json" > /dev/null || { echo 'The installation check failed.' >&2; exit 1; }
echo 'Fresh install works.'
