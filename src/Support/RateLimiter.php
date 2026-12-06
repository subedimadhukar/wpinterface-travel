<?php
/**
 * Request rate limits.
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Counts requests per IP in fixed windows, stored in transients.
 *
 * The IP is REMOTE_ADDR. Behind a proxy or CDN, a site can supply the real
 * client IP with the `wpitravel_client_ip` filter.
 */
final class RateLimiter {

	/**
	 * Counts a request and reports whether it is within the limit.
	 *
	 * @param string $bucket Name of the limited action.
	 * @param int    $limit  Requests allowed per window.
	 * @param int    $window Window length in seconds.
	 * @param string $who    Who or what is counted ('' = the client, see client_key()),
	 *                       e.g. a hashed email address for limits per recipient.
	 */
	public static function hit( string $bucket, int $limit, int $window, string $who = '' ): bool {
		$limit = self::limit( $bucket, $limit );

		if ( $limit <= 0 ) {
			return true;
		}

		$key   = self::key( $bucket, $window, $who );
		$count = (int) get_transient( $key ) + 1;

		set_transient( $key, $count, $window );

		return $count <= $limit;
	}

	/**
	 * Whether the limit is already used up, without counting this request.
	 *
	 * For limits that only count failures (wrong coupon codes, unverified
	 * webhooks): check this first, and call hit() when the attempt failed.
	 *
	 * @param string $bucket Name of the limited action.
	 * @param int    $limit  Failures allowed per window.
	 * @param int    $window Window length in seconds.
	 * @param string $who    Who or what is counted ('' = the client).
	 */
	public static function is_over( string $bucket, int $limit, int $window, string $who = '' ): bool {
		$limit = self::limit( $bucket, $limit );

		return $limit > 0 && (int) get_transient( self::key( $bucket, $window, $who ) ) >= $limit;
	}

	/**
	 * The limit for an action, after the site's filter.
	 *
	 * @param string $bucket Action.
	 * @param int    $limit  Default limit.
	 */
	private static function limit( string $bucket, int $limit ): int {
		/**
		 * Filters the request limit for an action. Return 0 to disable it.
		 *
		 * @param int    $limit  Requests per window.
		 * @param string $bucket Action, e.g. "bookings".
		 */
		return (int) apply_filters( 'wpitravel_rate_limit', $limit, $bucket );
	}

	/**
	 * Transient name of the current window's counter.
	 *
	 * @param string $bucket Action.
	 * @param int    $window Window length in seconds.
	 * @param string $who    Who or what is counted ('' = the client).
	 */
	private static function key( string $bucket, int $window, string $who ): string {
		$slot = (int) floor( time() / $window );

		return 'wpitravel_rl_' . md5( $bucket . '|' . ( '' !== $who ? $who : self::client_key() ) . '|' . $slot );
	}

	/**
	 * Who is asking, for limits: the logged-in user, else the IP. IPv6
	 * addresses count per /64 network, since one connection usually gets a
	 * whole /64 and could otherwise rotate addresses to dodge limits.
	 */
	public static function client_key(): string {
		$user = get_current_user_id();

		if ( $user > 0 ) {
			return 'user:' . $user;
		}

		return 'ip:' . self::network( self::client_ip() );
	}

	/**
	 * An IP address as counted for limits: IPv4 as it is, IPv6 as its /64.
	 *
	 * @param string $ip IP address.
	 */
	public static function network( string $ip ): string {
		if ( false !== filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = (string) inet_pton( $ip );
			$ip     = bin2hex( substr( $packed, 0, 8 ) ) . '::/64';
		}

		return $ip;
	}

	/**
	 * The client IP, validated.
	 */
	public static function client_ip(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Filters the client IP, e.g. to read a trusted proxy header.
		 *
		 * @param string $ip REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'wpitravel_client_ip', $ip );

		return false !== filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
