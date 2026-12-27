/**
 * The trip details box: sections down the side (across the top on small
 * screens), a mark on each section that has its content, and a meter of
 * how complete the trip page is.
 */
import { __, sprintf } from '@wordpress/i18n';
import { useMemo, useRef, useState } from '@wordpress/element';
import { applyFilters } from '@wordpress/hooks';
import useTripMeta from './useTripMeta';
import OverviewTab from './tabs/OverviewTab';
import PricingTab from './tabs/PricingTab';
import DatesTab from './tabs/DatesTab';
import ItineraryTab from './tabs/ItineraryTab';
import IncludesTab from './tabs/IncludesTab';
import FaqsTab from './tabs/FaqsTab';
import FactsTab from './tabs/FactsTab';
import GalleryTab from './tabs/GalleryTab';
import MapTab from './tabs/MapTab';

const TABS = [
	{
		name: 'overview',
		title: __( 'Overview', 'wpinterface-travel' ),
		Component: OverviewTab,
	},
	{
		name: 'pricing',
		title: __( 'Pricing', 'wpinterface-travel' ),
		Component: PricingTab,
	},
	{
		name: 'dates',
		title: __( 'Dates', 'wpinterface-travel' ),
		Component: DatesTab,
	},
	{
		name: 'itinerary',
		title: __( 'Itinerary', 'wpinterface-travel' ),
		Component: ItineraryTab,
	},
	{
		name: 'includes',
		title: __( 'Included / Excluded', 'wpinterface-travel' ),
		Component: IncludesTab,
	},
	{
		name: 'faqs',
		title: __( 'FAQs', 'wpinterface-travel' ),
		Component: FaqsTab,
	},
	{
		name: 'facts',
		title: __( 'Facts', 'wpinterface-travel' ),
		Component: FactsTab,
	},
	{
		name: 'gallery',
		title: __( 'Gallery', 'wpinterface-travel' ),
		Component: GalleryTab,
	},
	{
		name: 'map',
		title: __( 'Map', 'wpinterface-travel' ),
		Component: MapTab,
	},
];

const filled = ( value ) =>
	Array.isArray( value )
		? value.length > 0
		: !! value &&
		  ( typeof value !== 'object' || Object.keys( value ).length > 0 );

/**
 * Whether a built-in section has its main content. Sections added by
 * add-ons are not judged.
 */
const DONE = {
	overview: ( meta ) => {
		const duration = meta._wpitravel_duration || {};
		return ( duration.days || 0 ) > 0 || ( duration.hours || 0 ) > 0;
	},
	pricing: ( meta ) =>
		!! meta._wpitravel_price_on_request ||
		( meta._wpitravel_pricing?.options || [] ).some( ( option ) =>
			( option.categories || [] ).some(
				( category ) => parseFloat( category.price ) > 0
			)
		),
	dates: ( meta ) => {
		const rules = meta._wpitravel_departure_rules || {};
		return filled( rules.fixed ) || filled( rules.recurring );
	},
	itinerary: ( meta ) => filled( meta._wpitravel_itinerary ),
	includes: ( meta ) =>
		filled( meta._wpitravel_includes ) ||
		filled( meta._wpitravel_excludes ),
	faqs: ( meta ) => filled( meta._wpitravel_faqs ),
	facts: ( meta ) => filled( meta._wpitravel_facts ),
	gallery: ( meta ) => filled( meta._wpitravel_gallery ),
	map: ( meta ) => {
		const map = meta._wpitravel_map || {};
		return ( map.lat || 0 ) !== 0 || ( map.lng || 0 ) !== 0;
	},
};

