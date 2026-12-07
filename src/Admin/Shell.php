<?php
/**
 * The frame around every Travel admin screen.
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Admin;

use WPInterface\Travel\Content\PostTypes;
use WPInterface\Travel\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Draws one header on the plugin's own screens (the dashboard, bookings,
 * the trip list, settings, add-on pages under the Travel menu): the name,
 * a search, "New booking" and tabs for the sections. It is plain HTML from
 * PHP, so it is there before any script runs. The tabs are the Travel
 * menu's own items, so add-on pages appear by themselves and capabilities
 * are respected.
 *
 * The block editor (editing a trip) keeps WordPress's full-screen layout
 * and gets no frame.
 */
final class Shell {

	/**
	 * Pages shown as tabs, in this order; other pages of the Travel menu
	 * go under "More".
	 */
	private const MAIN = array( 'wpitravel-dashboard', 'wpitravel-bookings', 'wpitravel-calendar', 'edit.php?post_type=wpitravel_trip', 'wpitravel-enquiries', 'wpitravelpro-reports', 'wpitravel-settings', 'wpitravel-pro' );

	/**
	 * Registers hooks.
	 */
	public function register(): void {
		add_filter( 'admin_body_class', array( $this, 'body_class' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ), 5 );
		add_action( 'in_admin_header', array( $this, 'render' ) );
	}

