/**
 * The store: an order from an ad through the store's checkout (the CRM gets it
 * with the visit, and the pixel's Purchase carries the order's event ID), a
 * refund made in the admin, and a cart left at the classic checkout that is
 * sent as abandoned, offered by its link, put back by the shopper's own press and recovered when it is bought.
 */
const { test, expect } = require( '@playwright/test' );
const { SITE, reset, connect, send, events } = require( '../helpers' );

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

let orderId;

test.describe.configure( { mode: 'serial' } );

test.beforeAll( async ( { browser, request } ) => {
	await reset( request );
	const admin = await browser.newPage();
	await connect( admin );
	await admin.close();
	await request.post( '/wp-json/ancrm-e2e/v1/tools-on' );
} );

test( 'an order through the store checkout reaches the CRM with its visit and the pixel uses its event ID', async ( {
	browser,
	request,
} ) => {
	const context = await browser.newContext( guest );
	const page = await context.newPage();
	await quietMeta( page );

	await page.goto(
		'/?utm_source=facebook&utm_campaign=spring&fbclid=IwAR_shop'
	);
	await expect
		.poll( async () =>
			( await context.cookies() ).some(
				( c ) => c.name === 'ancrm_visit'
			)
		)
		.toBe( true );
	await addPeonyBox( page );

	// The store's own checkout page: the block checkout on WooCommerce 11, the classic one on 8.2.
	await page.goto( '/checkout/' );
	orderId = await placeOrder( page, {
		email: 'maya@example.com',
		first: 'Maya',
		last: 'Chen',
		address: '1 Rose Lane',
		city: 'Portland',
		zip: '97201',
		phone: '5550100',
	} );

	// The pixel's Purchase on the thank-you page.
	// The pixel runs from the page's footer: wait for it.
	await page.waitForLoadState( 'load' );
	const readPurchase = () =>
		page.evaluate( () =>
			( window.fbq && window.fbq.queue
				? Array.from( window.fbq.queue ).map( ( args ) =>
						Array.from( args )
					)
				: []
			).find(
				( args ) => args[ 0 ] === 'track' && args[ 1 ] === 'Purchase'
			)
		);
	await expect.poll( readPurchase ).toBeTruthy();
	const purchase = await readPurchase();
	expect( purchase ).toBeTruthy();
	expect( purchase[ 2 ] ).toMatchObject( { value: 64, currency: 'USD' } );
	expect( purchase[ 3 ].eventID ).toMatch( /^ancrm_[0-9a-f]{32}$/ );

	await send( request );
	const orders = ( await events( request, 'order' ) ).filter(
		( e ) => e.data.id === orderId
	);
	expect( orders.length ).toBeGreaterThanOrEqual( 1 );
	const data = orders[ orders.length - 1 ].data;
	expect( data.status ).toBe( 'processing' );
	expect( data.total ).toBe( '64.00' );
	expect( data.currency ).toBe( 'USD' );
	expect( data.payment_method_title ).toBe( 'Cash on delivery' );
	expect( data.customer ).toMatchObject( {
		email: 'maya@example.com',
		first_name: 'Maya',
		last_name: 'Chen',
	} );
	expect( data.items[ 0 ] ).toMatchObject( {
		name: 'Peony box',
		sku: 'PB-1',
		quantity: 1,
		total: '64.00',
	} );
	expect( data.visit.utm ).toEqual( {
		source: 'facebook',
		campaign: 'spring',
	} );
	expect( data.visit.click_ids ).toEqual( { fbclid: 'IwAR_shop' } );
	expect( data.visit.landing_page ).toContain( 'fbclid=IwAR_shop' );
	expect( data.meta.fbc ).toMatch( /^fb\.1\.\d+\.IwAR_shop$/ );
	expect( data.meta.event_id ).toBe( purchase[ 3 ].eventID );
	expect( data.imported ).toBe( false );
	await context.close();
} );

