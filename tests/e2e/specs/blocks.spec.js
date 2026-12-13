/**
 * Both blocks: inserted in the editor, the real form shown there, and on the
 * page a frame with the visit passed on, fitted to the height the form posts.
 */
const { test, expect } = require( '@playwright/test' );
const path = require( 'path' );
const { reset, connect, toolsOn } = require( '../helpers' );

const shot = ( name ) => path.join( __dirname, '../.screens', name + '.png' );

const FORM_ID = '5b1d0f7e-3333-4f0a-8c2d-9e8f7a6b5c4d';

test.beforeEach( async ( { page, request } ) => {
	await reset( request );
	await connect( page );
} );

async function openEditor( page ) {
	await page.goto( '/wp-admin/post-new.php?post_type=page' );
	await page.waitForFunction(
		() =>
			window.wp &&
			window.wp.data &&
			window.wp.data.select( 'core/editor' )
	);
	// The starter patterns may still open while the editor loads: closed.
	const patterns = page.getByRole( 'dialog', { name: /Choose a pattern/i } );
	if (
		await patterns
			.waitFor( { timeout: 3000 } )
			.then( () => true )
			.catch( () => false )
	) {
		await patterns.getByRole( 'button', { name: 'Close' } ).first().click();
	}
	// WordPress frames the editor's canvas when every block allows it (7.x here; not 6.4 with WooCommerce 8.2).
	await page
		.locator( 'iframe[name="editor-canvas"], .editor-post-title__input' )
		.first()
		.waitFor();
	const framed =
		( await page.locator( 'iframe[name="editor-canvas"]' ).count() ) > 0;
	const canvas = framed
		? page.frameLocator( 'iframe[name="editor-canvas"]' )
		: page;
	await canvas
		.locator( '.editor-post-title__input, h1[contenteditable]' )
		.first()
		.fill( 'Wedding flowers' );
	return canvas;
}

async function publish( page ) {
	await page.getByRole( 'button', { name: 'Publish', exact: true } ).click();
	await page
		.getByRole( 'region', { name: /Editor publish/i } )
		.getByRole( 'button', { name: 'Publish', exact: true } )
		.click();
	await expect( page.getByText( /is now live/ ).first() ).toBeVisible();
	return page.evaluate( () =>
		window.wp.data.select( 'core/editor' ).getPermalink()
	);
}

async function insert( page, name ) {
	const search = page.locator( '.block-editor-inserter__search input' );
	// The inserter can still be closing from the block before: open it, search
	// and pick, and do it again if it closed in the meantime.
	await expect( async () => {
		if ( ! ( await search.isVisible().catch( () => false ) ) ) {
			await page
				.getByRole( 'button', {
					name: /Block Inserter|Toggle block inserter/i,
				} )
				.first()
				.click( { timeout: 5000 } );
		}
		await search.fill( name, { timeout: 5000 } );
		await page
			.locator( '.block-editor-block-types-list' )
			.getByRole( 'option', { name } )
			.first()
			.click( { timeout: 5000 } );
	} ).toPass( { timeout: 60000 } );
	// WordPress 6.4 keeps the inserter open: closed, with the block's settings beside it.
	if ( await search.isVisible().catch( () => false ) ) {
		await page
			.getByRole( 'button', {
				name: /Block Inserter|Toggle block inserter/i,
			} )
			.first()
			.click();
	}
	const settings = page.getByRole( 'button', {
		name: 'Settings',
		exact: true,
	} );
	if (
		( await settings.count() ) &&
		( await settings.first().getAttribute( 'aria-pressed' ) ) === 'false'
	) {
		await settings.first().click();
	}
}

