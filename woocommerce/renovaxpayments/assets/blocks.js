( function () {
	var el = window.wp.element.createElement;
	var decode = window.wp.htmlEntities.decodeEntities;
	var data = window.wc.wcSettings.getSetting( 'renovaxpayments_data', {} );
	var title = decode( data.title || 'RENOVAX Payments' );
	var content = el( 'div', null, decode( data.description || '' ) );

	window.wc.wcBlocksRegistry.registerPaymentMethod( {
		name: 'renovaxpayments',
		label: el(
			'span',
			{ style: { display: 'inline-flex', alignItems: 'center', gap: '8px' } },
			title,
			data.icon ? el( 'img', { src: data.icon, alt: '', style: { maxHeight: '24px' } } ) : null
		),
		ariaLabel: title,
		content: content,
		edit: content,
		canMakePayment: function () {
			return true;
		},
		supports: { features: data.supports || [ 'products' ] },
	} );
} )();