export default function TripEditor() {
	const [ meta, set ] = useTripMeta();
	const [ current, setCurrent ] = useState( 'overview' );
	const list = useRef();

	/**
	 * Lets add-ons add tabs ({ name, title, Component }). Each Component gets
	 * meta and set( key, value ) for its own registered trip meta.
	 */
	const tabs = useMemo(
		() =>
			applyFilters( 'wpitravel.tripEditor.tabs', TABS ).filter(
				( tab ) => tab && tab.name && tab.Component
			),
		[]
	);

	const active = tabs.find( ( tab ) => tab.name === current ) || tabs[ 0 ];
	const judged = tabs.filter( ( tab ) => DONE[ tab.name ] );
	const done = judged.filter( ( tab ) => DONE[ tab.name ]( meta ) );
	const percent = judged.length
		? Math.round( ( done.length / judged.length ) * 100 )
		: 0;
	const missing = judged.filter( ( tab ) => ! done.includes( tab ) );

	// Arrow keys move between the sections, as in any tab list.
	const onKeyDown = ( event ) => {
		const index = tabs.indexOf( active );
		const steps = {
			ArrowDown: 1,
			ArrowRight: 1,
			ArrowUp: -1,
			ArrowLeft: -1,
		};
		let next = null;

		if ( steps[ event.key ] ) {
			next =
				tabs[
					( index + steps[ event.key ] + tabs.length ) % tabs.length
				];
		} else if ( event.key === 'Home' ) {
			next = tabs[ 0 ];
		} else if ( event.key === 'End' ) {
			next = tabs[ tabs.length - 1 ];
		}

		if ( next ) {
			event.preventDefault();
			setCurrent( next.name );
			list.current
				?.querySelector( `#wpitravel-tab-${ next.name }` )
				?.focus();
		}
	};

	const { Component } = active;

	return (
		<div className="wpitravel-trip-editor">
			<div className="wpitravel-trip-editor__side">
				<div className="wpitravel-trip-editor__meter">
					<strong>
						{ sprintf(
							/* translators: %d: percent. */
							__(
								'Trip page %d%% complete',
								'wpinterface-travel'
							),
							percent
						) }
					</strong>
					<span
						className="wpitravel-trip-editor__bar"
						aria-hidden="true"
					>
						<span style={ { width: `${ percent }%` } } />
					</span>
					{ missing.length > 0 && (
						<span className="wpitravel-help">
							{ sprintf(
								/* translators: %s: names of sections. */
								__( 'Still empty: %s', 'wpinterface-travel' ),
								missing.map( ( tab ) => tab.title ).join( ', ' )
							) }
						</span>
					) }
				</div>
				{ /* eslint-disable-next-line jsx-a11y/interactive-supports-focus -- The tabs inside take the focus, one at a time. */ }
				<div
					className="wpitravel-trip-editor__tabs"
					role="tablist"
					aria-orientation="vertical"
					aria-label={ __( 'Trip details', 'wpinterface-travel' ) }
					ref={ list }
					onKeyDown={ onKeyDown }
				>
					{ tabs.map( ( tab ) => {
						const selected = tab === active;
						const state = DONE[ tab.name ]
							? DONE[ tab.name ]( meta )
							: null;

						return (
							<button
								key={ tab.name }
								type="button"
								role="tab"
								id={ `wpitravel-tab-${ tab.name }` }
								aria-selected={ selected }
								aria-controls="wpitravel-trip-panel"
								tabIndex={ selected ? 0 : -1 }
								onClick={ () => setCurrent( tab.name ) }
							>
								{ tab.title }
								{ state !== null && (
									<span
										className={ `wpitravel-trip-editor__mark${
											state ? ' is-done' : ''
										}` }
									>
										<span className="screen-reader-text">
											{ state
												? __(
														'(has content)',
														'wpinterface-travel'
												  )
												: __(
														'(empty)',
														'wpinterface-travel'
												  ) }
										</span>
									</span>
								) }
							</button>
						);
					} ) }
				</div>
			</div>
			<div
				className="wpitravel-trip-editor__panel"
				role="tabpanel"
				id="wpitravel-trip-panel"
				aria-labelledby={ `wpitravel-tab-${ active.name }` }
				tabIndex={ 0 }
			>
				<Component meta={ meta } set={ set } />
			</div>
		</div>
	);
}
