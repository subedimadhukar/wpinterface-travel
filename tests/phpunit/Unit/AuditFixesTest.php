<?php
/**
 * Fixes from the 1.0.1 QA and security audit (January 2027).
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Tests\Unit;

use ReflectionMethod;
use WP_REST_Request;
use WP_UnitTestCase;
use WPInterface\Travel\Booking\BookingAccess;
use WPInterface\Travel\Booking\BookingRepository;
use WPInterface\Travel\Content\TripIndex;
use WPInterface\Travel\Content\TripMeta;
use WPInterface\Travel\Emails\Tags;
use WPInterface\Travel\Frontend\TripQuery;
use WPInterface\Travel\Import\Importer;
use WPInterface\Travel\Payments\Gateways;
use WPInterface\Travel\Payments\Gateways\PayPal;
use WPInterface\Travel\Payments\PaymentRepository;
use WPInterface\Travel\Payments\PaymentService;
use WPInterface\Travel\Support\Currencies;

/**
 * One test per audit finding that was fixed.
 */
class AuditFixesTest extends WP_UnitTestCase {

	use BookingFixtures;
	use PaymentFixtures;

	/**
	 * PayPal-Request-Id headers sent for refunds.
	 *
	 * @var list<string>
	 */
	private array $refund_ids = array();

	public function set_up(): void {
		parent::set_up();
		$this->set_up_booking( 50 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_paypal' ) );
		remove_filter( 'pre_http_request', array( $this, 'note_refund_id' ), 9 );
		Gateways::reset();
		parent::tear_down();
	}

	/**
	 * Records the idempotency key of refund requests, then lets the fake answer.
	 *
	 * @param mixed                $pre  Short-circuit value.
	 * @param array<string, mixed> $args Request args.
	 * @param string               $url  URL.
	 * @return mixed
	 */
	public function note_refund_id( $pre, $args, $url ) {
		if ( false !== strpos( (string) $url, '/refund' ) ) {
			$this->refund_ids[] = (string) ( $args['headers']['PayPal-Request-Id'] ?? '' );
		}

		return $pre;
	}

	public function test_price_on_request_trips_keep_prices_out_of_rest_and_the_price_index(): void {
		$this->assertNotSame( '', (string) get_post_meta( $this->trip, TripIndex::PRICE, true ), 'Priced trips are indexed.' );

		update_post_meta( $this->trip, TripMeta::ON_REQUEST, true );
		$this->assertSame( '', (string) get_post_meta( $this->trip, TripIndex::PRICE, true ), 'No price copy for filters or sorting.' );

		wp_set_current_user( 0 );
		$meta = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/trips/' . $this->trip ) )->get_data()['meta'];
		$this->assertArrayNotHasKey( TripMeta::PRICING, $meta, 'Visitors do not get the prices.' );
		$this->assertArrayNotHasKey( TripMeta::SCHEDULE, $meta );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$meta = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/trips/' . $this->trip ) )->get_data()['meta'];
		$this->assertArrayHasKey( TripMeta::PRICING, $meta, 'Editors still see them.' );

		delete_post_meta( $this->trip, TripMeta::ON_REQUEST );
		$this->assertNotSame( '', (string) get_post_meta( $this->trip, TripIndex::PRICE, true ), 'Indexed again once priced.' );
	}

	public function test_paypal_whole_unit_currencies_count_as_paid(): void {
		$this->assertSame( 0, Currencies::decimals( 'HUF' ) );
		$this->assertSame( 0, Currencies::decimals( 'TWD' ) );

		$received = new ReflectionMethod( PayPal::class, 'received' );
		$received->setAccessible( true );
		$payment = array(
			'amount'   => '170.40',
			'currency' => 'HUF',
		);

		$this->assertSame( '170.40', $received->invoke( null, $payment, '170', 'HUF' ), 'The rounded capture pays the total.' );
		$this->assertSame( '160', $received->invoke( null, $payment, '160', 'HUF' ), 'A short capture stays short.' );
		$this->assertSame(
			'170.00',
			$received->invoke(
				null,
				array(
					'amount'   => '170.40',
					'currency' => 'USD',
				),
				'170.00',
				'USD'
			),
			'Two-decimal currencies are never adjusted.'
		);
	}

	public function test_add_ons_see_a_staff_booking_as_one(): void {
		$seen = null;
		$spy  = static function ( $valid, $input ) use ( &$seen ) {
			$seen = (int) ( $input['staff_id'] ?? 0 );

			return $valid;
		};
		add_filter( 'wpitravel_validate_booking', $spy, 10, 2 );

		$staff = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $staff );
		$response = $this->api(
			'POST',
			'/bookings/manual',
			array_merge(
				$this->selection(),
				array(
					'customer' => array(
						'email'      => 'desk@example.com',
						'first_name' => 'Front',
						'last_name'  => 'Desk',
					),
					'status'   => 'confirmed',
					'notify'   => false,
				)
			)
		);
		remove_filter( 'wpitravel_validate_booking', $spy, 10 );

		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$this->assertSame( $staff, $seen, 'Waivers and checkout questions can skip staff bookings.' );
	}

