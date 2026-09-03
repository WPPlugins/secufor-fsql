/* global secuforfsqlLogin */
document.addEventListener( 'DOMContentLoaded', function () {
	var button = document.getElementById( 'unregister-button' );

	if ( ! button || typeof secuforfsqlLogin === 'undefined' ) {
		return;
	}

	button.addEventListener( 'click', function ( event ) {
		event.preventDefault();
		button.disabled = true;

		var body = new URLSearchParams();
		body.append( 'action', 'secuforfsql_unregister_action' );
		body.append( 'nonce', secuforfsqlLogin.nonce );

		window.fetch( secuforfsqlLogin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( function ( response ) {
			if ( ! response.ok ) {
				throw new Error( 'request-failed' );
			}
			window.location.reload();
		} ).catch( function () {
			button.disabled = false;
			window.alert( secuforfsqlLogin.errorMessage );
		} );
	} );
} );
