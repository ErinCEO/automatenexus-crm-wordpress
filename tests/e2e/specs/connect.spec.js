/**
 * Connecting with the Connect button, cancelling, a pasted key, disconnecting.
 */
const { test, expect } = require( '@playwright/test' );
const { CRM, reset, connect, crmState } = require( '../helpers' );

test.beforeEach( async ( { request } ) => {
	await reset( request );
} );

test( 'the menu item has its pages and the notice offers to connect', async ( {
	page,
} ) => {
	await page.goto( '/wp-admin/index.php' );
	await expect( page.locator( '.ancrm-connect-notice' ) ).toContainText(
		'Connect your CRM'
	);
	const menu = page.locator( '#toplevel_page_automatenexus-crm' );
	await expect( menu.locator( '.wp-menu-name' ) ).toHaveText(
		'AutomateNexus CRM'
	);
	await expect( menu.locator( '.wp-submenu a' ) ).toHaveText( [
		'Overview',
		'WooCommerce',
		'Site tools',
	] );
} );

test( 'connects through the CRM with PKCE and comes back connected', async ( {
	page,
	request,
} ) => {
	await page.goto( '/wp-admin/admin.php?page=automatenexus-crm' );
	await expect( page.locator( '.ancrm-header__ws' ) ).toHaveText(
		'Not connected'
	);
	await page
		.getByRole( 'button', { name: 'Connect to AutomateNexus CRM' } )
		.click();

	await expect( page ).toHaveURL(
		/^http:\/\/localhost:9123\/connect\/wordpress\?/
	);
	const asked = new URL( page.url() ).searchParams;
	expect( asked.get( 'site' ) ).toBe( 'http://localhost:8888' );
	expect( asked.get( 'name' ) ).toBe( 'Bloom & Stem' );
	expect( asked.get( 'return' ) ).toBe(
		'http://localhost:8888/wp-admin/admin.php?page=automatenexus-crm'
	);
	expect( asked.get( 'state' ) ).toMatch( /^[0-9a-f]{32}$/ );
	expect( asked.get( 'challenge' ) ).toMatch( /^[A-Za-z0-9_-]{43}$/ );
	expect( asked.get( 'woo' ) ).toBe( '1' );
	expect( asked.get( 'v' ) ).toBe( '1.0.0' );

	await page.getByRole( 'link', { name: 'Connect site' } ).click();
	await expect( page ).toHaveURL(
		'http://localhost:8888/wp-admin/admin.php?page=automatenexus-crm'
	);
	await expect(
		page.getByText( 'Connected to Bloom & Stem · Main workspace.' )
	).toBeVisible();
	await expect( page.locator( '.ancrm-header__ws' ) ).toHaveText(
		'Bloom & Stem · Main workspace'
	);
	await expect( page.getByText( /Connected by Ana Silva on/ ) ).toBeVisible();
	await expect( page.locator( '.ancrm-tabs .nav-tab' ) ).toHaveText( [
		'Overview',
		'WooCommerce',
		'Site tools',
	] );

	const calls = ( await crmState( request ) ).calls;
	expect( calls[ 0 ] ).toMatchObject( {
		action: 'exchange',
		auth: '',
		plugin: '1.0.0',
	} );
	expect( calls.find( ( c ) => c.action === 'hello' ).auth ).toMatch(
		/^Bearer ans_[0-9a-f]{48}$/
	);

	// Gone once connected.
	await page.goto( '/wp-admin/index.php' );
	await expect( page.locator( '.ancrm-connect-notice' ) ).toHaveCount( 0 );
} );

test( 'cancelling in the CRM connects nothing', async ( { page } ) => {
	await page.goto( '/wp-admin/admin.php?page=automatenexus-crm' );
	await page
		.getByRole( 'button', { name: 'Connect to AutomateNexus CRM' } )
		.click();
	await page.getByRole( 'link', { name: 'Cancel' } ).click();
	await expect( page.getByText( 'Nothing was connected.' ) ).toBeVisible();
	await expect( page.locator( '.ancrm-header__ws' ) ).toHaveText(
		'Not connected'
	);
} );

test( 'a way back with a state this site did not make is refused and Connect is offered again', async ( {
	page,
} ) => {
	await page.goto( '/wp-admin/admin.php?page=automatenexus-crm' );
	await page
		.getByRole( 'button', { name: 'Connect to AutomateNexus CRM' } )
		.click();
	const approve = await page
		.getByRole( 'link', { name: 'Connect site' } )
		.getAttribute( 'href' );
	// A different hand-off's state is not this person's: refused before the CRM is asked.
	await page.goto(
		approve.replace( /state=[^&]+/, 'state=' + '0'.repeat( 32 ) )
	);
	await expect(
		page.getByText( /started somewhere else or more than ten minutes ago/ )
	).toBeVisible();
	await expect(
		page.getByRole( 'button', { name: 'Connect to AutomateNexus CRM' } )
	).toBeVisible();
} );

test( 'disconnecting stops the key in the CRM', async ( { page, request } ) => {
	await connect( page );
	page.once( 'dialog', ( dialog ) => dialog.accept() );
	await page.getByRole( 'button', { name: 'Disconnect' } ).click();
	await expect(
		page.getByText(
			'This site is no longer connected. What it sent stays in the CRM.'
		)
	).toBeVisible();
	await expect( page.locator( '.ancrm-header__ws' ) ).toHaveText(
		'Not connected'
	);
	expect( ( await crmState( request ) ).disconnected ).toBe( true );
} );

test( 'WooCommerce lists the plugin as working with its order tables and block checkout', async ( {
	page,
} ) => {
	await page.goto( '/wp-admin/plugins.php' );
	const row = page.locator( 'tr[data-slug="automatenexus-crm"]' );
	await expect( row ).toBeVisible();
	await expect(
		page.locator(
			'tr[data-slug="automatenexus-crm"] + tr.plugin-update-tr'
		)
	).toHaveCount( 0 );
	await page.goto(
		'/wp-admin/plugins.php?plugin_status=incompatible_with_feature'
	);
	await expect(
		page.locator( 'tr[data-slug="automatenexus-crm"]' )
	).toHaveCount( 0 );
	expect( CRM ).toBe( 'http://localhost:9123' );
} );
