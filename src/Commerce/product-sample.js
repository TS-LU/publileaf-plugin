/**
 * Show the reading sample button of the chosen edition.
 */
( function () {
	'use strict';

	const buttons = () => document.querySelectorAll( '.publileaf-product-sample' );
	const show = ( variation ) => {
		let found = false;
		buttons().forEach( ( button ) => {
			const match = button.dataset.publileafVariations.split( ',' ).includes( String( variation ) );
			button.hidden = ! match;
			found = found || match;
		} );
		// No edition chosen, or one without a sample of its own.
		if ( ! found && ! variation ) {
			buttons().forEach( ( button ) => {
				button.hidden = button.dataset.publileafDefault !== '1';
			} );
		}
	};
	const read = () => {
		const field = document.querySelector( 'input[name="variation_id"]' );
		if ( field ) {
			show( Number( field.value ) || 0 );
		}
	};

	// The classic form announces the choice; the block form only changes its hidden field.
	if ( window.jQuery ) {
		window.jQuery( document )
			.on( 'found_variation', 'form.variations_form', ( event, variation ) => show( variation.variation_id ) )
			.on( 'reset_data', 'form.variations_form', () => show( 0 ) );
	}
	[ 'change', 'click' ].forEach( ( type ) => document.addEventListener( type, () => window.setTimeout( read, 100 ) ) );
}() );
