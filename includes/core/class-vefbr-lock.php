<?php
/**
 * One step at a time: an atomic lock so two requests (the browser and the scheduler, two tabs) never
 * write the same backup together.
 *
 * `add_option()` is not atomic, so the lock is a row inserted with INSERT IGNORE in the options table of the
 * main site: exactly one request gets "1 row affected". A lock left by a request that died is taken over
 * after a delay, with a compare-and-swap UPDATE (again only one request wins).
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Lock {

	/**
	 * Name of the lock row.
	 */
	const NAME = 'vefbr_lock';

	/**
	 * Seconds after which a lock is considered abandoned.
	 */
	const TTL = 180;

	/**
	 * Token of the lock held by this request.
	 *
	 * @var string
	 */
	private static $token = '';

	/**
	 * Table that holds the lock: the options table of the main site, whatever site the request runs on.
	 *
	 * @return string
	 */
	private static function table() {
		global $wpdb;

		return $wpdb->base_prefix . 'options';
	}

	/**
	 * Tries to take the lock.
	 *
	 * @return bool True when this request now holds it.
	 */
	public static function acquire() {
		global $wpdb;

		if ( '' !== self::$token ) {
			return true;
		}

		$token = bin2hex( random_bytes( 8 ) );
		$value = $token . ':' . time();
		$table = self::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- atomic lock row; the table name is $wpdb->base_prefix . 'options'.
		$won = (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'off')", $table, self::NAME, $value ) );

		if ( 1 === $won ) {
			self::$token = $token;
			return true;
		}

		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM %i WHERE option_name = %s", $table, self::NAME ) );

		if ( ! is_string( $current ) ) {
			return false;
		}

		$parts = explode( ':', $current );
		$since = isset( $parts[1] ) ? (int) $parts[1] : 0;

		if ( time() - $since < self::TTL ) {
			return false;
		}

		$swapped = (int) $wpdb->query( $wpdb->prepare( "UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s", $table, $value, self::NAME, $current ) );
		// phpcs:enable

		if ( 1 === $swapped ) {
			self::$token = $token;
			return true;
		}

		return false;
	}

	/**
	 * Tells the lock that the holder is still alive (long steps call it between two units of work).
	 *
	 * @return void
	 */
	public static function touch() {
		global $wpdb;

		if ( '' === self::$token ) {
			return;
		}

		$table = self::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- see acquire().
		$wpdb->query( $wpdb->prepare( "UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value LIKE %s", $table, self::$token . ':' . time(), self::NAME, $wpdb->esc_like( self::$token ) . ':%' ) );
		// phpcs:enable
	}

	/**
	 * Releases the lock, only if this request still holds it.
	 *
	 * @return void
	 */
	public static function release() {
		global $wpdb;

		if ( '' === self::$token ) {
			return;
		}

		$table = self::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- see acquire().
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE option_name = %s AND option_value LIKE %s", $table, self::NAME, $wpdb->esc_like( self::$token ) . ':%' ) );
		// phpcs:enable

		self::$token = '';
	}

	/**
	 * Whether a live lock exists (held by anyone).
	 *
	 * @return bool
	 */
	public static function is_held() {
		global $wpdb;

		$table = self::table();

		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- see acquire().
		$current = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM %i WHERE option_name = %s", $table, self::NAME ) );
		// phpcs:enable

		if ( ! is_string( $current ) ) {
			return false;
		}

		$parts = explode( ':', $current );

		return isset( $parts[1] ) && ( time() - (int) $parts[1] ) < self::TTL;
	}
}
