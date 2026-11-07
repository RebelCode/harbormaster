document.addEventListener( 'click', function ( event ) {
	var button = event.target.closest( '[data-mcpaa-confirm]' );
	if ( button && ! window.confirm( button.getAttribute( 'data-mcpaa-confirm' ) ) ) {
		event.preventDefault();
	}
} );
