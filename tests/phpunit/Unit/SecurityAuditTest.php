<?php
/**
 * Regression tests for the December 2026 security audit.
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Tests\Unit;

use WP_REST_Request;
use WP_UnitTestCase;
use WPInterface\Travel\Abilities\Abilities;
use WPInterface\Travel\Announcements\AnnouncementBar;
use WPInterface\Travel\Booking\BookingAccess;
use WPInterface\Travel\Booking\BookingRepository;
use WPInterface\Travel\Booking\BookingService;
use WPInterface\Travel\Emails\Tags;
use WPInterface\Travel\Frontend\AccountPage;
use WPInterface\Travel\Frontend\ReviewsDisplay;
use WPInterface\Travel\Frontend\TripData;
use WPInterface\Travel\Frontend\TripQuery;
use WPInterface\Travel\Install\Schema;
use WPInterface\Travel\Install\Uninstaller;
use WPInterface\Travel\Payments\Gateways;
use WPInterface\Travel\Payments\PaymentService;
use WPInterface\Travel\Privacy\PersonalData;
use WPInterface\Travel\Reviews\Reviews;
use WPInterface\Travel\Support\Capabilities;
use WPInterface\Travel\Support\RateLimiter;

/**
 * Each test pins one finding of the authorization and input/output audits.
 */
class SecurityAuditTest extends WP_UnitTestCase {

	use BookingFixtures;
	use PaymentFixtures;

	public function set_up(): void {
		parent::set_up();
		$this->set_up_booking( 50 );
		add_filter( 'comment_flood_filter', '__return_false' );
		update_option( 'admin_email', 'office@example.com' );
		reset_phpmailer_instance();
		wp_set_current_user( 0 );
	}

	public function tear_down(): void {
		remove_filter( 'pre_http_request', array( $this, 'fake_paypal' ) );
		Gateways::reset();
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		parent::tear_down();
	}

	/**
	 * Books one adult as a guest and returns the booking.
	 *
	 * @param array<string, string> $customer Customer overrides.
	 * @param array<string, mixed>  $extra    Extra body fields.
	 * @return array<string, mixed>
	 */
	private function booked( array $customer = array(), array $extra = array() ): array {
		$response = $this->book(
			$this->hold( array( 'adult' => 1 ) ),
			array_merge(
				array(
					'customer' => array_merge(
						array(
							'email'      => 'ada@example.com',
							'first_name' => 'Ada',
							'last_name'  => 'Lovelace',
						),
						$customer
					),
				),
				$extra
			)
		);
		$this->assertSame( 201, $response->get_status(), wp_json_encode( $response->get_data() ) );

		return (array) ( new BookingRepository() )->find_by_key( $response->get_data()['booking_key'] );
	}

	/**
	 * GET or POST on a booking's customer route.
	 *
	 * @param string                $method Method.
	 * @param array<string, mixed>  $booking Booking.
	 * @param string                $suffix  Path after the key.
	 * @param array<string, string> $args    Query arguments.
	 */
	private function customer_route( string $method, array $booking, string $suffix = '', array $args = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/wpinterface-travel/v1/bookings/' . $booking['booking_key'] . $suffix );
		$request->set_query_params( $args );

		return rest_do_request( $request );
	}

	/**
	 * A user who may view bookings but not manage them.
	 */
	private function view_only_staff(): int {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		get_userdata( $user_id )->add_cap( Capabilities::VIEW_BOOKINGS );

		return $user_id;
	}

	/**
	 * Emails sent to an address (mock mailer).
	 *
	 * @param string $to Address.
	 * @return list<string> Subjects.
	 */
	private function mail_to( string $to ): array {
		$subjects = array();

		foreach ( tests_retrieve_phpmailer_instance()->mock_sent as $mail ) {
			if ( $to === $mail['to'][0][0] ) {
				$subjects[] = $mail['subject'];
			}
		}

		return $subjects;
	}

	// Authorization M1: the shared customer record.

