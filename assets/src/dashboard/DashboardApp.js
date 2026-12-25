/**
 * Travel dashboard: a greeting and the period's numbers, the bookings that
 * wait for staff, money over time, new enquiries, where bookings come
 * from, and on the side the next departures, what needs doing and the
 * balances still to collect.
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
import TypeChart from './TypeChart';

const PERIODS = [
	[ '7d', __( '7 days', 'wpinterface-travel' ) ],
	[ '30d', __( '30 days', 'wpinterface-travel' ) ],
	[ '90d', __( '90 days', 'wpinterface-travel' ) ],
	[ '12m', __( '12 months', 'wpinterface-travel' ) ],
];

const TONES = [ 'is-sea', 'is-violet', 'is-leaf', 'is-rose', 'is-sun' ];

/**
 * A colour for a name, the same each time.
 *
 * @param {string} name Name.
 */
const toneFor = ( name ) =>
	TONES[
		[ ...( name || '' ) ].reduce(
			( sum, c ) => sum + c.charCodeAt( 0 ),
			0
		) % TONES.length
	];

/**
 * "See all" style link in a card head.
 *
 * @param {Object} props
 * @param {string} props.href  Address.
 * @param {string} props.label Text.
 */
function More( { href, label } ) {
	return href ? (
		<a className="wpit-card__more" href={ href }>
			{ label }
		</a>
	) : null;
}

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
	const periodLabel = PERIODS.find( ( [ key ] ) => key === period )[ 1 ];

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
	const lastPeriod = sprintf(
		/* translators: %s: period, such as "30 days". */
		__( 'Last %s', 'wpinterface-travel' ),
		periodLabel
	);
	const fill =
		data.fill.capacity > 0
			? Math.round( ( data.fill.booked / data.fill.capacity ) * 100 )
			: null;

	const needs = [
		[
			data.attention.pending,
			'is-warn',
			/* translators: %s: number of bookings. */
			_n(
				'Confirm %s booking',
				'Confirm %s bookings',
				data.attention.pending,
				'wpinterface-travel'
			),
			bookingsLink( { status: 'pending' } ),
		],
		[
			data.attention.cancel_requested,
			'is-bad',
			/* translators: %s: number of bookings. */
			_n(
				'Answer %s cancellation request',
				'Answer %s cancellation requests',
				data.attention.cancel_requested,
				'wpinterface-travel'
			),
			bookingsLink( { status: 'cancel_requested' } ),
		],
		[
			data.attention.unpaid_soon,
			'is-info',
			/* translators: %s: number of bookings. */
			_n(
				'Collect %s balance due this week',
				'Collect %s balances due this week',
				data.attention.unpaid_soon,
				'wpinterface-travel'
			),
			bookingsLink( { payment_status: 'unpaid' } ),
		],
		[
			data.attention.enquiries,
			'',
			/* translators: %s: number of enquiries. */
			_n(
				'Reply to %s enquiry',
				'Reply to %s enquiries',
				data.attention.enquiries,
				'wpinterface-travel'
			),
			config.enquiriesUrl,
		],
	].filter( ( [ count, , , url ] ) => count > 0 && url );

	const waiting = data.waiting?.length > 0;
	const rows = waiting ? data.waiting : data.recent.slice( 0, 4 );
	const firstName = ( config.userName || '' ).split( ' ' )[ 0 ];

	// Departures grouped by day.
	const days = data.upcoming.reduce( ( groups, row ) => {
		( groups[ row.date ] = groups[ row.date ] || [] ).push( row );
		return groups;
	}, {} );

	let countryName = ( code ) => code;
	try {
		const names = new window.Intl.DisplayNames( [ config.locale || 'en' ], {
			type: 'region',
		} );
		countryName = ( code ) => names.of( code ) || code;
	} catch ( e ) {
		// Older browsers: show the code.
	}

	return (
		<div className="wpitravel-dashboard" aria-busy={ loading }>
			{ head }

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

			<div className="wpit-dash">
				<div className="wpit-dash__well">
					<div className="wpit-dash__stats">
						<div className="wpit-card wpit-hello">
							<span
								className="wpit-side__avatar is-large"
								aria-hidden="true"
							>
								{ initials( config.userName ) }
							</span>
							<strong>
								{ firstName
									? sprintf(
											/* translators: %s: first name. */
											__(
												'Hello %s',
												'wpinterface-travel'
											),
											firstName
									  )
									: __( 'Hello', 'wpinterface-travel' ) }
							</strong>
							<span>
								{ data.attention.pending > 0
									? sprintf(
											/* translators: %d: number of bookings. */
											_n(
												'%d booking is waiting',
												'%d bookings are waiting',
												data.attention.pending,
												'wpinterface-travel'
											),
											data.attention.pending
									  )
									: __(
											'Nothing is waiting for you',
											'wpinterface-travel'
									  ) }
							</span>
						</div>
						<Stat
							label={ __(
								'Money received',
								'wpinterface-travel'
							) }
							value={ money( data.revenue ) }
							points={ data.series.map(
								( point ) => parseFloat( point.revenue ) || 0
							) }
							delta={ change(
								parseFloat( data.revenue ),
								parseFloat( before.revenue )
							) }
							note={ lastPeriod }
						/>
						<Stat
							label={ __( 'New bookings', 'wpinterface-travel' ) }
							value={ data.bookings }
							points={ data.series.map(
								( point ) => point.bookings
							) }
							delta={ change( data.bookings, before.bookings ) }
							note={ lastPeriod }
						/>
						<Stat
							label={ __( 'Travelers', 'wpinterface-travel' ) }
							value={ data.pax }
							delta={ change( data.pax, before.pax ) }
							note={ lastPeriod }
						/>
					</div>

					{ rows.length > 0 && (
						<Card
							title={
								waiting
									? __(
											'Bookings awaiting confirmation',
											'wpinterface-travel'
									  )
									: __(
											'Latest bookings',
											'wpinterface-travel'
									  )
							}
							actions={
								<More
									href={ bookingsLink(
										waiting ? { status: 'pending' } : {}
									) }
									label={ __(
										'All bookings',
										'wpinterface-travel'
									) }
								/>
							}
						>
							<div className="wpit-table-wrap">
								<table className="wpit-table">
									<thead>
										<tr>
											<th>
												{ __(
													'Traveler',
													'wpinterface-travel'
												) }
											</th>
											<th>
												{ __(
													'Trip and departure',
													'wpinterface-travel'
												) }
											</th>
											<th>
												{ __(
													'Status',
													'wpinterface-travel'
												) }
											</th>
											<th>
												{ __(
													'Payment',
													'wpinterface-travel'
												) }
											</th>
											<th>
												{ __(
													'Group',
													'wpinterface-travel'
												) }
											</th>
										</tr>
									</thead>
									<tbody>
										{ rows.map( ( booking ) => (
											<tr key={ booking.id }>
												<td>
													<a
														className="wpit-table__title"
														href={ bookingsLink( {
															booking: booking.id,
														} ) }
													>
														{ booking.customer
															.name ||
															booking.customer
																.email }
													</a>
													<small>
														{ booking.number }
													</small>
												</td>
												<td>
													{ booking.trip.title }
													<small>
														{ date( booking.date ) }
														{ booking.time &&
															` · ${ booking.time }` }
													</small>
												</td>
												<td>
													<Pill
														status={
															booking.status
														}
													>
														{ booking.status_label }
													</Pill>
												</td>
												<td>
													<span className="wpit-tag">
														<svg
															width="15"
															height="15"
															viewBox="0 0 24 24"
															fill="none"
															stroke="currentColor"
															strokeWidth="1.8"
															aria-hidden="true"
															focusable="false"
														>
															<rect
																x="3"
																y="6"
																width="18"
																height="12"
																rx="2"
															/>
															<path d="M3 10h18" />
														</svg>
														{
															booking.payment_status_label
														}{ ' ' }
														<span className="wpit-num">
															{ money(
																booking.total
															) }
														</span>
													</span>
												</td>
												<td>
													<span
														className="wpit-stack"
														aria-label={ sprintf(
															/* translators: %d: travelers. */
															_n(
																'%d traveler',
																'%d travelers',
																booking.pax,
																'wpinterface-travel'
															),
															booking.pax
														) }
														role="img"
													>
														<span
															className={ `wpit-side__avatar ${ toneFor(
																booking.customer
																	.name
															) }` }
														>
															{ initials(
																booking.customer
																	.name
															) }
														</span>
														{ booking.pax > 1 && (
															<span className="wpit-side__avatar is-violet">
																+
																{ booking.pax -
																	1 }
															</span>
														) }
													</span>
												</td>
											</tr>
										) ) }
									</tbody>
								</table>
							</div>
						</Card>
					) }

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

					{ config.enquiriesUrl && data.messages?.length > 0 && (
						<Card
							title={ __( 'Enquiries', 'wpinterface-travel' ) }
							actions={
								<More
									href={ config.enquiriesUrl }
									label={ __(
										'See all',
										'wpinterface-travel'
									) }
								/>
							}
						>
							<ul className="wpit-messages">
								{ data.messages.map( ( message ) => (
									<li key={ message.id }>
										<strong>
											{ message.name }
											{ message.trip && (
												<span className="wpit-muted">
													{ ' · ' }
													{ message.trip }
												</span>
											) }
										</strong>
										<p>{ message.message }</p>
										<span
											className={ `wpit-messages__time${
												message.status === 'new'
													? ' is-new'
													: ''
											}` }
										>
											{ humanTimeDiff(
												message.created.replace(
													' ',
													'T'
												)
											) }
											{ message.status === 'new' && (
												<span className="screen-reader-text">
													{ __(
														'(new)',
														'wpinterface-travel'
													) }
												</span>
											) }
										</span>
									</li>
								) ) }
							</ul>
						</Card>
					) }

					<div className="wpit-grid is-2">
						<Card
							title={ __(
								'Bookings by trip type',
								'wpinterface-travel'
							) }
						>
							<div className="wpit-card__body">
								{ data.mix.by_type.length === 0 ? (
									<p className="wpit-muted">
										{ __(
											'No bookings in this period.',
											'wpinterface-travel'
										) }
									</p>
								) : (
									<TypeChart rows={ data.mix.by_type } />
								) }
							</div>
						</Card>

						<Card
							title={ __(
								'Travelers by country',
								'wpinterface-travel'
							) }
						>
							{ data.mix.by_country.length === 0 ? (
								<p className="wpit-card__body wpit-muted">
									{ __(
										'No travelers with a country in this period.',
										'wpinterface-travel'
									) }
								</p>
							) : (
								<div className="wpit-table-wrap">
									<table className="wpit-table">
										<thead>
											<tr>
												<th>
													{ __(
														'Country',
														'wpinterface-travel'
													) }
												</th>
												<th>
													{ __(
														'Travelers',
														'wpinterface-travel'
													) }
												</th>
												<th>
													<span className="screen-reader-text">
														{ __(
															'Change',
															'wpinterface-travel'
														) }
													</span>
												</th>
											</tr>
										</thead>
										<tbody>
											{ data.mix.by_country.map(
												( row ) => {
													const delta = change(
														row.pax,
														row.before
													);

													return (
														<tr key={ row.country }>
															<td>
																<b>
																	{ countryName(
																		row.country
																	) }
																</b>
															</td>
															<td className="wpit-num">
																<b>
																	{ row.pax }
																</b>
															</td>
															<td
																className={ `wpit-trend${
																	delta?.direction
																		? ` is-${ delta.direction }`
																		: ''
																}` }
															>
																{ delta
																	? delta.text
																	: __(
																			'New',
																			'wpinterface-travel'
																	  ) }
															</td>
														</tr>
													);
												}
											) }
										</tbody>
									</table>
								</div>
							) }
						</Card>
					</div>

					<div className="wpit-grid is-2">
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
												  parseFloat(
														data.booking_value
												  )
												: 0;

										return (
											<li key={ trip.id }>
												<span className="wpit-list__main">
													<strong>
														<a
															href={ bookingsLink(
																{
																	trip_id:
																		trip.id,
																}
															) }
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
															Math.round(
																share * 100
															)
														) }
													/>
												</span>
											</li>
										);
									} ) }
								</ul>
							) }
						</Card>

						<Card
							title={ __(
								'Latest activity',
								'wpinterface-travel'
							) }
						>
							{ data.activity.length === 0 ? (
								<p className="wpit-card__body wpit-muted">
									{ __(
										'Nothing yet.',
										'wpinterface-travel'
									) }
								</p>
							) : (
								<ul className="wpit-timeline">
									{ data.activity.map( ( entry, index ) => (
										<li key={ index }>
											<span>
												<a
													href={ bookingsLink( {
														booking:
															entry.booking_id,
													} ) }
												>
													{ entry.number }
												</a>{ ' ' }
												{ entry.message }
												<br />
												<span className="wpit-muted">
													{ humanTimeDiff(
														entry.created
													) }
												</span>
											</span>
										</li>
									) ) }
								</ul>
							) }
						</Card>
					</div>

					{ config.proUrl && (
						<p className="wpit-card wpit-card__body wpitravel-dashboard__pro">
							<strong>
								{ __(
									'WPInterface Travel Pro',
									'wpinterface-travel'
								) }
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

				<aside className="wpit-dash__side">
					<Card
						title={ __( 'Departures', 'wpinterface-travel' ) }
						actions={
							config.calendarUrl && (
								<a
									className="wpit-plus"
									href={ config.calendarUrl }
								>
									<span aria-hidden="true">+</span>
									<span className="screen-reader-text">
										{ __(
											'Open calendar',
											'wpinterface-travel'
										) }
									</span>
								</a>
							)
						}
					>
						<div className="wpit-card__body">
							{ fill !== null && (
								<p className="wpit-fill">
									<span className="wpit-muted">
										{ sprintf(
											/* translators: 1: percent, 2: seats booked, 3: all seats. */
											__(
												'%1$d%% filled, next 30 days (%2$d of %3$d seats)',
												'wpinterface-travel'
											),
											fill,
											data.fill.booked,
											data.fill.capacity
										) }
									</span>
									<Meter
										heat
										value={ data.fill.booked }
										max={ data.fill.capacity }
										label={ sprintf(
											/* translators: %d: percent. */
											__(
												'%d%% of seats booked',
												'wpinterface-travel'
											),
											fill
										) }
									/>
								</p>
							) }
							{ data.upcoming.length === 0 ? (
								<p className="wpit-muted">
									{ __(
										'No departures with travelers in the next 14 days.',
										'wpinterface-travel'
									) }
								</p>
							) : (
								Object.entries( days ).map(
									( [ day, list ] ) => (
										<div
											key={ day }
											className="wpit-agenda"
										>
											<h3
												className={
													day === config.today
														? 'is-today'
														: ''
												}
											>
												{ date( day, 'D j' ) }
											</h3>
											{ list.map( ( row ) => {
												const share = row.capacity
													? row.booked / row.capacity
													: 0;
												let state = 'is-open';

												if ( share >= 1 ) {
													state = 'is-full';
												} else if ( share >= 0.8 ) {
													state = 'is-hot';
												} else if ( row.capacity ) {
													state = 'is-ok';
												}

												return (
													<div
														key={ `${ row.trip.id }-${ row.time }` }
														className={ `wpit-agenda__slot ${ state }` }
													>
														<time>
															{ row.time || '—' }
														</time>
														<span>
															<b>
																{
																	row.trip
																		.title
																}
															</b>
															<small>
																{ row.capacity
																	? sprintf(
																			/* translators: 1: seats booked, 2: capacity. */
																			__(
																				'%1$d of %2$d seats',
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
															</small>
														</span>
													</div>
												);
											} ) }
										</div>
									)
								)
							) }
						</div>
					</Card>

					<Card title={ __( 'Needs you', 'wpinterface-travel' ) }>
						{ needs.length === 0 ? (
							<p className="wpit-card__body wpit-muted">
								{ __(
									'Nothing is waiting for you.',
									'wpinterface-travel'
								) }
							</p>
						) : (
							<ul className="wpit-todo">
								{ needs.map(
									( [ count, kind, label, url ] ) => (
										<li key={ label } className={ kind }>
											<a href={ url }>
												{ sprintf(
													label,
													count.toLocaleString()
												) }
											</a>
										</li>
									)
								) }
							</ul>
						) }
					</Card>

					{ data.due?.length > 0 && (
						<Card
							title={ __( 'Balances due', 'wpinterface-travel' ) }
							actions={
								<More
									href={ bookingsLink( {
										payment_status: 'unpaid',
									} ) }
									label={ __(
										'See all',
										'wpinterface-travel'
									) }
								/>
							}
						>
							<ul className="wpit-todo is-due">
								{ data.due.map( ( booking ) => (
									<li key={ booking.id }>
										<a
											href={ bookingsLink( {
												booking: booking.id,
											} ) }
										>
											{ booking.number }
											{ booking.customer.name &&
												` · ${
													booking.customer.name.split(
														' '
													)[ 0 ]
												}` }
										</a>
										<span className="wpit-num">
											{ money( booking.balance ) }
											<small>
												{ date( booking.date, 'M j' ) }
											</small>
										</span>
									</li>
								) ) }
							</ul>
						</Card>
					) }
				</aside>
			</div>
		</div>
	);
}
