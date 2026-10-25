/**
 * Pictures of each screen, for looking at them against the approved mockups
 * (tests/e2e/.screens/). They also fail when a screen does not draw.
 */
const { test, expect } = require( '@playwright/test' );
const path = require( 'path' );
const { reset, connect } = require( '../helpers' );

const shot = ( name ) => path.join( __dirname, '../.screens', name + '.png' );

test( 'every screen draws', async ( { page, request } ) => {
	await reset( request );
	await page.goto( '/wp-admin/admin.php?page=automatenexus-crm' );
	await expect( page.locator( '.ancrm-connect' ) ).toBeVisible();
	await page.screenshot( { path: shot( '1-connect' ), fullPage: true } );

	await connect( page );
	await page.goto( '/wp-admin/admin.php?page=automatenexus-crm' );
	await expect( page.locator( '.ancrm-feat' ) ).toBeVisible();
	await page.screenshot( { path: shot( '2-overview' ), fullPage: true } );

	await page.goto( '/wp-admin/admin.php?page=automatenexus-crm-woocommerce' );
	await expect( page.getByText( 'What goes to the CRM' ) ).toBeVisible();
	await page.screenshot( { path: shot( '3-woocommerce' ), fullPage: true } );

	await page.goto( '/wp-admin/admin.php?page=automatenexus-crm-site-tools' );
	await expect( page.getByText( 'Ad and visit capture' ) ).toBeVisible();
	await page.screenshot( { path: shot( '4-site-tools' ), fullPage: true } );

	await page.goto( '/wp-admin/edit.php?post_type=product' );
	await page
		.getByRole( 'link', { name: 'Peony box', exact: true } )
		.first()
		.click();
	await expect( page.locator( '#ancrm-product-tags' ) ).toBeVisible();
	await page
		.locator( '#ancrm-product-tags' )
		.screenshot( { path: shot( '5-product-box' ) } );
} );
