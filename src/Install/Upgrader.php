<?php
/**
 * Install and upgrade routines.
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Install;

use WPInterface\Travel\Content\TripIndex;

use WPInterface\Travel\Frontend\AccountPage;
use WPInterface\Travel\Options;
use WPInterface\Travel\Support\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Runs migrations when the stored DB version is behind WPITRAVEL_DB_VERSION.
 *
 * Runs on every `plugins_loaded` (cheap: one autoloaded option read) because
 * the activation hook does not fire on plugin updates.
 */
final class Upgrader {

	public const VERSION_OPTION    = 'wpitravel_version';
	public const DB_VERSION_OPTION = 'wpitravel_db_version';
	private const LOCK_OPTION      = 'wpitravel_upgrade_lock';
	private const LOCK_TTL         = 600;

	/**
	 * Why the tables could not be made: list of missing tables and errors.
	 */
	public const ERROR_OPTION = 'wpitravel_install_error';

	/**
	 * Waits between attempts after tables could not be made.
	 */
	private const RETRY_TRANSIENT = 'wpitravel_install_retry';

	/**
	 * Upgrades the current site when needed.
	 *
	 * @param bool $now Try again at once, even right after a failed attempt.
	 */
	public static function maybe_upgrade( bool $now = false ): void {
		$installed = (int) get_option( self::DB_VERSION_OPTION, 0 );

		if ( $now ) {
			delete_transient( self::RETRY_TRANSIENT );
		}

		if ( $installed < WPITRAVEL_DB_VERSION && ! get_transient( self::RETRY_TRANSIENT ) && self::acquire_lock() ) {
			try {
				self::upgrade( $installed );
			} finally {
				delete_option( self::LOCK_OPTION );
			}
		}

		if ( get_option( self::VERSION_OPTION ) !== WPITRAVEL_VERSION ) {
			update_option( self::VERSION_OPTION, WPITRAVEL_VERSION, true );
		}
	}

	/**
	 * Runs table updates and every migration newer than `$from`.
	 *
	 * @param int $from Installed DB version (0 on a fresh install).
	 */
	private static function upgrade( int $from ): void {
		$errors  = Schema::install();
		$missing = Schema::missing_tables();

		// Without every table nothing else can run. Keep the old version so
		// the next request tries again (after a pause), and say why.
		if ( array() !== $missing ) {
			update_option(
				self::ERROR_OPTION,
				array(
					'tables' => $missing,
					'errors' => array_slice( $errors, 0, 5 ),
				),
				false
			);
			set_transient( self::RETRY_TRANSIENT, 1, 10 * MINUTE_IN_SECONDS );

			return;
		}

		delete_option( self::ERROR_OPTION );

		foreach ( self::migrations() as $version => $callback ) {
			if ( $version > $from && $version <= WPITRAVEL_DB_VERSION ) {
				call_user_func( $callback );
			}
		}

		update_option( self::DB_VERSION_OPTION, WPITRAVEL_DB_VERSION, true );

		/**
		 * Fires after the plugin database was upgraded.
		 *
		 * @param int $from Previous DB version.
		 * @param int $to   New DB version.
		 */
		do_action( 'wpitravel_upgraded', $from, WPITRAVEL_DB_VERSION );
	}

	/**
	 * Migrations keyed by the DB version they upgrade to.
	 *
	 * @return array<int, callable>
	 */
	private static function migrations(): array {
		return array(
			1 => array( self::class, 'migrate_1' ),
			2 => array( self::class, 'migrate_2' ),
			3 => array( self::class, 'migrate_3' ),
			4 => array( self::class, 'migrate_4' ),
			5 => array( self::class, 'migrate_5' ),
			6 => array( self::class, 'migrate_6' ),
			7 => array( self::class, 'migrate_7' ),
			8 => array( self::class, 'migrate_8' ),
			9 => array( self::class, 'migrate_9' ),
		);
	}

	/**
	 * DB version 9: shorter provider ID columns on payments, so their keys
	 * fit MySQL 5.6's 767-byte limit (changed by Schema::install()).
	 */
	public static function migrate_9(): void {
	}

	/**
	 * DB version 8: a `meta` column on bookings (added by Schema::install())
	 * for data added by add-ons (deposit plan, invoice number…).
	 */
	public static function migrate_8(): void {
	}

	/**
	 * DB version 7: holds remember who made them (added by Schema::install()),
	 * so one visitor cannot hold every seat. Nothing else to migrate.
	 */
	public static function migrate_7(): void {
	}

	/**
	 * DB version 6: numeric price/days/rating copies for trip filters and sorting.
	 */
	public static function migrate_6(): void {
		TripIndex::rebuild();
	}

	/**
	 * DB version 5: "My bookings" page for customers.
	 */
	public static function migrate_5(): void {
		AccountPage::ensure();
	}

	/**
	 * DB version 4: payment reference/parent and booking payment method
	 * columns (added by Schema::install()). Nothing else to migrate.
	 */
	public static function migrate_4(): void {
	}

	/**
	 * DB version 3: hold selection and booking time/option columns (added by
	 * Schema::install()), and the hourly clean-up of expired holds.
	 */
	public static function migrate_3(): void {
		Cron::schedule();
	}

	/**
	 * DB version 2: trip post type capabilities and its rewrite rules.
	 */
	public static function migrate_2(): void {
		Capabilities::add_to_roles();
		update_option( 'wpitravel_flush_rewrite_rules', 1, true );
	}

	/**
	 * DB version 1: initial install (tables are created by Schema::install()).
	 */
	public static function migrate_1(): void {
		Capabilities::add_to_roles();

		if ( false === get_option( Options::OPTION ) ) {
			add_option( Options::OPTION, array(), '', true );
		}

		update_option( 'wpitravel_flush_rewrite_rules', 1, true );
	}

	/**
	 * Says on the Plugins screen when the plugin's tables could not be made.
	 */
	public static function notice(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		$error  = get_option( self::ERROR_OPTION );

		if ( ! $screen || 'plugins' !== $screen->id || ! is_array( $error ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}

		$tables = array_map( 'strval', (array) ( $error['tables'] ?? array() ) );
		$errors = array_map( 'strval', (array) ( $error['errors'] ?? array() ) );
		?>
		<div class="notice notice-error">
			<p>
				<strong><?php esc_html_e( 'WPInterface Travel could not create its database tables.', 'wpinterface-travel' ); ?></strong>
				<?php
				/* translators: %s: comma-separated table names. */
				echo esc_html( sprintf( __( 'Missing: %s. Bookings and payments cannot be saved until they exist. The plugin tries again every few minutes; deactivating and activating it tries at once.', 'wpinterface-travel' ), implode( ', ', $tables ) ) );
				?>
			</p>
			<?php foreach ( $errors as $message ) : ?>
				<p><code><?php echo esc_html( $message ); ?></code></p>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Prevents concurrent upgrades. Stale locks expire after LOCK_TTL seconds.
	 */
	private static function acquire_lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}

		$locked_at = (int) get_option( self::LOCK_OPTION, 0 );

		if ( $locked_at && time() - $locked_at > self::LOCK_TTL ) {
			update_option( self::LOCK_OPTION, time(), false );

			return true;
		}

		return false;
	}
}
