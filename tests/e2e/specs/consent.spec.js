/**
 * What goes to Meta, and when: nothing until the site's owner turns it on, and
 * then nothing of a visitor whose cookie plugin has no yes from them.
 */
const { test, expect } = require( '@playwright/test' );
const {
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
} = require( '../helpers' );

const FORM_ID = '5b1d0f7e-3333-4f0a-8c2d-9e8f7a6b5c4d';

const NOTHING = {
	event_id: '',
	fbp: '',
	fbc: '',
	consent: 'denied',
	ip: '',
	user_agent: '',
	page_url: '',
};

test.describe.configure( { mode: 'serial' } );

/**
 * A visitor who comes from an ad, with the cookies Meta's pixel may have left
 * on this site before, and buys.
 *
 * @param {Object}      browser Playwright's browser.
 * @param {Object}      request Playwright's request.
 * @param {string}      email   Who buys.
 * @param {string|null} answer  Their cookie answer, if they gave one.
 * @return {Promise<Object>} What the CRM got of the order, the addresses of Meta's that were asked for, and the cookies left.
 */
async function buys( browser, request, email, answer = null ) {
	const context = await browser.newContext( guest );
	const page = await context.newPage();
	const meta = [];
	page.on( 'request', ( r ) => {
		if ( /facebook\.(net|com)/.test( r.url() ) ) {
			meta.push( r.url() );
		}
	} );
	await quietMeta( page );
	await page.goto( '/robots.txt' );
	const url = new URL( page.url() ).origin;
	await context.addCookies( [
		{ name: '_fbp', value: 'fb.1.1700000000000.1234567890', url },
		...( answer ? [ { name: 'e2e_marketing', value: answer, url } ] : [] ),
	] );
	await page.goto( '/?utm_source=facebook&fbclid=IwAR_consent' );
	await page.waitForLoadState( 'load' );
	await addPeonyBox( page );
	await page.goto( '/checkout/' );
	const id = await placeOrder( page, {
		email,
		first: 'Noor',
		last: 'Haddad',
		address: '3 Rose Lane',
		city: 'Portland',
		zip: '97201',
		phone: '5550102',
	} );
	await page.waitForLoadState( 'load' );
	await send( request );
	const sent = ( await events( request, 'order' ) ).filter(
		( e ) => e.data.id === id
	);
	expect( sent.length ).toBeGreaterThanOrEqual( 1 );
	const cookies = ( await context.cookies() ).map( ( c ) => c.name );
	await context.close();
	return { data: sent[ sent.length - 1 ].data, meta, cookies };
}

test.beforeAll( async ( { browser, request } ) => {
	await reset( request );
	const admin = await browser.newPage();
	await connect( admin );
	await admin.goto(
		'/wp-admin/admin.php?page=automatenexus-crm-woocommerce'
	);
	await expect(
		admin.locator( 'input[name="meta_purchases"]' )
	).not.toBeChecked();
	await admin.goto( '/wp-admin/admin.php?page=automatenexus-crm-site-tools' );
	for ( const name of [ 'pixel', 'capture', 'meta_leads' ] ) {
		await expect(
			admin.locator( `input[name="${ name }"]` ),
			name
		).not.toBeChecked();
	}
	await admin.close();
} );

test( 'connecting a store turns nothing on: no purchases to Meta, and nothing of the buyer’s browser', async ( {
	browser,
	request,
} ) => {
	// (the CRM’s own copy said "crm": it was not taken for a yes)
	expect( ( await crmState( request ) ).settings.meta_purchases ).toBe(
		'other'
	);
	const { data, meta, cookies } = await buys(
		browser,
		request,
		'noor@example.com'
	);
	expect( data.meta ).toEqual( NOTHING );
	expect( data.visit ).toEqual( {
		landing_page: '',
		referrer: '',
		first_seen_at: null,
		utm: {},
		click_ids: {},
	} );
	expect( meta ).toEqual( [] );
	expect( cookies.filter( ( c ) => /^ancrm_(visit|px)/.test( c ) ) ).toEqual(
		[]
	);
	expect( JSON.stringify( await crmState( request ) ) ).not.toMatch(
		/IwAR_consent|1234567890/
	);
} );