test( 'the CRM form block shows the real form in the editor and on the page', async ( {
	page,
	request,
} ) => {
	const canvas = await openEditor( page );
	await insert( page, 'CRM form' );

	const block = canvas.locator( '[data-type="automatenexus-crm/form"]' );
	await expect( block.getByText( 'CRM form' ).first() ).toBeVisible();
	await block
		.getByRole( 'combobox' )
		.selectOption( { label: 'Plan your wedding flowers' } );

	const preview = block.locator( '.ancrm-block-frame iframe' );
	await expect( preview ).toHaveAttribute(
		'src',
		`http://localhost:9123/form/${ FORM_ID }?ax_consent=denied`
	);
	await expect(
		canvas
			.frameLocator( '.ancrm-block-frame iframe' )
			.getByRole( 'heading', { name: 'Plan your wedding flowers' } )
	).toBeVisible();
	await expect
		.poll( async () => preview.evaluate( ( el ) => el.style.height ) )
		.not.toBe( '560px' );

	// The sidebar: published forms of the workspace, show it, width and corners.
	await expect(
		page.getByText( 'Published forms in Bloom & Stem · Main' )
	).toBeVisible();
	await expect(
		page
			.getByRole( 'radio', { name: 'Behind a button' } )
			.or( page.getByRole( 'button', { name: 'Behind a button' } ) )
			.first()
	).toBeVisible();

	await insert( page, 'Booking page' );
	const booking = canvas.locator( '[data-type="automatenexus-crm/booking"]' );
	await booking
		.getByRole( 'combobox' )
		.selectOption( { label: 'Wedding consultation' } );
	await expect(
		booking.locator( '.ancrm-block-frame iframe' )
	).toHaveAttribute(
		'src',
		'http://localhost:9123/book/consultation?embed=true&ax_consent=denied'
	);

	const link = await publish( page );

	// A visitor from an ad, on a site whose owner turned nothing on: the page they are on, and that Meta may not hear.
	const fromAd =
		link +
		( link.includes( '?' ) ? '&' : '?' ) +
		'utm_source=facebook&utm_campaign=spring&fbclid=IwAR_e2e';
	const frame = page
		.locator( '.ancrm-embed--form iframe.ancrm-embed__frame' )
		.first();
	const open = async () => {
		await page.goto( fromAd );
		await expect( frame ).toHaveAttribute( 'src', /\/form\/5b1d0f7e/ );
		return new URL( await frame.getAttribute( 'src' ) );
	};
	let src = await open();
	expect( src.searchParams.get( 'ax_consent' ) ).toBe( 'denied' );
	expect( src.searchParams.get( 'ax_page' ) ).toContain( '/' );
	expect( src.toString() ).not.toMatch( /fbclid|utm_|ax_ref|IwAR/ );

	// "Ad and visit capture" on: the ad click, the campaign tags and the page with them. Meta may still not hear.
	await toolsOn( request, { capture: true } );
	src = await open();
	expect( src.searchParams.get( 'ax_consent' ) ).toBe( 'denied' );
	expect( src.searchParams.get( 'fbclid' ) ).toBe( 'IwAR_e2e' );
	expect( src.searchParams.get( 'utm_source' ) ).toBe( 'facebook' );
	expect( src.searchParams.get( 'utm_campaign' ) ).toBe( 'spring' );
	expect( src.searchParams.get( 'ax_page' ) ).toContain(
		'utm_source=facebook'
	);

	// "Leads to Meta" on too, and no cookie plugin asks visitors here: the form's own rule.
	await toolsOn( request, { capture: true, meta_leads: true } );
	src = await open();
	expect( src.searchParams.get( 'ax_consent' ) ).toBe( 'ask' );
	await expect
		.poll( async () => frame.evaluate( ( el ) => el.style.height ) )
		.not.toBe( '560px' );
	await expect(
		page
			.locator( '.ancrm-embed--booking iframe.ancrm-embed__frame' )
			.first()
	).toHaveAttribute( 'src', /\/book\/consultation\?embed=true&/ );
	await page.screenshot( {
		path: shot( '6-page-with-form-and-booking' ),
		fullPage: true,
	} );
} );

test( 'a form behind a button opens in a dialog', async ( { page } ) => {
	const canvas = await openEditor( page );
	await insert( page, 'CRM form' );
	const block = canvas.locator( '[data-type="automatenexus-crm/form"]' );
	await block
		.getByRole( 'combobox' )
		.selectOption( { label: 'Plan your wedding flowers' } );
	await page
		.getByRole( 'radio', { name: 'Behind a button' } )
		.or( page.getByRole( 'button', { name: 'Behind a button' } ) )
		.first()
		.click();
	await page.getByLabel( 'Button text' ).fill( 'Plan your flowers' );
	await expect( block.getByText( 'Plan your flowers' ) ).toBeVisible();
	await page.screenshot( { path: shot( '8-editor-button' ) } );

	const link = await publish( page );
	await page.goto( link );
	const dialog = page.locator( 'dialog.ancrm-embed__dialog' );
	await expect( dialog ).not.toBeVisible();
	await page.getByRole( 'button', { name: 'Plan your flowers' } ).click();
	await expect( dialog ).toBeVisible();
	await expect( dialog.locator( 'iframe' ) ).toHaveAttribute(
		'src',
		/\/form\/5b1d0f7e.*ax_page=/
	);
	await page.screenshot( { path: shot( '7-form-behind-a-button' ) } );
	await dialog.getByRole( 'button', { name: 'Close' } ).click();
	await expect( dialog ).not.toBeVisible();
} );
