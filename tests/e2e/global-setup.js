/**
 * Before the browser tests: the store set up (WP-CLI in the wp-env site) and
 * the administrator signed in.
 */
const { execFileSync } = require( 'child_process' );
const path = require( 'path' );
const fs = require( 'fs' );
const { chromium } = require( '@playwright/test' );

const root = process.env.WP_ENV_DIR
	? path.resolve( process.env.WP_ENV_DIR )
	: path.resolve( __dirname, '../..' );
const base = process.env.WP_BASE_URL || 'http://localhost:8888';

function wp( args ) {
	return execFileSync(
		'npx',
		[ 'wp-env', 'run', 'cli', '--', 'wp', ...args ],
		{ cwd: root, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] }
	).trim();
}

// An option WooCommerce manages may refuse an update it does not need.
function option( name, value, ...more ) {
	try {
		wp( [ 'option', 'update', name, value, ...more ] );
	} catch {
		// Already as wanted.
	}
}

// A page, made once.
function page( slug, title, content ) {
	if (
		! wp( [
			'post',
			'list',
			'--post_type=page',
			`--name=${ slug }`,
			'--field=ID',
		] )
	) {
		wp( [
			'post',
			'create',
			'--post_type=page',
			'--post_status=publish',
			`--post_title=${ title }`,
			`--post_name=${ slug }`,
			`--post_content=${ content }`,
		] );
	}
}

module.exports = async () => {
	option( 'blogname', 'Bloom & Stem' );
	wp( [ 'rewrite', 'structure', '/%postname%/' ] );
	wp( [ 'rewrite', 'flush' ] );
	option( 'woocommerce_coming_soon', 'no' );
	option( 'woocommerce_currency', 'USD' );
	option( 'woocommerce_default_country', 'US:CA' );
	option( 'woocommerce_task_list_hidden', 'yes' );
	option(
		'woocommerce_onboarding_profile',
		'{"skipped":true}',
		'--format=json'
	);
	option(
		'woocommerce_cod_settings',
		'{"enabled":"yes","title":"Cash on delivery","description":"Pay with cash upon delivery.","instructions":"","enable_for_methods":[],"enable_for_virtual":"yes"}',
		'--format=json'
	);

	if (
		! wp( [
			'post',
			'list',
			'--post_type=product',
			'--name=peony-box',
			'--field=ID',
		] )
	) {
		wp( [
			'wc',
			'product',
			'create',
			'--name=Peony box',
			'--slug=peony-box',
			'--regular_price=64',
			'--sku=PB-1',
			'--virtual=true',
			'--user=admin',
		] );
	}

	// Both checkouts on every WooCommerce version (8.2 makes its own checkout page the classic one).
	page(
		'block-checkout',
		'Block checkout',
		'<!-- wp:woocommerce/checkout --><div class="wp-block-woocommerce-checkout alignwide wc-block-checkout is-loading"></div><!-- /wp:woocommerce/checkout -->'
	);
	page(
		'classic-checkout',
		'Classic checkout',
		'<!-- wp:shortcode -->[woocommerce_checkout]<!-- /wp:shortcode -->'
	);

	// The editor opens on an empty page: no welcome guide, no starter patterns.
	wp( [
		'user',
		'meta',
		'update',
		'admin',
		'wp_persisted_preferences',
		'{"core":{"enableChoosePatternModal":false},"core/edit-post":{"welcomeGuide":false}}',
		'--format=json',
	] );

	fs.mkdirSync( path.join( __dirname, '.auth' ), { recursive: true } );
	const browser = await chromium.launch();
	const login = await browser.newPage();
	await login.goto( base + '/wp-login.php' );
	await login.fill( '#user_login', 'admin' );
	await login.fill( '#user_pass', 'password' );
	await login.click( '#wp-submit' );
	await login.waitForURL( /wp-admin/ );
	await login
		.context()
		.storageState( { path: path.join( __dirname, '.auth/admin.json' ) } );
	await browser.close();
};
