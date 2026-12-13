/**
 * A stand-in for AutomateNexus CRM for the browser tests, on http://localhost:9123
 * (the WordPress container reaches it as host.docker.internal:9123). It answers
 * as docs/crm-contract.md says the CRM does:
 *
 *   GET  /connect/wordpress     the Connect page: Approve or Cancel, back to WordPress
 *   POST /functions/v1/wordpress-site   exchange (checks the PKCE verifier), hello,
 *                                       settings, forms, booking_pages, tags, events, disconnect
 *   GET  /form/<id>, /book/<slug>       public pages that post their height to the parent
 *   GET  /messenger.js                  the site chat's stub
 *
 * and keeps what it was sent: GET /__state (calls, events), POST /__reset.
 */
import http from 'node:http';
import crypto from 'node:crypto';

const PORT = Number( process.env.STUB_CRM_PORT || 9123 );
const KEY = 'ans_' + 'ab12'.repeat( 12 );
const FORM_ID = '5b1d0f7e-3333-4f0a-8c2d-9e8f7a6b5c4d';

let state;
function reset() {
	state = {
		codes: {},
		calls: [],
		events: [],
		settings: null,
		disconnected: false,
	};
}
reset();

const connection = ( siteUrl ) => ( {
	id: 'c0nn-e2e',
	organization_id: '7d0f8d4c-1111-4c3a-9a77-2b5f1c8e0001',
	organization_name: 'Bloom & Stem',
	workspace_id: '7d0f8d4c-2222-4c3a-9a77-2b5f1c8e0002',
	workspace_name: 'Main',
	site_url: siteUrl || 'http://localhost:8888',
	connected_by_name: 'Ana Silva',
	connected_at: new Date().toISOString(),
} );

