<?php
/**
 * The return from a payment provider changes nothing without the booking's
 * signed token (WordPress.org review, December 2026).
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Tests\Unit;

use RuntimeException;
use WP_UnitTestCase;
use WPInterface\Travel\Booking\BookingAccess;
use WPInterface\Travel\Booking\BookingRepository;
use WPInterface\Travel\Frontend\PaymentReturn;
use WPInterface\Travel\Payments\Gateways;
use WPInterface\Travel\Payments\PaymentRepository;
use WPInterface\Travel\Support\Capabilities;

/**
 * Runs the whole return request, as a visitor or view-only staff would.
 */
class PaymentReturnTest extends WP_UnitTestCase {

	use BookingFixtures;
	use PaymentFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_booking( 50 );
		add_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
	}

	public function tear_down(): void {
		remove_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		remove_filter( 'pre_http_request', array( $this, 'fake_paypal' ) );
		Gateways::reset();
		$_GET = array();
		parent::tear_down();
	}

	/**
	 * Stops at the redirect, with its address.
	 *
	 * @param string $location Address.
	 * @throws RuntimeException Always.
	 */
	public function stop_redirect( $location ): void {
		throw new RuntimeException( esc_url_raw( (string) $location ) );
	}

	/**
	 * A PayPal booking with a pending payment for order ORDER-7.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>}
	 */
	private function pending_paypal_booking(): array {
		$this->set_up_payments( array( 'paypal' => $this->paypal_settings() ) );
		$this->paypal_order_created( 'ORDER-7' );
		$response = $this->book( $this->hold(), array( 'gateway' => 'paypal' ) );
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );
		$booking = ( new BookingRepository() )->find_by_key( $response->get_data()['booking_key'] );

		return array( $booking, ( new PaymentRepository() )->for_booking( $booking['id'] )[0] );
	}

	/**
	 * Runs the return request and gives the redirect's query arguments.
	 *
	 * @param array<string, string> $query Query string.
	 * @return array<string, string>
	 */
	private function come_back( array $query ): array {
		$_GET = $query;

		try {
			( new PaymentReturn() )->maybe_handle();
		} catch ( RuntimeException $redirect ) {
			$args = array();
			wp_parse_str( (string) wp_parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $args );

			return $args;
		}

		$this->fail( 'The return page always redirects.' );
	}

	public function test_view_only_staff_cannot_cancel_a_payment_with_the_key_and_order(): void {
		list( $booking, $payment ) = $this->pending_paypal_booking();

		// Staff who only view bookings can read the key and PayPal's order ID.
		$viewer = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $viewer )->add_cap( Capabilities::VIEW_BOOKINGS );
		wp_set_current_user( $viewer );

		$attempts = array(
			'no token'    => array(),
			'wrong token' => array( 'wpitravel_token' => str_repeat( 'f', 32 ) ),
			'empty token' => array( 'wpitravel_token' => '' ),
		);

		foreach ( $attempts as $label => $extra ) {
			$args = $this->come_back(
				array_merge(
					array(
						'wpitravel_payment_return' => 'paypal',
						'booking'                  => $booking['booking_key'],
						'token'                    => 'ORDER-7',
						'cancel'                   => '1',
					),
					$extra
				)
			);

			$this->assertSame( 'pending', ( new PaymentRepository() )->find( $payment['id'] )['status'], $label . ': the payment is untouched.' );
			$this->assertArrayNotHasKey( 'wpitravel_booking', $args, $label . ': nothing about the booking is passed on.' );
			$this->assertArrayNotHasKey( 'wpitravel_token', $args, $label );
		}

		$this->assertSame( array(), $this->paypal_calls( 'POST /v2/checkout/orders/ORDER-7/capture' ), 'Nothing was sent to PayPal either.' );
	}

	public function test_the_customer_with_the_signed_return_address_can_cancel(): void {
		list( $booking, $payment ) = $this->pending_paypal_booking();
		wp_set_current_user( 0 );

		$args = $this->come_back(
			array(
				'wpitravel_payment_return' => 'paypal',
				'booking'                  => $booking['booking_key'],
				'wpitravel_token'          => BookingAccess::token( $booking ),
				'token'                    => 'ORDER-7',
				'cancel'                   => '1',
			)
		);

		$this->assertSame( 'cancelled', ( new PaymentRepository() )->find( $payment['id'] )['status'] );
		$this->assertSame( 'cancelled', $args['wpitravel_result'] );
		$this->assertSame( $booking['booking_key'], $args['wpitravel_booking'] );
		$this->assertSame( BookingAccess::token( $booking ), $args['wpitravel_token'] );
	}

	public function test_the_paypal_gateway_checks_the_token_itself(): void {
		list( $booking, $payment ) = $this->pending_paypal_booking();
		$this->paypal_capture( 'ORDER-7', 'CAP-7', '200.00' );

		$paypal = Gateways::get( 'paypal' );
		$params = array(
			'token'   => 'ORDER-7',
			'booking' => $booking['booking_key'],
			'cancel'  => '1',
		);

		$this->assertSame( 'failed', $paypal->handle_return( $params ) );
		$this->assertSame( 'failed', $paypal->handle_return( array_merge( $params, array( 'wpitravel_token' => str_repeat( '0', 32 ) ) ) ) );
		$this->assertSame( 'pending', ( new PaymentRepository() )->find( $payment['id'] )['status'] );

		unset( $params['cancel'] );
		$this->assertSame( 'failed', $paypal->handle_return( $params ), 'Capturing needs the token too.' );
		$this->assertSame( array(), $this->paypal_calls( 'POST /v2/checkout/orders/ORDER-7/capture' ) );
	}

	public function test_the_return_address_sent_to_paypal_carries_the_token(): void {
		list( $booking ) = $this->pending_paypal_booking();

		$order  = json_decode( $this->paypal_calls( 'POST /v2/checkout/orders' )[0], true );
		$return = (string) $order['payment_source']['paypal']['experience_context']['return_url'];
		$cancel = (string) $order['payment_source']['paypal']['experience_context']['cancel_url'];

		foreach ( array( $return, $cancel ) as $url ) {
			$args = array();
			wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $args );
			$this->assertSame( BookingAccess::token( $booking ), $args['wpitravel_token'] ?? '' );
		}
	}

	public function test_staff_viewing_a_booking_get_no_token_in_any_link(): void {
		list( $booking ) = $this->pending_paypal_booking();
		$token           = BookingAccess::token( $booking );
		$add_link        = static function ( array $links ) use ( $token ): array {
			$links[] = array(
				'label' => 'Invoice',
				'url'   => add_query_arg(
					array(
						'wpitravel_invoice' => 'x',
						'token'             => $token,
					),
					home_url( '/' )
				),
			);

			return $links;
		};
		add_filter( 'wpitravel_customer_booking_links', $add_link );

		$viewer = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $viewer )->add_cap( Capabilities::VIEW_BOOKINGS );
		wp_set_current_user( $viewer );

		$response = rest_do_request( new \WP_REST_Request( 'GET', '/wpinterface-travel/v1/bookings/' . $booking['booking_key'] ) );
		remove_filter( 'wpitravel_customer_booking_links', $add_link );

		$this->assertSame( 200, $response->get_status() );
		$this->assertStringNotContainsString( $token, (string) wp_json_encode( $response->get_data() ), 'The token appears nowhere.' );
		$this->assertNotEmpty( $response->get_data()['links'], 'The link itself stays, without the token.' );
	}

	public function test_an_unknown_booking_gives_nothing_away(): void {
		$args = $this->come_back(
			array(
				'wpitravel_payment_return' => 'paypal',
				'booking'                  => str_repeat( 'a', 32 ),
				'token'                    => 'ORDER-7',
			)
		);

		$this->assertSame( array( 'wpitravel_result' => 'failed' ), $args );
	}
}
