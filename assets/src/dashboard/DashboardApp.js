/**
 * Travel dashboard: what needs doing first, then how the period compares
 * with the one before, how full the next departures are, and what
 * happened last.
 */
import { __, _n, sprintf } from '@wordpress/i18n';
import { useEffect, useState } from '@wordpress/element';
import apiFetch from '@wordpress/api-fetch';
import { addQueryArgs } from '@wordpress/url';
import { dateI18n, humanTimeDiff } from '@wordpress/date';
import { Notice, Spinner } from '@wordpress/components';
import formatPrice from '../components/formatPrice';
import { Card, Meter, Pill, Stat, change, initials } from '../components/ui';
import RevenueChart from './RevenueChart';

const PERIODS = [
	[ '7d', __( '7 days', 'wpinterface-travel' ) ],
	[ '30d', __( '30 days', 'wpinterface-travel' ) ],
	[ '90d', __( '90 days', 'wpinterface-travel' ) ],
	[ '12m', __( '12 months', 'wpinterface-travel' ) ],
];

export default function DashboardApp( { config } ) {
	const [ period, setPeriod ] = useState( '30d' );
	const [ data, setData ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ loading, setLoading ] = useState( true );

	useEffect( () => {
		setLoading( true );
		apiFetch( {
			path: addQueryArgs( '/wpinterface-travel/v1/reports/summary', {
				period,
			} ),
		} )
			.then( ( response ) => {
				setData( response );
				setError( null );
			} )
			.catch( ( e ) => setError( e.message ) )
			.finally( () => setLoading( false ) );
	}, [ period ] );

	const money = ( amount ) =>
		formatPrice(
			parseFloat( amount ) || 0,
			config.currency,
			config.symbol
		);
	const date = ( value, format = config.dateFormat ) =>
		value ? dateI18n( format, `${ value }T12:00:00` ) : '';
	const bookingsLink = ( params ) =>
		addQueryArgs( config.bookingsUrl, params );

	const head = (
		<div className="wpit-head">
			<div>
				<h1>{ __( 'Dashboard', 'wpinterface-travel' ) }</h1>
				<p>{ dateI18n( 'l, ' + config.dateFormat, new Date() ) }</p>
			</div>
			<div className="wpit-head__actions">
				{ loading && data && <Spinner /> }
				<div
					className="wpit-seg"
					role="group"
					aria-label={ __( 'Period', 'wpinterface-travel' ) }
				>
					{ PERIODS.map( ( [ value, label ] ) => (
						<button
							key={ value }
							type="button"
							aria-pressed={ period === value }
							onClick={ () => setPeriod( value ) }
						>
							{ label }
						</button>
					) ) }
				</div>
			</div>
		</div>
	);

	if ( error ) {
		return (
			<div className="wpitravel-dashboard">
				{ head }
				<Notice status="error" isDismissible={ false }>
					{ error }
				</Notice>
			</div>
		);
	}

	if ( ! data ) {
		return (
			<div className="wpitravel-dashboard">
				{ head }
				<Spinner />
			</div>
		);
	}

	const before = data.previous;
	const versus = __( 'vs the period before', 'wpinterface-travel' );
	const revenuePoints = data.series.map(
		( point ) => parseFloat( point.revenue ) || 0
	);
	const bookingPoints = data.series.map( ( point ) => point.bookings );
	const fill =
		data.fill.capacity > 0
			? Math.round( ( data.fill.booked / data.fill.capacity ) * 100 )
			: null;

	const needs = [
		[
			data.attention.pending,
			'warn',
			/* translators: %s: number of bookings. */
			_n(
				'%s booking awaiting confirmation',
				'%s bookings awaiting confirmation',
				data.attention.pending,
				'wpinterface-travel'
			),
			bookingsLink( { status: 'pending' } ),
			__( 'Review', 'wpinterface-travel' ),
		],
		[
			data.attention.cancel_requested,
			'bad',
			/* translators: %s: number of bookings. */
			_n(
				'%s cancellation request',
				'%s cancellation requests',
				data.attention.cancel_requested,
				'wpinterface-travel'
			),
			bookingsLink( { status: 'cancel_requested' } ),
			__( 'Open', 'wpinterface-travel' ),
		],
		[
			data.attention.unpaid_soon,
			'info',
			/* translators: %s: number of bookings. */
			_n(
				'%s unpaid booking leaving within a week',
				'%s unpaid bookings leaving within a week',
				data.attention.unpaid_soon,
				'wpinterface-travel'
			),
			bookingsLink( { payment_status: 'unpaid' } ),
			__( 'See', 'wpinterface-travel' ),
		],
		[
			data.attention.enquiries,
			'',
			/* translators: %s: number of enquiries. */
			_n(
				'%s new enquiry',
				'%s new enquiries',
				data.attention.enquiries,
				'wpinterface-travel'
			),
			config.enquiriesUrl,
			__( 'Reply', 'wpinterface-travel' ),
		],
	].filter( ( [ count, , , url ] ) => count > 0 && url );

	return (
		<div className="wpitravel-dashboard" aria-busy={ loading }>
			{ head }

			<div className="wpit-grid is-4">
				<Stat
					label={ __( 'Money received', 'wpinterface-travel' ) }
					value={ money( data.revenue ) }
					points={ revenuePoints }
					delta={ change(
						parseFloat( data.revenue ),
						parseFloat( before.revenue )
					) }
					note={ versus }
				/>
				<Stat
					label={ __( 'Bookings', 'wpinterface-travel' ) }
					value={ data.bookings }
					points={ bookingPoints }
					delta={ change( data.bookings, before.bookings ) }
					note={ versus }
				/>
				<Stat
					label={ __( 'Travelers', 'wpinterface-travel' ) }
					value={ data.pax }
					delta={ change( data.pax, before.pax ) }
					note={ versus }
				/>
				<Stat
					label={ __(
						'Seats filled, next 30 days',
						'wpinterface-travel'
					) }
					value={ fill === null ? '—' : `${ fill }%` }
					note={
						fill === null
							? __(
									'No departures with a seat limit',
									'wpinterface-travel'
							  )
							: sprintf(
									/* translators: 1: seats booked, 2: all seats. */
									__(
										'%1$d of %2$d seats',
										'wpinterface-travel'
									),
									data.fill.booked,
									data.fill.capacity
							  )
					}
				/>
			</div>

			{ data.other_currencies.length > 0 && (
				<Notice status="info" isDismissible={ false }>
					{ sprintf(
						/* translators: %s: currency codes. */
						__(
							'Payments in %s are not included in these totals.',
							'wpinterface-travel'
						),
						data.other_currencies.join( ', ' )
					) }
				</Notice>
			) }

			<div className="wpit-grid is-2-1">
				<Card
					title={ __( 'Money received', 'wpinterface-travel' ) }
					hint={ sprintf(
						/* translators: 1: booking value, 2: average booking. */
						__(
							'Booked %1$s · average %2$s',
							'wpinterface-travel'
						),
						money( data.booking_value ),
						money( data.average_value )
					) }
				>
					<div className="wpit-card__body">
						<RevenueChart
							series={ data.series }
							interval={ data.interval }
							money={ money }
							dateFormat={ config.dateFormat }
						/>
					</div>
				</Card>

				<Card
					title={ __( 'Needs you', 'wpinterface-travel' ) }
					actions={
						needs.length > 0 && (
							<Pill tone="warn">
								{ sprintf(
									/* translators: %d: number of things to do. */
									__( '%d open', 'wpinterface-travel' ),
									needs.length
								) }
							</Pill>
						)
					}
				>
					{ needs.length === 0 ? (
						<p className="wpit-card__body wpit-muted">
							{ __(
								'Nothing is waiting for you.',
								'wpinterface-travel'
							) }
						</p>
					) : (
						<ul className="wpit-list">
							{ needs.map(
								( [ count, kind, label, url, action ] ) => (
									<li key={ label }>
										<span
											className={ `wpit-dot is-${ kind }` }
										/>
										<span className="wpit-list__main">
											<strong>
												{ sprintf( label, count ) }
											</strong>
										</span>
										<a
											className="wpit-btn is-small"
											href={ url }
										>
											{ action }
											<span className="screen-reader-text">
												: { sprintf( label, count ) }
											</span>
										</a>
									</li>
								)
							) }
						</ul>
					) }
				</Card>
			</div>

			<div className="wpit-grid is-2-1">
				<Card
					title={ __( 'Next 14 days', 'wpinterface-travel' ) }
					actions={
						config.calendarUrl && (
							<a
								className="wpit-btn is-small is-quiet"
								href={ config.calendarUrl }
							>
								{ __( 'Open calendar', 'wpinterface-travel' ) }
							</a>
						)
					}
				>
					{ data.upcoming.length === 0 ? (
						<p className="wpit-card__body wpit-muted">
							{ __(
								'No departures with travelers.',
								'wpinterface-travel'
							) }
						</p>
					) : (
						<ul className="wpit-list">
							{ data.upcoming.map( ( row ) => (
								<li
									key={ `${ row.trip.id }-${ row.date }-${ row.time }` }
								>
									<span
										className={ `wpit-day${
											row.date === config.today
												? ' is-today'
												: ''
										}` }
									>
										<small>{ date( row.date, 'D' ) }</small>
										<b className="wpit-num">
											{ date( row.date, 'j' ) }
										</b>
									</span>
									<span className="wpit-list__main">
										<strong>{ row.trip.title }</strong>
										<span className="wpit-muted">
											{ date( row.date, 'F j' ) }
											{ row.time && ` · ${ row.time }` }
										</span>
									</span>
									<span className="wpit-list__end wpitravel-dashboard__seats">
										<span className="wpit-muted wpit-num">
											{ row.capacity
												? sprintf(
														/* translators: 1: seats booked, 2: capacity. */
														__(
															'%1$d / %2$d seats',
															'wpinterface-travel'
														),
														row.booked,
														row.capacity
												  )
												: sprintf(
														/* translators: %d: travelers. */
														_n(
															'%d traveler',
															'%d travelers',
															row.booked,
															'wpinterface-travel'
														),
														row.booked
												  ) }
										</span>
										{ row.capacity > 0 && (
											<Meter
												heat
												value={ row.booked }
												max={ row.capacity }
												label={ sprintf(
													/* translators: 1: seats booked, 2: capacity. */
													__(
														'%1$d of %2$d seats booked',
														'wpinterface-travel'
													),
													row.booked,
													row.capacity
												) }
											/>
										) }
									</span>
								</li>
							) ) }
						</ul>
					) }
				</Card>

				<Card title={ __( 'Latest activity', 'wpinterface-travel' ) }>
					{ data.activity.length === 0 ? (
						<p className="wpit-card__body wpit-muted">
							{ __( 'Nothing yet.', 'wpinterface-travel' ) }
						</p>
					) : (
						<ul className="wpit-timeline">
							{ data.activity.map( ( entry, index ) => (
								<li key={ index }>
									<span>
										<a
											href={ bookingsLink( {
												booking: entry.booking_id,
											} ) }
										>
											{ entry.number }
										</a>{ ' ' }
										{ entry.message }
										<br />
										<span className="wpit-muted">
											{ humanTimeDiff( entry.created ) }
										</span>
									</span>
								</li>
							) ) }
						</ul>
					) }
				</Card>
			</div>

			<div className="wpit-grid is-2-1">
				<Card title={ __( 'Top trips', 'wpinterface-travel' ) }>
					{ data.top_trips.length === 0 ? (
						<p className="wpit-card__body wpit-muted">
							{ __(
								'No bookings in this period.',
								'wpinterface-travel'
							) }
						</p>
					) : (
						<ul className="wpit-list">
							{ data.top_trips.map( ( trip ) => {
								const share =
									parseFloat( data.booking_value ) > 0
										? parseFloat( trip.value ) /
										  parseFloat( data.booking_value )
										: 0;

								return (
									<li key={ trip.id }>
										<span className="wpit-list__main">
											<strong>
												<a
													href={ bookingsLink( {
														trip_id: trip.id,
													} ) }
												>
													{ trip.title }
												</a>
											</strong>
											<span className="wpit-muted">
												{ sprintf(
													/* translators: 1: bookings, 2: travelers. */
													__(
														'%1$d bookings · %2$d travelers',
														'wpinterface-travel'
													),
													trip.bookings,
													trip.pax
												) }
											</span>
										</span>
										<span className="wpit-list__end wpitravel-dashboard__seats">
											<strong className="wpit-num">
												{ money( trip.value ) }
											</strong>
											<Meter
												value={ share }
												max={ 1 }
												label={ sprintf(
													/* translators: %d: percent. */
													__(
														'%d%% of the booked value',
														'wpinterface-travel'
													),
													Math.round( share * 100 )
												) }
											/>
										</span>
									</li>
								);
							} ) }
						</ul>
					) }
				</Card>

				{ data.recent.length > 0 && (
					<Card
						title={ __( 'Latest bookings', 'wpinterface-travel' ) }
					>
						<ul className="wpit-list">
							{ data.recent.map( ( booking ) => (
								<li key={ booking.id }>
									<span
										className="wpit-avatar"
										aria-hidden="true"
									>
										{ initials( booking.customer.name ) }
									</span>
									<span className="wpit-list__main">
										<strong>
											<a
												href={ bookingsLink( {
													booking: booking.id,
												} ) }
											>
												{ booking.number }
											</a>{ ' ' }
											{ booking.customer.name }
										</strong>
										<span className="wpit-muted">
											{ booking.trip.title } ·{ ' ' }
											{ date( booking.date ) }
										</span>
									</span>
									<span className="wpit-list__end">
										<strong className="wpit-num">
											{ money( booking.total ) }
										</strong>
										<br />
										<Pill status={ booking.status }>
											{ booking.status_label }
										</Pill>
									</span>
								</li>
							) ) }
						</ul>
					</Card>
				) }
			</div>

			{ config.proUrl && (
				<p className="wpit-card wpit-card__body wpitravel-dashboard__pro">
					<strong>
						{ __( 'WPInterface Travel Pro', 'wpinterface-travel' ) }
					</strong>{ ' ' }
					{ __(
						'adds card payments with Stripe and other gateways, deposits and installments, tour extras, group discounts and branded invoices.',
						'wpinterface-travel'
					) }{ ' ' }
					<a
						href={ config.proUrl }
						target="_blank"
						rel="noopener noreferrer"
					>
						{ __( 'Learn more', 'wpinterface-travel' ) }
						<span className="screen-reader-text">
							{ __(
								'(opens in a new tab)',
								'wpinterface-travel'
							) }
						</span>
					</a>
				</p>
			) }
		</div>
	);
}