test( 'turned on, and the visitor has not said yes to the cookie plugin: the same', async ( {
	browser,
	request,
} ) => {
	await toolsOn( request, {
		pixel: true,
		capture: true,
		meta_purchases: true,
		meta_leads: true,
	} );
	expect( ( await crmState( request ) ).settings.meta_purchases ).toBe(
		'crm'
	);
	await request.post( '/wp-json/ancrm-e2e/v1/cookie-plugin', {
		data: { on: true },
	} );
	for ( const answer of [ null, 'no' ] ) {
		const { data, meta, cookies } = await buys(
			browser,
			request,
			`noor-${ answer }@example.com`,
			answer
		);
		expect( data.meta ).toEqual( NOTHING );
		expect( data.visit.utm ).toEqual( {} );
		expect( meta ).toEqual( [] );
		expect(
			cookies.filter( ( c ) => /^ancrm_(visit|px)/.test( c ) )
		).toEqual( [] );
	}
	expect( JSON.stringify( await crmState( request ) ) ).not.toMatch(
		/IwAR_consent|1234567890/
	);
} );

test( 'turned on, and the visitor said yes: the order carries what matches it to them', async ( {
	browser,
	request,
} ) => {
	const { data, meta } = await buys(
		browser,
		request,
		'noor-yes@example.com',
		'yes'
	);
	expect( data.meta.consent ).toBe( 'granted' );
	expect( data.meta.event_id ).toMatch( /^ancrm_[0-9a-f]{32}$/ );
	expect( data.meta.fbp ).toBe( 'fb.1.1700000000000.1234567890' );
	expect( data.meta.fbc ).toMatch( /^fb\.1\.\d+\.IwAR_consent$/ );
	expect( data.meta.ip ).not.toBe( '' );
	expect( data.meta.user_agent ).toContain( 'Mozilla' );
	expect( data.meta.page_url ).not.toContain( 'key=' );
	expect( data.visit.click_ids ).toEqual( { fbclid: 'IwAR_consent' } );
	expect( meta.length ).toBeGreaterThan( 0 );
} );

test( 'an answer given on the page reaches the pixel and an open CRM form; taken back, they stop', async ( {
	browser,
	request,
} ) => {
	const admin = await browser.newPage();
	const page = await request.post( '/wp-json/ancrm-e2e/v1/page', {
		data: { content: `[automatenexus_form id="${ FORM_ID }"]` },
	} );
	const { link } = await page.json();
	await admin.close();

	const context = await browser.newContext( guest );
	const visitor = await context.newPage();
	await quietMeta( visitor );
	await visitor.goto( link );
	const frame = visitor.locator(
		'.ancrm-embed--form iframe.ancrm-embed__frame'
	);
	await expect( frame ).toHaveAttribute( 'src', /ax_consent=denied/ );
	expect( await visitor.evaluate( () => typeof window.fbq ) ).toBe(
		'undefined'
	);
	await expect
		.poll( async () => frame.evaluate( ( el ) => el.style.height ) )
		.not.toBe( '560px' );
	const heard = () =>
		visitor
			.frames()
			.find( ( f ) => f.url().includes( '/form/' ) )
			.evaluate( () => window.__said || [] );
	expect( await heard() ).toEqual( [] );

	await visitor.evaluate( () => window.e2eAnswer( true ) );
	await expect
		.poll( () => visitor.evaluate( () => typeof window.fbq ) )
		.toBe( 'function' );
	await expect.poll( heard ).toEqual( [ 'granted' ] );

	await visitor.evaluate( () => window.e2eAnswer( false ) );
	await expect.poll( heard ).toEqual( [ 'granted', 'denied' ] );
	expect(
		await visitor.evaluate( () => {
			const calls = Array.from( window.fbq.queue ).map( ( args ) =>
				Array.from( args )
			);
			return calls[ calls.length - 1 ];
		} )
	).toEqual( [ 'consent', 'revoke' ] );
	await context.close();
} );
