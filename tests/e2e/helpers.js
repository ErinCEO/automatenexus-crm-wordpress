/**
 * What the specs share: resetting the site and the stub CRM, connecting, and
 * reading what the stub CRM was sent.
 */
const { expect } = require( '@playwright/test' );

const CRM = 'http://localhost:9123';
const SITE = process.env.WP_BASE_URL || 'http://localhost:8888';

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

module.exports = { CRM, SITE, reset, connect, send, crmState, events };
