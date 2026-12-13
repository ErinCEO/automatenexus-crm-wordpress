/**
 * What the specs share: resetting the site and the stub CRM, connecting, and
 * reading what the stub CRM was sent.
 */
const { expect } = require( '@playwright/test' );

const CRM = 'http://localhost:9123';
const SITE = process.env.WP_BASE_URL || 'http://localhost:8888';

const guest = { storageState: { cookies: [], origins: [] } };

// Meta's pixel script is not fetched: the calls stay in the page's own queue, where they can be read.
async function quietMeta( page ) {
	await page.route( 'https://connect.facebook.net/**', ( route ) =>
		route.fulfill( {
			status: 200,
			contentType: 'application/javascript',
			body: '',
		} )
	);
}

async function addPeonyBox( page ) {
	await page.goto( '/product/peony-box/' );
	await page
		.getByRole( 'button', { name: /Add to cart/i } )
		.first()
		.click();
	await expect(
		page
			.getByRole( 'link', { name: /View cart|cart/i } )
			.or( page.getByText( /added to your cart/i ) )
			.first()
	).toBeVisible();
}

/**
 * Fills the checkout on the page, the block one or the classic one, and places
 * the order (cash on delivery). The state stays the store's own.
 *
 * @param {Object} page   The page, at a checkout.
 * @param {Object} person email, first, last, address, city, zip, phone.
 * @return {Promise<number>} The order's id.
 */
async function placeOrder( page, person ) {
	const classic =
		( await page.locator( 'form.woocommerce-checkout' ).count() ) > 0;
	if ( classic ) {
		const fields = {
			billing_email: person.email,
			billing_first_name: person.first,
			billing_last_name: person.last,
			billing_address_1: person.address,
			billing_city: person.city,
			billing_postcode: person.zip,
			billing_phone: person.phone,
		};
		for ( const [ id, value ] of Object.entries( fields ) ) {
			const field = page.locator( '#' + id );
			if ( ( await field.count() ) && ! ( await field.inputValue() ) ) {
				await field.fill( value );
			}
		}
		await page.locator( '#place_order' ).click();
	} else {
		const email = page.getByLabel( 'Email address' );
		if ( ! ( await email.inputValue() ) ) {
			await email.fill( person.email );
		}
		await page.getByLabel( 'First name' ).fill( person.first );
		await page.getByLabel( 'Last name' ).fill( person.last );
		await page
			.getByLabel( 'Address', { exact: true } )
			.fill( person.address );
		await page.getByLabel( 'City' ).fill( person.city );
		await page.getByLabel( /ZIP Code|Postcode/ ).fill( person.zip );
		const phone = page.getByLabel( /^Phone/ );
		if ( await phone.count() ) {
			await phone.first().fill( person.phone );
		}
		await page.getByRole( 'button', { name: /Place Order/i } ).click();
	}
	await expect( page ).toHaveURL( /order-received\/(\d+)/, {
		timeout: 60000,
	} );
	return Number( page.url().match( /order-received\/(\d+)/ )[ 1 ] );
}

async function reset( request ) {
	await request.post( '/wp-json/ancrm-e2e/v1/reset' );
	await request.post( CRM + '/__reset' );
}

async function connect( page ) {
	await page.goto( '/wp-admin/admin.php?page=automatenexus-crm' );
	if ( await page.getByText( 'Not connected' ).isVisible() ) {
		await page
			.getByRole( 'button', { name: 'Connect to AutomateNexus CRM' } )
			.click();
		await page.getByRole( 'link', { name: 'Connect site' } ).click();
		await expect(
			page.getByText( 'Connected to Bloom & Stem · Main workspace.' )
		).toBeVisible();
	}
}

/**
 * The site's owner turns on these of the site tools (and turns the rest off).
 *
 * @param {Object} request Playwright's request.
 * @param {Object} tools   Such as { pixel: true }.
 */
async function toolsOn( request, tools ) {
	const response = await request.post( '/wp-json/ancrm-e2e/v1/tools', {
		data: tools,
	} );
	expect( response.ok() ).toBeTruthy();
}

async function send( request ) {
	const response = await request.post( '/wp-json/ancrm-e2e/v1/send' );
	expect( response.ok() ).toBeTruthy();
}

async function crmState( request ) {
	return ( await request.get( CRM + '/__state' ) ).json();
}

async function events( request, type ) {
	const state = await crmState( request );
	return state.events.filter( ( event ) => ! type || event.type === type );
}

module.exports = {
	CRM,
	SITE,
	guest,
	reset,
	connect,
	toolsOn,
	send,
	crmState,
	events,
	quietMeta,
	addPeonyBox,
	placeOrder,
};
