/**
 * A site without a store: forms, booking pages, chat and form plugins work,
 * and nothing of the store shows.
 */
const { test, expect } = require( '@playwright/test' );
const { execFileSync } = require( 'child_process' );
const path = require( 'path' );
const { reset, connect } = require( '../helpers' );

const wp = ( ...args ) =>
	execFileSync( 'npx', [ 'wp-env', 'run', 'cli', '--', 'wp', ...args ], {
		cwd: process.env.WP_ENV_DIR
			? path.resolve( process.env.WP_ENV_DIR )
			: path.resolve( __dirname, '../../..' ),
		stdio: 'ignore',
	} );

test.describe.configure( { mode: 'serial' } );

test.beforeAll( () => wp( 'plugin', 'deactivate', 'woocommerce' ) );
test.afterAll( () => wp( 'plugin', 'activate', 'woocommerce' ) );

test( 'the screens and the site work without WooCommerce', async ( {
	page,
	request,
} ) => {
	await reset( request );
	await connect( page );
	await expect( page.locator( '.ancrm-tabs .nav-tab' ) ).toHaveText( [
		'Overview',
		'Site tools',
	] );
	await expect(
		page.locator( '#toplevel_page_automatenexus-crm .wp-submenu a' )
	).toHaveText( [ 'Overview', 'Site tools' ] );
	await expect( page.locator( '.ancrm-fi' ) ).toHaveCount( 4 );
	await expect( page.getByText( 'Store settings' ) ).toHaveCount( 0 );

	await page.goto( '/wp-admin/admin.php?page=automatenexus-crm-site-tools' );
	await expect( page.getByText( 'Other form plugins' ) ).toBeVisible();

	const errors = [];
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );
	await page.route( 'https://connect.facebook.net/**', ( route ) =>
		route.fulfill( {
			status: 200,
			contentType: 'application/javascript',
			body: '',
		} )
	);
	await page.goto( '/' );
	await expect( page.locator( 'body' ) ).toBeVisible();
	expect( errors ).toEqual( [] );
} );