test( 'a refund made in the admin reaches the CRM with its line', async ( {
	page,
	request,
} ) => {
	expect( orderId ).toBeTruthy();
	await page.goto(
		`/wp-admin/admin.php?page=wc-orders&action=edit&id=${ orderId }`
	);
	if (
		! ( await page
			.locator( 'button.refund-items' )
			.isVisible()
			.catch( () => false ) )
	) {
		await page.goto( `/wp-admin/post.php?post=${ orderId }&action=edit` );
	}
	await page.locator( 'button.refund-items' ).click();
	await page.locator( 'input.refund_line_total' ).first().fill( '24' );
	await page.locator( '#refund_reason' ).fill( 'Bruised petals' );
	page.once( 'dialog', ( dialog ) => dialog.accept() );
	await page.locator( 'button.do-manual-refund' ).click();
	await expect(
		page
			.locator( '#order_line_items tr.refund, #order_refunds tr.refund' )
			.first()
	).toContainText( 'Bruised petals', { timeout: 30000 } );

	// WordPress answers the browser before the refund's request has queued the order (at its very
	// end), so the order may only be there for the next send.
	const lastOrder = async () => {
		await send( request );
		const orders = ( await events( request, 'order' ) ).filter(
			( e ) => e.data.id === orderId
		);
		return orders[ orders.length - 1 ].data;
	};
	await expect
		.poll( async () => ( await lastOrder() ).refunds.length, {
			timeout: 20000,
		} )
		.toBe( 1 );
	const last = await lastOrder();
	expect( last.refunds ).toHaveLength( 1 );
	expect( last.refunds[ 0 ] ).toMatchObject( {
		amount: '24.00',
		reason: 'Bruised petals',
	} );
	expect( last.refunds[ 0 ].items ).toEqual( [
		{ item_id: last.items[ 0 ].id, amount: '24.00' },
	] );
} );

test( 'a cart left at the classic checkout is sent as abandoned, offered by its link, put back by the shopper and recovered', async ( {
	browser,
	request,
} ) => {
	const context = await browser.newContext( guest );
	const page = await context.newPage();
	await quietMeta( page );
	await addPeonyBox( page );
	await page.goto( '/classic-checkout/' );
	// The email goes as soon as it is typed; the name follows once it is typed too.
	const captured = page.waitForResponse(
		( r ) =>
			r.url().includes( 'wc-ajax=ancrm_checkout_contact' ) &&
			r.ok() &&
			( r.request().postData() || '' ).includes( 'first_name=Jo' )
	);
	await page.locator( '#billing_email' ).fill( 'jo@example.com' );
	await page.locator( '#billing_first_name' ).fill( 'Jo' );
	await page.locator( '#billing_first_name' ).press( 'Tab' );
	await captured;
	await context.close();

	// Nothing goes while it is open.
	let carts = await (
		await request.post( '/wp-json/ancrm-e2e/v1/carts/age', {
			data: { minutes: 30 },
		} )
	).json();
	expect( carts.find( ( c ) => c.email === 'jo@example.com' ).status ).toBe(
		'open'
	);
	expect( await events( request, 'cart' ) ).toHaveLength( 0 );

	// Left for an hour: abandoned, with the link that puts it back.
	carts = await (
		await request.post( '/wp-json/ancrm-e2e/v1/carts/age', {
			data: { minutes: 61 },
		} )
	).json();
	expect( carts.find( ( c ) => c.email === 'jo@example.com' ).status ).toBe(
		'abandoned'
	);
	const left = ( await events( request, 'cart' ) )[ 0 ];
	expect( left.data ).toMatchObject( {
		status: 'abandoned',
		email: 'jo@example.com',
		first_name: 'Jo',
		currency: 'USD',
		total: '64.00',
		order_id: null,
	} );
	expect( left.data.items ).toEqual( [
		{
			product_id: expect.any( Number ),
			variation_id: 0,
			name: 'Peony box',
			quantity: 1,
			total: '64.00',
		},
	] );
	expect( left.data.recovery_url ).toMatch(
		new RegExp( '^' + SITE + '/.*[?&]ancrm_cart=[0-9a-f]{32}$' )
	);

	// The link from the CRM's email, opened later in another browser.
	const back = await browser.newContext( guest );
	const shopper = await back.newPage();
	await quietMeta( shopper );
	await shopper.goto( left.data.recovery_url + '&utm_source=crm' );
	// Opening the link changes nothing: the cart page offers the saved cart.
	await expect( shopper ).toHaveURL(
		/\/cart\/\?ancrm_cart=[0-9a-f]{32}&utm_source=crm$/
	);
	const saved = shopper.locator( '.ancrm-saved-cart' );
	await expect( saved ).toContainText(
		'Welcome back. Your saved cart: Peony box'
	);
	await expect( saved ).toHaveCount( 1 );

	// The button sent on to someone else (an attacker's page posting it) puts nothing in their cart.
	const form = await saved.locator( 'form' ).evaluate( ( f ) => ( {
		action: f.action,
		fields: Object.fromEntries( new FormData( f ).entries() ),
	} ) );
	const other = await browser.newContext( guest );
	const victim = await other.newPage();
	await quietMeta( victim );
	await victim.goto( '/' );
	await Promise.all( [
		victim.waitForURL( /ancrm_cart=/ ),
		victim.evaluate( ( { action, fields } ) => {
			const f = document.createElement( 'form' );
			f.method = 'post';
			f.action = action;
			for ( const [ name, value ] of Object.entries( fields ) ) {
				const input = document.createElement( 'input' );
				input.type = 'hidden';
				input.name = name;
				input.value = value;
				f.appendChild( input );
			}
			document.body.appendChild( f );
			f.submit();
		}, form ),
	] );
	await expect( victim.locator( '.ancrm-saved-cart' ) ).toBeVisible();
	const victimCart = await (
		await victim.request.get( '/wp-json/wc/store/v1/cart' )
	).json();
	expect( victimCart.items ).toHaveLength( 0 );
	expect( victimCart.billing_address.email ).toBe( '' );
	await other.close();

	// The shopper's own press puts it back and goes on to checkout.
	await saved.getByRole( 'button', { name: 'Put my cart back' } ).click();
	await expect( shopper ).toHaveURL( /\/checkout\/\?utm_source=crm/ );
	await expect( shopper.getByText( 'Peony box' ).first() ).toBeVisible();
	await expect(
		shopper
			.locator( '#billing_email' )
			.or( shopper.getByLabel( 'Email address' ) )
			.first()
	).toHaveValue( 'jo@example.com' );
	const bought = await placeOrder( shopper, {
		email: 'jo@example.com',
		first: 'Jo',
		last: 'Rivera',
		address: '9 Elm St',
		city: 'Austin',
		zip: '73301',
		phone: '5550111',
	} );
	await back.close();

	await send( request );
	const recovered = ( await events( request, 'cart' ) ).find(
		( e ) => e.data.status === 'recovered'
	);
	expect( recovered ).toBeTruthy();
	expect( recovered.id ).toBe(
		`cart:${ left.data.key }:recovered:${ bought }`
	);
	expect( recovered.data.order_id ).toBe( bought );
} );

