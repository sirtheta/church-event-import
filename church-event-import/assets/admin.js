( function () {
	'use strict';
	const form = document.getElementById( 'cei-import-form' );
	if ( ! form ) {
		return;
	}
	const table = form.querySelector( '.cei-table' );
	const body = table.querySelector( 'tbody' );
	const all = document.getElementById( 'cei-all' );
	const message = document.getElementById( 'cei-message' );
	// Kennzeichnet jede Zeile eindeutig, damit doppeltes Absenden keine zweite Veranstaltung anlegt.
	let keys = 0;
	let submitting = false;
	const field = ( row, name ) => row.querySelector( '[data-field="' + name + '"]' );
	const selected = () => [ ...body.querySelectorAll( '.cei-row' ) ].filter( ( row ) => row.querySelector( '.cei-select:checked' ) );

	function assignKey( row ) {
		const data = JSON.parse( row.dataset.row );
		if ( ! data.key ) {
			data.key = form.dataset.token + '-' + ( ++keys );
			row.dataset.row = JSON.stringify( data );
		}
	}

	function actionOf( row ) {
		const choice = row.querySelector( '.cei-action' );
		return choice ? choice.value : JSON.parse( row.dataset.row ).action;
	}

	function refresh() {
		const boxes = [ ...body.querySelectorAll( '.cei-select' ) ];
		const count = boxes.filter( ( box ) => box.checked ).length;
		document.getElementById( 'cei-count' ).textContent = count + ' ausgewählt';
		// Löschungen wählt «Alle» nicht aus, sie zählen deshalb hier nicht mit.
		const regular = boxes.filter( ( box ) => actionOf( box.closest( '.cei-row' ) ) !== 'trash' );
		all.checked = regular.length > 0 && regular.every( ( box ) => box.checked );
		all.indeterminate = count > 0 && ! all.checked;
		// Beim Verknüpfen bleibt die Veranstaltung unverändert, Eingaben hätten keine Wirkung.
		body.querySelectorAll( '.cei-suspected' ).forEach( ( row ) => {
			row.querySelectorAll( '[data-field]' ).forEach( ( input ) => {
				input.disabled = actionOf( row ) === 'link';
			} );
		} );
	}

	function problem( row ) {
		if ( ! [ 'create', 'update' ].includes( actionOf( row ) ) ) {
			return null;
		}
		const title = field( row, 'title' );
		const start = field( row, 'start' );
		const end = field( row, 'end' );
		if ( ! title.value.trim() ) {
			return [ title, 'Bitte einen Titel eingeben.' ];
		}
		if ( ! start.value ) {
			return [ start, 'Bitte einen gültigen Beginn eingeben.' ];
		}
		if ( ! end.value ) {
			return [ end, 'Bitte ein gültiges Ende eingeben.' ];
		}
		return end.value < start.value ? [ end, 'Das Ende liegt vor dem Beginn.' ] : null;
	}

	function serialize( row ) {
		const data = JSON.parse( row.dataset.row );
		data.action = actionOf( row );
		row.querySelectorAll( '[data-field]' ).forEach( ( input ) => {
			data[ input.dataset.field ] = input.value;
		} );
		if ( data.title === undefined ) {
			data.title = data.cal.title;
		}
		return data;
	}

	document.getElementById( 'cei-add' ).addEventListener( 'click', () => {
		body.append( document.getElementById( 'cei-row-template' ).content.cloneNode( true ) );
		assignKey( body.lastElementChild );
		table.hidden = false;
		form.querySelector( '.cei-submit' ).hidden = false;
		refresh();
		field( body.lastElementChild, 'title' ).focus();
	} );

	all.addEventListener( 'change', () => {
		body.querySelectorAll( '.cei-select' ).forEach( ( box ) => {
			// «Alle» wählt nie Löschungen aus, hebt sie aber auf.
			box.checked = all.checked && actionOf( box.closest( '.cei-row' ) ) !== 'trash';
		} );
		refresh();
	} );
	body.addEventListener( 'change', refresh );

	// Enter in einem Feld würde sonst sofort veröffentlichen.
	form.addEventListener( 'keydown', ( event ) => {
		if ( event.key === 'Enter' && event.target.tagName === 'INPUT' ) {
			event.preventDefault();
		}
	} );

	// Nach «Zurück» im Browser ist das Formular wieder benutzbar.
	window.addEventListener( 'pageshow', () => {
		submitting = false;
		form.classList.remove( 'cei-busy' );
	} );

	form.addEventListener( 'submit', ( event ) => {
		if ( submitting ) {
			event.preventDefault();
			return;
		}
		const rows = selected();
		let error = rows.length ? null : [ null, 'Bitte mindestens einen Termin auswählen.' ];
		for ( const row of rows ) {
			error = error || problem( row );
		}
		message.textContent = error ? error[ 1 ] : '';
		if ( error ) {
			event.preventDefault();
			if ( error[ 0 ] ) {
				error[ 0 ].focus();
			}
			return;
		}
		const trash = rows.filter( ( row ) => actionOf( row ) === 'trash' ).length;
		if ( trash && ! window.confirm( trash + ' Veranstaltung(en) in den Papierkorb legen?' ) ) {
			event.preventDefault();
			return;
		}
		form.elements.rows.value = JSON.stringify( rows.map( serialize ) );
		submitting = true;
		form.classList.add( 'cei-busy' );
		document.getElementById( 'cei-count' ).textContent = 'Wird übernommen …';
	} );

	body.querySelectorAll( '.cei-row' ).forEach( assignKey );
	refresh();
}() );
