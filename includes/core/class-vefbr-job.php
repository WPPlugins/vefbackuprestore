<?php
/**
 * The conductor: runs a backup phase by phase, one short step at a time.
 *
 * Phases: init, db (SQL dump), scan (list the files), archive (ZIP parts), verify (checksums and structure of
 * every piece), manifest, upload (each destination switched on), retention, done. Every step takes the lock,
 * reads the state of the backup, works until its time budget is spent, saves the state and lets go. Steps are
 * driven by the browser of the webmaster (the Backups screen calls "vefbr_step" again and again) and, as a
 * safety net, by a WP-Cron event that resumes the backup if nobody is watching.
 *
 * A step that dies (memory, time limit, server restart) leaves the previous saved state untouched: the next
 * step starts from there, with a shorter budget. After three such crashes in a row the backup stops with a
 * clear message instead of looping forever.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads backup pieces at an offset to verify them.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for the journal; they are escaped where they are displayed.

final class VEFBR_Job {

	/**
	 * Option that holds the identifier of the running backup.
	 */
	const CURRENT_OPTION = 'vefbr_current';

	/**
	 * Option that holds the identifier of a backup the webmaster asked to cancel.
	 */
	const CANCEL_OPTION = 'vefbr_cancel';

	/**
	 * Event that resumes a backup nobody is watching.
	 */
	const RESUME_HOOK = 'vefbr_cron_resume';

	/**
	 * Load profiles. "budget": longest step in seconds; "rest": pause after a step, as a share of the time the
	 * step worked (the pause is a delay asked of the caller, never a sleeping PHP process); "batch": most
	 * database rows per query; "read_cap": bytes read per query; "load": server load per CPU core above which
	 * the backup waits (0: no check).
	 */
	const PROFILES = array(
		'gentle'   => array(
			'budget'   => 6,
			'rest'     => 1.0,
			'batch'    => 300,
			'read_cap' => 1048576,
			'load'     => 1.0,
		),
		'balanced' => array(
			'budget'   => 12,
			'rest'     => 0.3,
			'batch'    => 1000,
			'read_cap' => 2097152,
			'load'     => 2.0,
		),
		'fast'     => array(
			'budget'   => 3600,
			'rest'     => 0.0,
			'batch'    => 2000,
			'read_cap' => 4194304,
			'load'     => 0.0,
		),
	);

	/**
	 * Steps in a row that may be put off because the server is busy.
	 */
	const MAX_DEFERRALS = 3;

	/**
	 * Pauses for a busy server over a whole backup. Once used up, the backup goes on without waiting: on a shared host the load
	 * is the neighbours' and does not drop because this backup waits.
	 */
	const MAX_DEFERRALS_TOTAL = 9;

	/**
	 * Failed attempts of a phase before the backup is stopped.
	 */
	const MAX_RETRIES = 3;

	/**
	 * Crashed steps before the backup is stopped.
	 */
	const MAX_CRASHES = 3;

	/**
	 * Hooks the resume event.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( self::RESUME_HOOK, array( __CLASS__, 'cron_resume' ) );
	}

	/**
	 * Identifier of the running backup, or an empty string.
	 *
	 * @return string
	 */
	public static function current_id() {
		$id = get_site_option( self::CURRENT_OPTION, '' );

		return VEFBR_Paths::valid_id( $id ) ? $id : '';
	}

	/**
	 * Whether a backup is running.
	 *
	 * @return bool
	 */
	public static function is_running() {
		$id = self::current_id();

		if ( '' === $id ) {
			return false;
		}

		$state = VEFBR_State::load( $id );

		if ( null === $state || 'running' !== $state['status'] ) {
			delete_site_option( self::CURRENT_OPTION );
			return false;
		}

		return true;
	}

	/**
	 * Starts a backup.
	 *
	 * @param string              $scope     "full", "db" or "files".
	 * @param string              $trigger   "manual" or "schedule".
	 * @param array<string,mixed> $overrides Settings that apply to this backup only: "destinations" => array() sends it nowhere, "keep_on_server" => 1 keeps the files on the server even when the settings free the server after the upload, "tier" => "long" makes a long-term backup (kept by its own rules).
	 * @return array<string,mixed>|WP_Error The state of the new backup.
	 */
	public static function start( $scope, $trigger = 'manual', array $overrides = array() ) {
		if ( ! in_array( $scope, array( 'full', 'db', 'files' ), true ) ) {
			return new WP_Error( 'vefbr_scope', __( 'Unknown kind of backup.', 'vefbackuprestore' ) );
		}

		if ( self::is_running() ) {
			return new WP_Error( 'vefbr_busy', __( 'A backup is already running.', 'vefbackuprestore' ) );
		}

		if ( VEFBR_Restore::is_running() ) {
			return new WP_Error( 'vefbr_busy', __( 'A restore is running. A backup cannot start until it ends.', 'vefbackuprestore' ) );
		}

		$problems = VEFBR_Environment::blocking_problems();

		if ( ! empty( $problems ) ) {
			return new WP_Error( 'vefbr_environment', implode( ' ', $problems ) );
		}

		$settings = VEFBR_Settings::all();
		$groups   = array();

		if ( 'db' !== $scope ) {
			foreach ( VEFBR_Settings::GROUPS as $group ) {
				if ( ! empty( $settings[ 'include_' . $group ] ) ) {
					$groups[] = $group;
				}
			}

			if ( empty( $groups ) ) {
				return new WP_Error( 'vefbr_nothing', __( 'No file group is selected. Select at least one in the settings.', 'vefbackuprestore' ) );
			}
		}

		$destinations = array_keys( VEFBR_Destinations::ready() );

		if ( isset( $overrides['destinations'] ) && is_array( $overrides['destinations'] ) ) {
			$destinations = array_values( array_intersect( $destinations, $overrides['destinations'] ) );
		}

		$tier = isset( $overrides['tier'] ) && 'long' === $overrides['tier'] ? 'long' : 'frequent';

		$config = array(
			'tier'                => $tier,
			'groups'              => $groups,
			'all_tables'          => (int) $settings['all_tables'],
			'follow'              => (int) $settings['follow_symlinks'],
			'exclusions'          => (string) $settings['exclusions'],
			'part_bytes'          => (int) $settings['part_size_mb'] * 1048576,
			'time_budget'         => (int) $settings['time_budget'],
			'load'                => (string) $settings['load'],
			'destinations'        => $destinations,
			'keep_local'          => (int) $settings[ 'long' === $tier ? 'keep_long_local' : 'keep_local' ],
			'keep_remote'         => (int) $settings[ 'long' === $tier ? 'keep_long_remote' : 'keep_remote' ],
			'delete_after_upload' => empty( $overrides['keep_on_server'] ) ? (int) $settings['delete_after_upload'] : 0,
			'notify'              => (string) $settings['notify'],
			'notify_email'        => (string) $settings['notify_email'],
		);

		$id  = VEFBR_Paths::new_id();
		$dir = VEFBR_Paths::make_set_dir( $id );

		if ( is_wp_error( $dir ) ) {
			return $dir;
		}

		$state = VEFBR_State::create( $id, $scope, 'schedule' === $trigger ? 'schedule' : 'manual', $config );

		if ( ! VEFBR_State::save( $state ) ) {
			return new WP_Error( 'vefbr_state', __( 'The state of the backup cannot be saved in the backup folder.', 'vefbackuprestore' ) );
		}

		update_site_option( self::CURRENT_OPTION, $id );
		delete_site_option( self::CANCEL_OPTION );
		VEFBR_Log::add( $id, 'info', 'Backup started (' . $scope . ', ' . $tier . ', ' . $state['trigger'] . ', plugin ' . VEFBR_VERSION . ').' );
		self::schedule_resume( 60 );

		return $state;
	}

	/**
	 * Runs one step of the running backup.
	 *
	 * @return array<string,mixed> Summary (see summary()), with "busy" => true when another request holds the lock.
	 */
	public static function step() {
		$id = self::current_id();

		if ( '' === $id ) {
			return self::idle_summary();
		}

		if ( ! VEFBR_Lock::acquire() ) {
			$state   = VEFBR_State::load( $id );
			$summary = null === $state ? self::idle_summary() : self::summary( $state );

			$summary['busy'] = true;

			return $summary;
		}

		register_shutdown_function( array( 'VEFBR_Lock', 'release' ) );
		if ( function_exists( 'ignore_user_abort' ) ) {
			ignore_user_abort( true );
		}
		wp_raise_memory_limit( 'admin' );

		$state = VEFBR_State::load( $id );

		if ( null === $state || 'running' !== $state['status'] ) {
			delete_site_option( self::CURRENT_OPTION );
			VEFBR_Lock::release();

			return null === $state ? self::idle_summary() : self::summary( $state );
		}

		try {
			if ( self::cancel_requested( $id ) ) {
				self::cancel_now( $state );
				return self::summary( $state );
			}

			if ( self::should_defer( $state ) ) {
				// The server is busy with visitors: the backup waits a little instead of competing with them.
				$state['deferred']       = (int) ( $state['deferred'] ?? 0 ) + 1;
				$state['deferred_total'] = (int) ( $state['deferred_total'] ?? 0 ) + 1;
				$state['delay']          = 20.0;
				$state['waiting']        = 1;
				VEFBR_Log::add( $id, 'info', 'The server is busy: the backup waits 20 seconds (' . $state['deferred_total'] . '/' . self::MAX_DEFERRALS_TOTAL . ').' );
				VEFBR_State::save( $state );
				VEFBR_Lock::release();

				return self::summary( $state );
			}

			$state['deferred'] = 0;
			$state['waiting']  = 0;
			$crashed           = ! empty( $state['running_since'] );
			$started_at        = microtime( true );

			if ( $crashed ) {
				$state['crashes']       = (int) ( $state['crashes'] ?? 0 ) + 1;
				$state['crashes_total'] = (int) ( $state['crashes_total'] ?? 0 ) + 1;
				$state['factor']        = max( 0.25, (float) ( $state['factor'] ?? 1.0 ) / 2 );
				VEFBR_Log::add( $id, 'warning', 'The previous step was stopped by the server (memory or time limit). Continuing with shorter steps.' );

				if ( $state['crashes'] > self::MAX_CRASHES || $state['crashes_total'] > 5 * self::MAX_CRASHES ) {
					self::fail( $state, __( 'The server stopped the backup several times in a row. Raise the PHP memory limit, or shorten the "Longest step" in the settings, and start again.', 'vefbackuprestore' ) );
					return self::summary( $state );
				}
			}

			$state['running_since'] = time();
			VEFBR_State::save( $state );

			$deadline = microtime( true ) + self::budget( $state );

			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( (int) ceil( self::budget( $state ) ) + 30 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- gives the step room to finish its last unit of work.
			}

			while ( 'running' === $state['status'] && microtime( true ) < $deadline ) {
				// A stop asked while this step works is honoured between two phases, not only at the next step.
				if ( self::cancel_requested( $id ) ) {
					self::cancel_now( $state );
					return self::summary( $state );
				}

				$finished_phase = self::run_phase( $state, $deadline );

				if ( ! $finished_phase ) {
					break;
				}
			}

			++$state['steps'];

			// A step that went through: the crashes no longer count as "in a row", and the steps grow back.
			if ( 'running' === $state['status'] ) {
				$state['crashes'] = 0;
				$state['factor']  = min( 1.0, (float) ( $state['factor'] ?? 1.0 ) * 1.5 );
			}
		} catch ( Throwable $e ) {
			// Progress made by the failed step is thrown away: the last saved state matches what is on disk.
			$saved = VEFBR_State::load( $id );

			if ( null !== $saved && 'running' === $saved['status'] ) {
				$state = $saved;
			}

			self::handle_exception( $state, $e );
		}

		$state['running_since'] = 0;

		if ( 'running' === $state['status'] ) {
			// Pause asked of the caller: a share of the time the step worked, longer after a crash.
			$worked         = isset( $started_at ) ? microtime( true ) - $started_at : 0.0;
			$ratio          = (float) self::profile( $state )['rest'] * ( empty( $state['crashes'] ) ? 1.0 : 2.0 );
			$state['delay'] = (float) min( 30.0, round( $worked * $ratio, 1 ) );
		} else {
			$state['delay'] = 0.0;
		}

		VEFBR_State::save( $state );

		if ( 'running' === $state['status'] ) {
			self::schedule_resume( max( 5, (int) ceil( $state['delay'] ) ) );
		}

		VEFBR_Lock::release();

		return self::summary( $state );
	}

	/**
	 * The resume event: one step, then the next resume.
	 *
	 * @return void
	 */
	public static function cron_resume() {
		self::drive();
	}

	/**
	 * Runs steps one after the other for a while, without a browser: used by the resume event and by a
	 * scheduled backup. Stops before the server would, and leaves the rest to the next resume event.
	 *
	 * @return void
	 */
	public static function drive() {
		if ( '' === self::current_id() ) {
			return;
		}

		$limit = VEFBR_Environment::max_execution_time();
		$until = microtime( true ) + ( $limit > 0 ? min( 120, $limit * 0.6 ) : 120 );

		do {
			$summary = self::step();

			// A pause is not slept through (that would keep a PHP process busy for nothing): the next resume
			// event, planned by the step, carries on later.
			if ( 'running' !== $summary['status'] || ! empty( $summary['busy'] ) || ( $summary['delay'] ?? 0 ) >= 1 ) {
				break;
			}
		} while ( microtime( true ) + 30 < $until );
	}

	/**
	 * Plans the resume event, if none is planned.
	 *
	 * @param int $delay Seconds from now.
	 * @return void
	 */
	private static function schedule_resume( $delay ) {
		VEFBR_Scheduler::on_main_site(
			static function () use ( $delay ) {
				$at   = time() + (int) $delay;
				$next = wp_next_scheduled( self::RESUME_HOOK );

				// Keep the planned event when it is about as early as asked; bring it forward when it is much later.
				if ( false !== $next && $next <= $at + 5 ) {
					return;
				}

				if ( false !== $next ) {
					wp_unschedule_event( $next, self::RESUME_HOOK );
				}

				wp_schedule_single_event( $at, self::RESUME_HOOK );
			}
		);
	}

	/**
	 * The load profile of a backup.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	private static function profile( array $state ) {
		$name = isset( $state['config']['load'], self::PROFILES[ $state['config']['load'] ] ) ? $state['config']['load'] : 'balanced';

		return self::PROFILES[ $name ];
	}

	/**
	 * Whether this step waits because the server is busy. Only the phases that work hard wait: writing the summary, sending
	 * the files to a destination and removing old copies cost the server next to nothing, so they never wait.
	 *
	 * @param array<string,mixed> $state State.
	 * @return bool
	 */
	private static function should_defer( array $state ) {
		if ( in_array( $state['phase'], array( 'manifest', 'upload', 'retention' ), true ) ) {
			return false;
		}

		return (int) ( $state['deferred'] ?? 0 ) < self::MAX_DEFERRALS && (int) ( $state['deferred_total'] ?? 0 ) < self::MAX_DEFERRALS_TOTAL && self::server_busy( $state );
	}

	/**
	 * Whether the server is too busy for a step right now (load average per CPU core above the profile's limit).
	 *
	 * @param array<string,mixed> $state State.
	 * @return bool
	 */
	private static function server_busy( array $state ) {
		$limit = (float) self::profile( $state )['load'];

		if ( $limit <= 0 || ! function_exists( 'sys_getloadavg' ) ) {
			return false;
		}

		$load = sys_getloadavg();

		if ( ! is_array( $load ) || ! isset( $load[0] ) ) {
			return false;
		}

		$cores = 1;

		if ( @is_readable( '/proc/cpuinfo' ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- open_basedir may forbid it.
			$cores = max( 1, (int) preg_match_all( '/^processor\s*:/m', (string) file_get_contents( '/proc/cpuinfo' ) ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local, tiny.
		}

		/**
		 * Server load (1 minute average) above which a backup step waits. Return a very large number to never wait.
		 *
		 * @param float $max   Allowed load.
		 * @param float $load  Current load.
		 * @param int   $cores CPU cores.
		 */
		return (float) $load[0] > (float) apply_filters( 'vefbr_max_server_load', $limit * $cores, (float) $load[0], $cores );
	}

	/**
	 * Seconds a step may work: the setting, shortened after a crash, and never more than half of what the
	 * server allows a request.
	 *
	 * @param array<string,mixed> $state State.
	 * @return float
	 */
	private static function budget( array $state ) {
		$budget = (float) min( (int) $state['config']['time_budget'], self::profile( $state )['budget'] ) * (float) ( $state['factor'] ?? 1.0 );
		$max    = VEFBR_Environment::max_execution_time();

		if ( $max > 0 ) {
			$budget = min( $budget, $max * 0.5 );
		}

		$budget = max( 3.0, $budget );

		/**
		 * Seconds a step of the backup may work. Hosts with a short request limit can lower it; the automated
		 * tests use a fraction of a second to force many resumed steps.
		 *
		 * @param float               $budget Seconds.
		 * @param array<string,mixed> $state  State of the backup.
		 */
		return max( 0.01, (float) apply_filters( 'vefbr_step_budget', $budget, $state ) );
	}

	/**
	 * Runs the current phase.
	 *
	 * @param array<string,mixed> $state    State.
	 * @param float               $deadline Time limit.
	 * @return bool True when the phase is complete (the state points to the next one).
	 */
	private static function run_phase( array &$state, $deadline ) {
		switch ( $state['phase'] ) {
			case 'init':
				return self::phase_init( $state );
			case 'db':
				return self::phase_db( $state, $deadline );
			case 'scan':
				return self::phase_scan( $state, $deadline );
			case 'archive':
				return self::phase_archive( $state, $deadline );
			case 'verify':
				return self::phase_verify( $state, $deadline );
			case 'manifest':
				return self::phase_manifest( $state );
			case 'upload':
				return self::phase_upload( $state, $deadline );
			case 'retention':
				return self::phase_retention( $state );
		}

		self::fail( $state, 'Unknown phase: ' . $state['phase'] );

		return false;
	}

	/**
	 * Prepares the work of the backup.
	 *
	 * @param array<string,mixed> $state State.
	 * @return bool
	 */
	private static function phase_init( array &$state ) {
		$config = $state['config'];

		if ( 'files' !== $state['scope'] ) {
			$tables      = VEFBR_DB_Dumper::list_tables( (bool) $config['all_tables'] );
			$state['db'] = array(
				'tables'    => $tables,
				'ti'        => 0,
				'cur'       => array(),
				'size'      => 0,
				'raw'       => 0,
				'rows'      => 0,
				'rows_est'  => array_sum( array_column( $tables, 'r' ) ),
				'max_batch' => self::profile( $state )['batch'],
				'read_cap'  => self::profile( $state )['read_cap'],
				'started'   => 0,
				'members'   => array(),
			);
			VEFBR_Log::add( $state['id'], 'info', count( $tables ) . ' tables to save.' );
		}

		if ( 'db' !== $state['scope'] ) {
			$state['scan']    = VEFBR_File_Scanner::initial_state( $config['groups'], (bool) $config['follow'] );
			$state['archive'] = VEFBR_Archiver::initial_state( $config['groups'] );
		}

		$state['phase'] = 'files' === $state['scope'] ? 'scan' : 'db';

		return true;
	}

	/**
	 * Writes the SQL file.
	 *
	 * @param array<string,mixed> $state    State.
	 * @param float               $deadline Time limit.
	 * @return bool
	 */
	private static function phase_db( array &$state, $deadline ) {
		$dir    = VEFBR_Paths::set_dir( $state['id'] );
		$name   = VEFBR_Paths::file_stem( $state['id'] ) . '-db.sql.gz';
		$dumper = new VEFBR_DB_Dumper( $dir . '/' . $name );
		$before = (int) $state['db']['size'];
		$done   = $dumper->step( $state['db'], $deadline );

		if ( (int) $state['db']['size'] > $before ) {
			$state['db']['members'][] = (int) $state['db']['size'];
		}

		if ( ! $done ) {
			return false;
		}

		$state['files'][] = array(
			'name'    => $name,
			'kind'    => 'db',
			'group'   => '',
			'size'    => (int) $state['db']['size'],
			'entries' => count( $state['db']['tables'] ),
		);

		VEFBR_Log::add( $state['id'], 'info', 'Database saved: ' . count( $state['db']['tables'] ) . ' tables, ' . $state['db']['rows'] . ' rows.' );
		$state['phase'] = 'db' === $state['scope'] ? 'verify' : 'scan';

		return true;
	}

	/**
	 * Lists the files.
	 *
	 * @param array<string,mixed> $state    State.
	 * @param float               $deadline Time limit.
	 * @return bool
	 */
	private static function phase_scan( array &$state, $deadline ) {
		$dir     = VEFBR_Paths::set_dir( $state['id'] );
		$scanner = new VEFBR_File_Scanner( $dir, (string) $state['config']['exclusions'] );

		if ( ! $scanner->step( $state['scan'], $deadline ) ) {
			return false;
		}

		$skipped = $state['scan']['skipped'];
		$total   = array_sum( $state['scan']['files'] );

		VEFBR_Log::add( $state['id'], 'info', 'Files listed: ' . $total . ' in ' . $state['scan']['dirs'] . ' folders, ' . size_format( array_sum( $state['scan']['bytes'] ) ) . '.' );

		foreach ( $skipped as $kind => $count ) {
			if ( $count > 0 ) {
				VEFBR_Log::add( $state['id'], 'warning', $count . ' item(s) skipped (' . $kind . ').' );
				$state['warnings'] += 1;
			}
		}

		$state['phase'] = 'archive';

		return true;
	}

	/**
	 * Writes the ZIP parts.
	 *
	 * @param array<string,mixed> $state    State.
	 * @param float               $deadline Time limit.
	 * @return bool
	 */
	private static function phase_archive( array &$state, $deadline ) {
		$archiver = new VEFBR_Archiver( $state['id'] );

		if ( ! $archiver->step( $state['archive'], $state['scan'], $state['files'], (int) $state['config']['part_bytes'], $deadline ) ) {
			return false;
		}

		if ( $state['archive']['skipped'] > 0 ) {
			VEFBR_Log::add( $state['id'], 'warning', $state['archive']['skipped'] . ' file(s) could not be read and are not in the backup.' );
			$state['warnings'] += 1;
		}

		VEFBR_Log::add( $state['id'], 'info', 'Files archived: ' . $state['archive']['count'] . ' files in ' . ( count( $state['files'] ) - ( 'files' === $state['scope'] ? 0 : 1 ) ) . ' part(s).' );
		$state['phase'] = 'verify';

		return true;
	}

	/**
	 * Computes the checksums of every piece and checks its structure.
	 *
	 * @param array<string,mixed> $state    State.
	 * @param float               $deadline Time limit.
	 * @return bool
	 * @throws RuntimeException When the operation cannot continue.
	 */
	private static function phase_verify( array &$state, $deadline ) {
		$dir = VEFBR_Paths::set_dir( $state['id'] );

		if ( empty( $state['verify'] ) ) {
			$state['verify'] = array(
				'i'      => 0,
				'stage'  => 'hash',
				'read'   => 0,
				'sha'    => '',
				'md5'    => '',
				'member' => 0,
			);
		}

		$count = count( $state['files'] );

		while ( $state['verify']['i'] < $count ) {
			$index = (int) $state['verify']['i'];
			$path  = $dir . '/' . $state['files'][ $index ]['name'];

			if ( ! is_file( $path ) ) {
				throw new RuntimeException( 'A piece of the backup is missing: ' . $state['files'][ $index ]['name'] );
			}

			if ( 'hash' === $state['verify']['stage'] ) {
				if ( ! self::hash_file_step( $state['verify'], $path, $state['files'][ $index ], $deadline ) ) {
					return false;
				}

				$state['verify']['stage'] = 'check';
			}

			if ( 'db' === $state['files'][ $index ]['kind'] ) {
				if ( ! self::check_gz( $state['db']['members'], $path, $state['verify'], $deadline ) ) {
					return false;
				}
			} else {
				self::check_zip( $path, $state['files'][ $index ] );
			}

			$state['verify']['stage']  = 'hash';
			$state['verify']['member'] = 0;
			++$state['verify']['i'];

			if ( microtime( true ) >= $deadline && $state['verify']['i'] < $count ) {
				return false;
			}
		}

		$state['verify'] = array();
		$state['phase']  = 'manifest';

		return true;
	}

	/**
	 * Reads a file in chunks to compute its SHA-256 and MD5, resumable.
	 *
	 * @param array<string,mixed> $verify   Verification progress.
	 * @param string              $path     Path.
	 * @param array<string,mixed> $file     The piece (receives the checksums).
	 * @param float               $deadline Time limit.
	 * @return bool True when the file is fully read.
	 * @throws RuntimeException When the operation cannot continue.
	 */
	private static function hash_file_step( array &$verify, $path, array &$file, $deadline ) {
		$sha = '' !== $verify['sha'] ? unserialize( base64_decode( $verify['sha'] ), array( 'allowed_classes' => array( 'HashContext' ) ) ) : hash_init( 'sha256' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- reads back a hash context saved by this function.
		$md5 = '' !== $verify['md5'] ? unserialize( base64_decode( $verify['md5'] ), array( 'allowed_classes' => array( 'HashContext' ) ) ) : hash_init( 'md5' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode, WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- same.

		if ( ! $sha instanceof HashContext || ! $md5 instanceof HashContext ) {
			throw new RuntimeException( 'Cannot resume the verification of ' . $file['name'] );
		}

		$in = fopen( $path, 'rb' );

		if ( false === $in ) {
			throw new RuntimeException( 'Cannot read ' . $file['name'] );
		}

		fseek( $in, (int) $verify['read'] );

		while ( ! feof( $in ) ) {
			$chunk = fread( $in, 1048576 );

			if ( false === $chunk ) {
				fclose( $in );
				throw new RuntimeException( 'Cannot read ' . $file['name'] );
			}

			hash_update( $sha, $chunk );
			hash_update( $md5, $chunk );
			$verify['read'] += strlen( $chunk );

			if ( microtime( true ) >= $deadline && ! feof( $in ) ) {
				$verify['sha'] = base64_encode( serialize( $sha ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- saves a hash context between two steps.
				$verify['md5'] = base64_encode( serialize( $md5 ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode, WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- same.
				fclose( $in );

				return false;
			}
		}

		fclose( $in );

		if ( (int) $verify['read'] !== (int) $file['size'] ) {
			throw new RuntimeException( 'The size of ' . $file['name'] . ' is not the size that was written.' );
		}

		$file['sha256'] = hash_final( $sha );
		$file['md5']    = hash_final( $md5 );
		$verify['read'] = 0;
		$verify['sha']  = '';
		$verify['md5']  = '';

		return true;
	}

	/**
	 * Decompresses every gzip member of the SQL file, to be sure it can be read back, and looks for the
	 * marker of a complete dump at its end. Resumable between members.
	 *
	 * @param array<int,int>      $members  Cumulative end offset of each member.
	 * @param string              $path     Path.
	 * @param array<string,mixed> $verify   Verification progress.
	 * @param float               $deadline Time limit.
	 * @return bool True when the whole file was read.
	 * @throws RuntimeException When the operation cannot continue.
	 */
	private static function check_gz( array $members, $path, array &$verify, $deadline ) {
		$count = count( $members );
		$in    = fopen( $path, 'rb' );

		if ( false === $in ) {
			throw new RuntimeException( 'Cannot read the SQL file.' );
		}

		while ( $verify['member'] < $count ) {
			$start = $verify['member'] > 0 ? (int) $members[ $verify['member'] - 1 ] : 0;
			$end   = (int) $members[ $verify['member'] ];
			$last  = $verify['member'] === $count - 1;
			$ctx   = inflate_init( ZLIB_ENCODING_GZIP );
			$tail  = '';
			$left  = $end - $start;

			fseek( $in, $start );

			while ( $left > 0 ) {
				$chunk = fread( $in, min( 65536, $left ) );

				if ( false === $chunk || '' === $chunk ) {
					fclose( $in );
					throw new RuntimeException( 'The SQL file is shorter than recorded.' );
				}

				$left -= strlen( $chunk );
				$out   = inflate_add( $ctx, $chunk, $left > 0 ? ZLIB_NO_FLUSH : ZLIB_FINISH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

				if ( false === $out ) {
					fclose( $in );
					throw new RuntimeException( 'The SQL file is damaged (it cannot be decompressed).' );
				}

				if ( $last ) {
					$tail = substr( $tail . $out, -200 );
				}
			}

			if ( ZLIB_STREAM_END !== inflate_get_status( $ctx ) ) {
				fclose( $in );
				throw new RuntimeException( 'The SQL file is damaged (a compressed block is incomplete).' );
			}

			if ( $last && ! str_contains( $tail, '-- Dump completed' ) ) {
				fclose( $in );
				throw new RuntimeException( 'The SQL file does not end with the marker of a complete dump.' );
			}

			++$verify['member'];

			if ( microtime( true ) >= $deadline && $verify['member'] < $count ) {
				fclose( $in );

				return false;
			}
		}

		fclose( $in );

		return true;
	}

	/**
	 * Checks that a ZIP part is complete: end record, number of entries, consistency of the directory.
	 *
	 * @param string              $path Path.
	 * @param array<string,mixed> $file The piece.
	 * @return void
	 * @throws RuntimeException When the part is damaged.
	 * @throws RuntimeException When the operation cannot continue.
	 */
	private static function check_zip( $path, array $file ) {
		$size = (int) filesize( $path );
		$in   = fopen( $path, 'rb' );

		if ( false === $in || $size < 22 ) {
			throw new RuntimeException( 'The archive ' . $file['name'] . ' is too short.' );
		}

		fseek( $in, $size - 22 );
		$tail = fread( $in, 22 );
		fclose( $in );

		$end = false === $tail ? false : unpack( 'Vsig/vdisk/vcddisk/vdiskentries/ventries/Vcdsize/Vcdoffset/vcomment', $tail );

		if ( ! is_array( $end ) || 0x06054b50 !== $end['sig'] || (int) $end['entries'] !== (int) $file['entries'] || $end['cdoffset'] + $end['cdsize'] + 22 !== $size ) {
			throw new RuntimeException( 'The archive ' . $file['name'] . ' is damaged (its directory does not match).' );
		}

		if ( class_exists( 'ZipArchive' ) ) {
			$zip    = new ZipArchive();
			$opened = $zip->open( $path, ZipArchive::CHECKCONS );

			if ( true !== $opened || (int) $zip->numFiles !== (int) $file['entries'] ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- ZipArchive::$numFiles is a PHP property.
				throw new RuntimeException( 'The archive ' . $file['name'] . ' is damaged (the ZIP check failed).' );
			}

			$zip->close();
		}
	}

	/**
	 * Writes the manifest.
	 *
	 * @param array<string,mixed> $state State.
	 * @return bool
	 * @throws RuntimeException When the operation cannot continue.
	 */
	private static function phase_manifest( array &$state ) {
		$manifest = VEFBR_Manifest::write( $state );

		if ( is_wp_error( $manifest ) ) {
			throw new RuntimeException( $manifest->get_error_message() );
		}

		$state['files'][] = $manifest;
		$state['phase']   = empty( $state['config']['destinations'] ) ? 'retention' : 'upload';

		VEFBR_Log::add( $state['id'], 'info', 'Backup verified: ' . count( $state['files'] ) . ' file(s), ' . size_format( VEFBR_Notifier::total_size( $state ) ) . '.' );

		return true;
	}

	/**
	 * Sends the backup to each destination.
	 *
	 * @param array<string,mixed> $state    State.
	 * @param float               $deadline Time limit.
	 * @return bool
	 * @throws RuntimeException When the operation cannot continue.
	 */
	private static function phase_upload( array &$state, $deadline ) {
		$dir = VEFBR_Paths::set_dir( $state['id'] );

		foreach ( $state['config']['destinations'] as $id ) {
			if ( ! isset( $state['upload'][ $id ] ) ) {
				$state['upload'][ $id ] = array( 'status' => 'running' );
			}

			if ( 'done' === $state['upload'][ $id ]['status'] ) {
				continue;
			}

			$destination = VEFBR_Destinations::get( $id );

			if ( null === $destination || ! $destination->is_ready() ) {
				self::upload_failed( $state, $id, __( 'This destination is no longer set up.', 'vefbackuprestore' ) );
				return false;
			}

			$result = $destination->send( $state, $state['upload'][ $id ], $dir, $deadline );

			if ( is_wp_error( $result ) ) {
				if ( 'vefbr_network' === $result->get_error_code() ) {
					throw new RuntimeException( $result->get_error_message() );
				}

				self::upload_failed( $state, $id, $result->get_error_message() );
				return false;
			}

			if ( false === $result ) {
				return false;
			}

			$state['upload'][ $id ]['status']   = 'done';
			$state['upload'][ $id ]['finished'] = time();
			unset( $state['upload'][ $id ]['up'] );
			VEFBR_Log::add( $state['id'], 'info', $destination->label() . ': backup sent and verified.' );
		}

		$state['phase'] = 'retention';

		return true;
	}

	/**
	 * Records that a destination gave up: the backup is kept on the server and ends as failed, so that
	 * the webmaster is told, and sending can be tried again later.
	 *
	 * @param array<string,mixed> $state   State.
	 * @param string              $id      Destination identifier.
	 * @param string              $message Reason.
	 * @return void
	 */
	private static function upload_failed( array &$state, $id, $message ) {
		$state['upload'][ $id ]['status'] = 'failed';
		$state['upload'][ $id ]['error']  = $message;
		VEFBR_Log::add( $state['id'], 'error', 'Sending failed (' . $id . '): ' . $message );
		self::fail( $state, sprintf( /* translators: %s: reason */ __( 'The backup was made and verified on the server, but it could not be sent: %s', 'vefbackuprestore' ), $message ) );
	}

	/**
	 * Applies the retention and ends the backup.
	 *
	 * @param array<string,mixed> $state State.
	 * @return bool
	 */
	private static function phase_retention( array &$state ) {
		$problems = VEFBR_Retention::apply( $state );

		foreach ( $problems as $problem ) {
			VEFBR_Log::add( $state['id'], 'warning', 'Retention: ' . $problem );
			++$state['warnings'];
		}

		$all_sent = ! empty( $state['config']['destinations'] );

		foreach ( $state['config']['destinations'] as $id ) {
			if ( empty( $state['upload'][ $id ]['status'] ) || 'done' !== $state['upload'][ $id ]['status'] ) {
				$all_sent = false;
			}
		}

		if ( $all_sent && ! empty( $state['config']['delete_after_upload'] ) ) {
			VEFBR_Retention::delete_files_keep_record( $state );
			$state['local_deleted'] = 1;
			VEFBR_Log::add( $state['id'], 'info', 'Local files deleted after the verified upload (as set in the settings).' );
		}

		self::finish( $state, 'done' );

		return true;
	}

	/**
	 * Ends the backup with a final status.
	 *
	 * @param array<string,mixed> $state  State.
	 * @param string              $status "done", "failed" or "cancelled".
	 * @return void
	 */
	private static function finish( array &$state, $status ) {
		$stopped = 'done' === $status && self::cancel_requested( (string) $state['id'] );

		if ( $stopped ) {
			// The backup was stopped while its last step was working: it is cancelled, not kept.
			$status = 'cancelled';
		}

		$state['status']        = $status;
		$state['finished']      = time();
		$state['running_since'] = 0;

		self::remove_temporary_files( $state['id'] );
		delete_site_option( self::CURRENT_OPTION );
		delete_site_option( self::CANCEL_OPTION );
		VEFBR_Scheduler::on_main_site(
			static function () {
				wp_clear_scheduled_hook( self::RESUME_HOOK );
			}
		);

		VEFBR_Log::add( $state['id'], 'done' === $status ? 'info' : 'error', 'Backup ' . $status . '.' . ( '' !== $state['error'] ? ' ' . $state['error'] : '' ) );
		VEFBR_State::save( $state );

		/**
		 * A backup ended.
		 *
		 * @param array<string,mixed> $state State of the backup (status "done", "failed" or "cancelled").
		 */
		do_action( 'vefbr_backup_finished', $state );

		VEFBR_Notifier::finished( $state );

		if ( $stopped ) {
			VEFBR_Paths::delete_set( $state['id'] );
		}
	}

	/**
	 * Whether a stop was asked for this backup. Read from the database: the request that asked for it is another one, and the
	 * options cache of a long step does not see it.
	 *
	 * @param string $id Backup identifier.
	 * @return bool
	 */
	private static function cancel_requested( $id ) {
		if ( is_multisite() ) {
			wp_cache_delete( get_current_network_id() . ':' . self::CANCEL_OPTION, 'site-options' );
		}

		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		return get_site_option( self::CANCEL_OPTION ) === $id;
	}

	/**
	 * Stops the backup with an error. What was written stays on disk.
	 *
	 * @param array<string,mixed> $state   State.
	 * @param string              $message Reason shown to the webmaster.
	 * @return void
	 */
	private static function fail( array &$state, $message ) {
		$state['error'] = $message;
		self::finish( $state, 'failed' );
	}

	/**
	 * Handles an error thrown by a phase: retry a few times, then stop.
	 *
	 * @param array<string,mixed> $state State.
	 * @param Throwable           $e     The error.
	 * @return void
	 */
	private static function handle_exception( array &$state, Throwable $e ) {
		$phase = (string) $state['phase'];

		$state['retries'][ $phase ] = (int) ( $state['retries'][ $phase ] ?? 0 ) + 1;
		VEFBR_Log::add( $state['id'], 'warning', 'Error in phase ' . $phase . ' (attempt ' . $state['retries'][ $phase ] . '): ' . $e->getMessage() );

		if ( $state['retries'][ $phase ] > self::MAX_RETRIES ) {
			self::fail( $state, $e->getMessage() );
		}
	}

	/**
	 * Cancels the backup: the files written so far are deleted.
	 *
	 * @param array<string,mixed> $state State.
	 * @return void
	 */
	private static function cancel_now( array &$state ) {
		$state['error'] = '';
		self::finish( $state, 'cancelled' );
		VEFBR_Paths::delete_set( $state['id'] );
		VEFBR_Lock::release();
	}

	/**
	 * Asks the running backup to stop (immediately if no step is running).
	 *
	 * @return array<string,mixed>
	 */
	public static function cancel() {
		$id = self::current_id();

		if ( '' === $id ) {
			return self::idle_summary();
		}

		update_site_option( self::CANCEL_OPTION, $id );

		return self::step();
	}

	/**
	 * Tries again to send a finished backup that was not sent (or not everywhere).
	 *
	 * @param string $id Backup identifier.
	 * @return array<string,mixed>|WP_Error The state.
	 */
	public static function resume_upload( $id ) {
		if ( self::is_running() ) {
			return new WP_Error( 'vefbr_busy', __( 'A backup is already running.', 'vefbackuprestore' ) );
		}

		$state = VEFBR_State::load( $id );

		if ( null === $state || ! empty( $state['local_deleted'] ) ) {
			return new WP_Error( 'vefbr_no_backup', __( 'This backup is not on the server any more.', 'vefbackuprestore' ) );
		}

		$destinations = array_keys( VEFBR_Destinations::ready() );

		if ( empty( $destinations ) ) {
			return new WP_Error( 'vefbr_no_destination', __( 'No online storage is set up. Set up Google Drive, Dropbox, WebDAV or SFTP on the Online storage screen first.', 'vefbackuprestore' ) );
		}

		foreach ( $state['files'] as $file ) {
			if ( ! is_file( VEFBR_Paths::set_dir( $id ) . '/' . $file['name'] ) ) {
				return new WP_Error( 'vefbr_incomplete', __( 'Some files of this backup are missing on the server.', 'vefbackuprestore' ) );
			}
		}

		$state['config']['destinations'] = $destinations;
		$state['status']                 = 'running';
		$state['phase']                  = 'upload';
		$state['error']                  = '';
		$state['finished']               = 0;
		$state['retries']                = array();
		$state['crashes']                = 0;
		$state['factor']                 = 1.0;
		$state['running_since']          = 0;

		foreach ( $destinations as $destination_id ) {
			if ( isset( $state['upload'][ $destination_id ] ) && 'done' !== $state['upload'][ $destination_id ]['status'] ) {
				$state['upload'][ $destination_id ]['status'] = 'running';
				unset( $state['upload'][ $destination_id ]['error'] );
			}
		}

		VEFBR_State::save( $state );
		update_site_option( self::CURRENT_OPTION, $id );
		VEFBR_Log::add( $id, 'info', 'Sending started again.' );
		self::schedule_resume( 60 );

		return $state;
	}

	/**
	 * Deletes the temporary files of a backup (lists of files, side files of the ZIP parts).
	 *
	 * @param string $id Backup identifier.
	 * @return void
	 */
	private static function remove_temporary_files( $id ) {
		$dir = VEFBR_Paths::set_dir( $id );

		if ( '' === $dir || ! is_dir( $dir ) ) {
			return;
		}

		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( preg_match( '/^(list-[a-z]+\.lst|.+\.cd|.+\.tmp)$/', (string) $entry ) && is_file( $dir . '/' . $entry ) ) {
				unlink( $dir . '/' . $entry ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- temporary files of this backup.
			}
		}
	}

	/**
	 * What the screens show about a backup.
	 *
	 * @param array<string,mixed> $state State.
	 * @return array<string,mixed>
	 */
	public static function summary( array $state ) {
		$sent = array();

		foreach ( $state['config']['destinations'] as $id ) {
			$sent[ $id ] = isset( $state['upload'][ $id ]['status'] ) ? $state['upload'][ $id ]['status'] : 'pending';
		}

		$summary = array(
			'id'           => $state['id'],
			'status'       => $state['status'],
			'phase'        => $state['phase'],
			'scope'        => $state['scope'],
			'tier'         => VEFBR_Retention::tier_of( $state ),
			'trigger'      => $state['trigger'],
			'percent'      => 'done' === $state['status'] ? 100 : self::percent( $state ),
			'message'      => ! empty( $state['waiting'] ) && 'running' === $state['status'] ? __( 'The server is busy, the backup waits a moment…', 'vefbackuprestore' ) : self::phase_message( $state ),
			'started'      => (int) $state['started'],
			'finished'     => (int) $state['finished'],
			'size'         => VEFBR_Notifier::total_size( $state ),
			'warnings'     => (int) $state['warnings'],
			'error'        => (string) $state['error'],
			'destinations' => $sent,
			'delay'        => (float) ( $state['delay'] ?? 0 ),
			'busy'         => false,
		);

		// A complete, verified backup that is still on the server can be downloaded: the screen offers the button.
		// The admin classes are not loaded when a scheduled backup ends in WP-Cron or WP-CLI: nobody sees the summary there.
		if ( 'done' === $state['status'] && class_exists( 'VEFBR_Screens' ) && VEFBR_State::is_downloadable( $state ) ) {
			$summary['download']      = VEFBR_Screens::download_url( (string) $state['id'] );
			$summary['download_size'] = size_format( (int) $summary['size'], 1 );
		}

		return $summary;
	}

	/**
	 * Summary when nothing is running.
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

	/**
	 * Progress from 0 to 100, weighted by the phases this backup really has.
	 *
	 * @param array<string,mixed> $state State.
	 * @return int
	 */
	private static function percent( array $state ) {
		$weights = array();

		if ( 'files' !== $state['scope'] ) {
			$weights['db'] = 15;
		}

		if ( 'db' !== $state['scope'] ) {
			$weights['scan']    = 5;
			$weights['archive'] = 50;
		}

		$weights['verify'] = 10;

		if ( ! empty( $state['config']['destinations'] ) ) {
			$weights['upload'] = 25;
		}

		$total  = array_sum( $weights );
		$done   = 0.0;
		$phases = array( 'init', 'db', 'scan', 'archive', 'verify', 'manifest', 'upload', 'retention' );
		$at     = array_search( $state['phase'], $phases, true );

		foreach ( $weights as $phase => $weight ) {
			$index = array_search( $phase, $phases, true );

			if ( $index < $at ) {
				$done += $weight;
			} elseif ( $phase === $state['phase'] ) {
				$done += $weight * self::phase_fraction( $state );
			}
		}

		return (int) max( 0, min( 99, round( 100 * $done / max( 1, $total ) ) ) );
	}

	/**
	 * Fraction (0 to 1) of the current phase that is done.
	 *
	 * @param array<string,mixed> $state State.
	 * @return float
	 */
	private static function phase_fraction( array $state ) {
		switch ( $state['phase'] ) {
			case 'db':
				$estimate = max( 1, (int) $state['db']['rows_est'] );
				$done     = (int) $state['db']['rows'] + (int) ( $state['db']['cur']['rows'] ?? 0 );

				return min( 0.99, $done / $estimate );
			case 'scan':
				return 0.5;
			case 'archive':
				$total = max( 1, (int) array_sum( $state['scan']['bytes'] ) );

				return min( 0.99, (int) $state['archive']['bytes'] / $total );
			case 'verify':
				return min( 0.99, (int) ( $state['verify']['i'] ?? 0 ) / max( 1, count( $state['files'] ) ) );
			case 'upload':
				$total = max( 1, VEFBR_Notifier::total_size( $state ) );
				$sent  = 0;

				foreach ( $state['upload'] as $progress ) {
					$sent += (int) ( $progress['bytes'] ?? 0 );
				}

				$count = max( 1, count( $state['config']['destinations'] ) );

				return min( 0.99, $sent / ( $total * $count ) );
		}

		return 0.0;
	}

	/**
	 * A sentence that tells what the backup is doing.
	 *
	 * @param array<string,mixed> $state State.
	 * @return string
	 */
	private static function phase_message( array $state ) {
		if ( 'running' !== $state['status'] ) {
			return '';
		}

		switch ( $state['phase'] ) {
			case 'init':
				return __( 'Preparing the backup…', 'vefbackuprestore' );
			case 'db':
				$table = isset( $state['db']['tables'][ $state['db']['ti'] ]['n'] ) ? $state['db']['tables'][ $state['db']['ti'] ]['n'] : '';
				/* translators: %s: table name */
				return sprintf( __( 'Saving the database (%s)…', 'vefbackuprestore' ), $table );
			case 'scan':
				/* translators: %s: number of files found */
				return sprintf( __( 'Listing the files (%s found)…', 'vefbackuprestore' ), number_format_i18n( (int) array_sum( $state['scan']['files'] ) ) );
			case 'archive':
				/* translators: 1: size archived, 2: total size */
				return sprintf( __( 'Archiving the files (%1$s of %2$s)…', 'vefbackuprestore' ), size_format( (int) $state['archive']['bytes'], 1 ), size_format( (int) array_sum( $state['scan']['bytes'] ), 1 ) );
			case 'verify':
				return __( 'Checking the copy…', 'vefbackuprestore' );
			case 'manifest':
				return __( 'Writing the summary of the backup…', 'vefbackuprestore' );
			case 'upload':
				$bytes = 0;

				foreach ( $state['upload'] as $progress ) {
					$bytes += (int) ( $progress['bytes'] ?? 0 );
				}

				/* translators: 1: size sent, 2: total size */
				return sprintf( __( 'Sending the backup (%1$s of %2$s)…', 'vefbackuprestore' ), size_format( $bytes, 1 ), size_format( VEFBR_Notifier::total_size( $state ), 1 ) );
			case 'retention':
				return __( 'Removing the oldest copies…', 'vefbackuprestore' );
		}

		return '';
	}
}
