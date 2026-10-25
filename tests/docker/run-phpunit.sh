#!/usr/bin/env bash
# Inside the PHP container: WordPress $1, WooCommerce $2, order tables $3 (hpos|posts), then PHPUnit.
set -euo pipefail

WP="$1"
WC="$2"
STORAGE="$3"
shift 3
PHPV="$(php -r 'echo PHP_MAJOR_VERSION . PHP_MINOR_VERSION;')"
CACHE=/cache
mkdir -p "$CACHE"

if [ ! -f "$CACHE/wordpress-$WP/wp-settings.php" ]; then
	rm -rf "/tmp/wp-$WP" && mkdir -p "/tmp/wp-$WP"
	curl -fsSL "https://wordpress.org/wordpress-$WP.tar.gz" | tar xz -C "/tmp/wp-$WP"
	rm -rf "$CACHE/wordpress-$WP" && mv "/tmp/wp-$WP/wordpress" "$CACHE/wordpress-$WP"
fi

if [ ! -f "$CACHE/woocommerce-$WC/woocommerce.php" ]; then
	rm -rf "/tmp/wc-$WC" && mkdir -p "/tmp/wc-$WC"
	curl -fsSL "https://downloads.wordpress.org/plugin/woocommerce.$WC.zip" -o "/tmp/wc-$WC/wc.zip"
	unzip -q "/tmp/wc-$WC/wc.zip" -d "/tmp/wc-$WC"
	rm -rf "$CACHE/woocommerce-$WC" && mv "/tmp/wc-$WC/woocommerce" "$CACHE/woocommerce-$WC"
fi

# The test suite of this WordPress version, PHPUnit 9 and its polyfills, per PHP version.
TOOLS="$CACHE/tools-php$PHPV-wp$WP"
if [ ! -f "$TOOLS/vendor/autoload.php" ]; then
	mkdir -p "$TOOLS"
	WP_MINOR="$(echo "$WP" | cut -d. -f1,2)"
	cat > "$TOOLS/composer.json" <<JSON
{
	"require-dev": {
		"phpunit/phpunit": "^9.6",
		"yoast/phpunit-polyfills": "^2.0",
		"wp-phpunit/wp-phpunit": "~$WP_MINOR.0"
	}
}
JSON
	composer --working-dir="$TOOLS" install --no-interaction --no-progress --quiet
fi

cat > "$CACHE/wp-tests-config-$WP.php" <<PHP
<?php
define( 'ABSPATH', '$CACHE/wordpress-$WP/' );
define( 'DB_NAME', 'wordpress_tests' );
define( 'DB_USER', 'root' );
define( 'DB_PASSWORD', 'root' );
define( 'DB_HOST', 'db' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'WP_TESTS_DOMAIN', 'shop.test' );
define( 'WP_TESTS_EMAIL', 'admin@shop.test' );
define( 'WP_TESTS_TITLE', 'Bloom & Stem' );
define( 'WP_PHP_BINARY', 'php' );
define( 'WPLANG', '' );
define( 'WP_DEBUG', true );
\$table_prefix = 'wptests_';
PHP

export WP_PHPUNIT__TESTS_CONFIG="$CACHE/wp-tests-config-$WP.php"
export ANCRM_TOOLS="$TOOLS"
export ANCRM_WC_DIR="$CACHE/woocommerce-$WC"
export ANCRM_ORDER_STORAGE="$STORAGE"

echo "PHP $(php -r 'echo PHP_VERSION;') · WordPress $WP · WooCommerce $WC · orders in $STORAGE"
php "$TOOLS/vendor/bin/phpunit" -c /plugin/phpunit.xml.dist "$@"
