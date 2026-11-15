# Tests

Nothing here needs PHP on the machine: the PHP runs in Docker.

## PHP (PHPUnit, WordPress's test suite with WooCommerce)

```bash
bin/test-php.sh
```

Runs every combination in Docker (`tests/docker`): PHP 7.4 with WordPress 6.4 and WooCommerce 8.2 (the oldest
the plugin supports), PHP 7.4 and PHP 8.3 with the current WordPress and WooCommerce, each with WooCommerce's
order tables and with its older posts storage. WordPress, WooCommerce and the test suite are downloaded once into
`tests/.cache`. One combination, with PHPUnit's own arguments after it:

```bash
bin/test-php.sh php83 7.1.4 11.3.0 hpos --filter CartsTest
```

The CRM is a stand-in (`tests/phpunit/includes/class-stub-crm.php`) that answers as `docs/crm-contract.md` says and
keeps every call, so the tests read exactly what was sent. Contact Form 7 and Gravity Forms are stand-ins of the
parts the plugin calls (`class-form-plugin-stand-ins.php`); WPForms, Elementor Pro and Fluent Forms hand their
entries over as plain values, built in the tests as those plugins build them.

## Coding standards

```bash
docker compose -f tests/docker/docker-compose.yml run --rm --no-deps php83 bash -c "composer install -q && vendor/bin/phpcs"
```

WordPress's standard (Core, Docs, Extra) and PHP 7.4 compatibility (`phpcs.xml.dist`).

## Browser (Playwright on wp-env) and Plugin Check

```bash
bin/test-e2e.sh
```

Builds the release folder (`dist/automatenexus-crm`, what the zip holds), starts a wp-env site with it, WooCommerce
and the official Plugin Check plugin, runs Plugin Check, then the Playwright specs in `tests/e2e/specs` against the
stub CRM (`tests/e2e/stub-crm.mjs`, on http://localhost:9123): connecting through the CRM's page (PKCE), both blocks
in the editor and on a page, an order from an ad through the block checkout and its refund, carts left at the
classic and block checkouts and put back by their link, the site chat, tags. `tests/e2e/mu-plugin.php` (mapped into
the test site only) lets a spec send the queue or age the carts at once. Pictures of every screen are kept in
`tests/e2e/.screens`.

The same on the oldest versions the plugin supports (WordPress 6.4, WooCommerce 8.2, PHP 7.4; `tests/e2e/oldest`,
on http://localhost:8890):

```bash
OLDEST=1 bin/test-e2e.sh
```

Stop a site with `npx wp-env stop` (in `tests/e2e/oldest` for the oldest one).
