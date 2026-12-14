/**
 * Upsell / downsell offer page: accept or decline the offer.
 *
 * Works with the shortcode buttons and with any link pointing to the CartFlows offer links
 * (…?class=wcf-up-offer-yes, wcf-up-offer-no, wcf-down-offer-yes, wcf-down-offer-no), so page
 * builder templates made for CartFlows keep working.
 */
( function () {
	'use strict';

	const cfg = window.wcf_mod_offer || {};
	const PATTERN = /wcf-(up|down)-offer-(yes|no)/;

	let busy = false;
	let overlay = null;

	const showOverlay = ( text ) => {
		if ( ! overlay ) {
			overlay = document.createElement( 'div' );
			overlay.className = 'wcf-mod-offer-overlay';
			overlay.setAttribute( 'role', 'status' );
			overlay.setAttribute( 'aria-live', 'polite' );
			overlay.innerHTML = '<div class="wcf-mod-offer-overlay__box"><span class="wcf-mod-offer-overlay__spinner" aria-hidden="true"></span><p class="wcf-mod-offer-overlay__text"></p></div>';
			document.body.appendChild( overlay );
		}

		overlay.querySelector( '.wcf-mod-offer-overlay__text' ).textContent = text || '';
		overlay.classList.add( 'is-visible' );
	};

	const actionFor = ( el ) => {
		const href = el.getAttribute( 'href' ) || '';
		const match = href.match( PATTERN ) || ( el.className && String( el.className ).match( PATTERN ) );
		return match ? match[ 2 ] : '';
	};

	const send = ( action ) => {
		const body = new window.FormData();
		body.append( 'action', 'wcf_mod_offer_action' );
		body.append( 'security', cfg.nonce );
		body.append( 'step_id', cfg.step_id );
		body.append( 'offer_action', action );
		body.append( 'wcf-order', cfg.order_id );
		body.append( 'wcf-key', cfg.order_key );

		return window.fetch( cfg.ajax_url, { method: 'POST', credentials: 'same-origin', body } ).then( ( r ) => r.json() );
	};

	document.addEventListener(
		'click',
		( event ) => {
			const el = event.target && event.target.closest ? event.target.closest( 'a, button, [class*="wcf-up-offer-"], [class*="wcf-down-offer-"]' ) : null;
			const action = el ? actionFor( el ) : '';

			if ( ! action ) {
				return;
			}

			event.preventDefault();
			event.stopPropagation();

			if ( busy ) {
				return;
			}

			if ( ! cfg.order_id ) {
				window.alert( cfg.preview_text );
				return;
			}

			busy = true;
			showOverlay( 'yes' === action ? cfg.process_text : '' );

			send( action )
				.then( ( response ) => {
					const data = ( response && response.data ) || {};

					if ( response && response.success ) {
						if ( 'yes' === action ) {
							showOverlay( cfg.success_text );
						}
					} else {
						showOverlay( data.message || cfg.failure_text );
					}

					if ( data.redirect ) {
						window.location.href = data.redirect;
					} else {
						busy = false;
						overlay.classList.remove( 'is-visible' );
					}
				} )
				.catch( () => {
					showOverlay( cfg.failure_text );
					busy = false;
					setTimeout( () => overlay.classList.remove( 'is-visible' ), 2500 );
				} );
		},
		true
	);
} )();
