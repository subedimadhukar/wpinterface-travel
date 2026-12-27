<?php
/**
 * Regression tests for the WordPress.org review of December 2026.
 *
 * @package WPInterface\Travel
 */

namespace WPInterface\Travel\Tests\Unit;

use WP_UnitTestCase;
use WPInterface\Travel\Announcements\AnnouncementBar;
use WPInterface\Travel\Booking\Pickups;
use WPInterface\Travel\Departures\Schedule;
use WPInterface\Travel\Install\Schema;
use WPInterface\Travel\Install\Upgrader;
use WPInterface\Travel\Pricing\Pricing;

/**
 * Nothing is capped, every key fits old MySQL, and a failed install retries.
 */
class DirectoryReviewTest extends WP_UnitTestCase {

	public function test_the_announcement_bar_keeps_every_message(): void {
		$messages = array();

		for ( $i = 1; $i <= 12; $i++ ) {
			$messages[] = array( 'text' => 'Message ' . $i );
		}

		$clean = AnnouncementBar::sanitize( array( 'messages' => $messages ) );

		$this->assertCount( 12, $clean['messages'] );
		$this->assertSame( 'Message 12', $clean['messages'][11]['text'] );
	}

	public function test_trip_lists_are_not_cut_short(): void {
		$categories = array();
		$options    = array();
		$points     = array();
		$rules      = array();

		for ( $i = 1; $i <= 30; $i++ ) {
			$categories[] = array(
				'label' => 'Group ' . $i,
				'price' => '10',
			);
		}

		for ( $i = 1; $i <= 40; $i++ ) {
			$options[] = array(
				'label'      => 'Option ' . $i,
				'categories' => array( array( 'price' => '10' ) ),
			);
			$points[]  = array( 'name' => 'Hotel ' . $i );
			$rules[]   = array( 'from' => '2030-01-01' );
		}

		$options[0]['categories'] = $categories;
		$pricing                  = Pricing::sanitize( array( 'options' => $options ), 2 );

		$this->assertCount( 40, $pricing['options'] );
		$this->assertCount( 30, $pricing['options'][0]['categories'] );
		$this->assertCount( 40, Pickups::sanitize( $points ) );
		$this->assertCount( 40, Schedule::sanitize( array( 'recurring' => $rules ) )['recurring'] );
	}

	public function test_no_source_caps_a_feature(): void {
		$root = dirname( __DIR__, 3 );

		foreach ( array( 'src/Pricing/Pricing.php', 'src/Booking/Pickups.php', 'src/Content/TripMeta.php', 'src/Departures/Schedule.php', 'src/Announcements/AnnouncementBar.php' ) as $file ) {
			$this->assertDoesNotMatchRegularExpression( '/array_slice\(/', (string) file_get_contents( $root . '/' . $file ), $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads a source file in a test.
		}
	}

	public function test_every_key_fits_767_bytes_in_utf8mb4(): void {
		foreach ( Schema::definitions() as $table => $sql ) {
			$lengths = array();

			foreach ( explode( "\n", $sql ) as $line ) {
				if ( preg_match( '/^(\w+) (?:varchar|char)\((\d+)\)/', trim( $line ), $match ) ) {
					$lengths[ $match[1] ] = (int) $match[2];
				}
			}

			preg_match_all( '/KEY\s+\w+\s+\(([^)]+)\)/', $sql, $keys );

			foreach ( $keys[1] as $columns ) {
				$bytes = 0;

				foreach ( array_map( 'trim', explode( ',', $columns ) ) as $column ) {
					$bytes += isset( $lengths[ $column ] ) ? 4 * $lengths[ $column ] : 8;
				}

				$this->assertLessThanOrEqual( 767, $bytes, $table . ' (' . $columns . ')' );
			}
		}
	}

	public function test_a_failed_install_keeps_the_old_version_and_says_why(): void {
		update_option( Upgrader::DB_VERSION_OPTION, 0 );

		// For one attempt the log table cannot be made: its CREATE fails and
		// it does not show up as existing. (The test suite cannot really drop
		// the plugin's tables, which were made before the tests started.)
		$block = static function ( string $query ): string {
			if ( preg_match( '/^\s*CREATE\s+(TEMPORARY\s+)?TABLE\b[^(]*booking_log/i', $query ) ) {
				return 'CREATE TABLE ( broken';
			}

			return preg_match( '/^\s*SHOW TABLES LIKE .*booking[\\\\]*_log/i', $query ) ? "SHOW TABLES LIKE 'wpitravel_no_such_table'" : $query;
		};
		add_filter( 'query', $block );

		ob_start();
		Upgrader::maybe_upgrade( true );
		$printed = ob_get_clean();

		remove_filter( 'query', $block );

		$this->assertSame( '', $printed, 'Nothing is printed.' );
		$this->assertSame( 0, (int) get_option( Upgrader::DB_VERSION_OPTION ), 'The version is not recorded.' );
		$this->assertContains( 'booking_log', get_option( Upgrader::ERROR_OPTION )['tables'] );

		Upgrader::maybe_upgrade( true );

		$this->assertSame( WPITRAVEL_DB_VERSION, (int) get_option( Upgrader::DB_VERSION_OPTION ), 'The next attempt finishes.' );
		$this->assertFalse( get_option( Upgrader::ERROR_OPTION ) );
		$this->assertSame( array(), Schema::missing_tables() );
	}
}