	public function test_each_booking_keeps_its_own_contact_details(): void {
		$this->book( $this->hold() );
		$second  = $this->book(
			$this->hold(),
			array(
				'customer' => array(
					'email'      => 'ada@example.com',
					'first_name' => 'Grace',
					'last_name'  => 'Hopper',
					'phone'      => '+1 555 0100',
					'country'    => 'US',
				),
			)
		);
		$booking = ( new BookingRepository() )->find_by_key( $second->get_data()['booking_key'] );
		$values  = Tags::for_booking( $booking );

		$this->assertSame( 'Grace Hopper', $values['customer_name'], 'Not the first booker sharing the email.' );
		$this->assertSame( '+1 555 0100', $values['customer_phone'] );
		$this->assertSame( 'US', ( new BookingRepository() )->contact( $booking )['country'] );
	}

	public function test_import_keeps_a_trip_password(): void {
		$source = self::factory()->post->create(
			array(
				'post_status'   => 'publish',
				'post_password' => 'secret',
			)
		);
		$fields = new ReflectionMethod( Importer::class, 'post_fields' );
		$fields->setAccessible( true );

		$this->assertSame( 'secret', $fields->invoke( null, $source )['post_password'] );
	}

	public function test_several_destinations_find_trips_in_any_of_them(): void {
		$filters = TripQuery::filters( array( 'destination' => 'Nepal, bhutan,,' ) );
		$this->assertSame( 'nepal,bhutan', $filters['destination'] );

		$args = TripQuery::args( $filters );
		$this->assertSame( array( 'nepal', 'bhutan' ), $args['tax_query'][0]['terms'] );
	}

	public function test_enquiry_form_on_a_trip_page_is_about_that_trip(): void {
		$this->go_to( (string) get_permalink( $this->trip ) );
		$this->assertTrue( is_singular() );

		$this->assertStringContainsString( 'data-trip-id="' . $this->trip . '"', do_shortcode( '[wpitravel_enquiry]' ) );
	}

	public function test_reports_refuse_dates_that_do_not_exist(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$summary = new WP_REST_Request( 'GET', '/wpinterface-travel/v1/reports/summary' );
		$summary->set_query_params(
			array(
				'from' => '2026-01-01',
				'to'   => '2026-02-31',
			)
		);
		$this->assertSame( 400, rest_do_request( $summary )->get_status() );

		$calendar = new WP_REST_Request( 'GET', '/wpinterface-travel/v1/reports/calendar' );
		$calendar->set_query_params(
			array(
				'from' => '2026-01-01',
				'to'   => '2026-01-99',
			)
		);
		$this->assertSame( 400, rest_do_request( $calendar )->get_status() );
	}

	public function test_email_subjects_show_characters_not_entities(): void {
		$this->assertSame( 'Tom’s Lake & Hill Trek', Tags::replace( '{trip_title}', array( 'trip_title' => 'Tom&#8217;s Lake &amp; Hill Trek' ), false ) );
	}

	public function test_a_retried_paypal_refund_reuses_its_request_id(): void {
		$this->set_up_payments( array( 'paypal' => $this->paypal_settings() ) );
		add_filter( 'pre_http_request', array( $this, 'note_refund_id' ), 9, 3 );
		$this->paypal_order_created( 'ORDER-1' );
		$this->paypal_capture( 'ORDER-1', 'CAPTURE-1', '200.00' );
		$response = $this->book( $this->hold(), array( 'gateway' => 'paypal' ) );
		$booking  = ( new BookingRepository() )->find_by_key( $response->get_data()['booking_key'] );
		$this->assertSame(
			'paid',
			Gateways::get( 'paypal' )->handle_return(
				array(
					'token'           => 'ORDER-1',
					'booking'         => $booking['booking_key'],
					'wpitravel_token' => BookingAccess::token( $booking ),
				)
			)
		);
		$payment = ( new PaymentRepository() )->find_by_transaction( 'paypal', 'CAPTURE-1' );
		$paypal  = Gateways::get( 'paypal' );

		// PayPal times out: nothing is recorded, staff try again.
		$this->paypal_routes['POST /v2/payments/captures/CAPTURE-1/refund'] = array( 504, array() );
		$paypal->refund( $payment, '50', '' );
		$this->paypal_routes['POST /v2/payments/captures/CAPTURE-1/refund'] = array(
			201,
			array(
				'id'     => 'REFUND-1',
				'status' => 'COMPLETED',
			),
		);
		$this->assertIsArray( ( new PaymentService() )->refund( $payment['id'], '50' ) );
		$this->assertSame( $this->refund_ids[0], $this->refund_ids[1], 'The retry is the same refund to PayPal.' );

		// A second, separate refund of the same amount is a new one.
		$this->paypal_routes['POST /v2/payments/captures/CAPTURE-1/refund'][1]['id'] = 'REFUND-2';
		( new PaymentService() )->refund( $payment['id'], '50' );
		$this->assertNotSame( $this->refund_ids[1], $this->refund_ids[2] );
	}
}
