# The plugin and the CRM: the contract (v1)

What this plugin and AutomateNexus CRM agree on. The CRM's `wordpress-site` function is built to the same
document; a change is made on both sides together.

## Addresses

- App: `https://app.automatenexuscrm.com` (constant `ANCRM_APP_URL`, which wp-config.php may define for a local copy
  of the CRM; `ANCRM_API_URL` when its functions are served elsewhere). Functions: `{APP}/functions/v1/`.
- Public pages: `{APP}/form/<id>`, `{APP}/book/<slug>?embed=true`, `{APP}/messenger.js`.

## Connecting (sign-in hand-off with PKCE)

1. The plugin makes `state` (32 random hex, kept in a transient for 10 minutes with the WordPress user's id) and
   `verifier` (64 characters of `[A-Za-z0-9-._~]`); `challenge` = base64url(sha256(verifier)) without padding.
2. The browser goes to
   `{APP}/connect/wordpress?site=<home_url()>&name=<blog name>&return=<admin_url('admin.php?page=automatenexus-crm')>&state=<state>&challenge=<challenge>&woo=<1|0>&v=<plugin version>`.
3. There the person signs in, chooses the account (their own, or a client account they manage) and workspace, and
   approves. The CRM makes a one-time code (5 minutes, single use) bound to the account, workspace, site host and
   challenge, and sends the browser to `<return>&ancrm_code=<code>&state=<state>`. Cancel sends it to
   `<return>&ancrm_error=declined&state=<state>` ("Nothing was connected."). The CRM refuses a `return` that is not on
   the `site`'s host or not in `/wp-admin/`.
4. The plugin checks `state` against its transient for the current user, then (no Authorization header)
   `POST {APP}/functions/v1/wordpress-site` `{"action":"exchange","code":"…","verifier":"…","site_url":"<home_url()>"}`
   → `{"ok":true,"key":"ans_…","connection":Connection}`. The key is kept in the option `ancrm_key` (not autoloaded).

Fallback: the CRM's Settings → Integrations → WordPress → "Connect with a key" makes a key; "Paste a connection key
instead" keeps it and calls `hello`.

## Calling the CRM

`POST {APP}/functions/v1/wordpress-site`, JSON `{"action": "<name>", …}`, headers `Authorization: Bearer ans_…`,
`Content-Type: application/json`, `X-ANCRM-Plugin: <plugin version>`. Key: `ans_` + 48 lowercase hex. Timeout 15 s.
At most 120 calls a minute per key.

Answers: `{"ok":true, …}` or `{"ok":false,"error":{"code":"…","message":"<a sentence a person can read>"}}`.

| HTTP | code | the plugin |
|---|---|---|
| 400 | `bad_request` | a batch of changes is sent again one at a time; a single change is logged as not sent and not retried |
| 401 | `key_invalid` | stops everything; shows "This site was disconnected in the CRM. Connect again." (waiting changes are kept for a new connection to the same account) |
| 402 | `plan_inactive` | pauses the sync (the queue is kept), shows the CRM's message, tries hourly |
| 409 | `code_used` / `code_expired` / `challenge_mismatch` | (exchange) shows the message and offers Connect again |
| 429 | `rate_limited` | waits `Retry-After` seconds |
| 5xx, or no answer | — | each change is tried again after 1 min, 5 min, 30 min, 2 h, 12 h, for a day |

Connection = `{"id","organization_id","organization_name","workspace_id","workspace_name","site_url","connected_by_name","connected_at"}`

## Actions

- `exchange` (above).
- `hello` `{"site":{"url","name","wp_version","php_version","plugin_version","woo_version"|null}}` →
  `{"ok":true,"connection":Connection,"messenger":{"key","enabled"},"pixel":{"pixel_id","ask_in_europe"},"settings":Settings}`.
  Called on connect, when a screen of the plugin loads (at most every 10 minutes) and daily.
- `settings` `{"settings":Settings}` → `{"ok":true,"settings":Settings}`. The plugin is where they are changed.
  Settings = `{"sync":{"customers","orders","carts"},"cart_minutes":15..1440,"buyer_tags":[TagRef],"cart_tags":[TagRef],"meta_purchases":"crm"|"other","form_plugins":bool}`;
  TagRef = a tag's id (uuid) or a new tag's name.
- `forms` → `{"ok":true,"forms":[{"id","name","url","updated_at"}]}`.
- `booking_pages` → `{"ok":true,"pages":[{"id","slug","name","url"}]}`.
- `tags` `{"create":["name",…]?}` → `{"ok":true,"tags":[{"id","name","color"}]}`.
- `events` `{"events":[Event,…]}` (1–50, of which at most 10 orders) → `{"ok":true,"results":[{"id","status":"done"|"skipped"|"refused"|"retry","code"?,"message"?,"record"?}]}`.
  `retry`: not saved this time (the CRM could not write it just now); the plugin sends it again with its backoff and
  shows the message. `retry` with `"code":"time_limit"`: the CRM's time for the batch ran out before it started this
  change; the plugin sends it in the next batch, not counted as a try. Any other status is treated as `retry`.
- `disconnect` → `{"ok":true}`.

## Events

Event = `{"id":"<idempotency key>","type":"…","occurred_at":"<ISO 8601>","data":{…}}`. The CRM keeps each id 30 days
per connection; a resend answers the first result.

The plugin's ids:

| type | id |
|---|---|
| `order` | `order:<order id>:<modified time>:<first 8 hex of md5 of the data>` (two changes in one second are two changes; the same state sent twice is one) |
| `customer` | `customer:<user id>:<modified time>:<8 hex>` |
| `cart` | `cart:<cart key>:abandoned:<when it was left>` and `cart:<cart key>:recovered:<order id>` |
| `form_entry` | `form_entry:<plugin>:<form id>:<entry id, or a uuid when the plugin keeps none>` |

- `order`: the order's whole current state, on every change (placed, paid, a new status, refunded, edited) and for
  past orders brought in (`"imported": true`):
  `{"id","number","status","currency","created_at","modified_at","paid_at"|null,"total","subtotal","tax_total","shipping_total","discount_total","payment_method_title","coupons":[string],"created_via","edit_url","customer":{"id","email","first_name","last_name","phone","company","billing":{"address_1","address_2","city","state","postcode","country"}},"shipping":{…}|null,"items":[{"id","product_id","variation_id","name","sku","quantity","subtotal","total","tax","tag_ids"}],"refunds":[{"id","amount","reason","created_at","items":[{"item_id","amount"}]}],"visit":Visit,"meta":{"event_id","fbp","fbc","consent","ip","user_agent","page_url"},"imported"}`.
  Money is a decimal string with at least two decimals (as many as the order's currency has, so "1500.00", "12.99", "1.250"). `shipping` is the shipping address (null when the order ships
  nowhere; the CRM then keeps the billing address). A `checkout-draft` (or trashed) order is never sent.
  `coupons` are the coupon codes used; `created_via` is WooCommerce's own word for where the order was made (`checkout`,
  `store-api`, `admin`, `subscription` for a Subscriptions renewal, or ""). An order made before the site was
  connected (and not paid since) is sent with `"imported": true`, so a change to it is kept quietly too.
