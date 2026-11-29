document.addEventListener( 'click', function ( event ) {
	var button = event.target.closest( '[data-harbormaster-confirm]' );
	if ( ! button || button.getAttribute( 'data-harbormaster-armed' ) === '1' ) {
		return;
	}
	event.preventDefault();

	var label = button.textContent;
	var note = document.createElement( 'span' );
	note.className = 'harbormaster-confirm-note';
	note.setAttribute( 'role', 'alert' );
	note.textContent = button.getAttribute( 'data-harbormaster-confirm' );
	button.insertAdjacentElement( 'afterend', note );
	button.setAttribute( 'data-harbormaster-armed', '1' );
	button.textContent = ( window.harbormasterAdmin && window.harbormasterAdmin.confirmLabel ) || 'Click again to confirm';
	button.focus();

	setTimeout( function () {
		button.removeAttribute( 'data-harbormaster-armed' );
		button.textContent = label;
		note.remove();
	}, 8000 );
} );
