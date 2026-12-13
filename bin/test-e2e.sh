#!/usr/bin/env bash
# The browser tests: builds the release folder, starts a wp-env site (WordPress,
# WooCommerce, Plugin Check and the release folder as the plugin), runs Plugin
# Check, then Playwright against the stub CRM (tests/e2e/stub-crm.mjs, started by
# Playwright).
#
#   bin/test-e2e.sh                 current WordPress and WooCommerce, PHP 8.3 (localhost:8888)
#   OLDEST=1 bin/test-e2e.sh        WordPress 6.4, WooCommerce 8.2, PHP 7.4 (localhost:8890)
#   bin/test-e2e.sh store           only specs whose file name matches "store"
set -euo pipefail
cd "$(dirname "$0")/.."

if [ "${OLDEST:-}" = "1" ]; then
	DIR=tests/e2e/oldest
	URL=http://localhost:8890
	PHP=7.4
else
	DIR=.
	URL=http://localhost:8888
	PHP=8.3
fi

# wp-env's images, taken from the public mirror of Docker's official images when
# they are not here yet (a pull from Docker Hub fails while Docker Desktop's
# saved sign-in is rejected).
for image in "wordpress:php$PHP" "wordpress:cli-php$PHP" mariadb:lts phpmyadmin:latest; do
	if ! docker image inspect "$image" >/dev/null 2>&1; then
		docker pull -q "public.ecr.aws/docker/library/$image" >/dev/null
		docker tag "public.ecr.aws/docker/library/$image" "$image"
	fi
done

bin/build-zip.sh >/dev/null
(cd "$DIR" && npx wp-env start)
# A site made with an earlier WordPress asks for a database update before any admin screen.
(cd "$DIR" && npx wp-env run cli wp core update-db >/dev/null)
(cd "$DIR" && npx wp-env run cli wp plugin check automatenexus-crm --include-experimental)
npx playwright install chromium >/dev/null
WP_ENV_DIR="$DIR" WP_BASE_URL="$URL" npx playwright test -c tests/e2e/playwright.config.js "$@"
