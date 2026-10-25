#!/usr/bin/env bash
# The browser tests: builds the release folder, starts the wp-env site (WordPress,
# WooCommerce, Plugin Check and the release folder as the plugin), runs Plugin Check,
# then Playwright against the stub CRM (tests/e2e/stub-crm.mjs, started by Playwright).
#
#   bin/test-e2e.sh            everything
#   bin/test-e2e.sh store      only specs whose file name matches "store"
set -euo pipefail
cd "$(dirname "$0")/.."

# wp-env's images, taken from the public mirror of Docker's official images when
# they are not here yet (a pull from Docker Hub fails while Docker Desktop's
# saved sign-in is rejected).
for image in wordpress:php8.3 wordpress:cli-php8.3 mariadb:lts phpmyadmin:latest; do
	if ! docker image inspect "$image" >/dev/null 2>&1; then
		docker pull -q "public.ecr.aws/docker/library/$image" >/dev/null
		docker tag "public.ecr.aws/docker/library/$image" "$image"
	fi
done

bin/build-zip.sh >/dev/null
npx wp-env start
npx wp-env run cli wp plugin check automatenexus-crm --include-experimental
npx playwright install chromium >/dev/null
npx playwright test -c tests/e2e/playwright.config.js "$@"
