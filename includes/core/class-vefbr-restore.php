<?php
/**
 * Restores the database from a backup, without ever touching the live tables until the very end.
 *
 * How it works, and why:
 *  1. The backup is checked (manifest, size and SHA-256 of the SQL file, same table prefix, same address).
 *  2. The SQL file is read member by member and every statement is executed against SHADOW tables (their names
 *     start with "vrs<hash>_"). The live site keeps running and keeps working: nothing it uses is changed.
 *  3. The number of rows of every shadow table is compared with the manifest.
 *  4. One RENAME TABLE statement (atomic: all tables or none) puts the restored tables in place and keeps the
 *     previous ones under another prefix ("vro<hash>_"). The settings and the connection to Google of this plugin
 *     are carried over, and the plugin stays active.
 *  5. The previous tables are kept for a while so the restore can be undone with one click; then they are removed.
 *
 * Only a small, fixed set of statements is ever executed (DROP TABLE IF EXISTS, CREATE TABLE, INSERT INTO and the
 * session settings, which are ignored): anything else in the file stops the restore. The state lives in a file, not
 * in the database, because the database is what is replaced.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming reader with offsets: WP_Filesystem cannot seek.
// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- a restore writes whole tables; identifiers are quoted by quote_identifier() and the statements come from a verified backup.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for the journal; they are escaped where they are displayed.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Restore {

	/**
	 * Single event that carries on the restore when the browser is closed.
	 */
	const RESUME_HOOK = 'vefbr_restore_resume';

	/**
	 * Single event that removes the previous tables once the time to undo is over.
	 */
	const CLEANUP_HOOK = 'vefbr_restore_cleanup';

	/**
	 * Days the previous tables are kept.
	 */
	const KEEP_DAYS = 7;

	/**
	 * Compressed bytes read at a time.
	 */
	const CHUNK = 65536;

	/**
	 * Hooks the events.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( self::RESUME_HOOK, array( __CLASS__, 'cron_resume' ) );
		add_action( self::CLEANUP_HOOK, array( __CLASS__, 'discard_previous' ) );
	}

	/**
	 * Path of the state file.
	 *
	 * @return string Empty when the backup folder is not available.
	 */
	private static function state_path() {
		$root = VEFBR_Paths::root();

		return is_wp_error( $root ) ? '' : $root . '/restore-state.json';
	}

	/**
	 * Path of the file that remembers the last restore (to undo it).
	 *
	 * @return string
	 */
	private static function last_path() {
		$root = VEFBR_Paths::root();

		return is_wp_error( $root ) ? '' : $root . '/restore-last.json';
	}

	/**
	 * Reads a JSON file.
	 *
	 * @param string $path File.
	 * @return array<string,mixed>|null
	 */
	private static function read_json( $path ) {
		if ( '' === $path || ! is_file( $path ) ) {
			return null;
		}

		$json = file_get_contents( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		$data = false === $json ? null : json_decode( $json, true );

		return is_array( $data ) ? $data : null;
	}

	/**
	 * Writes a JSON file atomically.
	 *
	 * @param string              $path File.
	 * @param array<string,mixed> $data Data.
	 * @return bool
	 */
	private static function write_json( $path, array $data ) {
		$json = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE );

		if ( '' === $path || false === $json || false === file_put_contents( $path . '.tmp', $json ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return false;
		}

		return rename( $path . '.tmp', $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * State of the restore in progress, or of the last one that ended (until it is dismissed).
	 *
	 * @return array<string,mixed>|null
	 */
	public static function load() {
		return self::read_json( self::state_path() );
	}

	/**
	 * Saves the state.
	 *
	 * @param array<string,mixed> $state State.
	 * @return bool
	 */
	public static function save( array $state ) {
		return self::write_json( self::state_path(), $state );
	}

	/**
	 * Whether a restore is in progress.
	 *
	 * @return bool
	 */
	public static function is_running() {
		$state = self::load();

		return null !== $state && 'running' === $state['status'];
	}

	/**
	 * Extra phases that another plugin registered (name => definition).
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private static $extra_phases = array();

	/**
	 * Lets another plugin run a phase of its own inside the steps of a restore it started with launch().
	 *
	 * The definition holds "run" (callable( array &$state, float $deadline ): bool, true when the phase ended and the
	 * state points to the next one), and, optionally, "share" (weight of the phase in the progress bar), "message"
	 * (what the screen says while it runs) and "fraction" (callable( array $state ): float, how far it has gone).
	 *
	 * @param string              $name       Name of the phase (letters, digits and dashes).
	 * @param array<string,mixed> $definition Definition.
	 * @return void
	 */
	public static function register_phase( $name, array $definition ) {
		if ( ! is_string( $name ) || ! preg_match( '/^[a-z0-9-]{1,20}$/', $name ) || ! isset( $definition['run'] ) || ! is_callable( $definition['run'] ) ) {
			return;
		}

		self::$extra_phases[ $name ] = $definition;
	}

	/**
	 * Forgets the state of a restore that ended (so the screen stops showing it).
	 *
	 * @return void
	 */
	public static function dismiss() {
		$state = self::load();

		if ( null !== $state && 'running' !== $state['status'] ) {
			wp_delete_file( self::state_path() );
		}
	}

	/**
	 * Name of the shadow table (the new copy) of a table.
	 *
	 * @param string $id    Backup identifier.
	 * @param string $table Live table name.
	 * @return string
	 */
	public static function shadow_name( $id, $table ) {
		return self::renamed( 'vrs', $id, $table );
	}

	/**
	 * Name under which a live table is kept after the restore.
	 *
	 * @param string $id    Backup identifier.
	 * @param string $table Live table name.
	 * @return string
	 */
	public static function previous_name( $id, $table ) {
		return self::renamed( 'vro', $id, $table );
	}

	/**
	 * Builds a table name with a prefix that is short and tied to the backup.
	 *
	 * @param string $kind  Three letters.
	 * @param string $id    Backup identifier.
	 * @param string $table Table name.
	 * @return string
	 */
	private static function renamed( $kind, $id, $table ) {
		global $wpdb;

		$base = $wpdb->base_prefix;
		$rest = 0 === strpos( $table, $base ) ? substr( $table, strlen( $base ) ) : 'x_' . $table;

		return $kind . substr( md5( $id ), 0, 5 ) . '_' . $rest;
	}

	/**
	 * Reads and checks the manifest of a backup.
	 *
	 * @param string $id Backup identifier.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function read_manifest( $id ) {
		$dir = VEFBR_Paths::set_dir( $id );

		if ( '' === $dir || ! is_dir( $dir ) ) {
			return new WP_Error( 'vefbr_restore_missing', __( 'This backup cannot be found on the server.', 'vefbackuprestore' ) );
		}

		$found = glob( $dir . '/*-manifest.json' );
		$data  = is_array( $found ) && ! empty( $found ) ? self::read_json( $found[0] ) : null;

		if ( null === $data || ! isset( $data['format'], $data['pieces'], $data['tables'] ) || 1 !== (int) $data['format'] ) {
			return new WP_Error( 'vefbr_restore_manifest', __( 'The manifest of this backup is missing or unreadable, so it cannot be restored.', 'vefbackuprestore' ) );
		}

		if ( ! isset( $data['db_prefix'] ) || '' === (string) $data['db_prefix'] || 1 !== preg_match( '/^[A-Za-z0-9_]+$/', (string) $data['db_prefix'] ) ) {
			return new WP_Error( 'vefbr_restore_manifest', __( 'The manifest of this backup is missing or unreadable, so it cannot be restored.', 'vefbackuprestore' ) );
		}

		return $data;
	}

	/**
	 * How a backup compares with this site.
	 *
	 * @param array<string,mixed> $manifest Manifest.
	 * @return array{network:bool,prefix:bool,url:bool,same:bool,from:string}
	 */
	public static function compatibility( array $manifest ) {
		global $wpdb;

		$network = (int) ( $manifest['multisite'] ?? 0 ) === ( is_multisite() ? 1 : 0 );
		$prefix  = (string) ( $manifest['db_prefix'] ?? '' ) === $wpdb->base_prefix;
		$url     = untrailingslashit( (string) ( $manifest['site_url'] ?? '' ) ) === untrailingslashit( site_url() );

		return array(
			'network' => $network,
			'prefix'  => $prefix,
			'url'     => $url,
			'same'    => $network && $prefix && $url,
			'from'    => (string) ( $manifest['site_url'] ?? '' ),
		);
	}

	/**
	 * The piece that holds the database.
	 *
	 * @param array<string,mixed> $manifest Manifest.
	 * @return array<string,mixed>|null
	 */
	private static function db_piece( array $manifest ) {
		foreach ( $manifest['pieces'] as $piece ) {
			if ( 'db' === $piece['kind'] ) {
				return $piece;
			}
		}

		return null;
	}

	/**
	 * Name of a table on this site that corresponds to a table of the backup (same name, with the prefix of this site).
	 *
	 * @param array<string,mixed> $state Restore state.
	 * @param string              $name  Table name in the backup.
	 * @return string
	 */
	public static function live_name( array $state, $name ) {
		global $wpdb;

		$from = isset( $state['src_prefix'] ) ? (string) $state['src_prefix'] : $wpdb->base_prefix;

		return '' !== $from && 0 === strpos( $name, $from ) ? $wpdb->base_prefix . substr( $name, strlen( $from ) ) : $name;
	}

	/**
	 * The phases of a restore, in order: the database first, then the files.
	 *
	 * @param string $scope "db", "files" or "full".
	 * @return array<int,string>
	 */
	private static function phases( $scope ) {
		$db    = array( 'verify', 'import', 'check', 'swap' );
		$files = array( 'fverify', 'fextract' );

		if ( 'db' === $scope ) {
			return $db;
		}

		return 'files' === $scope ? $files : array_merge( $db, $files );
	}

	/**
	 * Moves to the next phase, or ends the restore.
	 *
	 * @param array<string,mixed> $state State.
	 * @return bool True when another phase follows.
	 */
	public static function advance( array &$state ) {
		$order = (array) $state['order'];
		$index = array_search( $state['phase'], $order, true );
		$next  = false === $index ? null : ( $order[ $index + 1 ] ?? null );

		if ( null !== $next ) {
			$state['phase'] = $next;

			// Written now, not at the end of the step: a step killed in the next phase must not start again in this one
			// (setting the current files aside, for instance, cannot be repeated once the new files are in place).
			self::save( $state );

			return true;
		}

		self::finish( $state );

		return false;
	}

	/**
	 * Starts a restore of a backup made on this site.
	 *
	 * @param string            $id     Backup identifier.
	 * @param string            $scope  "db", "files" or "full" (both).
	 * @param array<int,string> $groups Groups of files to restore (for "files" and "full").
	 * @return array<string,mixed>|WP_Error Summary.
	 */
	public static function start( $id, $scope = 'db', array $groups = array() ) {
		$ready = self::prepare( $id, $scope, $groups );

		if ( is_wp_error( $ready ) ) {
			return $ready;
		}

		if ( 'files' !== $scope && ! $ready['compat']['same'] ) {
			return new WP_Error( 'vefbr_restore_other', __( 'This backup was made on another site (another address or another table prefix). The database of a backup can only be restored on the site it comes from. Restore its files only.', 'vefbackuprestore' ) );
		}

		return self::launch( $ready, self::phases( $scope ) );
	}

	/**
	 * Checks that a backup can be restored and gathers what the restore needs.
	 *
	 * @param string            $id     Backup identifier.
	 * @param string            $scope  "db", "files" or "full" (both).
	 * @param array<int,string> $groups Groups of files to restore (for "files" and "full").
	 * @return array<string,mixed>|WP_Error The manifest, the comparison with this site ("compat"), the SQL piece and the state of the files part.
	 */
	public static function prepare( $id, $scope, array $groups ) {
		if ( ! VEFBR_Paths::valid_id( $id ) ) {
			return new WP_Error( 'vefbr_bad_id', __( 'The backup identifier is not valid.', 'vefbackuprestore' ) );
		}

		if ( ! in_array( $scope, array( 'db', 'files', 'full' ), true ) ) {
			return new WP_Error( 'vefbr_restore_scope', __( 'Unknown kind of restore.', 'vefbackuprestore' ) );
		}

		if ( VEFBR_Job::is_running() || self::is_running() ) {
			return new WP_Error( 'vefbr_restore_busy', __( 'A backup or a restore is already running. Wait for it to end.', 'vefbackuprestore' ) );
		}

		$record = VEFBR_State::load( $id );

		if ( null !== $record && 'importing' === $record['status'] ) {
			return new WP_Error( 'vefbr_restore_importing', __( 'This backup is not completely imported yet. Finish the import first.', 'vefbackuprestore' ) );
		}

		$manifest = self::read_manifest( $id );

		if ( is_wp_error( $manifest ) ) {
			return $manifest;
		}

		$compat = self::compatibility( $manifest );

		if ( ! $compat['network'] ) {
			return new WP_Error( 'vefbr_restore_network', __( 'This backup comes from a different kind of site (single site or network) than this one. Restoring it here is not supported.', 'vefbackuprestore' ) );
		}

		$dir   = VEFBR_Paths::set_dir( $id );
		$piece = null;
		$files = null;

		if ( 'files' !== $scope ) {
			$piece = self::db_piece( $manifest );

			if ( null === $piece || ! is_file( $dir . '/' . $piece['name'] ) ) {
				return new WP_Error( 'vefbr_restore_nodb', __( 'This backup does not contain the database, or its SQL file is missing.', 'vefbackuprestore' ) );
			}

			if ( (int) filesize( $dir . '/' . $piece['name'] ) !== (int) $piece['size'] ) {
				return new WP_Error( 'vefbr_restore_size', __( 'The SQL file of this backup does not have the size recorded when it was made. It cannot be restored.', 'vefbackuprestore' ) );
			}
		}

		if ( 'db' !== $scope ) {
			$files = VEFBR_Restore_Files::prepare( $manifest, $dir, $groups );

			if ( is_wp_error( $files ) ) {
				return $files;
			}
		}

		return array(
			'id'       => $id,
			'scope'    => $scope,
			'manifest' => $manifest,
			'compat'   => $compat,
			'piece'    => $piece,
			'files'    => $files,
		);
	}

	/**
	 * Writes the state of a restore and plans its first step.
	 *
	 * @param array<string,mixed> $ready Result of prepare().
	 * @param array<int,string>   $order Phases, in order: the ones of this plugin ("verify", "import", "check", "swap", "fverify", "fextract") and the ones registered with register_phase().
	 * @param array<string,mixed> $extra Keys added to the state, for the phases registered by another plugin. Keys the swap phase reads: "keep_session" (false to log everybody out), "reset_permalinks" (true to rebuild them), "also_set_aside" (names of other tables to set aside with the replaced ones), "requires" (what must be active to undo this restore).
	 * @return array<string,mixed>|WP_Error Summary.
	 */
	public static function launch( array $ready, array $order, array $extra = array() ) {
		$id       = (string) $ready['id'];
		$scope    = (string) $ready['scope'];
		$manifest = $ready['manifest'];

		foreach ( $order as $name ) {
			if ( ! in_array( $name, array( 'verify', 'import', 'check', 'swap', 'fverify', 'fextract' ), true ) && ! isset( self::$extra_phases[ $name ] ) ) {
				return new WP_Error( 'vefbr_restore_phase', __( 'Unknown kind of restore.', 'vefbackuprestore' ) );
			}
		}

		if ( empty( $order ) ) {
			return new WP_Error( 'vefbr_restore_phase', __( 'Unknown kind of restore.', 'vefbackuprestore' ) );
		}

		$leftover = self::leftover_tables( $id );

		if ( ! empty( $leftover ) ) {
			self::drop_tables( $leftover );
		}

		// Restoring the same backup again: what the earlier restore kept for undoing it would be in the way.
		$earlier = self::last();

		if ( null !== $earlier && (string) $earlier['id'] === $id ) {
			self::discard_previous();
		}

		VEFBR_Restore_Files::discard( $id );

		$state = array_merge(
			array(
				'format'     => 1,
				'id'         => $id,
				'scope'      => $scope,
				'mode'       => 'restore',
				'order'      => $order,
				'src_prefix' => (string) $manifest['db_prefix'],
				'status'     => 'running',
				'phase'      => $order[0],
				'started'    => time(),
				'finished'   => 0,
				'error'      => '',
				'piece'      => $ready['piece'],
				'files'      => $ready['files'],
				'verify'     => array(
					'offset' => 0,
					'ctx'    => '',
				),
				'import'     => array(
					'member'    => 0,
					'skip'      => 0,
					'dirty'     => false,
					'statement' => 0,
					'skipped'   => 0,
				),
				'check'      => array( 'index' => 0 ),
				'steps'      => 0,
				'delay'      => 0.0,
				'crashes'    => 0,
				'since'      => 0,
				'warnings'   => 0,
				'load'       => (string) VEFBR_Settings::all()['load'],
			),
			$extra
		);

		if ( ! self::save( $state ) ) {
			return new WP_Error( 'vefbr_restore_state', __( 'The state of the restore cannot be written in the backup folder.', 'vefbackuprestore' ) );
		}

		VEFBR_Log::add( $id, 'info', 'Restore started (' . $scope . ').' );
		self::schedule_resume( 30 );

		return self::summary( $state );
	}

	/**
	 * Takes a lock on the restore (one step at a time).
	 *
	 * @return resource|false
	 */
	private static function lock() {
		$root = VEFBR_Paths::root();

		if ( is_wp_error( $root ) ) {
			return false;
		}

		$handle = fopen( $root . '/restore.lock', 'c' );

		if ( false === $handle ) {
			return false;
		}

		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			fclose( $handle );
			return false;
		}

		return $handle;
	}

	/**
	 * Seconds a step may work.
	 *
	 * @param array<string,mixed> $state State.
	 * @return float
	 */
	private static function budget( array $state ) {
		$profile = isset( VEFBR_Job::PROFILES[ $state['load'] ] ) ? VEFBR_Job::PROFILES[ $state['load'] ] : VEFBR_Job::PROFILES['balanced'];
		$budget  = (float) min( (int) VEFBR_Settings::all()['time_budget'], $profile['budget'] ) * ( 1 / ( 1 + (int) $state['crashes'] ) );
		$max     = VEFBR_Environment::max_execution_time();

		if ( $max > 0 ) {
			$budget = min( $budget, $max * 0.5 );
		}

		/** This filter is documented in includes/core/class-vefbr-job.php */
		return max( 0.01, (float) apply_filters( 'vefbr_step_budget', max( 3.0, $budget ), $state ) );
	}

	/**
	 * Runs one step.
	 *
	 * @return array<string,mixed> Summary, with "busy" when another request is already working.
	 * @throws RuntimeException Never out of this method: a failure ends the restore and is reported in the summary.
	 */
	public static function step() {
		$state = self::load();

		if ( null === $state ) {
			return self::idle_summary();
		}

		if ( 'running' !== $state['status'] ) {
			return self::summary( $state );
		}

		$lock = self::lock();

		if ( false === $lock ) {
			$summary         = self::summary( $state );
			$summary['busy'] = true;

			return $summary;
		}

		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		wp_raise_memory_limit( 'admin' );

		$id         = (string) $state['id'];
		$started_at = microtime( true );

		try {
			if ( ! empty( $state['since'] ) ) {
				// The previous step was killed by the server: shorter steps, and the rows of the table in progress are inserted with IGNORE.
				++$state['crashes'];
				$state['import']['dirty'] = true;
				VEFBR_Log::add( $id, 'warning', 'The previous restore step was stopped by the server. Continuing with shorter steps.' );

				if ( $state['crashes'] > 3 ) {
					throw new RuntimeException( __( 'The server stopped the restore several times in a row. Raise the PHP memory limit and start again.', 'vefbackuprestore' ) );
				}
			}

			$state['since'] = time();
			self::save( $state );

			$budget = self::budget( $state );

			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( (int) ceil( $budget ) + 30 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- gives the step room to finish its last statement.
			}

			$deadline = microtime( true ) + $budget;

			while ( 'running' === $state['status'] && microtime( true ) < $deadline ) {
				if ( ! self::run_phase( $state, $deadline ) ) {
					break;
				}
			}

			++$state['steps'];

			if ( 'running' === $state['status'] ) {
				$state['crashes'] = 0;
			}
		} catch ( Throwable $e ) {
			self::fail( $state, $e->getMessage() );
		}

		$state['since'] = 0;
		$profile        = isset( VEFBR_Job::PROFILES[ $state['load'] ] ) ? VEFBR_Job::PROFILES[ $state['load'] ] : VEFBR_Job::PROFILES['balanced'];
		$state['delay'] = 'running' === $state['status'] ? (float) min( 30.0, round( ( microtime( true ) - $started_at ) * (float) $profile['rest'], 1 ) ) : 0.0;

		self::save( $state );

		if ( 'running' === $state['status'] ) {
			self::schedule_resume( max( 30, (int) ceil( $state['delay'] ) + 30 ) );
		}

		flock( $lock, LOCK_UN );
		fclose( $lock );

		return self::summary( $state );
	}

	/**
	 * The resume event: one step, then the next resume.
	 *
	 * @return void
	 */
	public static function cron_resume() {
		self::step();
	}

	/**
	 * Plans the resume event.
	 *
	 * @param int $delay Seconds.
	 * @return void
	 */
	private static function schedule_resume( $delay ) {
		wp_clear_scheduled_hook( self::RESUME_HOOK );
		wp_schedule_single_event( time() + max( 5, (int) $delay ), self::RESUME_HOOK );
	}

	/**
	 * Runs the current phase.
	 *
	 * @param array<string,mixed> $state    State.
	 * @param float               $deadline Time limit.
	 * @return bool True when the phase ended and the state points to the next one.
	 * @throws RuntimeException When the phase fails.
	 */
	private static function run_phase( array &$state, $deadline ) {
		switch ( $state['phase'] ) {
			case 'verify':
				return self::phase_verify( $state, $deadline );
			case 'import':
				return self::phase_import( $state, $deadline );
			case 'check':
				return self::phase_check( $state, $deadline );
			case 'swap':
				return self::phase_swap( $state );
			case 'fverify':
				if ( ! VEFBR_Restore_Files::verify( $state, $deadline ) ) {
					return false;
				}

				return self::advance( $state );
			case 'fextract':
				if ( ! VEFBR_Restore_Files::extract( $state, $deadline ) ) {
					return false;
				}

				return self::advance( $state );
		}

		if ( isset( self::$extra_phases[ $state['phase'] ] ) ) {
			return (bool) call_user_func_array( self::$extra_phases[ $state['phase'] ]['run'], array( &$state, $deadline ) );
		}

		throw new RuntimeException( __( 'A step of this restore comes from a plugin that is not active, so the restore cannot go on. Activate that plugin again.', 'vefbackuprestore' ) );
	}

	/**
	 * Hashes a file with SHA-256, a few megabytes at a time, keeping the hash context between two calls.
	 *
	 * @param array<string,mixed> $verify   "offset" and "ctx" (updated).
	 * @param string              $path     File.
	 * @param int                 $size     Size of the file.
	 * @param float               $deadline Time limit.
	 * @return string|null The SHA-256 when the whole file was read, null when it goes on in the next step.
	 * @throws RuntimeException When the file cannot be read.
	 */
	public static function hash_step( array &$verify, $path, $size, $deadline ) {
		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			throw new RuntimeException( __( 'A file of the backup cannot be read.', 'vefbackuprestore' ) );
		}

		$ctx = '' === $verify['ctx'] ? hash_init( 'sha256' ) : unserialize( base64_decode( $verify['ctx'] ), array( 'allowed_classes' => array( 'HashContext' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a HashContext saved by this plugin between two steps.

		fseek( $handle, (int) $verify['offset'] );

		while ( (int) $verify['offset'] < $size && microtime( true ) < $deadline ) {
			$data = fread( $handle, 1048576 );

			if ( false === $data || '' === $data ) {
				break;
			}

			hash_update( $ctx, $data );
			$verify['offset'] += strlen( $data );
		}

		fclose( $handle );

		if ( (int) $verify['offset'] < $size ) {
			$verify['ctx'] = base64_encode( serialize( $ctx ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- keeps the hash context between two steps.

			return null;
		}

		return hash_final( $ctx );
	}

	/**
	 * Verifies the SHA-256 of the SQL file against the manifest, in steps.
	 *
	 * @param array<string,mixed> $state    State.
	 * @param float               $deadline Time limit.
	 * @return bool
	 * @throws RuntimeException When the file cannot be read or does not match its checksum.
	 */
	private static function phase_verify( array &$state, $deadline ) {
		$path = VEFBR_Paths::set_dir( $state['id'] ) . '/' . $state['piece']['name'];
		$hash = self::hash_step( $state['verify'], $path, (int) $state['piece']['size'], $deadline );

		if ( null === $hash ) {
			return false;
		}

		if ( ! hash_equals( (string) $state['piece']['sha256'], $hash ) ) {
			throw new RuntimeException( __( 'The SQL file of this backup does not match its checksum: it was changed or damaged since the backup was made. It cannot be restored.', 'vefbackuprestore' ) );
		}

		$state['verify'] = array(
			'offset' => (int) $state['piece']['size'],
			'ctx'    => '',
		);
		VEFBR_Log::add( $state['id'], 'info', 'The SQL file matches its checksum.' );

		return self::advance( $state );
	}

	/**
	 * Table names of this restore that exist (shadow copies of an earlier try).
	 *
	 * @param string $id Backup identifier.
	 * @return array<int,string>
	 */
	private static function leftover_tables( $id ) {
		global $wpdb;

		$like = $wpdb->esc_like( 'vrs' . substr( md5( $id ), 0, 5 ) . '_' ) . '%';
		$list = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $like ) );

		return is_array( $list ) ? $list : array();
	}

	/**
	 * Drops tables.
	 *
	 * @param array<int,string> $tables Names.
	 * @return void
	 */
	private static function drop_tables( array $tables ) {
		global $wpdb;

		foreach ( $tables as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the temporary tables of a restore, dropped by name.
		}
	}

	/**
	 * Executes one statement and stops on the first error.
	 *
	 * @param string $sql Statement.
	 * @return void
	 * @throws RuntimeException On a database error.
	 */
	public static function run_sql( $sql ) {
		global $wpdb;

		if ( $wpdb->dbh instanceof mysqli ) {
			// Straight to the driver: WordPress runs expensive regular expressions on every query it sends, and those fail on a statement of a megabyte.
			try {
				$ok    = $wpdb->dbh->query( $sql );
				$error = $ok ? '' : $wpdb->dbh->error;
			} catch ( mysqli_sql_exception $e ) {
				$ok    = false;
				$error = $e->getMessage();
			}

			if ( $ok instanceof mysqli_result ) {
				$ok->free();
			}
		} else {
			$wpdb->suppress_errors( true );
			$ok    = false !== $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- a statement of the backup that passed the whitelist (see execute()).
			$error = $wpdb->last_error;
			$wpdb->suppress_errors( false );
			$wpdb->flush();
		}

		if ( ! $ok ) {
			throw new RuntimeException(
				sprintf(
					/* translators: %s: database error message */
					__( 'The database refused a statement of the backup: %s', 'vefbackuprestore' ),
					$error
				)
			);
		}
	}

	/**
	 * Imports the SQL file into the shadow tables, member by member.
	 *
	 * @param array<string,mixed> $state    State.
	 * @param float               $deadline Time limit.
	 * @return bool
	 * @throws RuntimeException When the file cannot be read or a statement fails.
	 */
	private static function phase_import( array &$state, $deadline ) {
		$id     = (string) $state['id'];
		$path   = VEFBR_Paths::set_dir( $id ) . '/' . $state['piece']['name'];
		$size   = (int) $state['piece']['size'];
		$import = &$state['import'];
		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			throw new RuntimeException( __( 'The SQL file of the backup cannot be read.', 'vefbackuprestore' ) );
		}

		// Settings of the connection that the dump header would set (each step is a new connection).
		self::run_sql( 'SET foreign_key_checks = 0' );
		self::run_sql( 'SET unique_checks = 0' );
		self::run_sql( "SET sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
		self::run_sql( "SET time_zone = '+00:00'" );

		$finished = false;

		try {
			while ( ! $finished && microtime( true ) < $deadline ) {
				if ( (int) $import['member'] >= $size ) {
					$finished = true;
					break;
				}

				$result = self::import_member( $state, $handle, $deadline );

				if ( 'member_done' !== $result['status'] ) {
					// Out of time inside a member: the position of the last complete statement is kept.
					$import['skip'] = $result['skip'];
					break;
				}

				$import['member'] = $result['next'];
				$import['skip']   = 0;
				$import['dirty']  = false;
			}
		} finally {
			fclose( $handle );
		}

		if ( ! $finished && (int) $import['member'] < $size ) {
			return false;
		}

		VEFBR_Log::add( $id, 'info', sprintf( 'Imported %d statements into the new tables.', (int) $state['import']['statement'] ) );

		return self::advance( $state );
	}

	/**
	 * Reads one gzip member and executes its statements, starting after those already done.
	 *
	 * @param array<string,mixed> $state    State (the import position and counters are updated).
	 * @param resource            $handle   SQL file.
	 * @param float               $deadline Time limit.
	 * @return array{status:string,next?:int,skip?:int}
	 * @throws RuntimeException On a read error, an unexpected statement or a database error.
	 */
	private static function import_member( array &$state, $handle, $deadline ) {
		$id      = (string) $state['id'];
		$import  = &$state['import'];
		$inflate = inflate_init( ZLIB_ENCODING_GZIP );
		$offset  = (int) $import['member'];
		$skip    = (int) $import['skip'];
		$raw     = 0;
		$buffer  = '';
		$pending = '';
		$ended   = false;

		if ( false === $inflate ) {
			throw new RuntimeException( 'Cannot read the compressed SQL file.' );
		}

		fseek( $handle, $offset );

		while ( ! $ended ) {
			$chunk = fread( $handle, self::CHUNK );

			if ( false === $chunk || '' === $chunk ) {
				throw new RuntimeException( __( 'The SQL file of the backup ends in the middle of a block. It cannot be restored.', 'vefbackuprestore' ) );
			}

			$text = @inflate_add( $inflate, $chunk, ZLIB_NO_FLUSH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a damaged stream is reported below.

			if ( false === $text ) {
				throw new RuntimeException( __( 'The SQL file of the backup is damaged (it cannot be decompressed).', 'vefbackuprestore' ) );
			}

			$ended    = ZLIB_STREAM_END === inflate_get_status( $inflate );
			$pending .= $text;

			// Complete lines of the decompressed text (an offset walks through the text: cutting it line by line would be quadratic).
			$pos = 0;

			for ( $eol = strpos( $pending, "\n" ); false !== $eol; $eol = strpos( $pending, "\n", $pos ) ) { // Reads line by line.
				$line = substr( $pending, $pos, $eol + 1 - $pos );
				$pos  = $eol + 1;
				$raw += strlen( $line );

				if ( '' === $buffer && ( "\n" === $line || 0 === strpos( $line, '--' ) ) ) {
					continue;
				}

				$buffer .= $line;

				if ( ';' !== substr( rtrim( $line ), -1 ) ) {
					continue;
				}

				$statement = rtrim( $buffer );
				$buffer    = '';

				if ( $raw <= $skip ) {
					continue; // Done by an earlier step.
				}

				self::execute( $state, $statement, ! empty( $import['dirty'] ) );
				++$import['statement'];

				if ( microtime( true ) >= $deadline ) {
					return array(
						'status' => 'time',
						'skip'   => $raw,
					);
				}
			}

			$pending = (string) substr( $pending, $pos );
		}

		if ( '' !== trim( $buffer . $pending ) ) {
			throw new RuntimeException( __( 'The SQL file of the backup holds an incomplete statement. It cannot be restored.', 'vefbackuprestore' ) );
		}

		return array(
			'status' => 'member_done',
			'next'   => $offset + (int) inflate_get_read_len( $inflate ),
		);
	}

	/**
	 * Checks one statement against the short list of what a backup may contain, and executes it on the shadow tables.
	 *
	 * @param array<string,mixed> $state     State.
	 * @param string              $statement Statement, without its final line break.
	 * @param bool                $ignore    Whether a repeated row is ignored (after a step killed by the server).
	 * @return void
	 * @throws RuntimeException When the statement is not one that a backup contains.
	 */
	private static function execute( array &$state, $statement, $ignore ) {
		$id = (string) $state['id'];

		if ( 1 === preg_match( '/^SET (NAMES|time_zone|foreign_key_checks|unique_checks|sql_mode)\b/i', $statement ) ) {
			return; // The connection is set once per step.
		}

		if ( 1 === preg_match( '/^DROP TABLE IF EXISTS `((?:[^`]|``)+)`;$/', $statement, $m ) ) {
			self::run_sql( 'DROP TABLE IF EXISTS ' . VEFBR_DB_Dumper::quote_identifier( self::shadow_name( $id, self::live_name( $state, str_replace( '``', '`', $m[1] ) ) ) ) );
			return;
		}

		if ( 1 === preg_match( '/^CREATE TABLE `((?:[^`]|``)+)` \(/', $statement, $m ) ) {
			$name   = str_replace( '``', '`', $m[1] );
			$shadow = self::shadow_name( $id, self::live_name( $state, $name ) );

			if ( strlen( $shadow ) > 64 ) {
				throw new RuntimeException( sprintf( 'The table name %s is too long to be restored through a temporary copy.', $name ) );
			}

			// A step killed by the server may already have created this copy: start it again from scratch.
			self::run_sql( 'DROP TABLE IF EXISTS ' . VEFBR_DB_Dumper::quote_identifier( $shadow ) );

			// Keep the row format, engine and charset exactly as they were; only the name changes.
			self::run_sql( 'CREATE TABLE ' . VEFBR_DB_Dumper::quote_identifier( $shadow ) . substr( $statement, strlen( $m[0] ) - 2, -1 ) );
			return;
		}

		if ( 1 === preg_match( '/^INSERT INTO `((?:[^`]|``)+)` \(/', $statement, $m ) ) {
			$name = str_replace( '``', '`', $m[1] );

			self::run_sql( ( $ignore ? 'INSERT IGNORE INTO ' : 'INSERT INTO ' ) . VEFBR_DB_Dumper::quote_identifier( self::shadow_name( $id, self::live_name( $state, $name ) ) ) . substr( $statement, strlen( $m[0] ) - 2, -1 ) );
			return;
		}

		if ( 1 === preg_match( '/^(DROP VIEW IF EXISTS|CREATE (OR REPLACE )?(ALGORITHM=\w+ )?(SQL SECURITY \w+ )?VIEW)\b/i', $statement ) ) {
			++$state['import']['skipped'];

			if ( 1 === $state['import']['skipped'] ) {
				++$state['warnings'];
				VEFBR_Log::add( $id, 'warning', 'The backup contains database views; they are not restored by this version.' );
			}

			return;
		}

		throw new RuntimeException( __( 'The SQL file of the backup contains a statement that a backup never holds. The restore was stopped.', 'vefbackuprestore' ) );
	}

	/**
	 * Compares the number of rows of every new table with the manifest.
	 *
	 * @param array<string,mixed> $state    State.
	 * @param float               $deadline Time limit.
	 * @return bool
	 * @throws RuntimeException When a table is missing or has a different number of rows.
	 */
	private static function phase_check( array &$state, $deadline ) {
		global $wpdb;

		$id       = (string) $state['id'];
		$manifest = self::read_manifest( $id );

		if ( is_wp_error( $manifest ) ) {
			throw new RuntimeException( $manifest->get_error_message() );
		}

		$tables = array_values(
			array_filter(
				$manifest['tables'],
				static function ( $table ) {
					return empty( $table['view'] );
				}
			)
		);
		$index  = (int) $state['check']['index'];
		$count  = count( $tables );

		while ( $index < $count && microtime( true ) < $deadline ) {
			$shadow = self::shadow_name( $id, self::live_name( $state, $tables[ $index ]['name'] ) );
			$found  = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $shadow ) ) );

			if ( $found !== $shadow ) {
				throw new RuntimeException( sprintf( 'The table %s was not created by the restore.', $tables[ $index ]['name'] ) );
			}

			$rows = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $shadow ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- counts the rows of the temporary table just written.

			if ( $rows !== (int) $tables[ $index ]['rows'] ) {
				throw new RuntimeException(
					sprintf(
						'The table %1$s has %2$d rows after the restore instead of %3$d.',
						$tables[ $index ]['name'],
						$rows,
						(int) $tables[ $index ]['rows']
					)
				);
			}

			++$index;
		}

		$state['check']['index'] = $index;

		if ( $index < $count ) {
			return false;
		}

		VEFBR_Log::add( $id, 'info', sprintf( 'Row counts of %d tables match the manifest.', $count ) );

		return self::advance( $state );
	}

	/**
	 * Option rows of this plugin in the options table (and in the network table), to carry over the restore.
	 *
	 * @return array<string,array<int,array<string,mixed>>>
	 */
	private static function own_options() {
		global $wpdb;

		$out = array( 'options' => array() );

		if ( is_multisite() ) {
			$out['sitemeta'] = array();
		}

		foreach ( self::own_prefixes() as $prefix ) {
			$like = $wpdb->esc_like( $prefix ) . '%';

			foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s", $like ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the options of this plugin must be read as stored.
				$out['options'][ $row['option_name'] ] = $row;
			}

			if ( is_multisite() ) {
				foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT site_id, meta_key, meta_value FROM {$wpdb->sitemeta} WHERE meta_key LIKE %s", $like ), ARRAY_A ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- the network options of this plugin must be read as stored.
					$out['sitemeta'][ $row['site_id'] . '|' . $row['meta_key'] ] = $row;
				}
			}
		}

		// Rows only, without the keys used to avoid reading one row twice.
		return array_map( 'array_values', $out );
	}

	/**
	 * Beginnings of the names of the options that a restore carries over: those of this plugin and of its add-ons.
	 *
	 * @return array<int,string>
	 */
	private static function own_prefixes() {
		/**
		 * Filters the beginnings of the option names that survive a restore (the settings and the links of this plugin and of its add-ons).
		 *
		 * @param array<int,string> $prefixes Beginnings; "vefbr_" is always kept.
		 */
		$list = (array) apply_filters( 'vefbr_own_option_prefixes', array() );
		$out  = array( 'vefbr_' );

		foreach ( $list as $prefix ) {
			if ( is_string( $prefix ) && 1 === preg_match( '/^[a-z0-9]+_$/', $prefix ) && strlen( $prefix ) > 4 ) {
				$out[] = $prefix;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Writes back the option rows read by own_options().
	 *
	 * @param array<string,array<int,array<string,mixed>>> $rows Rows.
	 * @return void
	 */
	private static function restore_own_options( array $rows ) {
		global $wpdb;

		foreach ( $rows['options'] as $row ) {
			$wpdb->delete( $wpdb->options, array( 'option_name' => $row['option_name'] ) );
			$wpdb->insert( $wpdb->options, $row );
		}

		foreach ( $rows['sitemeta'] ?? array() as $row ) {
			$wpdb->delete(
				$wpdb->sitemeta,
				array(
					'site_id'  => $row['site_id'],
					'meta_key' => $row['meta_key'], // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one row of this plugin's own settings.
				)
			);
			$wpdb->insert( $wpdb->sitemeta, $row );
		}
	}

	/**
	 * Login sessions of a user, as stored (hashed verifiers, no password).
	 *
	 * @param int $user_id User.
	 * @return string|null Null when the user has none.
	 */
	private static function session_tokens( $user_id ) {
		global $wpdb;

		if ( $user_id < 1 ) {
			return null;
		}

		$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = 'session_tokens'", $user_id ) );

		return is_string( $value ) ? $value : null;
	}

	/**
	 * Gives the person who runs the restore their login sessions back, so they are not logged out when the
	 * password of their account is the same in the backup.
	 *
	 * @param int         $user_id User.
	 * @param string|null $tokens  Value read before the tables were replaced.
	 * @return void
	 */
	private static function keep_session( $user_id, $tokens ) {
		global $wpdb;

		if ( $user_id < 1 || null === $tokens ) {
			return;
		}

		if ( null === $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->users} WHERE ID = %d", $user_id ) ) ) {
			return;
		}

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = 'session_tokens'", $user_id ) );
		$wpdb->insert(
			$wpdb->usermeta,
			array(
				'user_id'    => $user_id,
				'meta_key'   => 'session_tokens', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- puts back the login sessions of the current user.
				'meta_value' => $tokens, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- see above.
			)
		);
	}

	/**
	 * Basename of this plugin ("vefbackuprestore/vefbackuprestore.php").
	 *
	 * @return string
	 */
	private static function plugin_basename() {
		return plugin_basename( VEFBR_PLUGIN_FILE );
	}

	/**
	 * Basenames of the plugins that must stay active across a restore: this one and its add-ons.
	 *
	 * @return array<int,string>
	 */
	private static function kept_plugins() {
		/**
		 * Filters the add-ons that stay active after the tables are replaced (the backup may be older than the add-on).
		 *
		 * @param array<int,string> $basenames Plugin basenames such as "folder/file.php".
		 */
		$list = (array) apply_filters( 'vefbr_keep_active_plugins', array() );
		$out  = array( self::plugin_basename() );

		foreach ( $list as $basename ) {
			if ( is_string( $basename ) && 1 === preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+\.php$#', $basename ) ) {
				$out[] = $basename;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Which of the kept plugins are active now, on the site and on the network.
	 *
	 * @return array<string,array{active:bool,network:bool}>
	 */
	private static function active_snapshot() {
		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$active = (array) get_option( 'active_plugins', array() );
		$out    = array();

		foreach ( self::kept_plugins() as $basename ) {
			$out[ $basename ] = array(
				'active'  => in_array( $basename, $active, true ),
				'network' => is_multisite() && is_plugin_active_for_network( $basename ),
			);
		}

		return $out;
	}

	/**
	 * Keeps the plugins active after the tables are replaced (the backup may be older than the plugin).
	 *
	 * @param array<string,array{active:bool,network:bool}> $snapshot Read by active_snapshot() before the tables were replaced.
	 * @return void
	 */
	private static function keep_active( array $snapshot ) {
		global $wpdb;

		foreach ( $snapshot as $basename => $was ) {
			if ( ! empty( $was['active'] ) ) {
				$list = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'active_plugins' ) );
				$list = is_string( $list ) ? maybe_unserialize( $list ) : array();
				$list = is_array( $list ) ? $list : array();

				if ( ! in_array( $basename, $list, true ) ) {
					$list[] = $basename;
					sort( $list );
					$wpdb->update( $wpdb->options, array( 'option_value' => maybe_serialize( $list ) ), array( 'option_name' => 'active_plugins' ) );
				}
			}

			if ( ! empty( $was['network'] ) && is_multisite() ) {
				$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d", 'active_sitewide_plugins', get_current_network_id() ) );
				$list  = is_string( $value ) ? maybe_unserialize( $value ) : array();
				$list  = is_array( $list ) ? $list : array();

				if ( ! isset( $list[ $basename ] ) ) {
					$list[ $basename ] = time();
					$wpdb->update(
						$wpdb->sitemeta,
						array( 'meta_value' => maybe_serialize( $list ) ), // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- the list of network plugins.
						array(
							'meta_key' => 'active_sitewide_plugins', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- the list of network plugins.
							'site_id'  => get_current_network_id(),
						)
					);
				}
			}
		}
	}

	/**
	 * Puts the restored tables in place with one atomic RENAME TABLE.
	 *
	 * The step can be killed at any point: what must survive (the settings of this plugin, read from the live tables)
	 * is written to the state file before the rename, and a step that finds the new tables already in place goes
	 * straight to what follows the rename.
	 *
	 * @param array<string,mixed> $state State.
	 * @return bool
	 * @throws RuntimeException When the rename fails.
	 */
	private static function phase_swap( array &$state ) {
		global $wpdb;

		$id       = (string) $state['id'];
		$manifest = self::read_manifest( $id );
		if ( is_wp_error( $manifest ) ) {
			throw new RuntimeException( $manifest->get_error_message() );
		}

		$names = array();

		foreach ( $manifest['tables'] as $table ) {
			if ( empty( $table['view'] ) ) {
				$names[] = self::live_name( $state, $table['name'] );
			}
		}

		$keep_session = ! isset( $state['keep_session'] ) || ! empty( $state['keep_session'] );

		if ( empty( $state['swap'] ) ) {
			// Only one restore can be undone: the copy kept by an earlier restore makes room for this one.
			self::make_room( $id );

			$kept = array();

			foreach ( $names as $name ) {
				if ( $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) ) {
					$kept[] = $name;
				}
			}

			$state['swap'] = array(
				'own'     => self::own_options(),
				'plugins' => self::active_snapshot(),
				'kept'    => $kept,
				'extras'  => array_values( array_filter( array_map( 'strval', (array) ( $state['also_set_aside'] ?? array() ) ) ) ),
				'added'   => array_values( array_diff( $names, $kept ) ),
				'user'    => get_current_user_id(),
				'session' => $keep_session ? self::session_tokens( get_current_user_id() ) : null,
			);
			self::save( $state );
		}

		$swap       = $state['swap'];
		$first      = self::shadow_name( $id, $names[0] );
		$in_waiting = $first === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $first ) ) );

		if ( $in_waiting ) {
			$pairs = array();

			foreach ( $names as $name ) {
				if ( in_array( $name, $swap['kept'], true ) ) {
					$pairs[] = VEFBR_DB_Dumper::quote_identifier( $name ) . ' TO ' . VEFBR_DB_Dumper::quote_identifier( self::previous_name( $id, $name ) );
				}

				$pairs[] = VEFBR_DB_Dumper::quote_identifier( self::shadow_name( $id, $name ) ) . ' TO ' . VEFBR_DB_Dumper::quote_identifier( $name );
			}

			foreach ( $swap['extras'] as $name ) {
				$pairs[] = VEFBR_DB_Dumper::quote_identifier( $name ) . ' TO ' . VEFBR_DB_Dumper::quote_identifier( self::previous_name( $id, $name ) );
			}

			self::run_sql( 'RENAME TABLE ' . implode( ', ', $pairs ) );
		}

		// From here on the site runs on the restored tables.
		self::restore_own_options( $swap['own'] );
		self::keep_active( (array) $swap['plugins'] );

		if ( $keep_session ) {
			self::keep_session( (int) $swap['user'], $swap['session'] );
		}

		if ( ! empty( $state['reset_permalinks'] ) ) {
			delete_option( 'rewrite_rules' ); // The permalinks are rebuilt on the next visit.
		}

		wp_cache_flush();

		$existing = self::read_json( self::last_path() );
		$last     = is_array( $existing ) && ( $existing['id'] ?? '' ) === $id && empty( $existing['removed'] ) ? $existing : array(
			'id'      => $id,
			'time'    => time(),
			'files'   => false,
			'removed' => false,
		);

		$last['tables'] = array_values( array_merge( $swap['kept'], $swap['extras'] ) );
		$last['added']  = $swap['added'];
		if ( ! empty( $state['requires'] ) ) {
			$last['requires'] = (string) $state['requires'];
		}

		if ( ! $keep_session ) {
			$last['reset_session'] = true;
		}

		self::write_json( self::last_path(), $last );

		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		wp_schedule_single_event( time() + self::KEEP_DAYS * DAY_IN_SECONDS, self::CLEANUP_HOOK );

		unset( $state['swap'] );
		VEFBR_Log::add( $id, 'info', sprintf( 'Database restored: %1$d tables put in place, the previous ones are kept for %2$d days.', count( $names ), self::KEEP_DAYS ) );

		return self::advance( $state );
	}

	/**
	 * Records that this restore changed files, so it can be undone (called before the first file is changed).
	 *
	 * @param string $id       Backup identifier.
	 * @param string $requires Identifier of what must be active to undo the change, when the change is made by another plugin ("" otherwise).
	 * @return void
	 */
	public static function note_files_changed( $id, $requires = '' ) {
		static $noted = '';

		if ( $noted === $id ) {
			return;
		}

		$noted = $id;
		$last  = self::read_json( self::last_path() );

		if ( null === $last || $last['id'] !== $id || ! empty( $last['removed'] ) ) {
			$last = array(
				'id'      => $id,
				'time'    => time(),
				'tables'  => array(),
				'files'   => true,
				'removed' => false,
			);
		}

		if ( '' !== $requires ) {
			$last['requires'] = $requires;
		}

		$last['files'] = true;
		self::write_json( self::last_path(), $last );

		if ( ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_single_event( time() + self::KEEP_DAYS * DAY_IN_SECONDS, self::CLEANUP_HOOK );
		}
	}

	/**
	 * Ends the restore.
	 *
	 * @param array<string,mixed> $state State.
	 * @return void
	 */
	private static function finish( array &$state ) {
		wp_cache_flush();

		if ( function_exists( 'opcache_reset' ) ) {
			@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the PHP files may have been replaced.
		}

		VEFBR_Restore_Files::clear_staging( (string) $state['id'] );

		$state['status']   = 'done';
		$state['phase']    = 'done';
		$state['finished'] = time();
		VEFBR_Log::add( (string) $state['id'], 'info', 'Restore done.' );
	}

	/**
	 * Sentence that tells what a stopped restore left behind.
	 *
	 * @param array<string,mixed> $state State of the restore.
	 * @return string
	 */
	private static function changes_note( array $state ) {
		$swapped   = ! empty( $state['swap'] ) && 'swap' !== $state['phase'];
		$noted     = self::last();
		$extracted = ! empty( $state['files']['extracted'] ) || ( null !== $noted && (string) $noted['id'] === (string) $state['id'] && ! empty( $noted['files'] ) );

		if ( $swapped || $extracted ) {
			return ' ' . __( 'Part of the restore was already done: use "Undo the last restore" to put the previous state back.', 'vefbackuprestore' );
		}

		return ' ' . __( 'Your site was not changed.', 'vefbackuprestore' );
	}

	/**
	 * Ends the restore in failure and removes the new tables.
	 *
	 * @param array<string,mixed> $state   State.
	 * @param string              $message Reason.
	 * @return void
	 */
	private static function fail( array &$state, $message ) {
		$state['status']   = 'failed';
		$state['error']    = $message . self::changes_note( $state );
		$state['finished'] = time();
		$state['delay']    = 0.0;
		VEFBR_Log::add( (string) $state['id'], 'error', 'Restore failed: ' . $message );
		self::drop_tables( self::leftover_tables( (string) $state['id'] ) );
		wp_clear_scheduled_hook( self::RESUME_HOOK );
	}

	/**
	 * Cancels the restore in progress; the live tables were never touched.
	 *
	 * @return array<string,mixed>
	 */
	public static function cancel() {
		$state = self::load();

		if ( null === $state || 'running' !== $state['status'] ) {
			return self::idle_summary();
		}

		$lock = self::lock();

		if ( false === $lock ) {
			$summary         = self::summary( $state );
			$summary['busy'] = true;

			return $summary;
		}

		self::fail( $state, __( 'The restore was cancelled.', 'vefbackuprestore' ) );
		$state['status'] = 'cancelled';
		self::save( $state );
		flock( $lock, LOCK_UN );
		fclose( $lock );

		return self::summary( $state );
	}

	/**
	 * What the last restore left, to undo it.
	 *
	 * @return array<string,mixed>|null Null when there is nothing to undo.
	 */
	public static function last() {
		$last = self::read_json( self::last_path() );

		return null !== $last && empty( $last['removed'] ) && ( ! empty( $last['tables'] ) || ! empty( $last['files'] ) ) ? $last : null;
	}

	/**
	 * Undoes the last restore: the previous tables come back and the restored ones are removed.
	 *
	 * @return true|WP_Error
	 */
	public static function undo() {
		global $wpdb;

		$last = self::last();

		if ( null === $last ) {
			return new WP_Error( 'vefbr_undo_none', __( 'There is nothing to undo.', 'vefbackuprestore' ) );
		}

		if ( VEFBR_Job::is_running() || self::is_running() ) {
			return new WP_Error( 'vefbr_restore_busy', __( 'A backup or a restore is already running. Wait for it to end.', 'vefbackuprestore' ) );
		}

		$requires = (string) ( $last['requires'] ?? '' );

		/**
		 * Filters whether what a restore made by another plugin needs to be undone is available (for instance when that plugin is active).
		 *
		 * @param bool   $available Whether the undo can run.
		 * @param string $requires  What the restore declared when it was started.
		 */
		if ( '' !== $requires && ! apply_filters( 'vefbr_undo_available', false, $requires ) ) {
			return new WP_Error( 'vefbr_undo_needs', __( 'This restore was made with another plugin. Activate it again to undo the restore.', 'vefbackuprestore' ) );
		}

		$id      = (string) $last['id'];
		$uid     = get_current_user_id();
		$session = self::session_tokens( $uid );
		$own     = self::own_options();
		$active  = self::active_snapshot();
		$pairs   = array();
		$trash   = array();

		foreach ( (array) $last['tables'] as $name ) {
			$old = self::previous_name( $id, $name );

			if ( $old !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old ) ) ) ) {
				return new WP_Error( 'vefbr_undo_gone', __( 'The previous tables are no longer there, so the restore cannot be undone.', 'vefbackuprestore' ) );
			}

			$live_there = $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) );

			if ( $live_there ) {
				$trash[] = 'vrt' . substr( md5( $id ), 0, 5 ) . '_' . substr( $name, strlen( $wpdb->base_prefix ) );
				$pairs[] = VEFBR_DB_Dumper::quote_identifier( $name ) . ' TO ' . VEFBR_DB_Dumper::quote_identifier( end( $trash ) );
			}

			$pairs[] = VEFBR_DB_Dumper::quote_identifier( $old ) . ' TO ' . VEFBR_DB_Dumper::quote_identifier( $name );
		}

		// Tables that the restore created and that did not exist before.
		foreach ( (array) ( $last['added'] ?? array() ) as $name ) {
			if ( $name === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $name ) ) ) ) {
				$trash[] = 'vrt' . substr( md5( $id ), 0, 5 ) . '_' . substr( $name, strlen( $wpdb->base_prefix ) );
				$pairs[] = VEFBR_DB_Dumper::quote_identifier( $name ) . ' TO ' . VEFBR_DB_Dumper::quote_identifier( end( $trash ) );
			}
		}

		if ( ! empty( $pairs ) ) {
			try {
				self::run_sql( 'RENAME TABLE ' . implode( ', ', $pairs ) );
			} catch ( RuntimeException $e ) {
				return new WP_Error( 'vefbr_undo_failed', $e->getMessage() );
			}

			self::restore_own_options( $own );
			self::keep_active( $active );
			if ( empty( $last['reset_session'] ) ) {
				self::keep_session( $uid, $session );
			}

			self::drop_tables( $trash );

			// The database is back: a second try, if the files fail, must not touch it again.
			$last['tables'] = array();
			$last['added']  = array();
			self::write_json( self::last_path(), $last );
		}

		if ( ! empty( $last['files'] ) ) {
			$put_back = VEFBR_Restore_Files::undo( $id );

			if ( is_wp_error( $put_back ) ) {
				return $put_back;
			}

			VEFBR_Log::add( $id, 'info', sprintf( 'The restore of the files was undone: %d items put back.', $put_back ) );
		}

		wp_cache_flush();
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );

		$last['removed'] = true;
		self::write_json( self::last_path(), $last );
		VEFBR_Log::add( $id, 'info', 'The restore was undone.' );

		return true;
	}

	/**
	 * Makes room for a restore: what an earlier restore kept for undoing is removed (only one can be undone).
	 *
	 * @param string $id Identifier of the restore that is going to change the site.
	 * @return void
	 */
	public static function make_room( $id ) {
		$earlier = self::last();

		if ( null !== $earlier && (string) $earlier['id'] !== (string) $id ) {
			self::discard_previous();
		}
	}

	/**
	 * Removes the previous tables (after the time to undo, or when asked).
	 *
	 * @return void
	 */
	public static function discard_previous() {
		$last = self::last();

		if ( null === $last ) {
			return;
		}

		$id = (string) $last['id'];

		foreach ( (array) $last['tables'] as $name ) {
			self::drop_tables( array( self::previous_name( $id, $name ) ) );
		}

		if ( ! empty( $last['files'] ) ) {
			VEFBR_Restore_Files::discard( $id );
		}

		$last['removed'] = true;
		self::write_json( self::last_path(), $last );
		wp_clear_scheduled_hook( self::CLEANUP_HOOK );
		VEFBR_Log::add( $id, 'info', 'The previous database and files were removed.' );
	}

	/**
	 * Summary of the state for the screen.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	public static function summary( array $state ) {
		$shares  = array(
			'verify'   => 5,
			'import'   => 40,
			'check'    => 4,
			'swap'     => 1,
			'fverify'  => 7,
			'fextract' => 43,
		);
		foreach ( self::$extra_phases as $name => $definition ) {
			$shares[ $name ] = (int) ( $definition['share'] ?? 1 );
		}

		$order   = isset( $state['order'] ) ? (array) $state['order'] : array( 'verify', 'import', 'check', 'swap' );
		$total   = 0;
		$start   = 0;
		$span    = 0;
		$phase   = (string) $state['phase'];
		$percent = 'done' === $state['status'] ? 100 : 0;

		foreach ( $order as $name ) {
			$total += $shares[ $name ] ?? 0;
		}

		foreach ( $order as $name ) {
			if ( $name === $phase ) {
				$span = (int) round( 100 * ( $shares[ $name ] ?? 0 ) / max( 1, $total ) );
				break;
			}

			$start += (int) round( 100 * ( $shares[ $name ] ?? 0 ) / max( 1, $total ) );
		}

		if ( 'running' === $state['status'] && $span > 0 ) {
			$fraction = 0.0;

			if ( 'verify' === $phase ) {
				$fraction = (int) $state['verify']['offset'] / max( 1, (int) $state['piece']['size'] );
			} elseif ( 'import' === $phase ) {
				$fraction = (int) $state['import']['member'] / max( 1, (int) $state['piece']['size'] );
			} elseif ( isset( self::$extra_phases[ $phase ]['fraction'] ) && is_callable( self::$extra_phases[ $phase ]['fraction'] ) ) {
				$fraction = (float) call_user_func( self::$extra_phases[ $phase ]['fraction'], $state );
			} elseif ( 'fverify' === $phase ) {
				$fraction = ( (int) $state['files']['verify']['done'] + (int) $state['files']['verify']['offset'] ) / max( 1, (int) $state['files']['bytes'] );
			} elseif ( 'fextract' === $phase ) {
				$fraction = (int) $state['files']['x']['done'] / max( 1, (int) $state['files']['entries'] );
			}

			$percent = (int) min( 99, floor( $start + $span * min( 1.0, $fraction ) ) );
		}

		$messages = array(
			'verify'   => __( 'Checking the backup file…', 'vefbackuprestore' ),
			'import'   => __( 'Building the new tables next to the live ones…', 'vefbackuprestore' ),
			'check'    => __( 'Comparing the new tables with the backup…', 'vefbackuprestore' ),
			'swap'     => __( 'Putting the restored tables in place…', 'vefbackuprestore' ),
			'fverify'  => __( 'Checking the files of the backup…', 'vefbackuprestore' ),
			'fextract' => __( 'Putting the files back…', 'vefbackuprestore' ),
		);

		foreach ( self::$extra_phases as $name => $definition ) {
			if ( ! empty( $definition['message'] ) ) {
				$messages[ $name ] = (string) $definition['message'];
			}
		}

		return array(
			'id'       => $state['id'],
			'status'   => $state['status'],
			'phase'    => $phase,
			'mode'     => (string) ( $state['mode'] ?? 'restore' ),
			'percent'  => $percent,
			'message'  => 'running' === $state['status'] && isset( $messages[ $phase ] ) ? $messages[ $phase ] : '',
			'started'  => (int) $state['started'],
			'finished' => (int) $state['finished'],
			'warnings' => (int) $state['warnings'],
			'error'    => (string) $state['error'],
			'delay'    => (float) $state['delay'],
			'busy'     => false,
		);
	}

	/**
	 * Summary when nothing is in progress.
	 *
	 * @return array<string,mixed>
	 */
	public static function idle_summary() {
		return array(
			'id'     => '',
			'status' => 'idle',
			'phase'  => '',
			'busy'   => false,
		);
	}
}
