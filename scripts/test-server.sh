#!/usr/bin/env bash
# Runs the PHP tests, with a throwaway MariaDB 10.11 for the HTTP ones.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
php "$ROOT/server/tests/engine.test.php"

NAME=chronik-test-db-$$
PORT=$(( 33000 + RANDOM % 2000 ))
HTTP_PORT=$(( 38000 + RANDOM % 2000 ))
DB_PASS=$(openssl rand -hex 16)
WEB_PID=
cleanup() {
  [ -z "$WEB_PID" ] || kill "$WEB_PID" 2>/dev/null || true
  docker rm -f "$NAME" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker run -d --rm --name "$NAME" -p "127.0.0.1:$PORT:3306" \
  -e MARIADB_DATABASE=app -e MARIADB_USER=app -e MARIADB_PASSWORD="$DB_PASS" \
  -e MARIADB_RANDOM_ROOT_PASSWORD=1 mariadb:10.11 >/dev/null
for _ in $(seq 1 60); do
  docker exec "$NAME" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1 && break
  sleep 1
done

export DB_HOST=127.0.0.1 DB_PORT=$PORT DB_DATABASE=app DB_USERNAME=app DB_PASSWORD=$DB_PASS
export APP_ENV=local CHRONIK_TEST_URL=http://127.0.0.1:$HTTP_PORT
php "$ROOT/server/bin/migrate.php"
php "$ROOT/server/bin/migrate.php"
PHP_CLI_SERVER_WORKERS=8 php -S "127.0.0.1:$HTTP_PORT" -t "$ROOT/server/public" "$ROOT/server/public/index.php" >/dev/null 2>&1 &
WEB_PID=$!
sleep 1
php "$ROOT/server/tests/http.test.php"
