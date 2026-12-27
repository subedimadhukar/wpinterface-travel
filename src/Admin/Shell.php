<?php
/**
 * The frame around every Travel admin screen.
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Admin;

use WPInterface\Travel\Content\PostTypes;
use WPInterface\Travel\Enquiries\Enquiries;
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
	 * SVG tags and attributes the menu icons use, for wp_kses().
	 */
	private const SVG = array(
		'svg'    => array(
			'class'           => true,
			'width'           => true,
			'height'          => true,
			'viewbox'         => true,
			'fill'            => true,
			'stroke'          => true,
			'stroke-width'    => true,
			'stroke-linecap'  => true,
			'stroke-linejoin' => true,
			'aria-hidden'     => true,
			'focusable'       => true,
		),
		'path'   => array(
			'd'                => true,
			'stroke-dasharray' => true,
		),
		'rect'   => array(
			'x'      => true,
			'y'      => true,
			'width'  => true,
			'height' => true,
			'rx'     => true,
		),
		'circle' => array(
			'cx' => true,
			'cy' => true,
			'r'  => true,
		),
	);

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

		if ( ! $screen || 'post' === $screen->base ) {
			return false;
		}

		// A Travel menu page opened as admin.php?page=… has no post type,
		// so it is recognised by its slug in the Travel menu.
		if ( PostTypes::TRIP !== $screen->post_type && ! self::in_menu() ) {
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
	 * Whether the page being shown is one of the Travel menu's own pages.
	 */
	private static function in_menu(): bool {
		global $submenu, $plugin_page;

		if ( ! is_string( $plugin_page ) || '' === $plugin_page ) {
			return false;
		}

		foreach ( (array) ( $submenu[ 'edit.php?post_type=' . PostTypes::TRIP ] ?? array() ) as $item ) {
			if ( is_array( $item ) && isset( $item[2] ) && $plugin_page === $item[2] ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Marks the body, so styles apply to these screens only.
	 *
	 * @param string $classes Classes.
	 */
	public function body_class( $classes ): string {
		if ( ! self::is_travel_screen() ) {
			return (string) $classes;
		}

		/**
		 * Filters whether WordPress's admin menu folds to icons on Travel
		 * screens, to give the Travel frame its room.
		 *
		 * @param bool $fold Whether to fold it.
		 */
		$fold = (bool) apply_filters( 'wpitravel_fold_admin_menu', true );

		return $classes . ' wpitravel-admin' . ( $fold && false === strpos( (string) $classes, 'folded' ) ? ' folded' : '' ) . ' ';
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
	 * An icon for a menu item, picked by its slug.
	 *
	 * @param string $slug Menu slug.
	 */
	private static function icon( string $slug ): string {
		$paths = array(
			'dashboard'   => '<rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/>',
			'bookings'    => '<path d="M6 3h9l4 4v14H6z"/><path d="M9 12h7M9 16h5"/>',
			'calendar'    => '<rect x="3" y="5" width="18" height="16" rx="3"/><path d="M3 10h18M8 3v4M16 3v4"/>',
			'trip'        => '<path d="M3 20l6-10 4 6 3-4 5 8z"/><circle cx="17" cy="6" r="2"/>',
			'enquiries'   => '<path d="M4 5h16v11H9l-5 4z"/>',
			'reports'     => '<path d="M4 20V10M10 20V4M16 20v-7M21 20H3"/>',
			'settings'    => '<path d="M9.2 5.3 L10.2 2.6 L13.8 2.6 L14.8 5.3 L14.8 5.3 L17.4 4.0 L20.0 6.6 L18.7 9.2 L18.7 9.2 L21.4 10.2 L21.4 13.8 L18.7 14.8 L18.7 14.8 L20.0 17.4 L17.4 20.0 L14.8 18.7 L14.8 18.7 L13.8 21.4 L10.2 21.4 L9.2 18.7 L9.2 18.7 L6.6 20.0 L4.0 17.4 L5.3 14.8 L5.3 14.8 L2.6 13.8 L2.6 10.2 L5.3 9.2 L5.3 9.2 L4.0 6.6 L6.6 4.0 L9.2 5.3z"/><circle cx="12" cy="12" r="3"/>',
			'pro'         => '<path d="M12 3l2.6 5.6 6 .7-4.5 4.1 1.2 6L12 16.4 6.7 19.4l1.2-6L3.4 9.3l6-.7z"/>',
			'coupons'     => '<path d="M3 9V5h18v4a3 3 0 000 6v4H3v-4a3 3 0 000-6z"/><path d="M14 5v14" stroke-dasharray="2 2"/>',
			'emails'      => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="M3 7l9 6 9-6"/>',
			'destination' => '<path d="M12 21s-7-6.2-7-11a7 7 0 0114 0c0 4.8-7 11-7 11z"/><circle cx="12" cy="10" r="2.5"/>',
			'activity'    => '<circle cx="12" cy="12" r="9"/><path d="M15.5 8.5l-2 5-5 2 2-5z"/>',
			'trip_type'   => '<path d="M3 12V3h9l9 9-9 9z"/><circle cx="7.5" cy="7.5" r="1.5"/>',
			'announce'    => '<path d="M3 10v4h4l7 4V6L7 10z"/><path d="M18 9a4 4 0 010 6"/>',
			'review'      => '<path d="M12 20s-7-4.4-7-10a4 4 0 017-2.6A4 4 0 0119 10c0 5.6-7 10-7 10z"/>',
			'manifest'    => '<path d="M9 4h6v3H9z"/><path d="M6 6H5v15h14V6h-1"/><path d="M9 12h6M9 16h4"/>',
		);
		$keys  = array(
			'dashboard'             => 'dashboard',
			'calendar'              => 'calendar',
			'enquiries'             => 'enquiries',
			'manifest'              => 'manifest',
			'traveler'              => 'manifest',
			'bookings'              => 'bookings',
			'report'                => 'reports',
			'settings'              => 'settings',
			'setup'                 => 'settings',
			'-pro'                  => 'pro',
			'coupon'                => 'coupons',
			'email'                 => 'emails',
			'wpitravel_destination' => 'destination',
			'wpitravel_activity'    => 'activity',
			'wpitravel_trip_type'   => 'trip_type',
			'announce'              => 'announce',
			'review'                => 'review',
			'post_type='            => 'trip',
		);
		$path  = '<circle cx="12" cy="12" r="3.5"/>';

		foreach ( $keys as $needle => $key ) {
			if ( false !== strpos( $slug, $needle ) ) {
				$path = $paths[ $key ];
				break;
			}
		}

		return '<svg class="wpit-side__icon" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' . $path . '</svg>';
	}

	/**
	 * One link of the side menu.
	 *
	 * @param array{slug: string, label: string, count: int, url: string, current: bool} $item Item.
	 * @param bool                                                                       $sub  Whether it is a sub item.
	 */
	private static function link( array $item, bool $sub = false ): void {
		$alert = in_array( $item['slug'], array( 'wpitravel-bookings' ), true );
		?>
		<a class="wpit-side__link<?php echo $sub ? ' is-sub' : ''; ?>" href="<?php echo esc_url( $item['url'] ); ?>" <?php echo $item['current'] ? 'aria-current="page"' : ''; ?>>
			<?php
			if ( ! $sub ) {
				echo wp_kses( self::icon( $item['slug'] ), self::SVG );
			}
			?>
			<span class="wpit-side__label"><?php echo esc_html( $item['label'] ); ?></span>
			<?php if ( $item['count'] > 0 ) : ?>
				<span class="wpit-side__count<?php echo $alert ? ' is-alert' : ''; ?>"><?php echo esc_html( number_format_i18n( $item['count'] ) ); ?></span>
			<?php endif; ?>
		</a>
		<?php
	}

	/**
	 * Letters for an avatar.
	 *
	 * @param string $name Name.
	 */
	private static function initials( string $name ): string {
		$parts = preg_split( '/\s+/u', trim( $name ), -1, PREG_SPLIT_NO_EMPTY );
		$parts = is_array( $parts ) ? $parts : array();
		$out   = '';

		foreach ( array_slice( $parts, 0, 2 ) as $part ) {
			$out .= function_exists( 'mb_substr' ) ? mb_substr( $part, 0, 1 ) : substr( $part, 0, 1 );
		}

		return function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $out ) : strtoupper( $out );
	}

	/**
	 * Prints the frame: a side menu, and a bar with search, "New booking",
	 * what needs you and who is signed in.
	 */
	public function render(): void {
		if ( ! self::is_travel_screen() ) {
			return;
		}

		$main  = array();
		$terms = array();
		$more  = array();

		foreach ( self::items() as $item ) {
			$place = array_search( $item['slug'], self::MAIN, true );

			// "Add New Trip" is a button on the trip list already.
			if ( 0 === strpos( $item['slug'], 'post-new.php' ) ) {
				continue;
			}

			if ( 0 === strpos( $item['slug'], 'edit-tags.php' ) ) {
				$terms[] = $item;
			} elseif ( false === $place ) {
				$more[] = $item;
			} else {
				$main[ $place ] = $item;
			}
		}

		ksort( $main );

		/**
		 * Filters the name shown in the Travel admin header (an add-on: white label).
		 *
		 * @param string $name Name.
		 */
		$name     = (string) apply_filters( 'wpitravel_admin_brand', __( 'WPInterface Travel', 'wpinterface-travel' ) );
		$can_book = current_user_can( Capabilities::MANAGE_BOOKINGS );
		$user     = wp_get_current_user();
		$roles    = wp_roles()->role_names;
		$role     = $user->roles ? translate_user_role( (string) ( $roles[ $user->roles[0] ] ?? '' ) ) : '';
		$waiting  = array_sum( array_column( $main, 'count' ) ) + array_sum( array_column( $more, 'count' ) );
		$messages = current_user_can( Capabilities::MANAGE_ENQUIRIES ) ? ( new Enquiries() )->paginate( 'new', '', 1, 3 )['items'] : array();
		$inbox    = admin_url( 'edit.php?post_type=' . PostTypes::TRIP . '&page=wpitravel-enquiries' );
		$tones    = array( 'is-sun', 'is-rose', 'is-violet', 'is-sea', 'is-leaf' );
		?>
		<div class="wpit-frame">
			<aside class="wpit-side" aria-label="<?php esc_attr_e( 'Travel sections', 'wpinterface-travel' ); ?>">
				<a class="wpit-side__brand" href="<?php echo esc_url( DashboardPage::url() ); ?>">
					<span class="wpit-side__mark" aria-hidden="true">
						<svg width="20" height="20" viewBox="0 0 24 24" focusable="false"><path d="M12.4 10.2c-.5 3.8.1 7.6 1.6 10.8" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round"/><path d="M12.4 10.2C10.6 6.6 6.9 5.6 4 7.2c3.1 0 5.9 1 8.4 3z" fill="#fff"/><path d="M12.4 10.2c1.9-3.6 5.6-4.5 8.5-2.9-3.1 0-5.9 1-8.5 2.9z" fill="#fff"/><path d="M12.4 10.2c-2.7-1.2-6.4.1-7.4 3.3 1.9-1.8 4.5-2.8 7.4-3.3z" fill="#fff"/><path d="M12.4 10.2c2.7-1.2 6.4.1 7.4 3.3-1.9-1.8-4.5-2.8-7.4-3.3z" fill="#fff"/><path d="M5 21h14" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" opacity=".75"/><circle cx="19" cy="3.8" r="1.7" fill="#ffd166"/></svg>
					</span>
					<span><?php echo esc_html( $name ); ?></span>
				</a>
				<nav class="wpit-side__nav">
					<p class="wpit-side__group"><?php esc_html_e( 'Main', 'wpinterface-travel' ); ?></p>
					<?php
					foreach ( $main as $item ) {
						self::link( $item );

						if ( 0 === strpos( $item['slug'], 'edit.php' ) && $terms ) {
							echo '<div class="wpit-side__sub">';

							foreach ( $terms as $term ) {
								self::link( $term, true );
							}

							echo '</div>';
						}
					}
					?>
					<?php if ( $more ) : ?>
						<p class="wpit-side__group"><?php esc_html_e( 'Manage', 'wpinterface-travel' ); ?></p>
						<?php
						foreach ( $more as $item ) {
							self::link( $item );
						}
						?>
					<?php endif; ?>
					<?php if ( $messages ) : ?>
						<div class="wpit-side__people">
							<p class="wpit-side__group"><?php esc_html_e( 'New enquiries', 'wpinterface-travel' ); ?></p>
							<?php foreach ( $messages as $index => $message ) : ?>
								<a class="wpit-side__link" href="<?php echo esc_url( $inbox ); ?>">
									<span class="wpit-side__avatar <?php echo esc_attr( $tones[ $index % count( $tones ) ] ); ?>" aria-hidden="true"><?php echo esc_html( self::initials( (string) $message['name'] ) ); ?></span>
									<span class="wpit-side__label"><?php echo esc_html( '' !== $message['name'] ? (string) $message['name'] : (string) $message['email'] ); ?></span>
								</a>
							<?php endforeach; ?>
						</div>
					<?php endif; ?>
				</nav>
			</aside>
			<div class="wpit-bar">
				<a class="wpit-bar__brand" href="<?php echo esc_url( DashboardPage::url() ); ?>">
					<span class="wpit-side__mark" aria-hidden="true">
						<svg width="18" height="18" viewBox="0 0 24 24" focusable="false"><path d="M12.4 10.2c-.5 3.8.1 7.6 1.6 10.8" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round"/><path d="M12.4 10.2C10.6 6.6 6.9 5.6 4 7.2c3.1 0 5.9 1 8.4 3z" fill="#fff"/><path d="M12.4 10.2c1.9-3.6 5.6-4.5 8.5-2.9-3.1 0-5.9 1-8.5 2.9z" fill="#fff"/><path d="M12.4 10.2c-2.7-1.2-6.4.1-7.4 3.3 1.9-1.8 4.5-2.8 7.4-3.3z" fill="#fff"/><path d="M12.4 10.2c2.7-1.2 6.4.1 7.4 3.3-1.9-1.8-4.5-2.8-7.4-3.3z" fill="#fff"/><path d="M5 21h14" fill="none" stroke="#fff" stroke-width="1.6" stroke-linecap="round" opacity=".75"/><circle cx="19" cy="3.8" r="1.7" fill="#ffd166"/></svg>
					</span>
					<span class="screen-reader-text"><?php echo esc_html( $name ); ?></span>
				</a>
				<?php if ( current_user_can( Capabilities::VIEW_BOOKINGS ) || current_user_can( 'edit_posts' ) ) : ?>
					<button type="button" class="wpit-bar__search" data-wpit-search aria-haspopup="dialog">
						<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" aria-hidden="true" focusable="false"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg>
						<span><?php esc_html_e( 'Search bookings, trips and sections…', 'wpinterface-travel' ); ?></span>
						<kbd aria-hidden="true">/</kbd>
					</button>
				<?php endif; ?>
				<?php if ( $can_book ) : ?>
					<a class="wpit-btn is-primary wpit-bar__new" href="<?php echo esc_url( BookingsPage::url( array( 'action' => 'new' ) ) ); ?>">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M12 5v14M5 12h14"/></svg>
						<span><?php esc_html_e( 'New booking', 'wpinterface-travel' ); ?></span>
					</a>
				<?php endif; ?>
				<a class="wpit-bar__bell<?php echo $waiting > 0 ? ' has-dot' : ''; ?>" href="<?php echo esc_url( DashboardPage::url() ); ?>">
					<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 16v-5a6 6 0 0112 0v5l2 2H4z"/><path d="M10 20a2 2 0 004 0"/></svg>
					<span class="screen-reader-text">
						<?php
						echo esc_html(
							sprintf(
								/* translators: %s: number of things waiting. */
								_n( '%s thing needs you', '%s things need you', $waiting, 'wpinterface-travel' ),
								number_format_i18n( $waiting )
							)
						);
						?>
					</span>
				</a>
				<a class="wpit-bar__me" href="<?php echo esc_url( get_edit_profile_url() ); ?>">
					<span class="wpit-bar__who">
						<small><?php echo esc_html( $role ); ?></small>
						<b><?php echo esc_html( $user->display_name ); ?></b>
					</span>
					<span class="wpit-side__avatar is-sun is-large" aria-hidden="true"><?php echo esc_html( self::initials( $user->display_name ) ); ?></span>
				</a>
			</div>
			<?php $this->phone_nav( $main, $terms, $more, $messages, $inbox, $name ); ?>
		</div>
		<?php
	}

	/**
	 * Phones and small tablets: a tab bar at the bottom with the first
	 * sections and "More", which opens a sheet with every section. The
	 * sheet is a native popover, so it opens, closes on Escape or a tap
	 * outside, and keeps focus right without any script.
	 *
	 * @param array<int, array{slug: string, label: string, count: int, url: string, current: bool}> $main     Main sections.
	 * @param list<array{slug: string, label: string, count: int, url: string, current: bool}>       $terms    Trip taxonomies.
	 * @param list<array{slug: string, label: string, count: int, url: string, current: bool}>       $more     Other sections.
	 * @param list<array<string, mixed>>                                                             $messages New enquiries.
	 * @param string                                                                                 $inbox    Enquiries page.
	 * @param string                                                                                 $name     Brand name.
	 */
	private function phone_nav( array $main, array $terms, array $more, array $messages, string $inbox, string $name ): void {
		$tabs    = array_slice( array_values( $main ), 0, 4 );
		$all     = array_merge( array_values( $main ), $terms, $more );
		$in_more = (bool) array_filter( array_slice( $all, count( $tabs ) ), static fn( array $item ): bool => $item['current'] );
		$extra   = array_sum( array_column( array_slice( $all, count( $tabs ) ), 'count' ) );
		?>
		<nav class="wpit-tabbar" aria-label="<?php esc_attr_e( 'Travel sections', 'wpinterface-travel' ); ?>">
			<?php foreach ( $tabs as $item ) : ?>
				<a class="wpit-tabbar__item" href="<?php echo esc_url( $item['url'] ); ?>" <?php echo $item['current'] ? 'aria-current="page"' : ''; ?>>
					<span class="wpit-tabbar__icon">
						<?php echo wp_kses( self::icon( $item['slug'] ), self::SVG ); ?>
						<?php if ( $item['count'] > 0 ) : ?>
							<span class="wpit-tabbar__badge" aria-hidden="true"><?php echo esc_html( number_format_i18n( $item['count'] ) ); ?></span>
						<?php endif; ?>
					</span>
					<span class="wpit-tabbar__label"><?php echo esc_html( $item['label'] ); ?></span>
					<?php if ( $item['count'] > 0 ) : ?>
						<span class="screen-reader-text"><?php echo esc_html( '(' . number_format_i18n( $item['count'] ) . ')' ); ?></span>
					<?php endif; ?>
				</a>
			<?php endforeach; ?>
			<button type="button" class="wpit-tabbar__item" popovertarget="wpit-sheet" data-wpit-sheet aria-haspopup="dialog" <?php echo $in_more ? 'aria-current="page"' : ''; ?>>
				<span class="wpit-tabbar__icon">
					<svg class="wpit-side__icon" width="20" height="20" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg>
					<?php if ( $extra > 0 ) : ?>
						<span class="wpit-tabbar__badge" aria-hidden="true"><?php echo esc_html( number_format_i18n( $extra ) ); ?></span>
					<?php endif; ?>
				</span>
				<span class="wpit-tabbar__label"><?php esc_html_e( 'More', 'wpinterface-travel' ); ?></span>
			</button>
		</nav>
		<div class="wpit-sheet" id="wpit-sheet" popover role="dialog" aria-label="<?php esc_attr_e( 'All Travel sections', 'wpinterface-travel' ); ?>">
			<div class="wpit-sheet__head">
				<span class="wpit-sheet__grip" aria-hidden="true"></span>
				<strong><?php echo esc_html( $name ); ?></strong>
				<button type="button" class="wpit-sheet__close" popovertarget="wpit-sheet" popovertargetaction="hide" data-wpit-sheet>
					<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg>
					<span class="screen-reader-text"><?php esc_html_e( 'Close', 'wpinterface-travel' ); ?></span>
				</button>
			</div>
			<div class="wpit-sheet__grid">
				<?php foreach ( $all as $item ) : ?>
					<a class="wpit-sheet__tile" href="<?php echo esc_url( $item['url'] ); ?>" <?php echo $item['current'] ? 'aria-current="page"' : ''; ?>>
						<span class="wpit-sheet__icon">
							<?php echo wp_kses( self::icon( $item['slug'] ), self::SVG ); ?>
							<?php if ( $item['count'] > 0 ) : ?>
								<span class="wpit-tabbar__badge" aria-hidden="true"><?php echo esc_html( number_format_i18n( $item['count'] ) ); ?></span>
							<?php endif; ?>
						</span>
						<span><?php echo esc_html( $item['label'] ); ?></span>
						<?php if ( $item['count'] > 0 ) : ?>
							<span class="screen-reader-text"><?php echo esc_html( '(' . number_format_i18n( $item['count'] ) . ')' ); ?></span>
						<?php endif; ?>
					</a>
				<?php endforeach; ?>
			</div>
			<?php if ( $messages ) : ?>
				<p class="wpit-side__group"><?php esc_html_e( 'New enquiries', 'wpinterface-travel' ); ?></p>
				<?php foreach ( $messages as $message ) : ?>
					<a class="wpit-side__link" href="<?php echo esc_url( $inbox ); ?>">
						<span class="wpit-side__avatar is-violet" aria-hidden="true"><?php echo esc_html( self::initials( (string) $message['name'] ) ); ?></span>
						<span class="wpit-side__label"><?php echo esc_html( '' !== $message['name'] ? (string) $message['name'] : (string) $message['email'] ); ?></span>
					</a>
				<?php endforeach; ?>
			<?php endif; ?>
		</div>
		<?php
	}
}