test( 'an email typed at the block checkout is enough to follow the cart', async ( {
	browser,
	request,
} ) => {
	const context = await browser.newContext( guest );
	const page = await context.newPage();
	await quietMeta( page );
	await addPeonyBox( page );
	await page.goto( '/block-checkout/' );
	const handed = page.waitForResponse(
		( r ) =>
			/wc\/store\/v1\/(cart\/update-customer|batch)/.test( r.url() ) &&
			r.request().method() === 'POST'
	);
	await page.getByLabel( 'Email address' ).fill( 'sam@example.com' );
	await page.getByLabel( 'Email address' ).press( 'Tab' );
	await handed;
	await context.close();

	const carts = await (
		await request.post( '/wp-json/ancrm-e2e/v1/carts/age', {
			data: { minutes: 61 },
		} )
	).json();
	expect( carts.find( ( c ) => c.email === 'sam@example.com' ).status ).toBe(
		'abandoned'
	);
	expect(
		( await events( request, 'cart' ) ).some(
			( e ) =>
				e.data.email === 'sam@example.com' &&
				e.data.status === 'abandoned'
		)
	).toBe( true );
} );

test( 'add to cart reaches the pixel through a pull only this visitor can make', async ( {
	browser,
} ) => {
	const context = await browser.newContext( guest );
	const page = await context.newPage();
	await quietMeta( page );

	// A forged pull is refused while the event is still waiting.
	await page.route( /wc-ajax=ancrm_pixel_events/, async ( route ) => {
		const forged = await route.fetch( { postData: 'token=forged' } );
		expect( forged.status() ).toBe( 403 );
		await route.continue();
	} );

	await addPeonyBox( page );
	await page.waitForLoadState( 'load' );
	const readAdd = () =>
		page.evaluate( () =>
			( window.fbq && window.fbq.queue
				? Array.from( window.fbq.queue ).map( ( args ) =>
						Array.from( args )
					)
				: []
			).some(
				( args ) => args[ 0 ] === 'track' && args[ 1 ] === 'AddToCart'
			)
		);
	await expect.poll( readAdd ).toBe( true );
	await context.close();
} );
