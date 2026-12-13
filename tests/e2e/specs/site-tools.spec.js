/**
 * Site tools and tags: the site chat on the site with its key, tags made in
 * the workspace from the store screen, and a product's tags.
 */
const { test, expect } = require( '@playwright/test' );
const { reset, connect, crmState } = require( '../helpers' );

test.beforeEach( async ( { page, request } ) => {
	await reset( request );
	await connect( page );
} );

test( 'turning the site chat on puts the CRM chat with its key on every page', async ( {
	page,
	browser,
} ) => {
	await page.goto( '/wp-admin/admin.php?page=automatenexus-crm-site-tools' );
	await page
		.locator( 'label.ancrm-switch' )
		.filter( { hasText: 'Show the chat' } )
		.click();
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect( page.getByText( 'Saved.' ) ).toBeVisible();

	const visitor = await browser.newContext( {
		storageState: { cookies: [], origins: [] },
	} );
	const site = await visitor.newPage();
	await site.route( 'https://connect.facebook.net/**', ( route ) =>
		route.fulfill( {
			status: 200,
			contentType: 'application/javascript',
			body: '',
		} )
	);
	await site.goto( '/' );
	await expect(
		site.locator( 'script[src^="http://localhost:9123/messenger.js"]' )
	).toHaveAttribute( 'data-key', 'msg_e2e123' );
	await expect
		.poll( () => site.evaluate( () => window.__ancrmMessenger ) )
		.toBe( 'msg_e2e123' );
	// The chat asks what it may be told of the visitor; with nothing else turned on, no ad tags and no Meta.
	expect( await site.evaluate( () => window.__ancrmAsks ) ).toBe( 'ask' );
	expect( await site.evaluate( () => window.AutomateNexusPage() ) ).toEqual( {
		visit: false,
		consent: 'denied',
	} );
	await visitor.close();

	await page.goto( '/wp-admin/admin.php?page=automatenexus-crm' );
	await expect(
		page.locator( '.ancrm-fi' ).filter( { hasText: 'Site chat' } )
	).toContainText( 'On, every page' );
} );

test( 'a new tag typed on the store screen is made in the workspace and kept by its id', async ( {
	page,
	request,
} ) => {
	await page.goto( '/wp-admin/admin.php?page=automatenexus-crm-woocommerce' );
	const buyers = page.locator( '.ancrm-tags' ).first();
	await buyers.getByRole( 'button', { name: '+ Add tag' } ).click();
	await buyers.locator( '.ancrm-tags__input' ).fill( 'Customer' );
	await buyers.locator( '.ancrm-tags__input' ).press( 'Enter' );
	await buyers.getByRole( 'button', { name: '+ Add tag' } ).click();
	await buyers.locator( '.ancrm-tags__input' ).fill( 'Bloom shop' );
	await buyers.locator( '.ancrm-tags__input' ).press( 'Enter' );
	await expect( buyers.locator( '.ancrm-tag' ) ).toHaveText( [
		/Customer/,
		/Bloom shop \(new\)/,
	] );
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	await expect(
		page.getByText( 'Saved. The CRM has the change.' )
	).toBeVisible();
	await expect(
		page.locator( '.ancrm-tags' ).first().locator( '.ancrm-tag' )
	).toHaveText( [ /Customer/, /Bloom shop/ ] );

	const settings = ( await crmState( request ) ).settings;
	expect( settings.buyer_tags ).toEqual( [
		'9a8b7c6d-4444-4e5f-8a9b-0c1d2e3f4a5b',
		'00000000-0000-4000-8000-000000000001',
	] );

	// Removed with its ✕.
	await page
		.locator( '.ancrm-tags' )
		.first()
		.getByRole( 'button', { name: 'Remove Customer' } )
		.click();
	await page.getByRole( 'button', { name: 'Save changes' } ).click();
	expect( ( await crmState( request ) ).settings.buyer_tags ).toEqual( [
		'00000000-0000-4000-8000-000000000001',
	] );
} );

test( "a product's tags are saved with it", async ( { page } ) => {
	await page.goto( '/wp-admin/edit.php?post_type=product' );
	await page
		.getByRole( 'link', { name: 'Peony box', exact: true } )
		.first()
		.click();
	const box = page.locator( '#ancrm-product-tags' );
	await box.getByRole( 'button', { name: '+ Add tag' } ).click();
	await box.locator( '.ancrm-tags__input' ).fill( 'Peony box buyer' );
	await box.locator( '.ancrm-tags__input' ).press( 'Enter' );
	await page.locator( '#publish' ).click();
	await expect( page.getByText( /Product updated/ ) ).toBeVisible();
	await expect( page.locator( '#ancrm-product-tags .ancrm-tag' ) ).toHaveText(
		[ /Peony box buyer/ ]
	);
} );
