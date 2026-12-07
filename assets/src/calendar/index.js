/**
 * Travel → Calendar screen.
 */
import { createRoot } from '@wordpress/element';
import domReady from '@wordpress/dom-ready';
import CalendarApp from './CalendarApp';
import './style.scss';

domReady( () => {
	const container = document.getElementById( 'wpitravel-calendar' );

	if ( container && window.wpitravelCalendar ) {
		createRoot( container ).render(
			<CalendarApp config={ window.wpitravelCalendar } />
		);
	}
} );
