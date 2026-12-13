=== AutomateNexus CRM ===
Contributors: automatenexus
Tags: crm, woocommerce, forms, abandoned cart, booking
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Your CRM's forms, booking pages and site chat on your site, and your WooCommerce orders, customers and abandoned carts in AutomateNexus CRM.

== Description ==

AutomateNexus CRM connects your site to one workspace of your AutomateNexus CRM account. Press Connect, sign in, choose the account and workspace, and the site is connected: no code to copy and no API key to paste.

Agencies and studios can connect each client's site to that client's own account, so every client's leads, bookings and sales land in the right place.

= Your CRM on your site =

* **CRM forms**: the "CRM form" block or the `[automatenexus_form]` shortcode shows any published form of the workspace, on the page or behind a button. The page editor shows the real form as visitors will see it, and the form grows to fit, with no scrollbar of its own. Entries go straight into the CRM.
* **Booking pages**: the "Booking page" block or `[automatenexus_booking]` shows a booking page, on the page or behind a button.
* **Site chat**: show the CRM's site chat on every page or on chosen pages. Replies arrive in the CRM.
* **Meta pixel**: when the workspace has Meta connected and the site has no pixel of its own, and you turn it on in Site tools, the plugin adds it, with page views, product views, add to cart and checkout, and purchases while "Purchases to Meta" is on too. It is off until you turn it on. With a cookie plugin that speaks the WordPress Consent API (Complianz, CookieYes, Cookiebot and others), it waits for each visitor's yes to marketing cookies. Without a cookie plugin there is nobody to ask, so once you turn it on it loads for visitors (except visitors in Europe, if "ask visitors in Europe first" is on in the CRM); getting any consent your visitors' laws require is then up to you.
* **Leads to Meta** (off until you turn it on in Site tools): the CRM may tell Meta of the leads that come in through the forms, booking pages and site chat on this site. While it is off, the CRM's forms and booking pages load no pixel on your site and nothing of an entry, booking or chat goes to Meta.
* **Ad and visit capture** (off until you turn it on in Site tools): the ad click and campaign tags a visitor arrived with are remembered for 90 days and sent to the CRM with their order, cart or form entry, so the sale or lead is credited to the ad in the CRM.
* **Your other form plugins**: entries of Contact Form 7, WPForms, Gravity Forms, Elementor Pro forms and Fluent Forms go to the CRM as leads. Choose which forms; name, email, phone, company and message are matched by type, and everything else is kept with the entry.

= WooCommerce in the CRM =

* **Customers and orders**: every order, as it is placed, paid, changed and refunded, becomes an order in the CRM's Commerce, on the buyer's record, with a line on their timeline. Registered customers become people in the CRM.
* **Refunds**, full or partial, line by line.
* **Abandoned carts**: once a shopper has typed an email address at checkout, a cart left for 60 minutes (or the time you choose) goes to the CRM with a link back to your cart page, ready for a "you left something" email or text. The link shows the saved cart with a "Put my cart back" button; the cart is put back only when the shopper presses it. When they buy, the cart is closed.
* **Tags**: tags for every buyer, tags for buyers of one product, and tags for a left cart that come off when they buy.
* **Purchases to Meta** (off until you turn it on in the WooCommerce screen): the CRM tells Meta of paid orders, for buyers who did not say no to marketing cookies. The pixel's purchase in the browser and the CRM's from its server share one event ID, so Meta keeps one.
* **Past orders**: the last 90 days come in quietly when you connect (or 12 months, or everything): they start no workflows and send nothing to Meta.
* **Nothing lost**: every change waits in a queue and is sent in the background. If the CRM cannot be reached it is tried again for a day, and Recent activity shows what went and what is waiting, with "Retry now".

Works with WooCommerce's order tables (high-performance order storage) and its older order storage, and with both the block checkout and the classic checkout.

= You need an AutomateNexus CRM account =

