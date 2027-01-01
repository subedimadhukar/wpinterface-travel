<?php
/**
 * Reports REST endpoint.
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Rest;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WPInterface\Travel\Booking\BookingSearch;
use WPInterface\Travel\Departures\Schedule;
use WPInterface\Travel\Enquiries\Enquiries;
use WPInterface\Travel\Reports\Reports;
use WPInterface\Travel\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * GET /reports/summary?period=30d (or from/to) for the Travel dashboard.
 */
final class ReportsController extends Controller {

	/**
	 * Registers routes.
	 */
	public function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/reports/summary',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'summary' ),
				'permission_callback' => $this->require_capability( Capabilities::VIEW_REPORTS ),
				'args'                => array(
					'period' => array(
						'type'    => 'string',
						'enum'    => Reports::PERIODS,
						'default' => '30d',
					),
					'from'   => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'pattern'           => '^(\d{4}-\d{2}-\d{2})?$',
						'default'           => '',
					),
					'to'     => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
						'pattern'           => '^(\d{4}-\d{2}-\d{2})?$',
						'default'           => '',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/reports/calendar',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'calendar' ),
				'permission_callback' => $this->require_capability( Capabilities::VIEW_BOOKINGS ),
				'args'                => array(
					'from' => array(
						'type'              => 'string',
						'format'            => 'date',
						'sanitize_callback' => 'sanitize_text_field',
						'required'          => true,
					),
					'to'   => array(
						'type'              => 'string',
						'format'            => 'date',
						'sanitize_callback' => 'sanitize_text_field',
						'required'          => true,
					),
				),
			)
		);
	}

	/**
	 * Departures of all trips in a range of up to 45 days.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function calendar( WP_REST_Request $request ) {
		$from = (string) $request['from'];
		$to   = (string) $request['to'];

		// Real calendar dates only: 2026-02-31 would otherwise throw further on.
		if ( '' === Schedule::date( $from ) || '' === Schedule::date( $to ) || $from > $to || ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS > 45 ) {
			return new WP_Error( 'wpitravel_invalid_range', __( 'Choose a date range of up to 45 days.', 'wpinterface-travel' ), array( 'status' => 400 ) );
		}

		return new WP_REST_Response(
			array(
				'from'  => $from,
				'to'    => $to,
				'today' => current_time( 'Y-m-d' ),
				'items' => Reports::calendar( $from, $to ),
			)
		);
	}

	/**
	 * Dashboard figures.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function summary( WP_REST_Request $request ) {
		$from = (string) $request['from'];
		$to   = (string) $request['to'];

		if ( '' === $from || '' === $to ) {
			list( $from, $to ) = Reports::range( (string) $request['period'] );
		}

		if ( '' === Schedule::date( $from ) || '' === Schedule::date( $to ) || $from > $to || ( strtotime( $to ) - strtotime( $from ) ) / DAY_IN_SECONDS > 731 ) {
			return new WP_Error( 'wpitravel_invalid_range', __( 'Choose a date range of up to two years.', 'wpinterface-travel' ), array( 'status' => 400 ) );
		}

		$staff     = current_user_can( Capabilities::VIEW_BOOKINGS );
		$recent    = $staff ? BookingSearch::run( array( 'per_page' => 6 ) )['items'] : array();
		$enquiries = current_user_can( Capabilities::MANAGE_ENQUIRIES ) ? new Enquiries() : null;

		return new WP_REST_Response(
			Reports::summary( $from, $to ) + array(
				'previous'  => Reports::previous( $from, $to ),
				'fill'      => Reports::fill(),
				'attention' => Reports::attention() + array(
					'enquiries' => $enquiries ? $enquiries->count_new() : 0,
				),
				'mix'       => Reports::mix( $from, $to ),
				'upcoming'  => Reports::upcoming(),
				'activity'  => $staff ? Reports::activity() : array(),
				'recent'    => $recent,
				'waiting'   => $staff ? BookingSearch::run(
					array(
						'status'   => 'pending',
						'per_page' => 4,
					)
				)['items'] : array(),
				'due'       => $staff ? Reports::due() : array(),
				'messages'  => $enquiries ? array_map(
					static fn( array $row ): array => array(
						'id'      => $row['id'],
						'name'    => $row['name'],
						'message' => wp_html_excerpt( (string) $row['message'], 160, '…' ),
						'trip'    => $row['trip_title'],
						'status'  => $row['status'],
						'created' => $row['created'],
					),
					$enquiries->paginate( '', '', 1, 3 )['items']
				) : array(),
			)
		);
	}
}
