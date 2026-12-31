( function () {
	'use strict';

	document.querySelectorAll( '.sc-run' ).forEach( function ( run ) {
		run.addEventListener( 'submit', function () {
			var button = run.querySelector( 'button[data-busy]' );
			if ( button ) {
				button.textContent = button.dataset.busy;
				button.disabled = true;
				document.querySelector( '.sc-progress' ).hidden = false;
			}
		} );
	} );
	// Coming back with the browser's Back button must not leave the button stuck.
	window.addEventListener( 'pageshow', function ( event ) {
		if ( event.persisted ) {
			window.location.reload();
		}
	} );

	var side = document.querySelector( '.sc-side' );
	if ( ! side ) {
		return;
	}
	var buttons = side.querySelectorAll( 'button' );
	var search = document.querySelector( '.sc-search' );
	var none = document.querySelector( '.sc-none' );
	var type = 'all';

	function apply() {
		var words = search.value.trim().toLowerCase();
		var any = false;
		document.querySelectorAll( '.sc-group' ).forEach( function ( group ) {
			var visible = 0;
			group.querySelectorAll( '.sc-row' ).forEach( function ( row ) {
				var text = row.querySelector( '.sc-product > div' ).textContent.toLowerCase();
				var show = ( 'all' === type || type === group.dataset.type ) && text.indexOf( words ) !== -1;
				row.hidden = ! show;
				visible += show ? 1 : 0;
			} );
			group.hidden = ! visible;
			any = any || visible > 0;
		} );
		none.hidden = any;
	}

	buttons.forEach( function ( button ) {
		button.addEventListener( 'click', function () {
			type = button.dataset.type;
			buttons.forEach( function ( other ) {
				other.setAttribute( 'aria-pressed', other === button ? 'true' : 'false' );
			} );
			apply();
		} );
	} );
	search.addEventListener( 'input', apply );
	side.hidden = false;
	search.hidden = false;
}() );
