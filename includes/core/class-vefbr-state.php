<?php
/**
 * The state of one backup: a JSON file in its folder.
 *
 * The state is what makes every step resumable: the phase, the table and the position in it, the list of
 * the pieces already written with their size, the upload session. It is written to a temporary file and
 * renamed over the old one, so a request that dies leaves either the old state or the new one, never half.
 * The same file is kept after the backup ends: it is the record that the screens list.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- atomic write of a small file inside the backup folder.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_State {

	/**
	 * Statuses of a backup.
	 *
	 * - running: steps are still being executed.
	 * - done: the backup is complete and verified (the destinations, if any, hold a verified copy).
	 * - failed: a step failed for good; what was written is kept for inspection.
	 * - cancelled: stopped by the webmaster.
	 * - importing: a backup being brought from another computer; it is not usable until every file is checked.
	 */
	const STATUSES = array( 'running', 'importing', 'done', 'failed', 'cancelled' );

	/**
	 * Path of the state file.
	 *
	 * @param string $id Backup identifier.
	 * @return string
	 */
	public static function path( $id ) {
		$dir = VEFBR_Paths::set_dir( $id );

		return '' === $dir ? '' : $dir . '/state.json';
	}

	/**
	 * Reads the state of a backup.
	 *
	 * @param string $id Backup identifier.
	 * @return array<string,mixed>|null Null when it does not exist or is unreadable.
	 */
	public static function load( $id ) {
		$path = self::path( $id );

		if ( '' === $path || ! is_file( $path ) ) {
			return null;
		}

		$json = file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $json ) {
			return null;
		}

		$state = json_decode( $json, true );

		return is_array( $state ) && isset( $state['id'] ) && $state['id'] === $id ? $state : null;
	}

	/**
	 * Writes the state of a backup, atomically.
	 *
	 * @param array<string,mixed> $state State.
	 * @return bool
	 */
	public static function save( array $state ) {
		$path = isset( $state['id'] ) ? self::path( (string) $state['id'] ) : '';

		if ( '' === $path ) {
			return false;
		}

		$json = wp_json_encode( $state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );

		if ( false === $json ) {
			return false;
		}

		$tmp = $path . '.tmp';

		if ( false === file_put_contents( $tmp, $json ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false;
		}

		return rename( $tmp, $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Builds the state of a new backup.
	 *
	 * @param string              $id      Identifier.
	 * @param string              $scope   "full", "db" or "files".
	 * @param string              $trigger "manual" or "schedule".
	 * @param array<string,mixed> $config  Frozen configuration of this run (see VEFBR_Job::start()).
	 * @return array<string,mixed>
	 */
	public static function create( $id, $scope, $trigger, array $config ) {
		return array(
			'id'       => $id,
			'format'   => 1,
			'version'  => VEFBR_VERSION,
			'created'  => time(),
			'started'  => time(),
			'finished' => 0,
			'status'   => 'running',
			'phase'    => 'init',
			'scope'    => $scope,
			'trigger'  => $trigger,
			'config'   => $config,
			'db'       => array(),
			'scan'     => array(),
			'archive'  => array(),
			'files'    => array(),
			'verify'   => array(),
			'upload'   => array(),
			'warnings' => 0,
			'error'    => '',
			'message'  => '',
			'steps'    => 0,
		);
	}

	/**
	 * Whether the files of a backup may be offered for download: the backup is over and was verified (the
	 * manifest is written only after the verification). A half-made or failed archive is never offered.
	 *
	 * @param array<string,mixed> $state State of the backup.
	 * @return bool
	 */
	public static function is_downloadable( array $state ) {
		if ( in_array( $state['status'], array( 'running', 'importing' ), true ) || ! empty( $state['local_deleted'] ) ) {
			return false;
		}

		foreach ( $state['files'] as $file ) {
			if ( 'manifest' === $file['kind'] ) {
				return true;
			}
		}

		return false;
	}
}