	public function test_customer_pages_show_the_name_given_with_the_booking(): void {
		$this->booked();

		// A stranger books with Ada's address and another name.
		$probe = $this->booked(
			array(
				'first_name' => 'Mallory',
				'last_name'  => 'Evil',
			)
		);

		$repository = new BookingRepository();
		$this->assertSame( 'Ada', $repository->customer( $probe )['first_name'], 'Staff still see the name the customer gave first.' );

		$view = $this->customer_route( 'GET', $probe, '', array( 'token' => BookingAccess::token( $probe ) ) )->get_data();
		$this->assertSame( 'Mallory', $view['contact']['first_name'] );
		$this->assertSame( 'Evil', $view['contact']['last_name'] );
		$this->assertStringNotContainsString( 'Lovelace', (string) wp_json_encode( $view ), 'The stored name is not revealed.' );
	}

	public function test_a_booking_joins_the_account_only_when_its_email_matches(): void {
		$stranger = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		wp_set_current_user( $stranger );

		$booking = $this->booked();
		$this->assertSame( 0, $booking['user_id'], 'Typing someone else\'s address does not make the booking yours.' );
		$this->assertSame( array(), $this->api( 'GET', '/my/bookings' )->get_data() );
		$this->assertSame( 404, $this->customer_route( 'GET', $booking )->get_status() );

		$owner = self::factory()->user->create(
			array(
				'role'       => 'subscriber',
				'user_email' => 'grace@example.com',
			)
		);
		wp_set_current_user( $owner );

		$own = $this->booked( array( 'email' => 'Grace@Example.com' ) );
		$this->assertSame( $owner, $own['user_id'] );
		$this->assertCount( 1, $this->api( 'GET', '/my/bookings' )->get_data() );
	}

	public function test_erasing_removes_the_name_kept_with_the_booking(): void {
		$booking = $this->booked();
		$this->assertSame( 'Ada', $booking['meta']['contact']['first_name'] );

		$export = wp_json_encode( ( new PersonalData() )->export( 'ada@example.com' ) );
		$this->assertStringContainsString( 'Ada Lovelace', (string) $export );

		( new PersonalData() )->erase( 'ada@example.com' );
		$this->assertArrayNotHasKey( 'contact', ( new BookingRepository() )->find( $booking['id'] )['meta'] );
	}

	// Authorization M2: seats held by unpaid bookings.

