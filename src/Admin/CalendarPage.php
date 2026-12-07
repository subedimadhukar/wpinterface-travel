<?php
/**
 * Calendar of all trips' departures.
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Admin;

use WPInterface\Travel\Content\PostTypes;
use WPInterface\Travel\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Travel → Calendar: a month of departures across all trips, with how full
 * each one is, and the day's departures with links to the traveler list,
 * the bookings and the trip.
 */
final class CalendarPage {

	public const SLUG = 'wpitravel-calendar';

	/**
	 * Hook suffix.
	 *
	 * @var string
	 */
	private string $hook = '';

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), 9 );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Screen URL.
	 */
	public static function url(): string {
		return admin_url( 'edit.php?post_type=' . PostTypes::TRIP . '&page=' . self::SLUG );
	}

	/**
	 * Adds the submenu after Bookings.
	 */
	public function add_page(): void {
		$hook = add_submenu_page(
			'edit.php?post_type=' . PostTypes::TRIP,
			__( 'Calendar', 'wpinterface-travel' ),
			__( 'Calendar', 'wpinterface-travel' ),
			Capabilities::VIEW_BOOKINGS,
			self::SLUG,
			array( $this, 'render' ),
			2
		);

		$this->hook = is_string( $hook ) ? $hook : '';
	}

	/**
	 * Loads the app.
	 *
	 * @param string $hook_suffix Screen.
	 */
	public function enqueue( $hook_suffix ): void {
		if ( '' === $this->hook || $hook_suffix !== $this->hook ) {
			return;
		}

		Assets::enqueue(
			'calendar',
			'wpitravelCalendar',
			array(
				'today'       => current_time( 'Y-m-d' ),
				'weekStart'   => (int) get_option( 'start_of_week', 1 ),
				'dateFormat'  => (string) get_option( 'date_format' ),
				'bookingsUrl' => BookingsPage::url(),
				'manifestUrl' => current_user_can( Capabilities::VIEW_BOOKINGS ) ? admin_url( 'edit.php?post_type=' . PostTypes::TRIP . '&page=' . ManifestPage::SLUG ) : '',
				'editTrip'    => current_user_can( 'edit_posts' ) ? admin_url( 'post.php?action=edit&post=' ) : '',
				'newTripUrl'  => current_user_can( 'edit_posts' ) ? admin_url( 'post-new.php?post_type=' . PostTypes::TRIP ) : '',
			),
			array( 'wpitravel-admin-shell' )
		);
	}

	/**
	 * Page shell.
	 */
	public function render(): void {
		echo '<div class="wrap">';

		if ( ! wp_script_is( 'wpitravel-calendar', 'enqueued' ) ) {
			echo '<h1>' . esc_html__( 'Calendar', 'wpinterface-travel' ) . '</h1>';
			echo wp_kses_post( Assets::missing_build_notice() );
		}

		echo '<div id="wpitravel-calendar"></div></div>';
	}
}
