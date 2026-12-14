( function ( $ ) {
	'use strict';

	const ProductOptions = {
		qtyTimers: {},

		init() {
			$( document ).on( 'change', '.wcf-po-wrap .wcf-po-input', this.onChange );

			// Quantity stepper (only rendered when "Allow Quantity Change" is on).
			$( document ).on( 'click', '.wcf-po-wrap .wcf-po-qty-btn', this.onStepClick );
			$( document ).on( 'change', '.wcf-po-wrap .wcf-po-qty-input', this.onQtyInput );
			$( document ).on( 'click', '.wcf-po-wrap .wcf-po-stepper', function ( e ) {
				// The stepper sits inside the row <label>: never let it toggle the checkbox.
				if ( ! $( e.target ).is( 'input' ) ) {
					e.preventDefault();
				}
			} );
			$( document ).on( 'keydown', '.wcf-po-wrap .wcf-po-qty-input', function ( e ) {
				if ( 'Enter' === e.key ) {
					e.preventDefault(); // Do not submit the checkout form.
					$( this ).trigger( 'change' );
				}
			} );
		},

		/**
		 * Reflect the server-side cart selection on the inputs.
		 *
		 * @param {jQuery} $wrap    section wrapper.
		 * @param {Array}  selected unique ids in the cart.
		 */
		syncSelection( $wrap, selected ) {
			$wrap.find( '.wcf-po-input' ).each( function () {
				const isSelected = selected.indexOf( this.value ) !== -1;
				this.checked = isSelected;
				$( this ).closest( '.wcf-po-item' ).toggleClass( 'wcf-po-selected', isSelected );
			} );
		},

		/**
		 * Reflect server quantities and prices on the rows.
		 *
		 * @param {jQuery} $wrap section wrapper.
		 * @param {Object} rows  unique_id => { qty, price_html }.
		 */
		syncRows( $wrap, rows ) {
			if ( ! rows ) {
				return;
			}
			$wrap.find( '.wcf-po-item' ).each( function () {
				const $item = $( this );
				const row = rows[ $item.data( 'unique-id' ) ];
				if ( ! row ) {
					return;
				}
				// An unselected row keeps the quantity the buyer picked, so re-ticking it restores that.
				if ( ! $item.hasClass( 'wcf-po-selected' ) ) {
					return;
				}
				$item.find( '.wcf-po-price' ).html( row.price_html );
				ProductOptions.setQty( $item, row.qty );
			} );
		},

		/**
		 * Write a quantity into a row's stepper and update the button states.
		 *
		 * @param {jQuery} $item row.
		 * @param {number} qty   quantity.
		 * @return {number} the quantity actually set.
		 */
		setQty( $item, qty ) {
			const $stepper = $item.find( '.wcf-po-stepper' );
			if ( ! $stepper.length ) {
				return 0;
			}
			const max = parseInt( $stepper.data( 'max' ), 10 ) || 99;
			qty = Math.max( 1, Math.min( max, parseInt( qty, 10 ) || 1 ) );
			$stepper.find( '.wcf-po-qty-input' ).val( qty );
			$stepper.find( '.wcf-po-minus' ).prop( 'disabled', qty <= 1 );
			$stepper.find( '.wcf-po-plus' ).prop( 'disabled', qty >= max );
			return qty;
		},

		getQty( $item ) {
			const $input = $item.find( '.wcf-po-qty-input' );
			return $input.length ? parseInt( $input.val(), 10 ) || 1 : 0;
		},

		onStepClick( e ) {
			e.preventDefault();
			e.stopPropagation();

			const $btn = $( this );
			const $item = $btn.closest( '.wcf-po-item' );
			const step = $btn.hasClass( 'wcf-po-plus' ) ? 1 : -1;
			const qty = ProductOptions.setQty( $item, ProductOptions.getQty( $item ) + step );

			ProductOptions.queueQuantity( $item, qty );
		},

		onQtyInput() {
			const $item = $( this ).closest( '.wcf-po-item' );
			const qty = ProductOptions.setQty( $item, $( this ).val() );

			ProductOptions.queueQuantity( $item, qty );
		},

		/**
		 * Wait a moment so several quick +/- clicks send one request.
		 *
		 * @param {jQuery} $item row.
		 * @param {number} qty   quantity.
		 */
		queueQuantity( $item, qty ) {
			const uid = $item.data( 'unique-id' );

			clearTimeout( ProductOptions.qtyTimers[ uid ] );
			ProductOptions.qtyTimers[ uid ] = setTimeout( function () {
				ProductOptions.sendQuantity( $item, qty );
			}, 400 );
		},

		sendQuantity( $item, qty ) {
			const $wrap = $item.closest( '.wcf-po-wrap' );

			$wrap.addClass( 'wcf-po-loading' );

			$.ajax( {
				url: wcf_product_options.ajax_url,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'wcf_product_option_quantity',
					security: wcf_product_options.nonce,
					checkout_id: $wrap.data( 'checkout-id' ),
					unique_id: $item.data( 'unique-id' ),
					quantity: qty,
				},
			} )
				.done( function ( response ) {
					const data = response && response.data ? response.data : {};

					if ( data.selected ) {
						ProductOptions.syncSelection( $wrap, data.selected );
					}
					ProductOptions.syncRows( $wrap, data.rows );

					if ( ! response.success && data.message ) {
						window.alert( data.message );
					}

					$( document.body ).trigger( 'update_checkout' );
				} )
				.always( function () {
					$wrap.removeClass( 'wcf-po-loading' );
				} );
		},

		onChange() {
			const $input = $( this );
			const $wrap = $input.closest( '.wcf-po-wrap' );
			const $item = $input.closest( '.wcf-po-item' );

			if ( $wrap.hasClass( 'wcf-po-loading' ) ) {
				return;
			}

			$wrap.addClass( 'wcf-po-loading' );

			$.ajax( {
				url: wcf_product_options.ajax_url,
				type: 'POST',
				dataType: 'json',
				data: {
					action: 'wcf_product_option_select',
					security: wcf_product_options.nonce,
					checkout_id: $wrap.data( 'checkout-id' ),
					unique_id: $input.val(),
					checked: $input.is( ':checked' ) ? 'yes' : 'no',
					quantity: ProductOptions.getQty( $item ),
				},
			} )
				.done( function ( response ) {
					const data = response && response.data ? response.data : {};

					if ( data.selected ) {
						ProductOptions.syncSelection( $wrap, data.selected );
					}
					ProductOptions.syncRows( $wrap, data.rows );

					if ( ! response.success && data.message ) {
						window.alert( data.message );
					}

					$( document.body ).trigger( 'update_checkout' );
				} )
				.fail( function () {
					// Revert the input; the cart did not change.
					$input.prop( 'checked', ! $input.is( ':checked' ) );
				} )
				.always( function () {
					$wrap.removeClass( 'wcf-po-loading' );
				} );
		},
	};

	$( function () {
		ProductOptions.init();
	} );
} )( jQuery );
