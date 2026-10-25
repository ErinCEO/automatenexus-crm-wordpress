/**
 * The workspace's forms and booking pages, from the site
 * (GET /wp-json/ancrm/v1/embeds, which asks the CRM and keeps the answer a minute).
 */
import apiFetch from '@wordpress/api-fetch';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

let kept = null;
let asking = null;
const listeners = new Set();

function ask( refresh ) {
	asking = apiFetch( {
		path: '/ancrm/v1/embeds' + ( refresh ? '?refresh=1' : '' ),
	} )
		.then( ( data ) => {
			kept = { loading: false, error: '', ...data };
		} )
		.catch( ( error ) => {
			kept = {
				loading: false,
				connected: kept ? kept.connected : true,
				forms: kept ? kept.forms : [],
				pages: kept ? kept.pages : [],
				error:
					( error && error.message ) ||
					__(
						"The CRM's forms could not be loaded.",
						'automatenexus-crm'
					),
			};
		} )
		.finally( () => {
			asking = null;
			listeners.forEach( ( listener ) => listener( kept ) );
		} );
	return asking;
}

export function useEmbeds() {
	const [ state, setState ] = useState(
		kept || { loading: true, forms: [], pages: [] }
	);

	useEffect( () => {
		listeners.add( setState );
		if ( ! kept && ! asking ) {
			ask( false );
		} else if ( kept ) {
			setState( kept );
		}
		return () => listeners.delete( setState );
	}, [] );

	const refresh = useCallback( () => {
		setState( ( current ) => ( { ...current, loading: true } ) );
		if ( ! asking ) {
			ask( true );
		}
	}, [] );

	return { ...state, refresh };
}
