/**
 * A month of departures across all trips. Colour and words say how full a
 * departure is; choosing a day lists its departures with the links staff
 * use most. Arrow keys move between days.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect, useMemo, useRef, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { dateI18n } from '@wordpress/date';
import { Notice, Spinner } from '@wordpress/components';
import { Card, Meter, Pill } from '../components/ui';

const pad = ( number ) => String( number ).padStart( 2, '0' );
const ymd = ( date ) =>
	`${ date.getFullYear() }-${ pad( date.getMonth() + 1 ) }-${ pad(
		date.getDate()
	) }`;
const parse = ( value ) => {
	const [ year, month, day ] = value.split( '-' ).map( Number );
	return new Date( year, month - 1, day );
};
const addDays = ( value, days ) => {
	const date = parse( value );
	date.setDate( date.getDate() + days );
	return ymd( date );
};

/**
 * The six weeks shown for a month.
 *
 * @param {string} month     First day of the month (Y-m-d).
 * @param {number} weekStart 0 (Sunday) to 6.
 * @return {string[]} 42 dates.
 */
const grid = ( month, weekStart ) => {
	const first = parse( month );
	const lead = ( first.getDay() - weekStart + 7 ) % 7;
	const start = addDays( month, -lead );

	return Array.from( { length: 42 }, ( _, index ) =>
		addDays( start, index )
	);
};

/**
 * How full a departure is, as a state.
 *
 * @param {Object} item Departure.
 */
const heat = ( item ) => {
	if ( item.status === 'cancelled' || item.status === 'closed' ) {
		return 'off';
	}
	if ( item.left === 0 ) {
		return 'full';
	}
	if ( item.capacity && item.booked / item.capacity >= 0.8 ) {
		return 'hot';
	}
	return 'open';
};