	public function test_unpaid_bookings_are_capped_per_visitor_and_per_email(): void {
		add_filter( 'wpitravel_max_unpaid_seats', static fn() => 2 );

		$first = $this->booked();
		$this->booked();

		$over = $this->book( $this->hold( array( 'adult' => 1 ) ) );
		$this->assertSame( 429, $over->get_status() );
		$this->assertSame( 'wpitravel_too_many_unpaid', $over->get_data()['code'] );

		// Another address from the same connection.
		$other = $this->book(
			$this->hold( array( 'adult' => 1 ) ),
			array(
				'customer' => array(
					'email'      => 'grace@example.com',
					'first_name' => 'Grace',
					'last_name'  => 'Hopper',
				),
			)
		);
		$this->assertSame( 'wpitravel_too_many_unpaid', $other->get_data()['code'], 'The visitor is counted, whatever address they type.' );

		// The same address from another connection.
		$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
		$this->assertSame( 'wpitravel_too_many_unpaid', $this->book( $this->hold( array( 'adult' => 1 ) ) )->get_data()['code'], 'The address is counted, wherever it is typed.' );

		// Seats staff confirmed no longer count.
		( new BookingService() )->set_status( $first['id'], 'confirmed' );
		$this->assertSame( 201, $this->book( $this->hold( array( 'adult' => 1 ) ) )->get_status() );
		$this->assertSame( 429, $this->book( $this->hold( array( 'adult' => 1 ) ) )->get_status() );

		// Staff enter bookings by hand without the cap.
		$staff = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $staff );
		$manual = ( new BookingService() )->create_manual(
			array_merge(
				$this->selection( array( 'adult' => 3 ) ),
				array(
					'customer' => array(
						'email'      => 'ada@example.com',
						'first_name' => 'Ada',
						'last_name'  => 'Lovelace',
					),
				)
			),
			$staff
		);
		$this->assertIsArray( $manual );
	}

	public function test_a_first_booking_is_never_refused_by_the_cap(): void {
		add_filter( 'wpitravel_max_unpaid_seats', static fn() => 2 );

		$this->assertSame( 201, $this->book( $this->hold( array( 'adult' => 4 ) ) )->get_status(), 'One large booking passes.' );
		$this->assertSame( 429, $this->book( $this->hold( array( 'adult' => 1 ) ) )->get_status() );
	}

	public function test_ipv6_visitors_are_counted_per_network(): void {
		add_filter( 'wpitravel_max_unpaid_seats', static fn( $max, $scope ) => 'client' === $scope ? 1 : 0, 10, 2 );

		$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2::1';
		$this->booked();

		$_SERVER['REMOTE_ADDR'] = '2001:db8:1:2:aaaa::2';
		$same                   = $this->book(
			$this->hold( array( 'adult' => 1 ) ),
			array(
				'customer' => array(
					'email'      => 'grace@example.com',
					'first_name' => 'Grace',
					'last_name'  => 'Hopper',
				),
			)
		);
		$this->assertSame( 429, $same->get_status(), 'Another address in the same /64 is the same visitor.' );

		$_SERVER['REMOTE_ADDR'] = '2001:db8:1:3::1';
		$this->assertSame( 201, $this->book( $this->hold( array( 'adult' => 1 ) ) )->get_status() );
	}

	public function test_unpaid_offline_bookings_can_expire_when_the_site_asks(): void {
		global $wpdb;

		$booking = $this->booked();
		$wpdb->update( Schema::table( 'bookings' ), array( 'created' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ), array( 'id' => $booking['id'] ) );

		$this->assertSame( 0, ( new PaymentService() )->cancel_abandoned(), 'Off by default.' );
		$this->assertSame( 'pending', ( new BookingRepository() )->find( $booking['id'] )['status'] );

		add_filter( 'wpitravel_offline_unpaid_timeout_hours', static fn() => 72 );
		$this->assertSame( 0, ( new PaymentService() )->cancel_abandoned(), 'Not old enough yet.' );

		add_filter( 'wpitravel_offline_unpaid_timeout_hours', static fn() => 24, 11 );
		$this->assertSame( 1, ( new PaymentService() )->cancel_abandoned() );
		$this->assertSame( 'cancelled', ( new BookingRepository() )->find( $booking['id'] )['status'] );
	}

	// Authorization L1: password-protected trips in listings.

	public function test_password_protected_trips_stay_out_of_listings_and_searches(): void {
		wp_update_post(
			array(
				'ID'            => $this->trip,
				'post_password' => 'secret',
			)
		);

		$this->assertSame( array(), TripQuery::query( TripQuery::filters( array() ) )->posts );
		$this->assertSame( array(), Abilities::search_trips( array( 'search' => 'Lake' ) ) );

		// The archive still lists the trip, as WordPress does: name and address only.
		$card = TripData::card( get_post( $this->trip ) );
		$this->assertNull( $card['price'] );
		$this->assertSame( '', $card['duration'] );
		$this->assertSame( 0, $card['rating']['count'] );
		$this->assertSame( array(), $card['destinations'] );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNotNull( TripData::card( get_post( $this->trip ) )['price'], 'Staff who can edit the trip see the full card.' );
	}

	// Authorization L2: reviews follow the trip's visibility.

	public function test_reviews_follow_the_trips_visibility(): void {
		wpitravel()->options()->update( array( 'reviews' => array( 'who' => 'anyone' ) ) );

		$guest = array(
			'rating'  => 4,
			'content' => 'A very good trip indeed.',
			'name'    => 'Visitor',
			'email'   => 'visitor@example.com',
		);
		$saved = ( new Reviews() )->create( $this->trip, $guest );
		$this->assertIsArray( $saved );
		wp_set_comment_status( $saved['id'], 'approve' );

		$display = new ReviewsDisplay();
		$this->assertStringContainsString( 'A very good trip indeed.', $display->render( $this->trip ) );

		wp_update_post(
			array(
				'ID'            => $this->trip,
				'post_password' => 'secret',
			)
		);
		$this->assertSame( '', $display->render( $this->trip ), 'Nothing below the password form.' );
		$this->assertSame( '', $display->shortcode( array( 'trip' => (string) $this->trip ) ) );

		$refused = ( new Reviews() )->create( $this->trip, array_merge( $guest, array( 'content' => 'Posting without the password.' ) ) );
		$this->assertWPError( $refused );
		$this->assertSame( 'wpitravel_trip_not_found', $refused->get_error_code() );

		wp_update_post(
			array(
				'ID'            => $this->trip,
				'post_password' => '',
				'post_status'   => 'private',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		$this->assertSame( '', $display->shortcode( array( 'trip' => (string) $this->trip ) ), 'A contributor cannot pull a private trip\'s reviews into a post.' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertNotSame( '', $display->render( $this->trip ) );
	}

	// Authorization L4: viewing is not acting.

	public function test_staff_who_only_view_bookings_cannot_act_as_the_customer(): void {
		$booking = $this->booked();
		$token   = BookingAccess::token( $booking );

		wp_set_current_user( $this->view_only_staff() );

		$view = $this->customer_route( 'GET', $booking );
		$this->assertSame( 200, $view->get_status(), 'They may look.' );
		$this->assertStringNotContainsString( $token, (string) wp_json_encode( $view->get_data() ), 'The customer\'s signed token is kept from them.' );

		$detail = $this->api( 'GET', '/bookings/' . $booking['id'] );
		$this->assertSame( 200, $detail->get_status() );
		$this->assertStringNotContainsString( $token, (string) wp_json_encode( $detail->get_data() ) );
		$this->assertStringNotContainsString( $booking['booking_key'], (string) wp_json_encode( $detail->get_data() ), 'They do not get the booking key either.' );

		$cancel = $this->customer_route( 'POST', $booking, '/cancel-request' );
		$this->assertSame( 403, $cancel->get_status() );
		$this->assertSame( 'pending', ( new BookingRepository() )->find( $booking['id'] )['status'] );

		// The key and the customer's email (both visible to staff) are not
		// proof of being the customer.
		$this->assertSame( 403, $this->customer_route( 'POST', $booking, '/cancel-request', array( 'email' => 'ada@example.com' ) )->get_status() );
		$pay = new WP_REST_Request( 'POST', '/wpinterface-travel/v1/bookings/' . $booking['booking_key'] . '/pay' );
		$pay->set_body_params( array( 'gateway' => 'bank_transfer' ) );
		$this->assertSame( 404, rest_do_request( $pay )->get_status(), 'Staff who only view bookings cannot start a payment.' );

		// The customer's own proof still works, and so does managing staff.
		wp_set_current_user( 0 );
		$this->assertSame( $token, $this->customer_route( 'GET', $booking, '', array( 'token' => $token ) )->get_data()['token'] );
		$this->assertSame( 404, $this->customer_route( 'POST', $booking, '/cancel-request', array( 'email' => 'ada@example.com' ) )->get_status(), 'A visitor with the key and the email is not the customer.' );
		$this->assertSame( 200, $this->customer_route( 'POST', $booking, '/cancel-request', array( 'token' => $token ) )->get_status() );

		$second = $this->booked();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertStringContainsString( BookingAccess::token( $second ), (string) wp_json_encode( $this->api( 'GET', '/bookings/' . $second['id'] )->get_data() ) );
		$this->assertSame( 200, $this->customer_route( 'POST', $second, '/cancel-request' )->get_status() );
	}

	// Authorization L5 and input/output M1: emails.

	public function test_only_link_tags_become_links_in_emails(): void {
		$values = array(
			'customer_first_name' => 'https://evil.example/refund-claim',
			'customer_phone'      => 'http://evil.example/call',
			'cancellation_reason' => 'https://evil.example/<b>x</b>',
			'booking_link'        => 'https://example.org/my-bookings/?booking=abc&token=def',
			'invoice_link'        => 'https://example.org/?invoice=1',
			'site_url'            => 'https://example.org/',
		);

		$html = Tags::replace( 'Hi {customer_first_name}, {customer_phone}, {cancellation_reason}', $values, true );
		$this->assertStringNotContainsString( '<a', $html );
		$this->assertStringNotContainsString( '<b>', $html );
		$this->assertStringContainsString( 'https://evil.example/refund-claim', $html, 'The text is kept, as plain text.' );

		$html = Tags::replace( '{booking_link} {invoice_link} {site_url}', $values, true );
		$this->assertSame( 3, substr_count( $html, '<a href="https://example.org/' ) );

		$this->assertStringNotContainsString( '<a', Tags::replace( '{booking_link}', array( 'booking_link' => 'javascript:alert(1)' ), true ) );
	}

	public function test_names_cannot_carry_links_or_long_texts(): void {
		foreach ( array( 'https://evil.example/claim', 'see www.evil.example now' ) as $name ) {
			$refused = $this->book( $this->hold( array( 'adult' => 1 ) ), array( 'customer' => array( 'email' => 'victim@example.com', 'first_name' => $name, 'last_name' => 'X' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Compact test data.
			$this->assertSame( 400, $refused->get_status() );
			$this->assertSame( 'customer.first_name', $refused->get_data()['data']['field'] );
		}

		$travelers = $this->book(
			$this->hold( array( 'adult' => 1 ) ),
			array(
				'travelers' => array(
					array(
						'first_name' => 'Go to',
						'last_name'  => 'http://evil.example',
					),
				),
			)
		);
		$this->assertSame( 'wpitravel_invalid_traveler', $travelers->get_data()['code'] );
		$this->assertSame( array(), $this->mail_to( 'victim@example.com' ), 'Nothing was sent.' );

		$long    = str_repeat( 'é', 300 );
		$booking = $this->booked(
			array(
				'email'      => 'long@example.com',
				'first_name' => $long,
			)
		);
		$this->assertSame( 100, mb_strlen( ( new BookingRepository() )->customer( $booking )['first_name'] ) );
		$this->assertSame( 100, mb_strlen( ( new BookingRepository() )->travelers( $booking['id'] )[0]['first_name'] ) );
	}

	public function test_one_address_gets_only_a_few_booking_received_emails(): void {
		remove_filter( 'wpitravel_rate_limit', '__return_zero' );

		for ( $i = 0; $i < 7; $i++ ) {
			$last = $this->booked( array( 'email' => 'victim@example.com' ) );
		}

		$this->assertCount( 5, $this->mail_to( 'victim@example.com' ) );
		$this->assertContains( 'email_skipped', array_column( ( new BookingRepository() )->history( $last['id'] ), 'event' ), 'Staff can see why no email went out.' );
		$this->assertCount( 7, $this->mail_to( 'office@example.com' ), 'Staff still hear about every booking.' );

		// The owner of the address, logged in, is not limited.
		wp_set_current_user(
			self::factory()->user->create(
				array(
					'role'       => 'subscriber',
					'user_email' => 'victim@example.com',
				)
			)
		);
		$this->booked( array( 'email' => 'victim@example.com' ) );
		$this->assertCount( 6, $this->mail_to( 'victim@example.com' ) );
	}

	// Authorization L6: accounts made at checkout.

	public function test_checkout_creates_only_a_few_accounts_per_visitor(): void {
		remove_filter( 'wpitravel_rate_limit', '__return_zero' );
		wpitravel()->options()->update( array( 'booking' => array( 'create_accounts' => true ) ) );

		$existing = self::factory()->user->create( array( 'user_email' => 'member@example.com' ) );
		$booking  = $this->booked( array( 'email' => 'member@example.com' ), array( 'create_account' => true ) );
		$this->assertSame( 0, $booking['user_id'], 'An address that has an account gets no second one, and the guest booking is not attached to it.' );
		$this->assertSame( $existing, email_exists( 'member@example.com' ) );

		for ( $i = 1; $i <= 5; $i++ ) {
			$this->booked( array( 'email' => "new{$i}@example.com" ), array( 'create_account' => true ) );
		}

		$created = array_filter( array_map( static fn( int $i ) => email_exists( "new{$i}@example.com" ), range( 1, 5 ) ) );
		$this->assertCount( 3, $created );
	}

	// Authorization L7 and input/output L3: the PayPal webhook.

	/**
	 * Posts a webhook event with PayPal's headers.
	 *
	 * @param array<string, mixed> $event    Event.
	 * @param string               $cert_url Certificate address.
	 */
	private function webhook( array $event, string $cert_url = 'https://api.paypal.com/v1/notifications/certs/CERT-1' ): \WP_REST_Response {
		$request = new WP_REST_Request( 'POST', '/wpinterface-travel/v1/payments/paypal/webhook' );
		$request->set_header( 'Content-Type', 'application/json' );

		foreach ( array( 'auth_algo', 'transmission_id', 'transmission_sig', 'transmission_time' ) as $header ) {
			$request->set_header( 'paypal_' . $header, 'value-' . $header );
		}

		$request->set_header( 'paypal_cert_url', $cert_url );
		$request->set_body( wp_json_encode( $event ) );

		return rest_do_request( $request );
	}

	public function test_fake_webhooks_do_not_make_the_site_call_paypal(): void {
		remove_filter( 'wpitravel_rate_limit', '__return_zero' );
		$this->set_up_payments( array( 'paypal' => $this->paypal_settings() ) );
		$this->paypal_routes['POST /v1/notifications/verify-webhook-signature'] = array( 200, array( 'verification_status' => 'FAILURE' ) );

		$verify = 'POST /v1/notifications/verify-webhook-signature';
		$event  = array(
			'event_type' => 'PAYMENT.CAPTURE.COMPLETED',
			'resource'   => array( 'id' => 'CAPTURE-1' ),
		);

		$this->assertSame( 200, $this->webhook( array( 'event_type' => 'BILLING.PLAN.CREATED' ) )->get_status(), 'Events nothing is done with are accepted unverified.' );
		$this->assertCount( 0, $this->paypal_calls( $verify ) );

		foreach ( array( 'https://evil.example/cert.pem', 'https://paypal.com.evil.example/cert', 'https://notpaypal.com/cert', 'http://api.paypal.com/cert' ) as $cert_url ) {
			$this->assertSame( 400, $this->webhook( $event, $cert_url )->get_status(), $cert_url );
		}

		$this->assertCount( 0, $this->paypal_calls( $verify ), 'Certificates not hosted by PayPal are refused without asking PayPal.' );

		// Four failures so far; sixteen more use up the allowance.
		for ( $i = 0; $i < 16; $i++ ) {
			$this->assertSame( 400, $this->webhook( $event )->get_status() );
		}

		$this->assertCount( 16, $this->paypal_calls( $verify ) );
		$this->assertSame( 429, $this->webhook( $event )->get_status() );
		$this->assertCount( 16, $this->paypal_calls( $verify ), 'A sender that keeps failing is no longer checked with PayPal.' );
	}

	// Authorization L8: guessing coupon codes.

	public function test_coupon_errors_do_not_tell_real_codes_from_wrong_ones(): void {
		$other = self::factory()->post->create(
			array(
				'post_type'   => get_post_type( $this->trip ),
				'post_status' => 'publish',
			)
		);

		$this->coupon(
			array(
				'code'          => 'EXPIRED',
				'discount_type' => 'percent',
				'amount'        => '10',
				'expires_at'    => '2020-01-01',
			)
		);
		$this->coupon(
			array(
				'code'          => 'ELSEWHERE',
				'discount_type' => 'percent',
				'amount'        => '10',
				'trip_ids'      => array( $other ),
			)
		);
		$this->coupon(
			array(
				'code'          => 'USEDUP',
				'discount_type' => 'percent',
				'amount'        => '10',
				'usage_limit'   => 1,
			)
		);
		$this->coupon(
			array(
				'code'          => 'OFF',
				'discount_type' => 'percent',
				'amount'        => '10',
				'status'        => 'inactive',
			)
		);

		global $wpdb;
		$wpdb->update( Schema::table( 'coupons' ), array( 'usage_count' => 1 ), array( 'code' => 'USEDUP' ) );

		$messages = array();

		foreach ( array( 'NOSUCHCODE', 'EXPIRED', 'ELSEWHERE', 'USEDUP', 'OFF' ) as $code ) {
			$quote = $this->api( 'POST', '/quote', $this->selection() + array( 'coupon' => $code ) );
			$this->assertSame( 200, $quote->get_status() );
			$messages[ $code ] = wp_json_encode( $quote->get_data()['messages'] );
		}

		$this->assertCount( 1, array_unique( $messages ), wp_json_encode( $messages ) );
	}

	public function test_wrong_coupon_codes_have_a_small_allowance(): void {
		remove_filter( 'wpitravel_rate_limit', '__return_zero' );
		$this->coupon(
			array(
				'code'          => 'SPRING',
				'discount_type' => 'percent',
				'amount'        => '10',
			)
		);

		// Quotes with a working code, or none, never count.
		for ( $i = 0; $i < 12; $i++ ) {
			$this->assertSame( 200, $this->api( 'POST', '/quote', $this->selection() + array( 'coupon' => 'SPRING' ) )->get_status() );
			$this->assertSame( 200, $this->api( 'POST', '/quote', $this->selection() )->get_status() );
		}

		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertSame( 200, $this->api( 'POST', '/quote', $this->selection() + array( 'coupon' => 'GUESS' . $i ) )->get_status() );
		}

		$blocked = $this->api( 'POST', '/quote', $this->selection() + array( 'coupon' => 'SPRING' ) );
		$this->assertSame( 429, $blocked->get_status(), 'After ten wrong codes, coupons wait.' );
		$this->assertSame( 200, $this->api( 'POST', '/quote', $this->selection() )->get_status(), 'Plain quotes go on.' );
	}

	public function test_rate_limiter_can_look_without_counting(): void {
		remove_filter( 'wpitravel_rate_limit', '__return_zero' );

		$this->assertFalse( RateLimiter::is_over( 'audit_test', 2, 60 ) );
		$this->assertFalse( RateLimiter::is_over( 'audit_test', 2, 60 ), 'Looking does not count.' );
		RateLimiter::hit( 'audit_test', 2, 60 );
		RateLimiter::hit( 'audit_test', 2, 60 );
		$this->assertTrue( RateLimiter::is_over( 'audit_test', 2, 60 ) );
		$this->assertFalse( RateLimiter::is_over( 'audit_test', 2, 60, 'email:someone' ), 'Counters are kept per subject.' );
	}

	// Input/output L1: the announcement form.

	public function test_no_input_sanitizing_suppressions(): void {
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( WPITRAVEL_PATH . 'src', \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $iterator as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$this->assertStringNotContainsString( 'InputNotSanitized', (string) file_get_contents( $file->getPathname() ), $file->getPathname() ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Source scan.
			}
		}
	}

	public function test_announcement_fields_sent_as_arrays_are_ignored(): void {
		$clean = AnnouncementBar::sanitize(
			array(
				'id'          => array( 'x' ),
				'count_label' => array( 'x' ),
				'exclude'     => array( 'x' ),
				'bg'          => array( '#fff' ),
				'position'    => array( 'top' ),
				'start'       => array( '2030-01-01T10:00' ),
				'messages'    => array(
					array(
						'text'  => array( 'x' ),
						'label' => array( 'x' ),
						'url'   => array( 'x' ),
					),
					array(
						'text'  => 'Sale <strong>now</strong><script>x</script>',
						'label' => 'Tom & Jerry',
						'url'   => 'https://example.org/?a=1&b=2',
					),
				),
			)
		);

		$this->assertSame( 'main', $clean['id'] );
		$this->assertSame( '', $clean['count_label'] );
		$this->assertSame( '', $clean['start'] );
		$this->assertCount( 1, $clean['messages'] );
		// WordPress 7.2's kses also drops the script's text; older versions keep it.
		$this->assertContains( $clean['messages'][0]['text'], array( 'Sale <strong>now</strong>x', 'Sale <strong>now</strong>' ) );
		$this->assertSame( 'Tom & Jerry', $clean['messages'][0]['label'] );
		$this->assertSame( 'https://example.org/?a=1&b=2', $clean['messages'][0]['url'] );
	}

	// Input/output L2: uninstall.

	public function test_uninstall_deletes_the_untouched_my_bookings_page(): void {
		$delete = new \ReflectionMethod( Uninstaller::class, 'delete_account_page' );
		$delete->setAccessible( true );

		$untouched = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => "<!-- wp:shortcode -->\n[" . AccountPage::SHORTCODE . "]\n<!-- /wp:shortcode -->",
			)
		);
		$edited    = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_content' => '<p>Welcome back.</p>[' . AccountPage::SHORTCODE . ']',
			)
		);
		$post      = self::factory()->post->create( array( 'post_content' => '[' . AccountPage::SHORTCODE . ']' ) );

		$delete->invoke( null, $untouched );
		$delete->invoke( null, $edited );
		$delete->invoke( null, $post );
		$delete->invoke( null, 0 );

		$this->assertNull( get_post( $untouched ) );
		$this->assertNotNull( get_post( $edited ), 'A page the owner wrote on is kept.' );
		$this->assertNotNull( get_post( $post ), 'Only pages are deleted.' );
	}

	// Input/output L4: the sender address.

	public function test_from_email_is_one_address(): void {
		$options = wpitravel()->options();

		$list = $options->update( array( 'emails' => array( 'from_email' => 'a@example.com, b@example.com' ) ) );
		$this->assertWPError( $list );

		$this->assertIsArray( $options->update( array( 'emails' => array( 'from_email' => 'bookings@example.com' ) ) ) );
		$this->assertIsArray( $options->update( array( 'emails' => array( 'admin_recipients' => 'a@example.com, b@example.com' ) ) ) );

		// A list saved by an older version no longer breaks the From header.
		$stored                         = (array) get_option( \WPInterface\Travel\Options::OPTION );
		$stored['emails']['from_email'] = 'a@example.com,b@example.com';
		update_option( \WPInterface\Travel\Options::OPTION, $stored );
		$options->flush();
		reset_phpmailer_instance();

		$this->booked();
		$this->assertNotEmpty( $this->mail_to( 'ada@example.com' ) );
		$this->assertStringNotContainsString( 'b@example.com', implode( "\n", (array) tests_retrieve_phpmailer_instance()->mock_sent[0]['header'] ) );
	}

	// Source scan: validation regexes.

	public function test_validation_regexes_end_with_z_not_dollar(): void {
		$flagged  = array();
		$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( WPITRAVEL_PATH . 'src', \FilesystemIterator::SKIP_DOTS ) );

		foreach ( $iterator as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}

			foreach ( file( $file->getPathname() ) as $number => $line ) {
				// preg_match( '/^…$/flags' with any delimiter; "m" patterns mean $ per line.
				if ( preg_match_all( '/preg_match\(\s*([\'"])(.)\^.*?\$\2([a-zA-Z]*)\1/', $line, $found, PREG_SET_ORDER ) ) {
					foreach ( $found as $pattern ) {
						if ( false === strpos( $pattern[3], 'm' ) ) {
							$flagged[] = basename( $file->getPathname() ) . ':' . ( $number + 1 );
						}
					}
				}
			}
		}

		$this->assertSame( array(), $flagged, 'A "$" anchor also matches before a trailing newline. End validation patterns with \z.' );

		// The scan itself: it must catch the bad form and leave the good ones.
		$scan = '/preg_match\(\s*([\'"])(.)\^.*?\$\2([a-zA-Z]*)\1/';
		$this->assertSame( 1, preg_match( $scan, 'if ( preg_match( \'/^[a-z]+$/\', $x ) ) {' ) );
		$this->assertSame( 1, preg_match( $scan, 'preg_match( "~^\d+$~i", $x )' ) );
		$this->assertSame( 0, preg_match( $scan, 'if ( preg_match( \'/^[a-z]+\z/\', $x ) ) {' ) );
	}
}
