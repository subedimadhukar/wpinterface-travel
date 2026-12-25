<?php
/**
 * Sales reports.
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Reports;

use DateTimeImmutable;
use DateTimeZone;
use WPInterface\Travel\Booking\BookingRepository;
use WPInterface\Travel\Booking\BookingSearch;
use WPInterface\Travel\Content\PostTypes;
use WPInterface\Travel\Departures\Availability;
use WPInterface\Travel\Install\Schema;
use WPInterface\Travel\Support\Currencies;
use WPInterface\Travel\Support\Money;

defined( 'ABSPATH' ) || exit;

/**
 * Figures for the Travel dashboard, in the site's timezone:
 *
 * - Revenue: money received minus refunds, by the day it was received.
 * - Bookings and booking value: bookings made in the period, not counting
 *   cancelled or failed ones.
 *
 * Amounts in another currency than the site's (after a currency change)
 * are left out of revenue totals; `other_currencies` reports them.
 */
final class Reports {

	public const PERIODS = array( '7d', '30d', '90d', '12m' );

	/**
	 * Date range of a period, ending today (site time).
	 *
	 * @param string $period Period key.
	 * @return array{0: string, 1: string} From and to (Y-m-d).
	 */
	public static function range( string $period ): array {
		$today = new DateTimeImmutable( 'now', wp_timezone() );
		$days  = array(
			'7d'  => 6,
			'30d' => 29,
			'90d' => 89,
		);

		$from = '12m' === $period
			? $today->modify( 'first day of this month' )->modify( '-11 months' )
			: $today->modify( '-' . ( $days[ $period ] ?? 29 ) . ' days' );

		return array( $from->format( 'Y-m-d' ), $today->format( 'Y-m-d' ) );
	}

	/**
	 * Everything the dashboard shows for a date range.
	 *
	 * @param string $from From (Y-m-d, site time).
	 * @param string $to   To (Y-m-d, site time, inclusive).
	 * @return array<string, mixed>
	 */
	public static function summary( string $from, string $to ): array {
		$currency = (string) wpitravel()->options()->get( 'currency.code', 'USD' );
		$decimals = Currencies::decimals( $currency );
		$monthly  = ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS > 92;
		$series   = self::empty_series( $from, $to, $monthly );
		$revenue  = 0;
		$others   = array();

		foreach ( self::payments( $from, $to ) as $row ) {
			$minor = Money::to_minor( (string) $row['amount'], Currencies::decimals( (string) $row['currency'] ) ) * ( 'refund' === $row['payment_type'] ? -1 : 1 );

			if ( $row['currency'] !== $currency ) {
				$others[ $row['currency'] ] = true;
				continue;
			}

			$bucket = self::bucket( self::site_date( (string) $row['created'] ), $monthly );

			if ( isset( $series[ $bucket ] ) ) {
				$series[ $bucket ]['revenue'] += $minor;
			}

			$revenue += $minor;
		}

		$bookings = 0;
		$pax      = 0;
		$value    = 0;
		$trips    = array();

		foreach ( self::bookings( $from, $to ) as $row ) {
			$bucket = self::bucket( self::site_date( (string) $row['created'] ), $monthly );
			$minor  = $row['currency'] === $currency ? Money::to_minor( (string) $row['total'], $decimals ) : 0;
			$trip   = (int) $row['trip_id'];

			if ( isset( $series[ $bucket ] ) ) {
				++$series[ $bucket ]['bookings'];
			}

			++$bookings;
			$pax   += (int) $row['pax'];
			$value += $minor;

			$trips[ $trip ] = $trips[ $trip ] ?? array(
				'bookings' => 0,
				'pax'      => 0,
				'value'    => 0,
			);
			++$trips[ $trip ]['bookings'];
			$trips[ $trip ]['pax']   += (int) $row['pax'];
			$trips[ $trip ]['value'] += $minor;
		}

		uasort( $trips, static fn( array $a, array $b ): int => array( $b['value'], $b['bookings'] ) <=> array( $a['value'], $a['bookings'] ) );

		$top = array();

		foreach ( array_slice( $trips, 0, 5, true ) as $trip_id => $row ) {
			$top[] = array(
				'id'       => $trip_id,
				'title'    => html_entity_decode( get_the_title( $trip_id ), ENT_QUOTES, 'UTF-8' ),
				'bookings' => $row['bookings'],
				'pax'      => $row['pax'],
				'value'    => Money::from_minor( $row['value'], $decimals ),
			);
		}

		return array(
			'from'             => $from,
			'to'               => $to,
			'interval'         => $monthly ? 'month' : 'day',
			'currency'         => $currency,
			'revenue'          => Money::from_minor( $revenue, $decimals ),
			'bookings'         => $bookings,
			'pax'              => $pax,
			'booking_value'    => Money::from_minor( $value, $decimals ),
			'average_value'    => Money::from_minor( $bookings > 0 ? intdiv( $value, $bookings ) : 0, $decimals ),
			'series'           => array_values(
				array_map(
					static fn( array $point ): array => array(
						'date'     => $point['date'],
						'revenue'  => Money::from_minor( $point['revenue'], $decimals ),
						'bookings' => $point['bookings'],
					),
					$series
				)
			),
			'top_trips'        => $top,
			'other_currencies' => array_keys( $others ),
		);
	}

