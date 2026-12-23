<?php
/**
 * Settings of the plugin: one network option, defaults, strict sanitising.
 *
 * Nothing secret lives here (the Google tokens have their own, encrypted option).
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Settings {

	/**
	 * Name of the option.
	 */
	const OPTION = 'vefbr_settings';

	/**
	 * Groups of files that can be saved, in the order they are archived.
	 */
	const GROUPS = array( 'core', 'plugins', 'themes', 'uploads', 'others' );

	/**
	 * Frequencies of a schedule.
	 */
	const LOADS = array( 'gentle', 'balanced', 'fast' );

	/**
	 * Frequencies of a schedule. "days" repeats every N days, N being the "interval" of the schedule.
	 */
	const FREQUENCIES = array( 'off', 'every4', 'every8', 'every12', 'daily', 'days', 'weekly', 'fortnightly', 'monthly' );

	/**
	 * Levels of automatic backup: "frequent" ones are replaced quickly, "long" ones are kept for months.
	 */
	const TIERS = array( 'frequent', 'long' );

	/**
	 * Settings of the current request, to read the option once.
	 *
	 * @var array<string,mixed>|null
	 */
	private static $cache = null;

	/**
	 * Default value of every setting.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults() {
		return array(
			'include_core'        => 1,
			'include_plugins'     => 1,
			'include_themes'      => 1,
			'include_uploads'     => 1,
			'include_others'      => 1,
			'all_tables'          => 0,
			'follow_symlinks'     => 0,
			'exclusions'          => self::default_exclusions(),
			'part_size_mb'        => 500,
			'time_budget'         => 20,
			'load'                => 'balanced',
			'backup_dir'          => '',
			'schedule_db'         => self::default_schedule(),
			'schedule_files'      => self::default_schedule(),
			'schedule_long'       => self::default_schedule( 30 ),
			'long_scope'          => 'full',
			'keep_local'          => 3,
			'keep_remote'         => 7,
			'keep_long_local'     => 2,
			'keep_long_remote'    => 6,
			'gdrive_enabled'      => 1,
			'dropbox_enabled'     => 1,
			'webdav_enabled'      => 1,
			'sftp_enabled'        => 1,
			'delete_after_upload' => 0,
			'notify'              => 'failure',
			'notify_email'        => '',
			'delete_data'         => 0,
		);
	}

	/**
	 * Default shape of one schedule.
	 *
	 * @param int $interval Days between two backups when the frequency is "days".
	 * @return array<string,mixed>
	 */
	public static function default_schedule( $interval = 1 ) {
		return array(
			'frequency' => 'off',
			'time'      => '03:00',
			'weekday'   => 1,
			'monthday'  => 1,
			'interval'  => (int) $interval,
		);
	}

	/**
	 * Patterns excluded by default: other backup plugins' folders, caches, logs and version-control folders.
	 *
	 * @return string One pattern per line.
	 */
	public static function default_exclusions() {
		$lines = array(
			'wp-content/cache',
			'wp-content/upgrade',
			'wp-content/upgrade-temp-backup',
			'wp-content/updraft',
			'wp-content/ai1wm-backups',
			'wp-content/wpvividbackups',
			'wp-content/backups',
			'wp-content/backup-db',
			'wp-content/backupwordpress-*',
			'wp-content/uploads/backwpup-*',
			'wp-content/uploads/wp-clone',
			'wp-content/wp-snapshots',
			'.git',
			'.svn',
			'node_modules',
			'error_log',
			'debug.log',
			'.DS_Store',
			'Thumbs.db',
		);

		return implode( "\n", $lines );
	}

	/**
	 * All settings, completed with the defaults.
	 *
	 * @return array<string,mixed>
	 */
	public static function all() {
		if ( null === self::$cache ) {
			$stored      = get_site_option( self::OPTION, array() );
			self::$cache = self::sanitize( is_array( $stored ) ? $stored : array() );
		}

		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Setting name.
	 * @return mixed
	 */
	public static function get( $key ) {
		$all = self::all();

		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	/**
	 * Saves some settings (the others keep their value).
	 *
	 * @param array<string,mixed> $values Raw values.
	 * @return void
	 */
	public static function update( array $values ) {
		$merged = array_merge( self::all(), $values );
		$clean  = self::sanitize( $merged );

		update_site_option( self::OPTION, $clean );
		self::$cache = $clean;

		/**
		 * Settings were saved. The scheduler listens to it to recompute the next runs.
		 *
		 * @param array<string,mixed> $clean Settings as saved.
		 */
		do_action( 'vefbr_settings_saved', $clean );
	}

	/**
	 * Forgets the copy kept for the request (tests, reset).
	 *
	 * @return void
	 */
	public static function flush() {
		self::$cache = null;
	}

	/**
	 * Validates a whole set of settings. Unknown keys are dropped, wrong values fall back to the default.
	 *
	 * @param array<string,mixed> $in Raw settings.
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $in ) {
		$out = self::defaults();

		foreach ( array( 'include_core', 'include_plugins', 'include_themes', 'include_uploads', 'include_others', 'all_tables', 'follow_symlinks', 'gdrive_enabled', 'dropbox_enabled', 'webdav_enabled', 'sftp_enabled', 'delete_after_upload', 'delete_data' ) as $key ) {
			if ( array_key_exists( $key, $in ) ) {
				$out[ $key ] = empty( $in[ $key ] ) ? 0 : 1;
			}
		}

		$out['part_size_mb'] = self::clamp_int( $in, 'part_size_mb', 20, 1000, $out['part_size_mb'] );
		$out['time_budget']  = self::clamp_int( $in, 'time_budget', 5, 60, $out['time_budget'] );

		if ( isset( $in['load'] ) && in_array( $in['load'], self::LOADS, true ) ) {
			$out['load'] = $in['load'];
		}

		$out['keep_local']  = self::clamp_int( $in, 'keep_local', 1, 50, $out['keep_local'] );
		$out['keep_remote'] = self::clamp_int( $in, 'keep_remote', 1, 100, $out['keep_remote'] );

		$out['keep_long_local']  = self::clamp_int( $in, 'keep_long_local', 1, 50, $out['keep_long_local'] );
		$out['keep_long_remote'] = self::clamp_int( $in, 'keep_long_remote', 1, 100, $out['keep_long_remote'] );

		if ( isset( $in['long_scope'] ) && in_array( $in['long_scope'], array( 'full', 'db', 'files' ), true ) ) {
			$out['long_scope'] = $in['long_scope'];
		}

		if ( isset( $in['exclusions'] ) && is_string( $in['exclusions'] ) ) {
			$out['exclusions'] = self::sanitize_exclusions( $in['exclusions'] );
		}

		if ( isset( $in['backup_dir'] ) && is_string( $in['backup_dir'] ) ) {
			$out['backup_dir'] = '' === trim( $in['backup_dir'] ) ? '' : wp_normalize_path( untrailingslashit( trim( sanitize_text_field( $in['backup_dir'] ) ) ) );
		}

		foreach ( array( 'schedule_db', 'schedule_files', 'schedule_long' ) as $key ) {
			$out[ $key ] = self::sanitize_schedule( isset( $in[ $key ] ) && is_array( $in[ $key ] ) ? $in[ $key ] : array(), 'schedule_long' === $key ? 30 : 1 );
		}

		if ( isset( $in['notify'] ) && in_array( $in['notify'], array( 'never', 'failure', 'always' ), true ) ) {
			$out['notify'] = $in['notify'];
		}

		if ( isset( $in['notify_email'] ) && is_string( $in['notify_email'] ) ) {
			$out['notify_email'] = (string) sanitize_email( $in['notify_email'] );
		}

		return $out;
	}

	/**
	 * Validates one schedule.
	 *
	 * @param array<string,mixed> $in       Raw schedule.
	 * @param int                 $interval Interval used when none is given.
	 * @return array<string,mixed>
	 */
	private static function sanitize_schedule( array $in, $interval = 1 ) {
		$out = self::default_schedule( $interval );

		if ( isset( $in['frequency'] ) && in_array( $in['frequency'], self::FREQUENCIES, true ) ) {
			$out['frequency'] = $in['frequency'];
		}

		if ( isset( $in['time'] ) && is_string( $in['time'] ) && 1 === preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $in['time'] ) ) {
			$out['time'] = $in['time'];
		}

		$out['weekday']  = self::clamp_int( $in, 'weekday', 1, 7, 1 );
		$out['monthday'] = self::clamp_int( $in, 'monthday', 1, 28, 1 );
		$out['interval'] = self::clamp_int( $in, 'interval', 1, 365, (int) $interval );

		return $out;
	}

	/**
	 * Cleans the list of excluded patterns: one per line, no control character, bounded.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	private static function sanitize_exclusions( $text ) {
		$lines = array();

		foreach ( preg_split( '/\R/', sanitize_textarea_field( $text ) ) as $line ) {
			$line = trim( preg_replace( '/[\x00-\x1F\x7F]/', '', (string) $line ) );
			$line = trim( str_replace( '\\', '/', $line ), '/ ' );

			if ( '' === $line || strlen( $line ) > 255 || str_contains( $line, '..' ) ) {
				continue;
			}

			$lines[ $line ] = $line;

			if ( count( $lines ) >= 200 ) {
				break;
			}
		}

		return implode( "\n", $lines );
	}

	/**
	 * Reads an integer from the input and keeps it between two bounds.
	 *
	 * @param array<string,mixed> $in      Input.
	 * @param string              $key     Key.
	 * @param int                 $min     Lowest value.
	 * @param int                 $max     Highest value.
	 * @param int                 $fallback Value when the key is missing.
	 * @return int
	 */
	private static function clamp_int( array $in, $key, $min, $max, $fallback ) {
		if ( ! isset( $in[ $key ] ) || ! is_numeric( $in[ $key ] ) ) {
			return (int) $fallback;
		}

		return max( $min, min( $max, (int) $in[ $key ] ) );
	}
}
