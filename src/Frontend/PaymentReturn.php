<?php
/**
 * Return from a payment provider.
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Frontend;

use WPInterface\Travel\Booking\BookingAccess;
use WPInterface\Travel\Booking\BookingRepository;
use WPInterface\Travel\Payments\Gateways;
use WPInterface\Travel\Support\Multilingual;

defined( 'ABSPATH' ) || exit;

/**
 * Handles /?wpitravel_payment_return={gateway}&booking={key}…, then sends the
 * customer back to the trip page, where the booking widget shows the result.
 */
final class PaymentReturn {

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_handle' ), 1 );
	}

	/**
	 * Handles a return request.
	 *
	 * The provider sends the customer back here with no WordPress nonce (it
	 * cannot carry one, and a guest's nonce is the same for every guest). The
	 * proof is the booking's signed token, which the gateway put in the return
	 * address when it started the payment. Nothing changes unless it matches:
	 * the booking key and the provider's order ID alone are not enough, as
	 * staff who can only view bookings see both.
	 */
	public function maybe_handle(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- No nonce can come back from the provider; the signed booking token below is checked before anything changes.
		if ( empty( $_GET['wpitravel_payment_return'] ) || ! is_string( $_GET['wpitravel_payment_return'] ) ) {
			return;
		}

		$gateway = Gateways::get( sanitize_key( wp_unslash( $_GET['wpitravel_payment_return'] ) ) );
		$key     = isset( $_GET['booking'] ) && is_string( $_GET['booking'] ) ? sanitize_key( wp_unslash( $_GET['booking'] ) ) : '';
		$token   = isset( $_GET['wpitravel_token'] ) && is_string( $_GET['wpitravel_token'] ) ? sanitize_key( wp_unslash( $_GET['wpitravel_token'] ) ) : '';
		// phpcs:enable

		$booking = '' !== $key ? ( new BookingRepository() )->find_by_key( $key ) : null;
		$proven  = $booking && '' !== $token && hash_equals( BookingAccess::token( $booking ), $token );

		nocache_headers();

		if ( ! $booking ) {
			wp_safe_redirect( add_query_arg( 'wpitravel_result', 'failed', home_url( '/' ) ) );
			exit;
		}

		// Without the token nothing is changed and nothing about the booking
		// is shown; the provider's webhook still settles the payment.
		$result = $gateway && $proven ? $gateway->handle_return( $this->provider_params( $key, $token ) ) : 'pending';
		$target = get_permalink( Multilingual::translated_id( (int) $booking['trip_id'] ) );
		$args   = array( 'wpitravel_result' => $result );

		if ( $proven ) {
			$booking = ( new BookingRepository() )->find( $booking['id'] );

			$args['wpitravel_booking'] = $booking['booking_key'];
			$args['wpitravel_number']  = $booking['number'];
			$args['wpitravel_token']   = $token;
		}

		wp_safe_redirect( add_query_arg( $args, $target ? $target : home_url( '/' ) ) . '#wpitravel-booking' );
		exit;
	}

	/**
	 * The return parameters for the gateway, read only after the booking's
	 * token was checked: the provider's own ones (PayPal: token, cancel;
	 * others: session or order IDs) plus the checked booking key and token.
	 *
	 * @param string $key   Booking key, checked.
	 * @param string $token Booking token, checked.
	 * @return array<string, string>
	 */
	private function provider_params( string $key, string $token ): array {
		$params = array();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Called after the signed booking token was checked.
		foreach ( array_slice( array_keys( $_GET ), 0, 20 ) as $name ) {
			$name = (string) $name;

			if ( sanitize_key( $name ) === $name && isset( $_GET[ $name ] ) && is_string( $_GET[ $name ] ) ) {
				$params[ $name ] = sanitize_text_field( wp_unslash( $_GET[ $name ] ) );
			}
		}
		// phpcs:enable

		$params['booking']         = $key;
		$params['wpitravel_token'] = $token;

		return $params;
	}
}
