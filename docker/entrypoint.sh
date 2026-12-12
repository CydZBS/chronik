#!/bin/sh
# Trusts X-Forwarded-For from the listed proxies only (each must write the header itself, as the
# bundled Caddy does), applies pending migrations, then starts Apache.
set -e
conf=/etc/apache2/conf-enabled/zz-chronik-proxies.conf
rm -f "$conf"
if [ -n "${CHRONIK_TRUSTED_PROXIES:-}" ]; then
  case "$CHRONIK_TRUSTED_PROXIES" in
    *[!0-9A-Fa-f.:/\ ]*)
      echo "chronik: CHRONIK_TRUSTED_PROXIES takes addresses and networks only" >&2
      exit 1
      ;;
  esac
  for proxy in $CHRONIK_TRUSTED_PROXIES; do
    case "$proxy" in
      */0 | 0.0.0.0* | ::/*)
        echo "chronik: CHRONIK_TRUSTED_PROXIES would trust everyone: $proxy" >&2
        exit 1
        ;;
      *.* | *:*) ;;
      *)
        echo "chronik: CHRONIK_TRUSTED_PROXIES takes addresses and networks only: $proxy" >&2
        exit 1
        ;;
    esac
  done
  printf 'RemoteIPHeader X-Forwarded-For\nRemoteIPInternalProxy %s\n' "$CHRONIK_TRUSTED_PROXIES" > "$conf"
fi
if [ "${APP_ENV:-}" = "local" ]; then
  echo "chronik: APP_ENV=local, development mode: never use it on an exposed server" >&2
fi
tries=0
until php /var/www/html/server/bin/migrate.php; do
  tries=$((tries + 1))
  if [ "$tries" -ge 30 ]; then
    echo "chronik: database still unreachable, giving up" >&2
    exit 1
  fi
  sleep 2
done
exec docker-php-entrypoint "$@"
