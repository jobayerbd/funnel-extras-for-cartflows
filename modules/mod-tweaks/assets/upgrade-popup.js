/**
 * Replace CartFlows "Upgrade to Pro" calls to action with a friendly popup.
 *
 * Runs in the capture phase on document, so it fires before the React apps' own click handlers.
 */
( function () {
	'use strict';

	const i18n = window.wcf_mod_upgrade_popup || {};

	// Links that lead to the CartFlows pricing / upgrade pages.
	const UPGRADE_URL = /cartflows\.com\/(pricing|pro|cartflows-pro)|utm_campaign=go-pro|getUpgradeToProUrl/i;

	// Buttons without a link, matched by their label (only inside CartFlows screens).
	const UPGRADE_TEXT = /^(upgrade( now)?|upgrade to (cartflows )?pro|get cartflows pro|unlock with pro|go pro)$/i;

	let modal = null;
	let lastFocus = null;

	const isUpgradeTarget = ( el ) => {
		const href = el.getAttribute( 'href' ) || '';
		const text = ( el.innerText || el.textContent || '' ).replace( /\s+/g, ' ' ).trim();

		if ( href && UPGRADE_URL.test( href ) ) {
			return true;
		}

		// Other plugins have their own "Upgrade" buttons; only handle CartFlows ones.
		const inCartFlows = el.closest( '#wcf-settings-app, #wcf-editor-app, [class*="wcf-"], #toplevel_page_cartflows' );

		return !! inCartFlows && ! href.startsWith( 'admin.php?page=elementor' ) && UPGRADE_TEXT.test( text );
	};

	const close = () => {
		if ( ! modal ) {
			return;
		}

		modal.classList.remove( 'is-open' );
		document.removeEventListener( 'keydown', onKeydown, true );

		if ( lastFocus && lastFocus.focus ) {
			lastFocus.focus();
		}
	};

	const onKeydown = ( event ) => {
		if ( 'Escape' === event.key ) {
			event.preventDefault();
			close();
		}
	};

	const build = () => {
		modal = document.createElement( 'div' );
		modal.className = 'wcf-mod-upgrade';
		modal.setAttribute( 'role', 'dialog' );
		modal.setAttribute( 'aria-modal', 'true' );
		modal.setAttribute( 'aria-labelledby', 'wcf-mod-upgrade-title' );
		modal.innerHTML =
			'<div class="wcf-mod-upgrade__backdrop" data-close></div>' +
			'<div class="wcf-mod-upgrade__card">' +
			'<button type="button" class="wcf-mod-upgrade__x" data-close aria-label="' + ( i18n.close || 'Close' ) + '">&times;</button>' +
			'<div class="wcf-mod-upgrade__icon" aria-hidden="true">&#127881;</div>' +
			'<h2 id="wcf-mod-upgrade-title" class="wcf-mod-upgrade__title"></h2>' +
			'<p class="wcf-mod-upgrade__text"></p>' +
			'<button type="button" class="wcf-mod-upgrade__btn" data-close></button>' +
			'</div>';

		// Text is set through textContent so translations can't inject markup.
		modal.querySelector( '.wcf-mod-upgrade__title' ).textContent = i18n.title || 'Already included';
		modal.querySelector( '.wcf-mod-upgrade__text' ).textContent =
			i18n.message || '';
		modal.querySelector( '.wcf-mod-upgrade__btn' ).textContent = i18n.button || 'Got it';

		modal.addEventListener( 'click', ( event ) => {
			if ( event.target.closest( '[data-close]' ) ) {
				close();
			}
		} );

		document.body.appendChild( modal );
	};

	const open = () => {
		if ( ! modal ) {
			build();
		}

		lastFocus = document.activeElement;
		modal.classList.add( 'is-open' );
		document.addEventListener( 'keydown', onKeydown, true );
		modal.querySelector( '.wcf-mod-upgrade__btn' ).focus();
	};

	document.addEventListener(
		'click',
		( event ) => {
			const el = event.target && event.target.closest ? event.target.closest( 'a, button' ) : null;

			if ( ! el || ( modal && modal.contains( el ) ) || ! isUpgradeTarget( el ) ) {
				return;
			}

			event.preventDefault();
			event.stopPropagation();
			event.stopImmediatePropagation();
			open();
		},
		true
	);
} )();
