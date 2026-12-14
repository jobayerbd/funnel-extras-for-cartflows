( function ( $ ) {
	'use strict';

	const OrderBump = {
		init() {
			$( document ).on( 'change', '.wcf-mod-ob .wcf-mod-ob__input', this.onChange );
		},

		onChange() {
			const $input = $( this );
			const $box = $input.closest( '.wcf-mod-ob' );
			const checked = $input.is( ':checked' );

			if ( $box.hasClass( 'is-loading' ) ) {
				return;
			}

			$box.addClass( 'is-loading' ).toggleClass( 'is-checked', checked );

			$.ajax( {
				url: wcf_mod_order_bump.ajax_url,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'wcf_mod_order_bump',
					security: wcf_mod_order_bump.nonce,
					checkout_id: $box.data( 'checkout-id' ),
					ob_id: $box.data( 'ob-id' ),
					checked: checked ? 'yes' : 'no',
				},
			} )
				.done( function ( response ) {
					if ( response && response.success ) {
						$input.prop( 'checked', !! response.data.checked );
						$box.toggleClass( 'is-checked', !! response.data.checked );
					} else {
						$input.prop( 'checked', ! checked );
						$box.toggleClass( 'is-checked', ! checked );

						if ( response && response.data && response.data.message ) {
							window.alert( response.data.message );
						}
					}

					$( document.body ).trigger( 'update_checkout' );
				} )
				.fail( function () {
					$input.prop( 'checked', ! checked );
					$box.toggleClass( 'is-checked', ! checked );
				} )
				.always( function () {
					$box.removeClass( 'is-loading' );
				} );
		},
	};

	$( function () {
		OrderBump.init();
	} );
} )( jQuery );
