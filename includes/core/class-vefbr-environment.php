<?php
/**
 * What the server must offer for a backup to run, and what it offers.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Environment {

	/**
	 * Things that make a backup impossible, as readable messages. Empty when the server is fit.
	 *
	 * @return array<int,string>
	 */
	public static function blocking_problems() {
		global $wpdb;

		$problems = array();

		foreach ( array( 'gzopen', 'gzwrite', 'deflate_init', 'inflate_init', 'hash_init', 'random_bytes' ) as $function ) {
			if ( ! function_exists( $function ) ) {
				$problems[] = sprintf(
					/* translators: %s: PHP function name */
					__( 'The PHP function %s is missing (the zlib or hash extension is not installed).', 'vefbackuprestore' ),
					$function
				);
			}
		}

		if ( ! ( $wpdb instanceof wpdb ) || empty( $wpdb->is_mysql ) ) {
			$problems[] = __( 'The database is not MySQL or MariaDB, which are the only ones supported.', 'vefbackuprestore' );
		}

		$root = VEFBR_Paths::root();

		if ( is_wp_error( $root ) ) {
			$problems[] = $root->get_error_message();
		} else {
			$free = VEFBR_Paths::free_space();

			if ( null !== $free && $free < 52428800 ) {
				$problems[] = __( 'The disk has less than 50 MB free where the backups are written.', 'vefbackuprestore' );
			}
		}

		return $problems;
	}

	/**
	 * Seconds a PHP request may run according to the server, or 0 for no limit.
	 *
	 * @return int
	 */
	public static function max_execution_time() {
		return max( 0, (int) ini_get( 'max_execution_time' ) );
	}

	/**
	 * Memory available to PHP, in bytes (-1 for no limit).
	 *
	 * @return int
	 */
	public static function memory_limit() {
		return (int) wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
	}
}