const base64url = ( buffer ) =>
	buffer
		.toString( 'base64' )
		.replace( /\+/g, '-' )
		.replace( /\//g, '_' )
		.replace( /=+$/, '' );

function send( res, status, body, headers = {} ) {
	const text = typeof body === 'string' ? body : JSON.stringify( body );
	res.writeHead( status, {
		'Content-Type':
			typeof body === 'string'
				? 'text/html; charset=utf-8'
				: 'application/json',
		'Access-Control-Allow-Origin': '*',
		...headers,
	} );
	res.end( text );
}

const fail = ( res, status, code, message ) =>
	send( res, status, { ok: false, error: { code, message } } );

function readBody( req ) {
	return new Promise( ( resolve ) => {
		let data = '';
		req.on( 'data', ( chunk ) => ( data += chunk ) );
		req.on( 'end', () => resolve( data ) );
	} );
}

const framedPage = (
	title,
	type,
	fields
) => `<!doctype html><html><head><meta charset="utf-8"><title>${ title }</title>
<style>body{margin:0;font:16px system-ui;background:#fff}form{padding:24px;display:grid;gap:12px}label{display:grid;gap:4px}</style></head>
<body><form><h2>${ title }</h2>${ fields }<button type="button">Send</button></form>
<p id="visit"></p>
<script>
document.getElementById('visit').textContent = location.search;
window.__said = [];
addEventListener('message', (e) => { if (e.source === parent && e.data && e.data.type === 'ax:consent') window.__said.push(e.data.consent); });
function tell(){ parent.postMessage({ type: '${ type }', height: Math.ceil(document.body.getBoundingClientRect().height) }, '*'); }
new ResizeObserver(tell).observe(document.body); tell();
</script></body></html>`;

const server = http.createServer( async ( req, res ) => {
	const url = new URL( req.url, `http://localhost:${ PORT }` );

	if ( req.method === 'OPTIONS' ) {
		return send( res, 204, '' );
	}
	if ( url.pathname === '/__state' ) {
		return send( res, 200, state );
	}
	if ( url.pathname === '/__reset' ) {
		reset();
		return send( res, 200, { ok: true } );
	}

	if ( url.pathname === '/connect/wordpress' ) {
		const p = url.searchParams;
		const back = new URL( p.get( 'return' ) );
		const code = crypto.randomBytes( 32 ).toString( 'hex' );
		state.codes[ code ] = {
			challenge: p.get( 'challenge' ),
			site: p.get( 'site' ),
		};
		const approve = new URL( back );
		approve.searchParams.set( 'ancrm_code', code );
		approve.searchParams.set( 'state', p.get( 'state' ) );
		const cancel = new URL( back );
		cancel.searchParams.set( 'ancrm_error', 'declined' );
		cancel.searchParams.set( 'state', p.get( 'state' ) );
		return send(
			res,
			200,
			`<!doctype html><html><head><meta charset="utf-8"><title>Connect ${ p.get( 'name' ) }</title></head><body>
<h1>Connect ${ new URL( p.get( 'site' ) ).host }</h1>
<p>Account: Bloom &amp; Stem · Workspace: Main</p>
<a id="approve" href="${ approve }">Connect site</a> <a id="cancel" href="${ cancel }">Cancel</a>
</body></html>`
		);
	}

	if ( url.pathname.startsWith( '/form/' ) ) {
		return send(
			res,
			200,
			framedPage(
				'Plan your wedding flowers',
				'form:height',
				'<label>Name<input name="name"></label><label>Email<input name="email"></label><label>Tell us about your day<textarea rows="6"></textarea></label>'
			)
		);
	}
	if ( url.pathname.startsWith( '/book/' ) ) {
		return send(
			res,
			200,
			framedPage(
				'Wedding consultation',
				'booking:height',
				'<p>Choose a time</p><div style="height:420px;background:#f3f4f8"></div>'
			)
		);
	}
	if ( url.pathname === '/messenger.js' ) {
		res.writeHead( 200, { 'Content-Type': 'application/javascript' } );
		return res.end(
			"window.__ancrmMessenger = (document.currentScript && document.currentScript.getAttribute('data-key')) || 'missing'; window.__ancrmAsks = document.currentScript && document.currentScript.getAttribute('data-consent');"
		);
	}
	if (
		url.pathname.startsWith( '/content/forms/builder/' ) ||
		url.pathname === '/comms/booking'
	) {
		return send(
			res,
			200,
			'<!doctype html><title>Form builder</title><h1>Form builder</h1>'
		);
	}

	if (
		url.pathname === '/functions/v1/wordpress-site' &&
		req.method === 'POST'
	) {
		const raw = await readBody( req );
		let body;
		try {
			body = JSON.parse( raw );
		} catch {
			return fail( res, 400, 'bad_request', 'The call was not JSON.' );
		}
		const auth = req.headers.authorization || '';
		state.calls.push( {
			action: body.action,
			auth,
			plugin: req.headers[ 'x-ancrm-plugin' ] || '',
		} );

		if ( body.action === 'exchange' ) {
			const kept = state.codes[ body.code ];
			if ( ! kept ) {
				return fail(
					res,
					409,
					'code_expired',
					'This connection request has expired. Connect again from WordPress.'
				);
			}
			delete state.codes[ body.code ];
			const challenge = base64url(
				crypto.createHash( 'sha256' ).update( body.verifier ).digest()
			);
			if ( challenge !== kept.challenge ) {
				return fail(
					res,
					409,
					'challenge_mismatch',
					'This connection request was not started by this site. Connect again from WordPress.'
				);
			}
			state.disconnected = false;
			return send( res, 200, {
				ok: true,
				key: KEY,
				connection: connection( body.site_url ),
			} );
		}

		if ( auth !== `Bearer ${ KEY }` || state.disconnected ) {
			return fail(
				res,
				401,
				'key_invalid',
				'This site was disconnected in the CRM. Connect again.'
			);
		}

		switch ( body.action ) {
			case 'hello':
				return send( res, 200, {
					ok: true,
					connection: connection( body.site && body.site.url ),
					messenger: { key: 'msg_e2e123', enabled: true },
					pixel: {
						pixel_id: '440211223344551187',
						ask_in_europe: false,
					},
					settings: state.settings || {
						sync: { customers: true, orders: true, carts: true },
						cart_minutes: 60,
						buyer_tags: [],
						cart_tags: [],
						// (the site's owner has the say: a "crm" here is not taken for a yes)
						meta_purchases: 'crm',
						form_plugins: true,
					},
				} );
			case 'settings':
				state.settings = body.settings;
				return send( res, 200, { ok: true, settings: body.settings } );
			case 'forms':
				return send( res, 200, {
					ok: true,
					forms: [
						{
							id: FORM_ID,
							name: 'Plan your wedding flowers',
							url: `http://localhost:${ PORT }/form/${ FORM_ID }`,
							updated_at: '2026-10-20T09:00:00Z',
						},
					],
				} );
			case 'booking_pages':
				return send( res, 200, {
					ok: true,
					pages: [
						{
							id: 'b00k-e2e',
							slug: 'consultation',
							name: 'Wedding consultation',
							url: `http://localhost:${ PORT }/book/consultation`,
						},
					],
				} );
			case 'tags':
				return send( res, 200, {
					ok: true,
					tags: [
						{
							id: '9a8b7c6d-4444-4e5f-8a9b-0c1d2e3f4a5b',
							name: 'Customer',
							color: '#2C53F0',
						},
					].concat(
						( body.create || [] ).map( ( name, i ) => ( {
							id: `00000000-0000-4000-8000-00000000000${ i + 1 }`,
							name,
							color: '#888888',
						} ) )
					),
				} );
			case 'events': {
				const results = ( body.events || [] ).map( ( event ) => {
					const seen = state.events.some(
						( e ) => e.id === event.id
					);
					if ( ! seen ) {
						state.events.push( event );
					}
					return seen
						? {
								id: event.id,
								status: 'skipped',
								message: 'Already received.',
							}
						: {
								id: event.id,
								status: 'done',
								record: {
									type: event.type,
									id: crypto.randomUUID(),
								},
							};
				} );
				return send( res, 200, { ok: true, results } );
			}
			case 'disconnect':
				state.disconnected = true;
				return send( res, 200, { ok: true } );
		}
		return fail(
			res,
			400,
			'bad_request',
			'The CRM does not know this action.'
		);
	}

	return send( res, 404, '<h1>Not found</h1>' );
} );

server.listen( PORT, '0.0.0.0', () => {
	console.log( `Stub CRM on http://localhost:${ PORT }` );
} );