- `customer`: `{"id","email","first_name","last_name","phone","company","billing":{…},"created_at"}`, when a store
  customer (not someone who runs the site) registers or saves their account.
- `cart` (`occurred_at`: for `abandoned`, when it was left, its last change plus the store's minutes, even when the
  plugin noticed later; for `recovered`, when it was paid): `{"key","status":"abandoned"|"recovered","email","first_name","last_name","phone","currency","total","items":[{"product_id","variation_id","name","quantity","total"}],"recovery_url","updated_at","order_id"|null,"visit":Visit}`.
- `form_entry`: `{"plugin":"cf7"|"wpforms"|"gravityforms"|"elementor"|"fluentforms","form_id","form_name","entry_id","fields":{"email","first_name","last_name","name","phone","company","message"},"extra":{"<label>":"<value>"},"page_url","referrer","visit":Visit,"meta":{"fbp","fbc","consent","ip","user_agent","event_id"},"submitted_at"}`.

Visit = `{"landing_page","referrer","first_seen_at"|null,"utm":{"source","medium","campaign","content","term"},"click_ids":{"fbclid","gclid",…}}`
(empty objects when nothing was captured: visit capture is off, or the visitor does not allow marketing cookies).

`meta` is what Meta may be told through the CRM. `consent` is `granted`, `unknown` (no cookie plugin asks visitors on
the site) or `denied`; `denied` means the CRM sends Meta nothing of it, and then every other value is empty. It is
`denied` unless the site's owner turned "Purchases to Meta" (orders) or "Leads to Meta" (form entries) on and the
visitor did not say no; for past orders, renewals and orders made in the admin; and, with no cookie plugin and
`pixel.ask_in_europe` on, for a buyer in Europe and for every form entry. `fbp`, `fbc`, `ip` and `user_agent` are sent
only when it is `granted`, and so is Meta's ad click (`fbclid`) in a form entry's `page_url` and in its Visit's `landing_page` (the CRM can
make `fbc` from either; the Visit's `click_ids.fbclid` stays, for crediting the ad in the CRM). An order's `page_url` and an entry's never carry a WooCommerce order's `key`. Once "Ad and visit capture" is
off, what still waits is sent with an empty Visit, no `referrer` and no tags in `page_url`.

## Rules the CRM relies on

- The browser's Purchase is sent on the thank-you page, once per order:
  `fbq('track','Purchase',{value,currency,…},{eventID: <the order's _ancrm_event_id>})`, only when this plugin loads
  the pixel (a pixel id from `hello`, no other Meta pixel or plugin, consent) and "Purchases to Meta" is on.
- `settings.meta_purchases` is "crm" only while "Purchases to Meta" is on in the plugin, which is where it is turned on:
  the plugin never takes it from the CRM's copy, and sends its own when they differ. Its default is "other" (none sent).
- The site chat's script tag has `data-consent="ask"` beside `data-key`: the loader asks `window.AutomateNexusPage()`,
  `{"consent":"granted"|"denied"?,"visit":bool}`. `denied`: Meta is told nothing of a lead from the chat. `visit` false:
  no ad click, campaign tags or referrer are passed on. No answer counts as `denied` and false.
- `meta.event_id` is made at checkout (when "Purchases to Meta" is on) and kept on the order as `_ancrm_event_id`.
- An embedded page is a frame of `{APP}/form/<id>` or `{APP}/book/<slug>?embed=true` with `ax_page` (the page it is on)
  and `ax_consent`: `denied` (no pixel, nothing to Meta: always in the editor, and unless "Leads to Meta" is on),
  `granted`, or `ask` (no cookie plugin on the site: the CRM's own rule). A later answer is posted to it as
  `{"type":"ax:consent","consent":…}`. With visit capture on and not `denied`, the visit is passed on too (ad click ids,
  ad id and `utm_*`, `ax_ref`). It is fitted to `{"type":"form:height","height":n}` and
  `{"type":"booking:height","height":n}` posted from `{APP}`'s origin.