	/**
	 * Totals of the period of the same length right before a range, to
	 * compare with.
	 *
	 * @param string $from From (Y-m-d).
	 * @param string $to   To (Y-m-d, inclusive).
	 * @return array{from: string, to: string, revenue: string, bookings: int, pax: int, booking_value: string}
	 */
	public static function previous( string $from, string $to ): array {
		$days     = (int) round( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS ) + 1;
		$prev_to  = gmdate( 'Y-m-d', (int) strtotime( $from . ' -1 day' ) );
		$prev     = gmdate( 'Y-m-d', (int) strtotime( $prev_to . ' -' . ( $days - 1 ) . ' days' ) );
		$currency = (string) wpitravel()->options()->get( 'currency.code', 'USD' );
		$decimals = Currencies::decimals( $currency );
		$revenue  = 0;
		$bookings = 0;
		$pax      = 0;
		$value    = 0;

		foreach ( self::payments( $prev, $prev_to ) as $row ) {
			if ( $row['currency'] === $currency ) {
				$revenue += Money::to_minor( (string) $row['amount'], $decimals ) * ( 'refund' === $row['payment_type'] ? -1 : 1 );
			}
		}

		foreach ( self::bookings( $prev, $prev_to ) as $row ) {
			++$bookings;
			$pax   += (int) $row['pax'];
			$value += $row['currency'] === $currency ? Money::to_minor( (string) $row['total'], $decimals ) : 0;
		}

		return array(
			'from'          => $prev,
			'to'            => $prev_to,
			'revenue'       => Money::from_minor( $revenue, $decimals ),
			'bookings'      => $bookings,
			'pax'           => $pax,
			'booking_value' => Money::from_minor( $value, $decimals ),
		);
	}

	/**
	 * Bookings of a range by trip type, and travelers by country with the
	 * change against the period of the same length before it.
	 *
	 * @param string $from From (Y-m-d, site time).
	 * @param string $to   To (Y-m-d, site time, inclusive).
	 * @return array{by_type: list<array{name: string, bookings: int}>, by_country: list<array{country: string, pax: int, before: int}>}
	 */
	public static function mix( string $from, string $to ): array {
		$trips = array();

		foreach ( self::bookings( $from, $to ) as $row ) {
			$trip           = (int) $row['trip_id'];
			$trips[ $trip ] = ( $trips[ $trip ] ?? 0 ) + 1;
		}

		$types = array();
		$named = array();

		// One query fills the term cache for every trip.
		update_object_term_cache( array_keys( $trips ), PostTypes::TRIP );

		foreach ( array_keys( $trips ) as $trip ) {
			$terms = get_the_terms( $trip, PostTypes::TRIP_TYPE );

			// A trip with several types counts under its first one.
			if ( is_array( $terms ) && $terms ) {
				$named[ $trip ] = html_entity_decode( $terms[0]->name, ENT_QUOTES, 'UTF-8' );
			}
		}

		foreach ( $trips as $trip => $count ) {
			$name           = $named[ $trip ] ?? __( 'Other', 'wpinterface-travel' );
			$types[ $name ] = ( $types[ $name ] ?? 0 ) + $count;
		}

		arsort( $types );

		$by_type = array();

		foreach ( array_slice( $types, 0, 5, true ) as $name => $count ) {
			$by_type[] = array(
				'name'     => (string) $name,
				'bookings' => $count,
			);
		}

		$days    = (int) round( ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS ) + 1;
		$prev_to = gmdate( 'Y-m-d', (int) strtotime( $from . ' -1 day' ) );
		$prev    = gmdate( 'Y-m-d', (int) strtotime( $prev_to . ' -' . ( $days - 1 ) . ' days' ) );
		$now     = self::countries( $from, $to );
		$before  = self::countries( $prev, $prev_to );
		$country = array();

		foreach ( array_slice( $now, 0, 5, true ) as $code => $pax ) {
			$country[] = array(
				'country' => (string) $code,
				'pax'     => $pax,
				'before'  => $before[ $code ] ?? 0,
			);
		}

		return array(
			'by_type'    => $by_type,
			'by_country' => $country,
		);
	}

