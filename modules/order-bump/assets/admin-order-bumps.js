/**
 * Order bump editor for the CartFlows step editor.
 *
 * Registers the components the editor asks for:
 * - cartflows.stepSettings.orderBumps      : Checkout step > "Order Bumps" tab.
 * - cartflows.stepSettings.orderBumpsSave  : the header "Save Settings" button on that tab.
 * - cartflows.flowEditor.orderBumps        : bump list under a checkout step in the funnel view.
 */
( function ( wp ) {
	'use strict';

	const { createElement: el, useState, useEffect, useRef, Fragment } = wp.element;
	const { __ } = wp.i18n;
	const cfg = window.wcf_mod_order_bumps || {};

	const POSITIONS = [
		{ value: 'before-checkout', label: __( 'Before Checkout Section', 'cartflows' ) },
		{ value: 'after-customer', label: __( 'After Customer Details', 'cartflows' ) },
		{ value: 'after-order', label: __( 'Before Payment Methods', 'cartflows' ) },
		{ value: 'after-payment', label: __( 'Before "Place Order" Button', 'cartflows' ) },
	];

	const DISCOUNTS = [
		{ value: '', label: __( 'No discount', 'cartflows' ) },
		{ value: 'discount_percent', label: __( 'Percentage (%)', 'cartflows' ) },
		{ value: 'discount_price', label: __( 'Fixed amount', 'cartflows' ) },
	];

	// Product names known to the editor (saved bumps + search results).
	const productNames = Object.assign( {}, cfg.product_names || {} );

	// Bumps being edited, shared between the tab and the header "Save Settings" handler.
	const draft = { stepId: 0, bumps: [], dirty: false, listeners: [] };

	const setDraft = ( bumps, dirty = true ) => {
		draft.bumps = bumps;
		draft.dirty = dirty;
		if ( dirty ) {
			window.wcfUnsavedChanges = true;
		}
		draft.listeners.forEach( ( fn ) => fn( bumps ) );
	};

	const newId = () => Math.random().toString( 36 ).slice( 2, 10 );

	const newBump = () => Object.assign( {}, cfg.defaults || {}, { id: newId(), title: __( 'Order Bump', 'cartflows' ) } );

	const post = ( data ) => {
		const body = new window.FormData();
		Object.keys( data ).forEach( ( key ) => body.append( key, data[ key ] ) );
		return window.fetch( cfg.ajax_url, { method: 'POST', credentials: 'same-origin', body } ).then( ( r ) => r.json() );
	};

	const saveBumps = ( stepId, bumps ) =>
		post( {
			action: 'cartflows_mod_save_order_bumps',
			security: cfg.save_nonce,
			step_id: stepId,
			bumps: JSON.stringify( bumps ),
		} );

	const bumpName = ( bump ) => bump.title || productNames[ bump.product ] || __( '(no title)', 'cartflows' );

	/* ----------------------------------------------------------------- UI bits */

	const Toggle = ( { checked, onChange, label } ) =>
		el(
			'button',
			{
				type: 'button',
				role: 'switch',
				'aria-checked': checked ? 'true' : 'false',
				'aria-label': label,
				className: 'wcf-mob-toggle' + ( checked ? ' is-on' : '' ),
				onClick: () => onChange( ! checked ),
			},
			el( 'span', { className: 'wcf-mob-toggle__knob' } )
		);

	const Field = ( { label, help, children } ) =>
		el(
			'div',
			{ className: 'wcf-mob-field' },
			el( 'label', { className: 'wcf-mob-field__label' }, label ),
			children,
			help && el( 'p', { className: 'wcf-mob-field__help' }, help )
		);

	const TextInput = ( props ) => el( 'input', Object.assign( { type: 'text', className: 'wcf-mob-input' }, props ) );

	const Select = ( { value, options, onChange } ) =>
		el(
			'select',
			{ className: 'wcf-mob-input', value, onChange: ( e ) => onChange( e.target.value ) },
			options.map( ( o ) => el( 'option', { key: o.value, value: o.value }, o.label ) )
		);

	/**
	 * Product search using WooCommerce's own product search endpoint.
	 */
	const ProductSearch = ( { value, onChange } ) => {
		const [ term, setTerm ] = useState( '' );
		const [ results, setResults ] = useState( [] );
		const [ open, setOpen ] = useState( false );
		const [ loading, setLoading ] = useState( false );
		const timer = useRef( null );

		useEffect( () => {
			if ( term.trim().length < 2 ) {
				setResults( [] );
				return undefined;
			}

			clearTimeout( timer.current );
			timer.current = setTimeout( () => {
				setLoading( true );
				const url =
					cfg.ajax_url +
					'?action=woocommerce_json_search_products_and_variations&exclude_type=grouped,external&security=' +
					encodeURIComponent( cfg.search_nonce ) +
					'&term=' +
					encodeURIComponent( term.trim() );

				window
					.fetch( url, { credentials: 'same-origin' } )
					.then( ( r ) => r.json() )
					.then( ( data ) => {
						const list = Object.keys( data || {} ).map( ( id ) => {
							const name = String( data[ id ] ).replace( /<[^>]*>/g, '' );
							productNames[ id ] = name;
							return { id, name };
						} );
						setResults( list );
						setOpen( true );
					} )
					.catch( () => setResults( [] ) )
					.finally( () => setLoading( false ) );
			}, 300 );

			return () => clearTimeout( timer.current );
		}, [ term ] );

		if ( value && ! open ) {
			return el(
				'div',
				{ className: 'wcf-mob-product' },
				el( 'span', { className: 'wcf-mob-product__name' }, productNames[ value ] || '#' + value ),
				el(
					'button',
					{
						type: 'button',
						className: 'wcf-mob-link',
						onClick: () => {
							setTerm( '' );
							setOpen( true );
						},
					},
					__( 'Change', 'cartflows' )
				)
			);
		}

		return el(
			'div',
			{ className: 'wcf-mob-search' },
			el( TextInput, {
				value: term,
				autoFocus: !! value,
				placeholder: __( 'Search for a product…', 'cartflows' ),
				onChange: ( e ) => setTerm( e.target.value ),
				onKeyDown: ( e ) => {
					if ( 'Escape' === e.key && value ) {
						setOpen( false );
					}
				},
			} ),
			loading && el( 'div', { className: 'wcf-mob-search__hint' }, __( 'Searching…', 'cartflows' ) ),
			! loading &&
				term.trim().length >= 2 &&
				0 === results.length &&
				el( 'div', { className: 'wcf-mob-search__hint' }, __( 'No products found.', 'cartflows' ) ),
			results.length > 0 &&
				el(
					'ul',
					{ className: 'wcf-mob-search__results' },
					results.map( ( r ) =>
						el(
							'li',
							{ key: r.id },
							el(
								'button',
								{
									type: 'button',
									onClick: () => {
										onChange( parseInt( r.id, 10 ) );
										setOpen( false );
										setTerm( '' );
										setResults( [] );
									},
								},
								r.name
							)
						)
					)
				),
			value &&
				el(
					'button',
					{ type: 'button', className: 'wcf-mob-link', onClick: () => setOpen( false ) },
					__( 'Cancel', 'cartflows' )
				)
		);
	};

	/* ------------------------------------------------------------ Edit form */

	const BumpForm = ( { bump, onChange, onBack } ) => {
		const set = ( key ) => ( value ) => onChange( Object.assign( {}, bump, { [ key ]: value } ) );
		const fromEvent = ( key ) => ( e ) => set( key )( e.target.value );

		return el(
			'div',
			{ className: 'wcf-mob-form' },
			el(
				'button',
				{ type: 'button', className: 'wcf-mob-link wcf-mob-back', onClick: onBack },
				'← ' + __( 'All order bumps', 'cartflows' )
			),
			el(
				'div',
				{ className: 'wcf-mob-form__head' },
				el( 'h3', null, bumpName( bump ) ),
				el(
					'div',
					{ className: 'wcf-mob-inline' },
					el( 'span', null, 'yes' === bump.status ? __( 'Enabled', 'cartflows' ) : __( 'Disabled', 'cartflows' ) ),
					el( Toggle, {
						checked: 'yes' === bump.status,
						label: __( 'Enable order bump', 'cartflows' ),
						onChange: ( on ) => set( 'status' )( on ? 'yes' : 'no' ),
					} )
				)
			),
			el(
				'div',
				{ className: 'wcf-mob-section' },
				el( 'h4', null, __( 'Product', 'cartflows' ) ),
				el( Field, { label: __( 'Internal name', 'cartflows' ), help: __( 'Only shown in the admin.', 'cartflows' ) }, el( TextInput, { value: bump.title, onChange: fromEvent( 'title' ) } ) ),
				el( Field, { label: __( 'Product', 'cartflows' ) }, el( ProductSearch, { value: bump.product, onChange: set( 'product' ) } ) ),
				el(
					'div',
					{ className: 'wcf-mob-grid' },
					el(
						Field,
						{ label: __( 'Quantity', 'cartflows' ) },
						el( TextInput, { type: 'number', min: 1, value: bump.quantity, onChange: fromEvent( 'quantity' ) } )
					),
					el( Field, { label: __( 'Discount', 'cartflows' ) }, el( Select, { value: bump.discount_type, options: DISCOUNTS, onChange: set( 'discount_type' ) } ) ),
					bump.discount_type &&
						el(
							Field,
							{ label: 'discount_percent' === bump.discount_type ? __( 'Discount (%)', 'cartflows' ) : __( 'Discount', 'cartflows' ) + ' (' + ( cfg.currency || '' ) + ')' },
							el( TextInput, { type: 'number', min: 0, step: 'any', value: bump.discount_value, onChange: fromEvent( 'discount_value' ) } )
						)
				)
			),
			el(
				'div',
				{ className: 'wcf-mob-section' },
				el( 'h4', null, __( 'Content', 'cartflows' ) ),
				el( Field, { label: __( 'Position', 'cartflows' ) }, el( Select, { value: bump.position, options: POSITIONS, onChange: set( 'position' ) } ) ),
				el( Field, { label: __( 'Checkbox label', 'cartflows' ) }, el( TextInput, { value: bump.checkbox_label, onChange: fromEvent( 'checkbox_label' ) } ) ),
				el( Field, { label: __( 'Highlight text', 'cartflows' ), help: __( 'Short text above the title, e.g. "ONE TIME OFFER".', 'cartflows' ) }, el( TextInput, { value: bump.hl_text, onChange: fromEvent( 'hl_text' ) } ) ),
				el( Field, { label: __( 'Title', 'cartflows' ), help: __( 'Leave empty to use the product name.', 'cartflows' ) }, el( TextInput, { value: bump.title_text, onChange: fromEvent( 'title_text' ) } ) ),
				el(
					Field,
					{ label: __( 'Description', 'cartflows' ) },
					el( 'textarea', { className: 'wcf-mob-input', rows: 4, value: bump.desc_text, onChange: fromEvent( 'desc_text' ) } )
				),
				el(
					'div',
					{ className: 'wcf-mob-inline wcf-mob-inline--between' },
					el( 'span', null, __( 'Show product image', 'cartflows' ) ),
					el( Toggle, {
						checked: 'yes' === bump.enable_show_image,
						label: __( 'Show product image', 'cartflows' ),
						onChange: ( on ) => set( 'enable_show_image' )( on ? 'yes' : 'no' ),
					} )
				)
			),
			el( 'p', { className: 'wcf-mob-field__help' }, __( 'Click "Save Settings" at the top to save your changes.', 'cartflows' ) )
		);
	};

	/* --------------------------------------------------- Step settings tab */

	const getUrlObId = () => new URLSearchParams( window.location.search ).get( 'ob_id' ) || '';

	const OrderBumpsTab = ( { stepId, options } ) => {
		const initial = Array.isArray( options && options[ 'wcf-order-bumps' ] ) ? options[ 'wcf-order-bumps' ] : [];
		const [ bumps, setBumps ] = useState( () => ( draft.stepId === stepId && draft.dirty ? draft.bumps : initial ) );
		const [ editId, setEditId ] = useState( getUrlObId );

		// Register this step as the one the header "Save Settings" saves.
		useEffect( () => {
			if ( draft.stepId !== stepId ) {
				draft.stepId = stepId;
				setDraft( bumps, false );
			}
			const listener = ( next ) => setBumps( next );
			draft.listeners.push( listener );
			return () => {
				draft.listeners = draft.listeners.filter( ( fn ) => fn !== listener );
			};
		}, [ stepId ] );

		// "Add" from the funnel view arrives as ob_id=new.
		useEffect( () => {
			if ( 'new' === editId ) {
				const bump = newBump();
				setDraft( bumps.concat( [ bump ] ) );
				setEditId( bump.id );
			}
		}, [ editId ] );

		const update = ( next ) => setDraft( next );
		const editing = bumps.find( ( b ) => b.id === editId );

		if ( editing ) {
			return el( BumpForm, {
				bump: editing,
				onChange: ( changed ) => update( bumps.map( ( b ) => ( b.id === changed.id ? changed : b ) ) ),
				onBack: () => setEditId( '' ),
			} );
		}

		const add = () => {
			const bump = newBump();
			update( bumps.concat( [ bump ] ) );
			setEditId( bump.id );
		};

		return el(
			'div',
			{ className: 'wcf-mob' },
			el(
				'div',
				{ className: 'wcf-mob-form__head' },
				el(
					'div',
					null,
					el( 'h3', null, __( 'Order Bumps', 'cartflows' ) ),
					el( 'p', { className: 'wcf-mob-field__help' }, __( 'Offer add-ons customers can buy at checkout with a single click.', 'cartflows' ) )
				),
				el( 'button', { type: 'button', className: 'wcf-mob-btn', onClick: add }, '+ ' + __( 'Add Order Bump', 'cartflows' ) )
			),
			0 === bumps.length
				? el( 'div', { className: 'wcf-mob-empty' }, __( 'No order bumps yet. Click "Add Order Bump" to create one.', 'cartflows' ) )
				: el(
						'table',
						{ className: 'wcf-mob-table' },
						el(
							'thead',
							null,
							el(
								'tr',
								null,
								el( 'th', null, __( 'Name', 'cartflows' ) ),
								el( 'th', null, __( 'Product', 'cartflows' ) ),
								el( 'th', null, __( 'Position', 'cartflows' ) ),
								el( 'th', null, __( 'Status', 'cartflows' ) ),
								el( 'th', { className: 'wcf-mob-table__actions' }, __( 'Actions', 'cartflows' ) )
							)
						),
						el(
							'tbody',
							null,
							bumps.map( ( bump ) =>
								el(
									'tr',
									{ key: bump.id },
									el( 'td', null, el( 'button', { type: 'button', className: 'wcf-mob-link wcf-mob-strong', onClick: () => setEditId( bump.id ) }, bumpName( bump ) ) ),
									el( 'td', null, bump.product ? productNames[ bump.product ] || '#' + bump.product : el( 'span', { className: 'wcf-mob-warn' }, __( 'No product selected', 'cartflows' ) ) ),
									el( 'td', null, ( POSITIONS.find( ( p ) => p.value === bump.position ) || POSITIONS[ 1 ] ).label ),
									el(
										'td',
										null,
										el( Toggle, {
											checked: 'yes' === bump.status,
											label: __( 'Enable order bump', 'cartflows' ),
											onChange: ( on ) => update( bumps.map( ( b ) => ( b.id === bump.id ? Object.assign( {}, b, { status: on ? 'yes' : 'no' } ) : b ) ) ),
										} )
									),
									el(
										'td',
										{ className: 'wcf-mob-table__actions' },
										el( 'button', { type: 'button', className: 'wcf-mob-link', onClick: () => setEditId( bump.id ) }, __( 'Edit', 'cartflows' ) ),
										el(
											'button',
											{
												type: 'button',
												className: 'wcf-mob-link',
												onClick: () => update( bumps.concat( [ Object.assign( {}, bump, { id: newId(), title: bumpName( bump ) + ' ' + __( '(Copy)', 'cartflows' ), status: 'no' } ) ] ) ),
											},
											__( 'Duplicate', 'cartflows' )
										),
										el(
											'button',
											{
												type: 'button',
												className: 'wcf-mob-link wcf-mob-danger',
												onClick: () => {
													if ( window.confirm( __( 'Delete this order bump?', 'cartflows' ) ) ) {
														update( bumps.filter( ( b ) => b.id !== bump.id ) );
													}
												},
											},
											__( 'Delete', 'cartflows' )
										)
									)
								)
							)
						)
				  ),
			draft.dirty && el( 'p', { className: 'wcf-mob-field__help' }, __( 'You have unsaved changes. Click "Save Settings" at the top.', 'cartflows' ) )
		);
	};

	/* -------------------------------------------------- Funnel view list */

	const FlowOrderBumps = ( { stepId, initialBumps, onCountChange, onEditNavigate } ) => {
		const [ bumps, setBumps ] = useState( Array.isArray( initialBumps ) ? initialBumps : [] );
		const [ busy, setBusy ] = useState( false );

		useEffect( () => {
			bumps.forEach( ( b ) => {
				if ( b.product && b.product_name ) {
					productNames[ b.product ] = b.product_name;
				}
			} );
			onCountChange && onCountChange( bumps.length );
		}, [ bumps ] );

		const toggle = ( id, on ) => {
			const next = bumps.map( ( b ) => ( b.id === id ? Object.assign( {}, b, { status: on ? 'yes' : 'no' } ) : b ) );
			setBumps( next );
			setBusy( true );
			saveBumps( stepId, next )
				.then( ( res ) => {
					if ( ! res || ! res.success ) {
						setBumps( bumps );
					}
				} )
				.catch( () => setBumps( bumps ) )
				.finally( () => setBusy( false ) );
		};

		return el(
			'div',
			{ className: 'wcf-mob-flow' + ( busy ? ' is-busy' : '' ) },
			bumps.length > 0 &&
				el(
					'ul',
					{ className: 'wcf-mob-flow__list' },
					bumps.map( ( bump ) =>
						el(
							'li',
							{ key: bump.id, className: 'wcf-mob-flow__item' },
							el(
								'div',
								{ className: 'wcf-mob-flow__name' },
								el( 'span', { className: 'wcf-mob-strong' }, bumpName( bump ) ),
								bump.product_name && bump.title && el( 'span', { className: 'wcf-mob-flow__product' }, bump.product_name )
							),
							el(
								'div',
								{ className: 'wcf-mob-inline' },
								el( Toggle, { checked: 'yes' === bump.status, label: __( 'Enable order bump', 'cartflows' ), onChange: ( on ) => toggle( bump.id, on ) } ),
								el( 'button', { type: 'button', className: 'wcf-mob-link', onClick: () => onEditNavigate && onEditNavigate( bump.id ) }, __( 'Edit', 'cartflows' ) )
							)
						)
					)
				),
			el(
				'button',
				{ type: 'button', className: 'wcf-mob-link', onClick: () => onEditNavigate && onEditNavigate( 'new' ) },
				'+ ' + __( 'Add Order Bump', 'cartflows' )
			)
		);
	};

	/* ------------------------------------------------------------ Register */

	wp.hooks.addFilter( 'cartflows.stepSettings.orderBumps', 'cartflows/mod-order-bumps', ( component ) => component || OrderBumpsTab );

	wp.hooks.addFilter( 'cartflows.flowEditor.orderBumps', 'cartflows/mod-order-bumps', ( component ) => component || FlowOrderBumps );

	wp.hooks.addFilter( 'cartflows.stepSettings.orderBumpsSave', 'cartflows/mod-order-bumps', ( handler ) => {
		if ( handler ) {
			return handler;
		}

		return ( { stepId, onStatus } ) => {
			const id = draft.stepId || stepId;

			// Bumps without a product cannot be shown; keep them but warn.
			const missing = draft.bumps.filter( ( b ) => ! b.product ).length;

			saveBumps( id, draft.bumps )
				.then( ( res ) => {
					if ( res && res.success ) {
						setDraft( res.data.bumps, false );
						window.wcfUnsavedChanges = false;
						onStatus && onStatus( 'SAVED' );
						if ( missing ) {
							window.alert( __( 'Saved. Note: order bumps without a product are not shown on the checkout.', 'cartflows' ) );
						}
					} else {
						onStatus && onStatus( 'UNSAVED' );
						window.alert( ( res && res.data && res.data.message ) || __( 'Could not save order bumps.', 'cartflows' ) );
					}
				} )
				.catch( () => {
					onStatus && onStatus( 'UNSAVED' );
					window.alert( __( 'Could not save order bumps.', 'cartflows' ) );
				} );
		};
	} );
} )( window.wp );
