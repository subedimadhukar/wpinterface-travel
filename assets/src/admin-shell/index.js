/**
 * The search box in the Travel admin header: bookings by number, name,
 * email or phone, trips by title, and the sections of the Travel menu.
 * Plain DOM code on purpose: it loads on every Travel screen, so it must
 * stay small and must not pull React in.
 */
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import './style.scss';

const config = window.wpitravelShell || {};
const text = config.text || {};
let dialog = null;
let timer = 0;
let request = 0;

const el = ( tag, props = {}, children = [] ) => {
	const node = document.createElement( tag );
	Object.entries( props ).forEach( ( [ key, value ] ) => {
		if ( key === 'className' ) {
			node.className = value;
		} else if ( key === 'text' ) {
			node.textContent = value;
		} else {
			node.setAttribute( key, value );
		}
	} );
	children.forEach( ( child ) => node.appendChild( child ) );
	return node;
};

const row = ( url, title, note, kind ) =>
	el( 'li', { role: 'option' }, [
		el( 'a', { href: url }, [
			el( 'span', { className: 'wpit-search__title', text: title } ),
			el( 'span', {
				className: 'wpit-search__note',
				text: [ kind, note ].filter( Boolean ).join( ' · ' ),
			} ),
		] ),
	] );

/**
 * Sections of the Travel menu whose name matches.
 *
 * @param {string} query Typed text.
 */
const sections = ( query ) =>
	[ ...document.querySelectorAll( '.wpit-side__nav a' ) ]
		.filter( ( link ) =>
			link.textContent.toLowerCase().includes( query.toLowerCase() )
		)
		.slice( 0, query ? 6 : 8 )
		.map( ( link ) =>
			row(
				link.href,
				link.querySelector( '.wpit-side__label' ).textContent.trim(),
				'',
				text.goTo
			)
		);

const search = ( query, list, status ) => {
	const mine = ++request;
	const show = ( rows ) => {
		if ( mine !== request ) {
			return;
		}
		list.replaceChildren( ...rows );
		status.textContent = rows.length
			? ( text.results || '%d' ).replace( '%d', rows.length )
			: text.nothing;
	};

	if ( query.length < 2 ) {
		show( sections( query ) );
		return;
	}

	status.textContent = text.loading;

	const bookings = config.canSearch
		? apiFetch( {
				path: addQueryArgs( '/wpinterface-travel/v1/bookings', {
					search: query,
					per_page: 5,
				} ),
		  } )
				.then( ( data ) =>
					( data.items || [] ).map( ( booking ) =>
						row(
							addQueryArgs( config.bookingsUrl, {
								booking: booking.id,
							} ),
							`${ booking.number } · ${ booking.customer.name }`,
							`${ booking.trip.title } · ${ booking.status_label }`,
							text.booking
						)
					)
				)
				.catch( () => [] )
		: Promise.resolve( [] );

	const trips = config.canTrips
		? apiFetch( {
				path: addQueryArgs( '/wp/v2/trips', {
					search: query,
					per_page: 5,
					status: 'publish,draft,private,future',
					_fields: 'id,title,status',
					context: 'edit',
				} ),
		  } )
				.then( ( items ) =>
					items.map( ( trip ) =>
						row(
							config.editTrip + trip.id,
							trip.title.raw || trip.title.rendered,
							trip.status === 'publish' ? '' : trip.status,
							text.trip
						)
					)
				)
				.catch( () => [] )
		: Promise.resolve( [] );

	Promise.all( [ bookings, trips ] ).then( ( found ) =>
		show( [ ...found[ 0 ], ...found[ 1 ], ...sections( query ) ] )
	);
};

const open = ( button ) => {
	if ( ! dialog ) {
		const input = el( 'input', {
			type: 'search',
			id: 'wpit-search-input',
			autocomplete: 'off',
			'aria-controls': 'wpit-search-list',
			'aria-label': button.textContent.trim(),
			placeholder: button.querySelector( 'span' ).textContent,
		} );
		const list = el( 'ul', { id: 'wpit-search-list', role: 'listbox' } );
		const status = el( 'p', {
			className: 'wpit-search__status',
			role: 'status',
		} );

		dialog = el( 'dialog', { className: 'wpit-search' }, [
			input,
			list,
			status,
		] );
		document.body.appendChild( dialog );

		input.addEventListener( 'input', () => {
			window.clearTimeout( timer );
			timer = window.setTimeout(
				() => search( input.value.trim(), list, status ),
				200
			);
		} );
		// Arrow keys move through the results.
		dialog.addEventListener( 'keydown', ( event ) => {
			if ( event.key !== 'ArrowDown' && event.key !== 'ArrowUp' ) {
				return;
			}
			const links = [ ...list.querySelectorAll( 'a' ) ];
			const at = links.indexOf( list.ownerDocument.activeElement );
			const next = event.key === 'ArrowDown' ? at + 1 : at - 1;
			event.preventDefault();
			( links[ next ] || ( next < 0 ? input : links[ 0 ] ) )?.focus();
		} );
		// A click on the backdrop closes it.
		dialog.addEventListener( 'click', ( event ) => {
			if ( event.target === dialog ) {
				dialog.close();
			}
		} );
		dialog.addEventListener( 'close', () => button.focus() );
		search( '', list, status );
	}

	if ( ! dialog.open ) {
		dialog.showModal();
		dialog.querySelector( 'input' ).select();
	}
};

const init = () => {
	const button = document.querySelector( '[data-wpit-search]' );

	if ( ! button || typeof window.HTMLDialogElement === 'undefined' ) {
		return;
	}

	button.addEventListener( 'click', () => open( button ) );
	// "/" opens the search, unless the user is typing somewhere.
	document.addEventListener( 'keydown', ( event ) => {
		const target = event.target;
		const typing =
			target instanceof window.HTMLElement &&
			( target.isContentEditable ||
				[ 'INPUT', 'TEXTAREA', 'SELECT' ].includes( target.tagName ) );

		if (
			event.key === '/' &&
			! typing &&
			! event.metaKey &&
			! event.ctrlKey &&
			! event.altKey
		) {
			event.preventDefault();
			open( button );
		}
	} );

	// Close "More" when clicking elsewhere or pressing Escape.
	const more = document.querySelector( '.wpit-frame__more' );
	if ( more ) {
		document.addEventListener( 'click', ( event ) => {
			if ( more.open && ! more.contains( event.target ) ) {
				more.open = false;
			}
		} );
		more.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Escape' && more.open ) {
				more.open = false;
				more.querySelector( 'summary' ).focus();
			}
		} );
	}
};

if ( document.readyState === 'loading' ) {
	document.addEventListener( 'DOMContentLoaded', init );
} else {
	init();
}

// The phone sheet is a native popover. Browsers without popovers (Safari
// before 17) get the same open and close from these few lines.
const sheet = document.getElementById( 'wpit-sheet' );

if (
	sheet &&
	! Object.prototype.hasOwnProperty.call(
		window.HTMLElement.prototype,
		'popover'
	)
) {
	sheet.hidden = true;
	document.querySelectorAll( '[data-wpit-sheet]' ).forEach( ( button ) =>
		button.addEventListener( 'click', () => {
			sheet.hidden = ! sheet.hidden;
			sheet.classList.toggle( 'is-open', ! sheet.hidden );
		} )
	);
}