	/**
	 * Whether this is one of the plugin's screens that gets the frame.
	 */
	public static function is_travel_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || PostTypes::TRIP !== $screen->post_type || 'post' === $screen->base ) {
			return false;
		}

		/**
		 * Filters whether a Travel admin screen gets the plugin's frame
		 * (header, tabs and styles).
		 *
		 * @param bool       $show   Whether to show it.
		 * @param \WP_Screen $screen Screen.
		 */
		return (bool) apply_filters( 'wpitravel_admin_frame', true, $screen );
	}

	/**
	 * Marks the body, so styles apply to these screens only.
	 *
	 * @param string $classes Classes.
	 */
	public function body_class( $classes ): string {
		return self::is_travel_screen() ? $classes . ' wpitravel-admin ' : (string) $classes;
	}

	/**
	 * Styles and the search script, on the plugin's screens only.
	 */
	public function enqueue(): void {
		if ( ! self::is_travel_screen() ) {
			return;
		}

		Assets::enqueue(
			'admin-shell',
			'wpitravelShell',
			array(
				'bookingsUrl' => BookingsPage::url(),
				'canSearch'   => current_user_can( Capabilities::VIEW_BOOKINGS ),
				'canTrips'    => current_user_can( 'edit_posts' ),
				'editTrip'    => admin_url( 'post.php?action=edit&post=' ),
				'text'        => array(
					'booking' => __( 'Booking', 'wpinterface-travel' ),
					'trip'    => __( 'Trip', 'wpinterface-travel' ),
					'goTo'    => __( 'Go to', 'wpinterface-travel' ),
					'nothing' => __( 'Nothing found.', 'wpinterface-travel' ),
					'loading' => __( 'Searching…', 'wpinterface-travel' ),
					/* translators: %d: number of results. */
					'results' => __( '%d results', 'wpinterface-travel' ),
				),
			),
			array()
		);
	}

	/**
	 * The Travel menu's items the current user may open.
	 *
	 * @return list<array{slug: string, label: string, count: int, url: string, current: bool}>
	 */
	public static function items(): array {
		global $submenu, $plugin_page, $pagenow, $taxnow;

		$parent = 'edit.php?post_type=' . PostTypes::TRIP;
		$items  = array();

		foreach ( (array) ( $submenu[ $parent ] ?? array() ) as $item ) {
			if ( ! is_array( $item ) || ! isset( $item[0], $item[1], $item[2] ) || ! current_user_can( (string) $item[1] ) ) {
				continue;
			}

			$slug  = (string) $item[2];
			$count = preg_match( '/pending-count[^>]*>\s*([\d.,\s]+)</', (string) $item[0], $found ) ? (int) preg_replace( '/\D/', '', $found[1] ) : 0;
			$label = trim( wp_strip_all_tags( (string) preg_replace( '/<span[^>]*awaiting-mod.*$/s', '', (string) $item[0] ) ) );
			$file  = false !== strpos( $slug, '.php' );

			if ( $file ) {
				$current = ! $plugin_page && 0 === strpos( $slug, (string) $pagenow ) && ( false !== strpos( $slug, 'taxonomy=' ) ? false !== strpos( $slug, 'taxonomy=' . $taxnow . '&' ) : ! $taxnow );
			} else {
				$current = $plugin_page === $slug;
			}

			$items[] = array(
				'slug'    => $slug,
				'label'   => $label,
				'count'   => $count,
				'url'     => $file ? admin_url( $slug ) : add_query_arg( 'page', $slug, admin_url( $parent ) ),
				'current' => $current,
			);
		}

		return $items;
	}

	/**
	 * Prints the frame.
	 */
	public function render(): void {
		if ( ! self::is_travel_screen() ) {
			return;
		}

		$main = array();
		$more = array();

		foreach ( self::items() as $item ) {
			$place = array_search( $item['slug'], self::MAIN, true );

			// "Add New Trip" is a button on the trip list already.
			if ( 0 === strpos( $item['slug'], 'post-new.php' ) ) {
				continue;
			}

			if ( false === $place ) {
				$more[] = $item;
			} else {
				$main[ $place ] = $item;
			}
		}

		ksort( $main );

		/**
		 * Filters the name shown in the Travel admin header (Pro: white label).
		 *
		 * @param string $name Name.
		 */
		$name     = (string) apply_filters( 'wpitravel_admin_brand', __( 'WPInterface Travel', 'wpinterface-travel' ) );
		$can_book = current_user_can( Capabilities::MANAGE_BOOKINGS );
		$in_more  = (bool) array_filter( $more, static fn( array $item ): bool => $item['current'] );
		?>
		<div class="wpit-frame">
			<div class="wpit-frame__top">
				<span class="wpit-frame__mark" aria-hidden="true">
					<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M3 18l6-10 4 6 2-3 6 7z"/><circle cx="17" cy="6" r="2"/></svg>
				</span>
				<span class="wpit-frame__name"><?php echo esc_html( $name ); ?></span>
				<span class="wpit-frame__grow"></span>
				<?php if ( current_user_can( Capabilities::VIEW_BOOKINGS ) || current_user_can( 'edit_posts' ) ) : ?>
					<button type="button" class="wpit-frame__search" data-wpit-search aria-haspopup="dialog">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7"/><path d="M20 20l-3.5-3.5"/></svg>
						<span><?php esc_html_e( 'Search bookings and trips', 'wpinterface-travel' ); ?></span>
						<kbd aria-hidden="true">/</kbd>
					</button>
				<?php endif; ?>
				<?php if ( $can_book ) : ?>
					<a class="wpit-btn is-primary" href="<?php echo esc_url( BookingsPage::url( array( 'action' => 'new' ) ) ); ?>"><?php esc_html_e( 'New booking', 'wpinterface-travel' ); ?></a>
				<?php endif; ?>
			</div>
			<nav class="wpit-frame__tabs" aria-label="<?php esc_attr_e( 'Travel sections', 'wpinterface-travel' ); ?>">
				<?php foreach ( $main as $item ) : ?>
					<a href="<?php echo esc_url( $item['url'] ); ?>" <?php echo $item['current'] ? 'aria-current="page"' : ''; ?>>
						<?php echo esc_html( $item['label'] ); ?>
						<?php if ( $item['count'] > 0 ) : ?>
							<span class="wpit-frame__count"><?php echo esc_html( number_format_i18n( $item['count'] ) ); ?></span>
						<?php endif; ?>
					</a>
				<?php endforeach; ?>
				<?php if ( $more ) : ?>
					<details class="wpit-frame__more">
						<summary <?php echo $in_more ? 'aria-current="page"' : ''; ?>><?php esc_html_e( 'More', 'wpinterface-travel' ); ?></summary>
						<div class="wpit-frame__menu">
							<?php foreach ( $more as $item ) : ?>
								<a href="<?php echo esc_url( $item['url'] ); ?>" <?php echo $item['current'] ? 'aria-current="page"' : ''; ?>>
									<?php echo esc_html( $item['label'] ); ?>
									<?php if ( $item['count'] > 0 ) : ?>
										<span class="wpit-frame__count"><?php echo esc_html( number_format_i18n( $item['count'] ) ); ?></span>
									<?php endif; ?>
								</a>
							<?php endforeach; ?>
						</div>
					</details>
				<?php endif; ?>
			</nav>
		</div>
		<?php
	}
}
