#!/usr/bin/env bash
# The plugin's PHP tests, in Docker (no PHP needed on this machine):
#   PHP 7.4 with the oldest WordPress and WooCommerce it supports (6.4, 8.2),
#   PHP 7.4 and PHP 8.3 with the current ones (7.1, 11.3),
# each with WooCommerce's order tables (hpos) and with its older posts storage.
#
#   bin/test-php.sh                 every combination
#   bin/test-php.sh php83 7.1.4 11.3.0 hpos [phpunit arguments]   one of them
set -euo pipefail
cd "$(dirname "$0")/.."

COMPOSE=(docker compose -f tests/docker/docker-compose.yml)
OLD_WP=6.4.13
OLD_WC=8.2.5
NEW_WP=7.1.4
NEW_WC=11.3.0

mkdir -p tests/.cache
"${COMPOSE[@]}" build --quiet

run() {
	local php="$1" wp="$2" wc="$3" storage="$4"
	shift 4
	"${COMPOSE[@]}" run --rm -T "$php" bash tests/docker/run-phpunit.sh "$wp" "$wc" "$storage" "$@"
}

if [ "$#" -ge 4 ]; then
	run "$@"
else
	for storage in hpos posts; do
		run php74 "$OLD_WP" "$OLD_WC" "$storage"
		run php74 "$NEW_WP" "$NEW_WC" "$storage"
		run php83 "$NEW_WP" "$NEW_WC" "$storage"
	done
fi
"${COMPOSE[@]}" down --remove-orphans >/dev/null 2>&1 || true