export default function CalendarApp( { config } ) {
	const [ month, setMonth ] = useState( config.today.slice( 0, 8 ) + '01' );
	const [ selected, setSelected ] = useState( config.today );
	const [ items, setItems ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ loading, setLoading ] = useState( true );
	const gridRef = useRef();
	const days = useMemo(
		() => grid( month, config.weekStart ),
		[ month, config.weekStart ]
	);

	useEffect( () => {
		setLoading( true );
		apiFetch( {
			path: addQueryArgs( '/wpinterface-travel/v1/reports/calendar', {
				from: days[ 0 ],
				to: days[ 41 ],
			} ),
		} )
			.then( ( response ) => {
				setItems( response.items );
				setError( null );
			} )
			.catch( ( e ) => setError( e.message ) )
			.finally( () => setLoading( false ) );
	}, [ days ] );

	const byDay = useMemo( () => {
		const map = {};
		( items || [] ).forEach( ( item ) => {
			( map[ item.date ] = map[ item.date ] || [] ).push( item );
		} );
		return map;
	}, [ items ] );

	const inMonth = ( items || [] ).filter(
		( item ) => item.date.slice( 0, 7 ) === month.slice( 0, 7 )
	);
	const booked = inMonth.reduce( ( sum, item ) => sum + item.booked, 0 );
	const seats = inMonth.reduce(
		( sum, item ) => sum + ( item.capacity || 0 ),
		0
	);

	const move = ( months ) => {
		const date = parse( month );
		date.setMonth( date.getMonth() + months );
		const next = ymd( date );
		setMonth( next );
		setSelected( next );
	};
	const goToday = () => {
		setMonth( config.today.slice( 0, 8 ) + '01' );
		setSelected( config.today );
	};

	// Arrow keys, Home and End move the chosen day; the grid follows.
	const onKeyDown = ( event ) => {
		const steps = {
			ArrowLeft: -1,
			ArrowRight: 1,
			ArrowUp: -7,
			ArrowDown: 7,
		};
		let next = null;

		if ( steps[ event.key ] ) {
			next = addDays( selected, steps[ event.key ] );
		} else if ( event.key === 'Home' ) {
			next = addDays( selected, -( days.indexOf( selected ) % 7 ) );
		} else if ( event.key === 'End' ) {
			next = addDays( selected, 6 - ( days.indexOf( selected ) % 7 ) );
		}

		if ( ! next ) {
			return;
		}

		event.preventDefault();
		setSelected( next );

		if ( next.slice( 0, 7 ) !== month.slice( 0, 7 ) ) {
			setMonth( next.slice( 0, 8 ) + '01' );
		}

		window.requestAnimationFrame( () =>
			gridRef.current?.querySelector( `[data-date="${ next }"]` )?.focus()
		);
	};

	const date = ( value, format ) => dateI18n( format, `${ value }T12:00:00` );
	const seatsText = ( item ) =>
		item.capacity
			? sprintf(
					/* translators: 1: seats booked, 2: capacity. */
					__( '%1$d of %2$d seats booked', 'wpinterface-travel' ),
					item.booked,
					item.capacity
			  )
			: sprintf(
					/* translators: %d: travelers. */
					_n(
						'%d traveler',
						'%d travelers',
						item.booked,
						'wpinterface-travel'
					),
					item.booked
			  );
	const stateText = ( item ) =>
		( {
			full: __( 'Full', 'wpinterface-travel' ),
			hot: sprintf(
				/* translators: %d: seats left. */
				_n(
					'%d seat left',
					'%d seats left',
					item.left,
					'wpinterface-travel'
				),
				item.left
			),
			off:
				item.status === 'cancelled'
					? __( 'Cancelled', 'wpinterface-travel' )
					: __( 'Closed', 'wpinterface-travel' ),
			open: __( 'Open', 'wpinterface-travel' ),
		} )[ heat( item ) ];
	const stateTone = { full: 'bad', hot: 'warn', off: '', open: 'ok' };
	const chosen = byDay[ selected ] || [];

	return (
		<div className="wpitravel-calendar">
			<div className="wpit-head">
				<div>
					<h1>{ __( 'Calendar', 'wpinterface-travel' ) }</h1>
					<p aria-live="polite">
						{ date( month, 'F Y' ) }
						{ items &&
							' · ' +
								sprintf(
									/* translators: %d: departures. */
									_n(
										'%d departure',
										'%d departures',
										inMonth.length,
										'wpinterface-travel'
									),
									inMonth.length
								) }
						{ seats > 0 &&
							' · ' +
								sprintf(
									/* translators: 1: seats booked, 2: all seats. */
									__(
										'%1$d of %2$d seats booked',
										'wpinterface-travel'
									),
									booked,
									seats
								) }
					</p>
				</div>
				<div className="wpit-head__actions">
					{ loading && <Spinner /> }
					<button
						type="button"
						className="wpit-btn"
						onClick={ () => move( -1 ) }
					>
						<span aria-hidden="true">‹</span>
						<span className="screen-reader-text">
							{ __( 'Previous month', 'wpinterface-travel' ) }
						</span>
					</button>
					<button
						type="button"
						className="wpit-btn"
						onClick={ goToday }
					>
						{ __( 'Today', 'wpinterface-travel' ) }
					</button>
					<button
						type="button"
						className="wpit-btn"
						onClick={ () => move( 1 ) }
					>
						<span aria-hidden="true">›</span>
						<span className="screen-reader-text">
							{ __( 'Next month', 'wpinterface-travel' ) }
						</span>
					</button>
				</div>
			</div>

			<p className="wpitravel-calendar__key wpit-muted">
				<span className="wpitravel-calendar__swatch is-open" />
				{ __( 'Open', 'wpinterface-travel' ) }
				<span className="wpitravel-calendar__swatch is-hot" />
				{ __( 'Filling (80% or more)', 'wpinterface-travel' ) }
				<span className="wpitravel-calendar__swatch is-full" />
				{ __( 'Full', 'wpinterface-travel' ) }
			</p>

			{ error && (
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			) }

			<div className="wpit-grid is-2-1">
				<div className="wpit-card wpitravel-calendar__month">
					<div className="wpitravel-calendar__dow" aria-hidden="true">
						{ days.slice( 0, 7 ).map( ( day ) => (
							<span key={ day }>{ date( day, 'D' ) }</span>
						) ) }
					</div>
					{ /* eslint-disable-next-line jsx-a11y/no-static-element-interactions -- Arrow keys move between the day buttons inside. */ }
					<div
						className="wpitravel-calendar__grid"
						ref={ gridRef }
						onKeyDown={ onKeyDown }
					>
						{ days.map( ( day ) => {
							const list = byDay[ day ] || [];
							const outside =
								day.slice( 0, 7 ) !== month.slice( 0, 7 );

							return (
								<button
									key={ day }
									type="button"
									data-date={ day }
									tabIndex={ day === selected ? 0 : -1 }
									aria-pressed={ day === selected }
									aria-label={
										date( day, 'l, ' + config.dateFormat ) +
										( list.length
											? ', ' +
											  sprintf(
													/* translators: %d: departures. */
													_n(
														'%d departure',
														'%d departures',
														list.length,
														'wpinterface-travel'
													),
													list.length
											  )
											: '' )
									}
									className={ [
										'wpitravel-calendar__cell',
										outside && 'is-outside',
										day === config.today && 'is-today',
									]
										.filter( Boolean )
										.join( ' ' ) }
									onClick={ () => setSelected( day ) }
								>
									<span className="wpitravel-calendar__date wpit-num">
										{ parse( day ).getDate() }
									</span>
									{ list.slice( 0, 3 ).map( ( item ) => (
										<span
											key={ `${ item.trip_id }-${ item.time }` }
											className={ `wpitravel-calendar__event is-${ heat(
												item
											) }` }
										>
											{ item.title }
											{ item.capacity
												? ` ${ item.booked }/${ item.capacity }`
												: '' }
										</span>
									) ) }
									{ list.length > 3 && (
										<span className="wpit-muted">
											{ sprintf(
												/* translators: %d: more departures. */
												__(
													'+%d more',
													'wpinterface-travel'
												),
												list.length - 3
											) }
										</span>
									) }
								</button>
							);
						} ) }
					</div>
				</div>

				<Card title={ date( selected, 'l, ' + config.dateFormat ) }>
					<div aria-live="polite">
						{ chosen.length === 0 ? (
							<p className="wpit-card__body wpit-muted">
								{ __(
									'No departures on this day.',
									'wpinterface-travel'
								) }
							</p>
						) : (
							<ul className="wpit-list wpitravel-calendar__day">
								{ chosen.map( ( item ) => (
									<li
										key={ `${ item.trip_id }-${ item.time }` }
									>
										<div className="wpitravel-calendar__title">
											<strong>{ item.title }</strong>
											<Pill
												tone={
													stateTone[ heat( item ) ]
												}
											>
												{ stateText( item ) }
											</Pill>
										</div>
										<span className="wpit-muted">
											{ [
												item.time,
												item.end_date !== item.date &&
													sprintf(
														/* translators: %s: date. */
														__(
															'until %s',
															'wpinterface-travel'
														),
														date(
															item.end_date,
															config.dateFormat
														)
													),
												item.private &&
													__(
														'Private',
														'wpinterface-travel'
													),
											]
												.filter( Boolean )
												.join( ' · ' ) }
										</span>
										{ item.capacity > 0 && (
											<Meter
												heat
												value={ item.booked }
												max={ item.capacity }
												label={ seatsText( item ) }
											/>
										) }
										<span className="wpit-muted wpit-num">
											{ seatsText( item ) }
											{ item.held > 0 &&
												' · ' +
													sprintf(
														/* translators: %d: seats. */
														__(
															'%d on hold',
															'wpinterface-travel'
														),
														item.held
													) }
										</span>
										<div className="wpitravel-calendar__links">
											{ item.booked > 0 &&
												config.manifestUrl && (
													<a
														className="wpit-btn is-small"
														href={ addQueryArgs(
															config.manifestUrl,
															{
																trip: item.trip_id,
																date: item.date,
																time:
																	item.time ||
																	undefined,
															}
														) }
													>
														{ __(
															'Traveler list',
															'wpinterface-travel'
														) }
													</a>
												) }
											<a
												className="wpit-btn is-small"
												href={ addQueryArgs(
													config.bookingsUrl,
													{
														trip_id: item.trip_id,
														date_from: item.date,
														date_to: item.date,
													}
												) }
											>
												{ __(
													'Bookings',
													'wpinterface-travel'
												) }
											</a>
											{ config.editTrip && (
												<a
													className="wpit-btn is-small"
													href={
														config.editTrip +
														item.trip_id
													}
												>
													{ __(
														'Edit dates',
														'wpinterface-travel'
													) }
												</a>
											) }
										</div>
									</li>
								) ) }
							</ul>
						) }
					</div>
				</Card>
			</div>
		</div>
	);
}
