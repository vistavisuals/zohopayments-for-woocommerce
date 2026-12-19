( function () {
	'use strict';

	var registry = window.wc && window.wc.wcBlocksRegistry && window.wc.wcBlocksRegistry.registerPaymentMethod;
	var settings = window.wc && window.wc.wcSettings && window.wc.wcSettings.getSetting
		? window.wc.wcSettings.getSetting( 'zoho_payments_data', {} )
		: {};
	var createElement = window.wp && window.wp.element && window.wp.element.createElement;
	var decodeEntities = ( window.wp && window.wp.htmlEntities && window.wp.htmlEntities.decodeEntities )
		? window.wp.htmlEntities.decodeEntities
		: function ( value ) { return value; };

	if ( ! registry || ! createElement ) {
		return;
	}

	var title = decodeEntities( settings.title || 'Zoho Payments' );
	var description = decodeEntities( settings.description || '' );
	var supports = Array.isArray( settings.supports ) ? settings.supports : [ 'products' ];

	function Label() {
		return createElement(
			'span',
			{ style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
			settings.icon
				? createElement( 'img', { src: settings.icon, alt: title, style: { height: '20px', width: 'auto' } } )
				: null,
			title
		);
	}

	function Content() {
		return createElement( 'div', null, description );
	}

	registry( {
		name: 'zoho_payments',
		label: createElement( Label ),
		content: createElement( Content ),
		edit: createElement( Content ),
		canMakePayment: function () { return true; },
		ariaLabel: title,
		supports: { features: supports },
	} );
} )();