This plugin connects to AutomateNexus CRM, a paid service with a free trial. [Start a free trial](https://app.automatenexuscrm.com/subscribe/starter).

== External services ==

This plugin connects your site to AutomateNexus CRM and, only when you turn it on, to Meta. Nothing is sent anywhere until you press "Connect to AutomateNexus CRM" or paste a connection key. Connecting turns on nothing for Meta: the pixel, purchases to Meta, leads to Meta and ad and visit capture each have their own switch, all off until you turn them on. The plugin does not track what anyone does in your WordPress admin.

= AutomateNexus CRM (app.automatenexuscrm.com) =

The service this plugin is for. It is provided by AutomateNexus: [Terms of service](https://automatenexuscrm.com/terms), [Privacy policy](https://automatenexuscrm.com/privacy).

* **When you connect**: your browser goes to the CRM's Connect page with this site's address and name, the plugin's version and whether WooCommerce is active. After you approve, the site's server swaps a one-time code for the site's key.
* **While connected, from the site's server**: the site's address and name and its WordPress, PHP, plugin and WooCommerce versions, on connect, when you open the plugin's screens (at most every ten minutes) and once a day; requests for the workspace's forms, booking pages and tags; the store settings, when you change them.
* **Orders** (when "Orders and refunds" is on), each time an order changes: the buyer's name, email address, phone number, company and billing and shipping addresses; what they bought, the totals, refunds, payment method and status. With ad and visit capture on, and unless the buyer does not allow marketing cookies: the first page of their visit, the page they came from and any ad click or campaign tags. Orders of the last 90 days are sent when you connect, and more when you bring them in.
* **Customers** (when "Customers" is on): a registered customer's name, email address, phone number, company and billing address, when they register or save their account.
* **Abandoned carts** (when "Abandoned carts" is on): once a shopper types an email address at checkout, their email address, name and phone number and what is in the cart, with a link that puts the cart back, after the minutes you choose; and again when they buy.
* **Form plugins**: each entry of the forms that are ticked in Site tools (all of them until you untick some), with the page it was sent from; with ad and visit capture on, the visit, as for orders.
* **In visitors' browsers**: the CRM's forms and booking pages you place on the site load from app.automatenexuscrm.com, and are told the address of the page they are on and that Meta may not hear of the visitor (see below). With ad and visit capture on, and unless the visitor does not allow marketing cookies, the page they came from and any ad click or campaign tags are passed on to them too.
* **Site chat** (when you turn it on): visitors' browsers load the chat from app.automatenexuscrm.com/messenger.js on the pages you choose; what visitors type in it goes to the CRM, with the address and title of the page they are on. With ad and visit capture on, and unless the visitor does not allow marketing cookies, the page they came from and any ad click or campaign tags go too.

= Meta, through AutomateNexus CRM =

Off until you turn it on, each on its own, and only when the workspace has Meta connected in the CRM:

* **Purchases to Meta** (WooCommerce screen): with a paid order the site also sends the CRM an event ID, the order's page and the buyer's cookie answer, and the CRM tells Meta of the purchase: the total, currency and products, and the buyer's name, email address, phone number and address in hashed form.
* **Leads to Meta** (Site tools): the same for entries of your form plugins, for new leads of the site chat, and for the CRM's forms and booking pages on your site, which may then load the workspace's Meta pixel from connect.facebook.net in their frame.

Where a cookie plugin asks visitors, nothing goes to Meta for a visitor who has not allowed marketing cookies. This plugin reads and sends Meta's browser cookies (_fbp, _fbc), the IP address and the browser for Meta only for a visitor who allowed marketing cookies. With no cookie plugin on the site, a purchase or form plugin's entry goes without them, and not at all for visitors who may be in Europe when "ask visitors in Europe first" is on in the CRM; the CRM's forms and booking pages then ask visitors in Europe themselves, and load the pixel in their frame for others. A cookie plugin whose answer cannot be read through the WordPress Consent API counts as a no. Turning a switch off also takes what was for Meta out of anything still waiting to be sent.

= Meta pixel (connect.facebook.net) =

Only after you turn on "Meta pixel" in Site tools (it is off by default), and when the workspace has Meta connected in the CRM and no other Meta plugin is on the site. With no cookie plugin it loads for visitors, except visitors in Europe when "ask visitors in Europe first" is on in the CRM. Visitors' browsers load Meta's pixel from connect.facebook.net and send Meta the pages and products viewed, products added to the cart, checkout started and, while "Purchases to Meta" is on too, purchases (with their value, currency, product IDs and an event ID). With a cookie plugin, only after the visitor allows marketing cookies through the WordPress Consent API. Meta's [Business Tools Terms](https://www.facebook.com/legal/terms/businesstools) and [Privacy Policy](https://www.facebook.com/privacy/policy/).

== Installation ==

1. Install the plugin from Plugins, Add New (search for "AutomateNexus CRM"), or upload the zip, and activate it.
2. Open **AutomateNexus CRM** in the admin menu and press **Connect to AutomateNexus CRM**.
3. Sign in, choose the account and workspace this site belongs to, and approve.
4. Add the "CRM form" or "Booking page" block to a page, turn on the site chat in **Site tools**, and check the **WooCommerce** screen if the site is a store.

For a site the Connect button cannot reach (a staging site behind a password), make a key in the CRM (Settings, Integrations, WordPress, "Connect with a key") and use **Paste a connection key instead**.

== Frequently Asked Questions ==

= Do I need an AutomateNexus CRM account? =

Yes. The plugin connects your site to it. You can [start a free trial](https://app.automatenexuscrm.com/subscribe/starter).

= Does it work without WooCommerce? =

Yes. Forms, booking pages, site chat, the Meta pixel, visit capture and your other form plugins work on any site. The WooCommerce screen appears when WooCommerce is active.

= I build sites for clients. Can I connect a client's site to their account? =

Yes. When you connect, the CRM lists your own accounts and the client accounts you manage, with their workspaces. Choose the client's.

= Which form plugins does it work with? =

Contact Form 7, WPForms, Gravity Forms, Elementor Pro forms and Fluent Forms. Each of their forms is listed in Site tools, where you choose which send their entries to the CRM.

= Will my purchases be counted twice in Meta? =

No. "Purchases to Meta" is off until you turn it on. When it is on, the pixel's purchase in the browser and the CRM's from its server carry the same event ID, and Meta keeps one. If Meta for WooCommerce, PixelYourSite or another Meta plugin is active, this plugin adds no pixel, and it turns "Purchases to Meta" off when it first finds that plugin.

= Does it respect cookie consent? =

Yes. The Meta pixel, purchases to Meta, leads to Meta and ad and visit capture are each off until you turn them on. With a cookie plugin that speaks the WordPress Consent API, they then wait for the visitor's yes to marketing cookies, and stop when the visitor takes it back. With a cookie plugin whose answer cannot be read, they count it as a no. Without a cookie plugin, nothing asks your visitors, so add one if the law where they live requires consent; this plugin then never sends Meta's browser cookies, IP addresses or browsers for Meta.

The plugin's own cookies: ancrm_visit (the ad and campaign a visitor came from, 90 days, only with ad and visit capture on) and ancrm_px (until the browser closes, only with the Meta pixel on, so the page can tell the pixel what was just added to the cart). Neither is set for a visitor who said no.

= I made a staging copy of my site. Will it send its test orders to the CRM? =

No. A copy notices that it is at another address than the one it was connected at, sends nothing and asks whether the site moved or is a copy. Choose "This is a copy" and only the copy lets go of the connection: the live site stays connected. Deleting the plugin on a copy does not disconnect the live site either.

= What happens to past orders? =

When you connect a store, its orders of the last 90 days go to the CRM quietly: the buyers, their orders and tags are written, and no workflows start and nothing goes to Meta. You can bring in 12 months or everything from the WooCommerce screen.

= What if the CRM cannot be reached? =

Changes wait and are tried again after 1 minute, 5 minutes, 30 minutes, 2 hours and 12 hours, for a day. If the account's plan lapses, sync pauses and nothing is lost. Recent activity shows each change, with "Retry now".

= What happens when I disconnect or delete the plugin? =

The site's key stops working in the CRM, and the forms, chat and sync stop on the site. The Meta pixel, purchases to Meta and leads to Meta are turned off, so connecting again starts with nothing going to Meta. What was sent stays in the CRM. Deleting the plugin also removes its settings, tables and scheduled jobs from WordPress.

== Screenshots ==

1. Connect a site to the CRM in one step.
2. Overview: forms, booking pages, site chat, the Meta pixel and the store's sync.
3. The WooCommerce screen: what goes to the CRM, tags, purchases to Meta, past orders and recent activity.
4. Site tools: site chat, the Meta pixel, leads to Meta, visit capture and the forms of your other form plugins.
5. The "CRM form" block shows the real form in the editor.

== Changelog ==

= 1.0.0 =
* First release: Connect, CRM forms and booking pages (blocks and shortcodes), site chat, the Meta pixel with consent, ad and visit capture, WooCommerce orders, refunds, customers, abandoned carts, past orders and product tags, and entries of Contact Form 7, WPForms, Gravity Forms, Elementor Pro forms and Fluent Forms.