	/**
	 * Open bookings with money still to pay, soonest departure first.
	 *
	 * @param int $limit Rows.
	 * @return list<array<string, mixed>>
	 */
	public static function due( int $limit = 4 ): array {
		global $wpdb;

		$repository = new BookingRepository();
		$ids        = (array) $wpdb->get_col( $wpdb->prepare( "SELECT id FROM %i WHERE status IN ('pending','confirmed') AND payment_status IN ('unpaid','partial') AND start_date >= %s ORDER BY start_date ASC, id ASC LIMIT %d", Schema::table( 'bookings' ), current_time( 'Y-m-d' ), $limit ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
		$rows       = array();

		foreach ( $ids as $id ) {
			$booking = $repository->find( (int) $id );

			if ( $booking ) {
				$rows[] = BookingSearch::summary( $booking, $repository->customer( $booking ) );
			}
		}

		return $rows;
	}

	/**
	 * Travelers per customer country for bookings made in a range.
	 *
	 * @param string $from From (site date).
	 * @param string $to   To (site date).
	 * @return array<string, int> Country code => travelers, most first.
	 */
	private static function countries( string $from, string $to ): array {
		global $wpdb;

		list( $start, $end ) = self::utc_bounds( $from, $to );
		$released            = BookingRepository::RELEASED_STATUSES;
		$rows                = (array) $wpdb->get_results( $wpdb->prepare( "SELECT c.country, SUM(b.pax) AS pax FROM %i b INNER JOIN %i c ON c.id = b.customer_id WHERE b.created >= %s AND b.created < %s AND b.status NOT IN (%s, %s) AND c.country <> '' GROUP BY c.country ORDER BY pax DESC LIMIT 20", Schema::table( 'bookings' ), Schema::table( 'customers' ), $start, $end, $released[0], $released[1] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom tables.
		$out                 = array();

		foreach ( $rows as $row ) {
			$out[ (string) $row['country'] ] = (int) $row['pax'];
		}

		return $out;
	}

	/**
	 * How full the departures of the next days are: seats booked out of
	 * the seats of departures that have a limit.
	 *
	 * @param int $days Days ahead.
	 * @return array{booked: int, capacity: int, departures: int}
	 */
	public static function fill( int $days = 30 ): array {
		$cached = get_transient( 'wpitravel_fill_' . $days );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$today = current_time( 'Y-m-d' );
		$fill  = array(
			'booked'     => 0,
			'capacity'   => 0,
			'departures' => 0,
		);

		// Seat limits often come from the trip's schedule, not the departure
		// row, so this reads the same list as the calendar.
		foreach ( self::calendar( $today, gmdate( 'Y-m-d', (int) strtotime( $today . ' +' . $days . ' days' ) ) ) as $item ) {
			if ( null === $item['capacity'] || $item['capacity'] <= 0 || in_array( $item['status'], array( 'cancelled', 'closed' ), true ) ) {
				continue;
			}

			$fill['booked']   += min( $item['booked'], $item['capacity'] );
			$fill['capacity'] += $item['capacity'];
			++$fill['departures'];
		}

		// Walking every trip's schedule is the costly part of the dashboard.
		set_transient( 'wpitravel_fill_' . $days, $fill, 5 * MINUTE_IN_SECONDS );

		return $fill;
	}

	/**
	 * The latest entries of all bookings' histories.
	 *
	 * @param int $limit How many.
	 * @return list<array{booking_id: int, number: string, event: string, message: string, created: string}>
	 */
	public static function activity( int $limit = 6 ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT booking_id, event, message, created FROM %i ORDER BY id DESC LIMIT %d', Schema::table( 'booking_log' ), max( 1, min( 20, $limit ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.

		return array_map(
			static fn( array $row ): array => array(
				'booking_id' => (int) $row['booking_id'],
				'number'     => BookingRepository::number( (int) $row['booking_id'] ),
				'event'      => (string) $row['event'],
				'message'    => (string) $row['message'],
				'created'    => mysql_to_rfc3339( (string) $row['created'] ) . 'Z',
			),
			(array) $rows
		);
	}

	/**
	 * Every trip's departures in a date range, for the calendar: dates
	 * from the schedules and dates that have bookings.
	 *
	 * @param string $from From (Y-m-d).
	 * @param string $to   To (Y-m-d, inclusive).
	 * @return list<array<string, mixed>>
	 */
	public static function calendar( string $from, string $to ): array {
		$trips = get_posts(
			array(
				'post_type'      => PostTypes::TRIP,
				'post_status'    => array( 'publish', 'private', 'future' ),
				'posts_per_page' => 300, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- One calendar of all trips; agencies have hundreds at most.
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);

		$availability = new Availability();
		$items        = array();

		foreach ( $trips as $trip ) {
			$title = html_entity_decode( get_the_title( $trip ), ENT_QUOTES, 'UTF-8' );

			foreach ( $availability->for_trip( (int) $trip->ID, $from, $to, true ) as $slot ) {
				// Past dates nobody booked say nothing.
				if ( in_array( $slot['status'], array( 'unscheduled', 'past' ), true ) && 0 === (int) $slot['seats_booked'] ) {
					continue;
				}

				$items[] = array(
					'trip_id'      => (int) $trip->ID,
					'title'        => $title,
					'date'         => (string) $slot['date'],
					'end_date'     => (string) $slot['end_date'],
					'time'         => (string) $slot['time'],
					'departure_id' => (int) $slot['departure_id'],
					'capacity'     => null === $slot['capacity'] ? null : (int) $slot['capacity'],
					'booked'       => (int) $slot['seats_booked'],
					'held'         => (int) $slot['seats_held'],
					'left'         => null === $slot['seats_left'] ? null : (int) $slot['seats_left'],
					'status'       => (string) $slot['status'],
					'private'      => (bool) $slot['private'],
				);
			}
		}

		usort( $items, static fn( array $a, array $b ): int => array( $a['date'], $a['time'], $a['title'] ) <=> array( $b['date'], $b['time'], $b['title'] ) );

		return $items;
	}

	/**
	 * Departures in the next days that have travelers.
	 *
	 * @param int $days Days ahead.
	 * @return list<array<string, mixed>>
	 */
	public static function upcoming( int $days = 14 ): array {
		global $wpdb;

		$today = current_time( 'Y-m-d' );
		$until = gmdate( 'Y-m-d', (int) strtotime( $today . ' +' . $days . ' days' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE start_date BETWEEN %s AND %s AND seats_booked > 0 ORDER BY start_date, start_time LIMIT 8', Schema::table( 'departures' ), $today, $until ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.

		return array_map(
			static fn( array $row ): array => array(
				'trip'     => array(
					'id'    => (int) $row['trip_id'],
					'title' => html_entity_decode( get_the_title( (int) $row['trip_id'] ), ENT_QUOTES, 'UTF-8' ),
				),
				'date'     => (string) $row['start_date'],
				'time'     => (string) $row['start_time'],
				'booked'   => (int) $row['seats_booked'],
				'capacity' => null === $row['capacity'] ? null : (int) $row['capacity'],
				'status'   => (string) $row['status'],
			),
			(array) $rows
		);
	}

	/**
	 * Bookings that need staff: awaiting confirmation, cancellation
	 * requests, and unpaid balances on trips leaving within a week.
	 *
	 * @return array<string, int>
	 */
	public static function attention(): array {
		global $wpdb;

		$counts = BookingSearch::status_counts();
		$today  = current_time( 'Y-m-d' );
		$week   = gmdate( 'Y-m-d', (int) strtotime( $today . ' +7 days' ) );
		$unpaid = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status IN ('pending','confirmed') AND payment_status IN ('unpaid','partial') AND start_date BETWEEN %s AND %s", Schema::table( 'bookings' ), $today, $week ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.

		return array(
			'pending'          => $counts['pending'],
			'cancel_requested' => $counts['cancel_requested'],
			'unpaid_soon'      => $unpaid,
		);
	}

	/**
	 * Completed payments and refunds received in the range.
	 *
	 * @param string $from From (site date).
	 * @param string $to   To (site date).
	 * @return list<array<string, mixed>>
	 */
	private static function payments( string $from, string $to ): array {
		global $wpdb;

		list( $start, $end ) = self::utc_bounds( $from, $to );

		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT amount, currency, payment_type, created FROM %i WHERE status = 'completed' AND created >= %s AND created < %s", Schema::table( 'payments' ), $start, $end ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
	}

	/**
	 * Bookings made in the range, without cancelled and failed ones.
	 *
	 * @param string $from From (site date).
	 * @param string $to   To (site date).
	 * @return list<array<string, mixed>>
	 */
	private static function bookings( string $from, string $to ): array {
		global $wpdb;

		list( $start, $end ) = self::utc_bounds( $from, $to );
		$released            = BookingRepository::RELEASED_STATUSES;

		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT trip_id, pax, total, currency, created FROM %i WHERE created >= %s AND created < %s AND status NOT IN (%s, %s)', Schema::table( 'bookings' ), $start, $end, $released[0], $released[1] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Custom table.
	}

	/**
	 * UTC datetimes for the start of $from and the end of $to in site time.
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 * @return array{0: string, 1: string}
	 */
	private static function utc_bounds( string $from, string $to ): array {
		$utc   = new DateTimeZone( 'UTC' );
		$start = new DateTimeImmutable( $from . ' 00:00:00', wp_timezone() );
		$end   = ( new DateTimeImmutable( $to . ' 00:00:00', wp_timezone() ) )->modify( '+1 day' );

		return array( $start->setTimezone( $utc )->format( 'Y-m-d H:i:s' ), $end->setTimezone( $utc )->format( 'Y-m-d H:i:s' ) );
	}

	/**
	 * Site date of a stored UTC datetime.
	 *
	 * @param string $utc Y-m-d H:i:s in UTC.
	 */
	private static function site_date( string $utc ): string {
		return ( new DateTimeImmutable( $utc, new DateTimeZone( 'UTC' ) ) )->setTimezone( wp_timezone() )->format( 'Y-m-d' );
	}

	/**
	 * Series key of a date.
	 *
	 * @param string $date    Y-m-d.
	 * @param bool   $monthly Monthly buckets.
	 */
	private static function bucket( string $date, bool $monthly ): string {
		return $monthly ? substr( $date, 0, 7 ) : $date;
	}

	/**
	 * Zero-filled series, so days without sales still show.
	 *
	 * @param string $from    From.
	 * @param string $to      To.
	 * @param bool   $monthly Monthly buckets.
	 * @return array<string, array{date: string, revenue: int, bookings: int}>
	 */
	private static function empty_series( string $from, string $to, bool $monthly ): array {
		$series = array();
		$date   = new DateTimeImmutable( $monthly ? substr( $from, 0, 7 ) . '-01' : $from );
		$end    = new DateTimeImmutable( $to );

		$guard = 0;

		while ( $date <= $end && $guard++ < 400 ) {
			$key            = self::bucket( $date->format( 'Y-m-d' ), $monthly );
			$series[ $key ] = array(
				'date'     => $key,
				'revenue'  => 0,
				'bookings' => 0,
			);
			$date           = $date->modify( $monthly ? '+1 month' : '+1 day' );
		}

		return $series;
	}
}
