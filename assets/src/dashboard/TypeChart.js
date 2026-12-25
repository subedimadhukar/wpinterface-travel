/**
 * Bookings by trip type: thin bars on a scale, with a legend that holds
 * the numbers (the bars are decoration for the legend).
 */
const COLORS = [ '#1677ff', '#ef4444', '#a855f7', '#f59e0b', '#22c55e' ];

export default function TypeChart( { rows } ) {
	const most = Math.max( 1, ...rows.map( ( row ) => row.bookings ) );
	const step = Math.max( 1, Math.ceil( most / 4 ) );
	const top = step * 4;
	const ticks = [ 4, 3, 2, 1, 0 ].map( ( n ) => n * step );

	return (
		<div className="wpit-types">
			<div className="wpit-types__chart" aria-hidden="true">
				{ ticks.map( ( tick ) => (
					<span
						key={ tick }
						className="wpit-types__tick"
						style={ { bottom: `${ ( tick / top ) * 100 }%` } }
					>
						{ tick }
					</span>
				) ) }
				<span className="wpit-types__bars">
					{ rows.map( ( row, index ) => (
						<i
							key={ row.name }
							style={ {
								height: `${ ( row.bookings / top ) * 100 }%`,
								background: COLORS[ index % COLORS.length ],
							} }
						/>
					) ) }
				</span>
			</div>
			<ul className="wpit-types__legend">
				{ rows.map( ( row, index ) => (
					<li
						key={ row.name }
						style={ { '--c': COLORS[ index % COLORS.length ] } }
					>
						<span>{ row.name }</span>
						<b className="wpit-num">{ row.bookings }</b>
					</li>
				) ) }
			</ul>
		</div>
	);
}
