<?php
/**
 * The admin frame, the dashboard's new figures and the calendar.
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPInterface\Travel\Admin\Shell;
use WPInterface\Travel\Booking\BookingRepository;
use WPInterface\Travel\Content\PostTypes;
use WPInterface\Travel\Reports\Reports;

/**
 * Covers Shell, Reports::previous/fill/activity/calendar and their routes.
 */
class AdminRevampTest extends WP_UnitTestCase {

	use BookingFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_booking();
		delete_transient( 'wpitravel_fill_30' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function tear_down(): void {
		unset( $GLOBALS['current_screen'], $GLOBALS['submenu'], $GLOBALS['plugin_page'], $GLOBALS['taxnow'] );
		parent::tear_down();
	}

	/**
	 * A calendar request.
	 *
	 * @param string $from From.
	 * @param string $to   To.
	 */
	private function calendar( string $from, string $to ): \WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/wpinterface-travel/v1/reports/calendar' );
		$request->set_query_params(
			array(
				'from' => $from,
				'to'   => $to,
			)
		);

		return rest_do_request( $request );
	}

	public function test_calendar_lists_departures_with_seats(): void {
		$this->assertSame( 201, $this->book( $this->hold( array( 'adult' => 3 ) ) )->get_status() );

		$response = $this->calendar( '2030-04-20', '2030-05-20' );
		$this->assertSame( 200, $response->get_status() );

		$items = $response->get_data()['items'];
		$this->assertCount( 1, $items );
		$this->assertSame( $this->trip, $items[0]['trip_id'] );
		$this->assertSame( 'Lake Trek', $items[0]['title'] );
		$this->assertSame( '2030-05-01', $items[0]['date'] );
		$this->assertSame( 10, $items[0]['capacity'] );
		$this->assertSame( 3, $items[0]['booked'] );
		$this->assertSame( 7, $items[0]['left'] );
	}

	public function test_calendar_leaves_out_drafts_and_checks_range_and_rights(): void {
		wp_update_post(
			array(
				'ID'          => $this->trip,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( array(), $this->calendar( '2030-04-20', '2030-05-20' )->get_data()['items'] );

		$this->assertSame( 400, $this->calendar( '2030-01-01', '2030-06-01' )->get_status(), 'At most 45 days.' );
		$this->assertSame( 400, $this->calendar( '2030-05-20', '2030-05-01' )->get_status(), 'From before to.' );
		$this->assertSame( 400, $this->calendar( 'tomorrow', '2030-05-02' )->get_status(), 'Dates only.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$this->assertSame( 403, $this->calendar( '2030-04-20', '2030-05-20' )->get_status() );
	}

	public function test_summary_compares_with_the_period_before_and_lists_activity(): void {
		$response = $this->book( $this->hold() );
		$booking  = ( new BookingRepository() )->find_by_key( $response->get_data()['booking_key'] );

		$data = $this->api( 'GET', '/reports/summary' )->get_data();

		$this->assertSame( 1, $data['bookings'] );
		$this->assertSame( 0, $data['previous']['bookings'] );
		$this->assertSame( '0.00', $data['previous']['revenue'] );
		$this->assertLessThan( $data['from'], $data['previous']['to'], 'The period before ends before this one starts.' );
		$this->assertArrayHasKey( 'enquiries', $data['attention'] );
		$this->assertNotEmpty( $data['activity'] );
		$this->assertSame( $booking['number'], $data['activity'][0]['number'] );
		$this->assertSame( (int) $booking['id'], $data['activity'][0]['booking_id'] );
	}

	public function test_previous_period_has_the_same_length(): void {
		$previous = Reports::previous( '2030-03-01', '2030-03-30' );

		$this->assertSame( '2030-01-30', $previous['from'] );
		$this->assertSame( '2030-02-28', $previous['to'] );
	}

	public function test_fill_counts_seats_of_the_next_days_and_is_cached(): void {
		update_post_meta(
			$this->trip,
			\WPInterface\Travel\Content\TripMeta::SCHEDULE,
			array(
				'fixed'        => array( array( 'date' => gmdate( 'Y-m-d', time() + 5 * DAY_IN_SECONDS ) ) ),
				'capacity'     => 10,
				'advance_days' => 0,
			)
		);

		$fill = Reports::fill();
		$this->assertSame( 10, $fill['capacity'] );
		$this->assertSame( 0, $fill['booked'] );
		$this->assertSame( 1, $fill['departures'] );
		$this->assertSame( $fill, get_transient( 'wpitravel_fill_30' ) );
	}

	public function test_frame_is_on_travel_screens_but_not_in_the_editor(): void {
		set_current_screen( 'edit-' . PostTypes::TRIP );
		$this->assertTrue( Shell::is_travel_screen() );
		$this->assertStringContainsString( 'wpitravel-admin', ( new Shell() )->body_class( 'x' ) );

		set_current_screen( 'dashboard' );
		$this->assertFalse( Shell::is_travel_screen() );
		$this->assertSame( 'x', ( new Shell() )->body_class( 'x' ) );

		$GLOBALS['current_screen'] = \WP_Screen::get( PostTypes::TRIP ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The edit screen of a trip.
		$this->assertSame( 'post', get_current_screen()->base );
		$this->assertFalse( Shell::is_travel_screen(), 'The block editor keeps its own layout.' );
	}

	public function test_tabs_come_from_the_menu_and_respect_capabilities(): void {
		global $submenu, $plugin_page;

		$parent             = 'edit.php?post_type=' . PostTypes::TRIP;
		$submenu[ $parent ] = array( // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A menu to read.
			array( 'Dashboard', 'read', 'wpitravel-dashboard' ),
			array( 'Bookings <span class="awaiting-mod count-3"><span class="pending-count">3</span></span>', 'read', 'wpitravel-bookings' ),
			array( 'Secret', 'manage_network', 'wpitravel-secret' ),
			array( 'All Trips', 'read', $parent ),
		);
		$plugin_page        = 'wpitravel-bookings'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The open page.
		set_current_screen( PostTypes::TRIP . '_page_wpitravel-bookings' );

		$items = Shell::items();

		$this->assertSame( array( 'wpitravel-dashboard', 'wpitravel-bookings', $parent ), array_column( $items, 'slug' ) );
		$this->assertSame( 'Bookings', $items[1]['label'] );
		$this->assertSame( 3, $items[1]['count'] );
		$this->assertTrue( $items[1]['current'] );
		$this->assertFalse( $items[0]['current'] );

		$GLOBALS['current_screen']      = \WP_Screen::get( 'edit-' . PostTypes::TRIP ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The trip list.
		get_current_screen()->post_type = PostTypes::TRIP;

		ob_start();
		( new Shell() )->render();
		$html = (string) ob_get_clean();

		$this->assertStringContainsString( 'aria-current="page"', $html );
		$this->assertStringContainsString( 'wpit-frame__count', $html );
		$this->assertStringNotContainsString( 'Secret', $html );
		$this->assertStringNotContainsString( 'awaiting-mod', $html, 'Menu markup is not printed.' );
	}
}
