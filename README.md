# AutomateNexus CRM for WordPress and WooCommerce

The official plugin of [AutomateNexus CRM](https://automatenexuscrm.com/) (slug `automatenexus-crm`): it connects a
WordPress site to a workspace of the CRM; puts the CRM's forms, booking pages and site chat on the site; adds the
workspace's Meta pixel with consent, when turned on; and sends WooCommerce customers, orders, refunds, abandoned carts and the
entries of the site's other form plugins to the CRM. `readme.txt` is the WordPress.org listing.

- `automatenexus-crm.php`, `includes/` the plugin (namespace `AutomateNexus\CRM`, prefix `ancrm_`)
- `src/` the blocks' source, built into `build/` with `npm run build` (@wordpress/scripts)
- `assets/` the plugin's own scripts and styles
- `docs/crm-contract.md` what the plugin and the CRM agree on
- `tests/` PHPUnit, Playwright and the Docker set-up (see `tests/README.md`)

```bash
npm install
npm run build
bin/build-zip.sh
```

`bin/build-zip.sh` builds the blocks and makes `dist/automatenexus-crm-<version>.zip` without tests or development
files (`.distignore`).

GPL-2.0-or-later.
