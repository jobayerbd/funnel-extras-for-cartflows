/**
 * Field Editor: add / remove custom checkout fields.
 *
 * The step editor asks the `cartflows.stepSettings.customFieldActions` filter for
 * { addNewField, removeField } and renders the "Add Custom Field" drawer when present.
 */
( function ( wp ) {
	'use strict';

	const { __ } = wp.i18n;
	const PREFIX = 'wcf-checkout-custom-fields[0][';

	const post = function ( data ) {
		const body = new window.FormData();
		Object.keys( data ).forEach( ( key ) => body.append( key, data[ key ] ) );

		return window
			.fetch( wcf_custom_fields.ajax_url, { method: 'POST', credentials: 'same-origin', body } )
			.then( ( response ) => response.json() );
	};

	/**
	 * Read the "Add Custom Field" drawer form.
	 *
	 * @return {Object} field values keyed by the part inside "[0][...]".
	 */
	const readForm = function () {
		const drawer = document.querySelector( '.wcf-add-custom-field-drawer' ) || document;
		const values = {};

		drawer.querySelectorAll( `[name^="${ PREFIX }"]` ).forEach( ( input ) => {
			const key = input.name.slice( PREFIX.length, -1 );

			if ( ( 'checkbox' === input.type || 'radio' === input.type ) && ! input.checked ) {
				if ( 'checkbox' === input.type && undefined === values[ key ] ) {
					values[ key ] = 'no';
				}
				return;
			}

			values[ key ] = 'checkbox' === input.type && 'on' === input.value ? 'yes' : input.value;
		} );

		// Min/max date inputs share the "default" name; read them by their wrapper class.
		const dateValue = ( cls ) => {
			const el = drawer.querySelector( `.${ cls } input, input.${ cls }` );
			return el ? el.value : '';
		};

		values.min_date = dateValue( 'wcf-cpf-min-date' );
		values.max_date = dateValue( 'wcf-cpf-max-date' );

		// The select components hold "undefined" until the user picks something.
		const isUnset = ( value ) => ! value || 'undefined' === value;

		if ( isUnset( values.add_to ) ) {
			values.add_to = 'billing';
		}

		if ( isUnset( values.type ) ) {
			values.type = 'text';
		}

		return values;
	};

	// Same shape the editor builds from the step-data API: [ { ...field, key } ].
	const toList = ( group ) =>
		Object.entries( ( group && group.fields ) || {} ).map( ( [ key, field ] ) => ( { ...field, key } ) );

	const setFields = function ( dispatch, data ) {
		[ 'billing', 'shipping' ].forEach( ( type ) => {
			const group = data[ `${ type }_fields` ];

			// Field setting panels read their values from these options.
			dispatch( { type: 'SET_OPTION', name: `wcf_field_order_${ type }`, value: ( group && group.fields ) || {} } );
			dispatch( { type: 'SET_FIELDS', field_type: type, fields: toList( group ) } );
		} );
	};

	wp.hooks.addFilter( 'cartflows.stepSettings.customFieldActions', 'cartflows/custom-fields', function ( actions ) {
		if ( actions ) {
			return actions;
		}

		return function ( { stepId, dispatch, confirm } ) {
			return {
				/**
				 * @param {Event}    event      click event.
				 * @param {Function} closeForm  resets and closes the drawer.
				 * @param {Function} setBtnText sets the submit button text.
				 * @return {boolean} true while the request is running.
				 */
				addNewField( event, closeForm, setBtnText ) {
					const form = readForm();

					if ( ! form.label || ! form.label.trim() ) {
						window.alert( __( 'Please enter a field label.', 'cartflows' ) );
						setBtnText( __( 'Add New Field', 'cartflows' ) );
						return false;
					}

					post( {
						...form,
						action: 'cartflows_add_checkout_custom_field',
						security: wcf_custom_fields.add_nonce,
						post_id: stepId,
					} )
						.then( ( response ) => {
							if ( response && response.success ) {
								setFields( dispatch, response.data );
							} else {
								window.alert( response?.data?.message || __( 'Could not add the field.', 'cartflows' ) );
							}
						} )
						.catch( () => window.alert( __( 'Could not add the field.', 'cartflows' ) ) )
						.finally( () => closeForm() );

					return true;
				},

				/**
				 * @param {Event}    event       click event on the delete icon (has data-key / data-type).
				 * @param {Function} setDeleting marks the field as being deleted (spinner).
				 */
				async removeField( event, setDeleting ) {
					event.preventDefault();

					const target = event.currentTarget;
					const key = target.getAttribute( 'data-key' );
					const type = target.getAttribute( 'data-type' );

					const ok = confirm
						? await confirm( {
								title: __( 'Delete Field', 'cartflows' ),
								description: __( 'Do you really want to delete this field?', 'cartflows' ),
								actionBtnText: __( 'Delete', 'cartflows' ),
								cancelBtnText: __( 'Cancel', 'cartflows' ),
						  } )
						: window.confirm( __( 'Do you really want to delete this field?', 'cartflows' ) );

					if ( ! ok ) {
						return;
					}

					setDeleting( key );

					try {
						const response = await post( {
							action: 'cartflows_delete_checkout_custom_field',
							security: wcf_custom_fields.delete_nonce,
							post_id: stepId,
							key,
							type,
						} );

						if ( response && response.success ) {
							setFields( dispatch, response.data );
						} else {
							window.alert( response?.data?.message || __( 'Could not delete the field.', 'cartflows' ) );
						}
					} finally {
						setDeleting( '' );
					}
				},
			};
		};
	} );
} )( window.wp );
