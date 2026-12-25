/**
 * Small parts shared by the Travel admin screens. Their styles are in
 * admin-shell/style.scss, which every Travel screen loads.
 */
import { __, sprintf } from '@wordpress/i18n';

/**
 * Colour of a booking or payment status.
 *
 * @param {string} status Status key.
 */
export const tone = ( status ) =>
	( {
		pending: 'warn',
		cancel_requested: 'bad',
		confirmed: 'ok',
		completed: '',
		cancelled: '',
		failed: 'bad',
		unpaid: 'warn',
		partial: 'info',
		paid: 'ok',
		refunded: '',
		partially_refunded: '',
		open: 'ok',
		sold_out: 'bad',
		closed: '',
	} )[ status ] ?? '';

export function Pill( { status, tone: forced, children } ) {
	const kind = forced ?? tone( status );

	return (
		<span className={ `wpit-pill${ kind ? ` is-${ kind }` : '' }` }>
			{ children }
		</span>
	);
}

/**
 * A bar for "this much of that": seats booked, money paid.
 *
 * @param {Object}  props
 * @param {number}  props.value Amount so far.
 * @param {number}  props.max   Whole.
 * @param {string}  props.label What it says to a screen reader.
 * @param {boolean} props.heat  Turn amber at 80% and red when full (seats).
 */
export function Meter( { value, max, label, heat = false } ) {
	const share = max > 0 ? Math.min( 1, value / max ) : 0;
	let state = '';

	if ( heat && share >= 1 ) {
		state = ' is-full';
	} else if ( heat && share >= 0.8 ) {
		state = ' is-hot';
	}

	return (
		<span
			className={ `wpit-meter${ state }` }
			role="img"
			aria-label={ label }
		>
			<span style={ { width: `${ Math.round( share * 100 ) }%` } } />
		</span>
	);
}

/**
 * A tiny trend line. Decoration: the number next to it says the same.
 *
 * @param {Object}   props
 * @param {number[]} props.points Values, oldest first.
 */
export function Sparkline( { points } ) {
	if ( ! points || points.length < 2 ) {
		return null;
	}

	const width = 112;
	const height = 40;
	const max = Math.max( ...points );
	const min = Math.min( ...points );
	const xy = points.map( ( point, index ) => [
		2 + ( index * ( width - 4 ) ) / ( points.length - 1 ),
		height - 4 - ( ( point - min ) / ( max - min || 1 ) ) * ( height - 8 ),
	] );
	// A smooth curve through the points (Catmull-Rom as Bézier segments).
	const at = ( index ) =>
		xy[ Math.max( 0, Math.min( xy.length - 1, index ) ) ];
	const line = xy.reduce( ( path, [ x, y ], index ) => {
		if ( ! index ) {
			return `M${ x.toFixed( 1 ) } ${ y.toFixed( 1 ) }`;
		}

		const [ x0, y0 ] = at( index - 2 );
		const [ x1, y1 ] = at( index - 1 );
		const [ x3, y3 ] = at( index + 1 );
		const c = [
			x1 + ( x - x0 ) / 6,
			y1 + ( y - y0 ) / 6,
			x - ( x3 - x1 ) / 6,
			y - ( y3 - y1 ) / 6,
		].map( ( n ) => n.toFixed( 1 ) );

		return `${ path } C${ c.join( ' ' ) } ${ x.toFixed( 1 ) } ${ y.toFixed(
			1
		) }`;
	}, '' );

	return (
		<svg
			className="wpit-spark"
			width={ width }
			height={ height }
			viewBox={ `0 0 ${ width } ${ height }` }
			aria-hidden="true"
			focusable="false"
		>
			<path
				d={ line }
				fill="none"
				stroke="currentColor"
				strokeWidth="2.4"
				strokeLinecap="round"
				strokeLinejoin="round"
			/>
		</svg>
	);
}

/**
 * Change against the period before, in words a screen reader can say.
 *
 * @param {number} now    This period.
 * @param {number} before The period before.
 * @return {{text: string, direction: string}|null} Null when there is nothing to compare with.
 */
export const change = ( now, before ) => {
	if ( ! before || before <= 0 ) {
		return null;
	}

	const percent = Math.round( ( ( now - before ) / before ) * 100 );

	if ( percent === 0 ) {
		return {
			text: __( 'Same as before', 'wpinterface-travel' ),
			direction: '',
		};
	}

	return {
		text:
			percent > 0
				? /* translators: %d: percent. */
				  sprintf( __( 'Up %d%%', 'wpinterface-travel' ), percent )
				: /* translators: %d: percent. */
				  sprintf( __( 'Down %d%%', 'wpinterface-travel' ), -percent ),
		direction: percent > 0 ? 'up' : 'down',
	};
};

export function Stat( { label, value, delta, note, points } ) {
	return (
		<div
			className={ `wpit-card wpit-stat${
				delta?.direction ? ` is-${ delta.direction }` : ''
			}` }
		>
			<span className="wpit-stat__label">{ label }</span>
			<Sparkline points={ points } />
			<span className="wpit-stat__value">{ value }</span>
			<span className="wpit-stat__delta">
				<span>{ note }</span>
				{ delta && <b>{ delta.text }</b> }
			</span>
		</div>
	);
}

export function Card( { title, hint, actions, children, className = '' } ) {
	return (
		<section className={ `wpit-card ${ className }` }>
			{ title && (
				<header className="wpit-card__head">
					<h2>{ title }</h2>
					{ hint && <span className="wpit-muted">{ hint }</span> }
					{ actions && <span>{ actions }</span> }
				</header>
			) }
			{ children }
		</section>
	);
}

/**
 * Initials of a name, for the round badge next to it.
 *
 * @param {string} name Name.
 */
export const initials = ( name ) =>
	( name || '' )
		.trim()
		.split( /\s+/ )
		.slice( 0, 2 )
		.map( ( part ) => part.charAt( 0 ) )
		.join( '' ) || '?';
