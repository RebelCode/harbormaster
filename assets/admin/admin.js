document.addEventListener( 'click', function ( event ) {
	var button = event.target.closest( '[data-mcpaa-confirm]' );
	if ( ! button || button.getAttribute( 'data-mcpaa-armed' ) === '1' ) {
		return;
	}
	event.preventDefault();

	var label = button.textContent;
	var note = document.createElement( 'span' );
	note.className = 'mcpaa-confirm-note';
	note.setAttribute( 'role', 'alert' );
	note.textContent = button.getAttribute( 'data-mcpaa-confirm' );
	button.insertAdjacentElement( 'afterend', note );
	button.setAttribute( 'data-mcpaa-armed', '1' );
	button.textContent = ( window.mcpaaAdmin && window.mcpaaAdmin.confirmLabel ) || 'Click again to confirm';
	button.focus();

	setTimeout( function () {
		button.removeAttribute( 'data-mcpaa-armed' );
		button.textContent = label;
		note.remove();
	}, 8000 );
} );
