<?php
/**
 * Plans the automatic backups: one schedule for the database, one for the files, each with its own frequency.
 *
 * Every plan is a single WP-Cron event that plans the next one when it runs, so a late run (a site with no
 * visitors) never piles up several backups. The events always live on the main site of a network, whatever
 * site is being visited; on other sites a light, throttled check wakes the main site's cron when an event is
 * overdue.
 *
 * WP-Cron only runs when the site is visited. For a backup at a precise hour the host should call
 * wp-cron.php from a real cron job (the Guide explains how).
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Scheduler {

	/**
	 * Event of a scheduled backup. Arguments: scope, attempt.
	 */
	const HOOK = 'vefbr_scheduled_backup';

	/**
	 * Option that remembers which schedule each event was planned from.
	 */
	const SIGNATURES = 'vefbr_sched_sig';

	/**
	 * Minutes between two attempts when another backup is still running.
	 */
	const RETRY_MINUTES = 10;

	/**
	 * Attempts before a scheduled backup is given up (about two hours).
	 */
	const MAX_ATTEMPTS = 12;

	/**
	 * Schedules ("plans") and the setting that holds each one. The "db" and "files" plans are the frequent
	 * level, one backup of that kind each; the "long" plan is the long-term level, whose content is chosen
	 * in the settings.
	 */
	const SCHEDULES = array(
		'db'    => 'schedule_db',
		'files' => 'schedule_files',
		'long'  => 'schedule_long',
	);

	/**
	 * Hooks the events.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( self::HOOK, array( __CLASS__, 'run' ), 10, 2 );
		add_action( 'vefbr_settings_saved', array( __CLASS__, 'reschedule_all' ) );
		add_action( 'admin_init', array( __CLASS__, 'ensure_scheduled' ) );

		if ( is_multisite() && ! is_main_site() ) {
			add_action( 'init', array( __CLASS__, 'wake_main_site' ), 20 );
		}
	}

	/**
	 * Runs a callback in the context of the main site (where events live), then comes back.
	 *
	 * @param callable $callback What to do.
	 * @return mixed Whatever the callback returns.
	 */
	public static function on_main_site( callable $callback ) {
		if ( ! is_multisite() || is_main_site() ) {
			return $callback();
		}

		switch_to_blog( get_main_site_id() );

		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Seconds timestamp of the next run of a schedule, strictly after a moment, in the site's time zone.
	 *
	 * @param array<string,mixed> $schedule A schedule from the settings.
	 * @param int                 $after    UTC timestamp.
	 * @param int                 $anchor   UTC timestamp of the last backup of this plan, 0 if unknown. "Every N days" counts from it.
	 * @return int 0 when the schedule is off.
	 */
	public static function next_run( array $schedule, $after, $anchor = 0 ) {
		$frequency = (string) ( $schedule['frequency'] ?? 'off' );
		$after     = (int) $after;

		if ( ! in_array( $frequency, VEFBR_Settings::FREQUENCIES, true ) || 'off' === $frequency ) {
			return 0;
		}

		$time = explode( ':', (string) ( $schedule['time'] ?? '03:00' ) );
		$hour = (int) $time[0];
		$min  = (int) ( $time[1] ?? 0 );
		$tz   = wp_timezone();
		$day  = ( new DateTimeImmutable( '@' . $after ) )->setTimezone( $tz )->setTime( $hour, $min, 0 );

		if ( 1 === preg_match( '/^every(\d+)$/', $frequency, $match ) ) {
			$step = (int) $match[1] * 3600;
			$base = $day->getTimestamp();

			return $base + ( (int) floor( ( $after - $base ) / $step ) + 1 ) * $step;
		}

		if ( 'daily' === $frequency ) {
			return self::first_after( $day, $after, '+1 day' );
		}

		if ( 'days' === $frequency ) {
			$every = max( 1, min( 365, (int) ( $schedule['interval'] ?? 1 ) ) );

			if ( (int) $anchor > 0 ) {
				$due = ( new DateTimeImmutable( '@' . (int) $anchor ) )->setTimezone( $tz )->setTime( $hour, $min, 0 )->modify( '+' . $every . ' days' );

				if ( $due->getTimestamp() > $after ) {
					return $due->getTimestamp();
				}
			}

			// Nothing to count from, or the date is already past: the next time of day.
			return self::first_after( $day, $after, '+1 day' );
		}

		if ( 'weekly' === $frequency || 'fortnightly' === $frequency ) {
			$weekday = max( 1, min( 7, (int) ( $schedule['weekday'] ?? 1 ) ) );
			$ahead   = ( $weekday - (int) $day->format( 'N' ) + 7 ) % 7;
			$cursor  = $ahead > 0 ? $day->modify( '+' . $ahead . ' days' ) : $day;

			for ( $i = 0; $i < 10; $i++ ) {
				$candidate = $cursor->getTimestamp();

				if ( $candidate > $after && ( 'weekly' === $frequency || 0 === self::week_index( $cursor ) % 2 ) ) {
					return $candidate;
				}

				$cursor = $cursor->modify( '+7 days' );
			}

			return 0;
		}

		// Monthly.
		$monthday  = max( 1, min( 28, (int) ( $schedule['monthday'] ?? 1 ) ) );
		$candidate = $day->setDate( (int) $day->format( 'Y' ), (int) $day->format( 'n' ), $monthday );

		if ( $candidate->getTimestamp() <= $after ) {
			$first     = $day->modify( 'first day of next month' );
			$candidate = $first->setDate( (int) $first->format( 'Y' ), (int) $first->format( 'n' ), $monthday );
		}

		return $candidate->getTimestamp();
	}

	/**
	 * The candidate, moved forward by a step until it is after the given moment.
	 *
	 * @param DateTimeImmutable $candidate First candidate.
	 * @param int               $after     UTC timestamp.
	 * @param string            $step      Relative step understood by DateTimeImmutable::modify().
	 * @return int
	 */
	private static function first_after( DateTimeImmutable $candidate, $after, $step ) {
		while ( $candidate->getTimestamp() <= $after ) {
			$candidate = $candidate->modify( $step );
		}

		return $candidate->getTimestamp();
	}

	/**
	 * Number of the week (from a fixed Monday) a day belongs to: tells which weeks a fortnightly backup runs.
	 *
	 * @param DateTimeImmutable $day A day in the site's time zone.
	 * @return int
	 */
	private static function week_index( DateTimeImmutable $day ) {
		$utc  = new DateTimeImmutable( $day->format( 'Y-m-d' ) . ' 00:00:00', new DateTimeZone( 'UTC' ) );
		$days = (int) floor( ( $utc->getTimestamp() - 345600 ) / DAY_IN_SECONDS );

		return intdiv( $days, 7 );
	}

	/**
	 * Plans the next event of each schedule that changed (or lost its event), replacing the old one. A
	 * schedule that did not change keeps its event: saving an unrelated setting must not push back a
	 * backup planned in three weeks.
	 *
	 * @return void
	 */
	public static function reschedule_all() {
		$settings = VEFBR_Settings::all();
		$old      = (array) get_site_option( self::SIGNATURES, array() );
		$sigs     = array();

		self::on_main_site(
			static function () use ( $settings, $old, &$sigs ) {
				foreach ( self::SCHEDULES as $plan => $key ) {
					$sig = self::signature( $settings[ $key ] );
					$on  = 'off' !== $settings[ $key ]['frequency'];

					$sigs[ $plan ] = $sig;

					if ( ( $old[ $plan ] ?? '' ) === $sig && ( ! $on || self::has_event( $plan ) ) ) {
						continue;
					}

					self::clear_scope( $plan );

					$next = self::next_run( $settings[ $key ], time(), self::last_done( $plan ) );

					if ( $next > 0 ) {
						wp_schedule_single_event( $next, self::HOOK, array( $plan, 1 ) );
					}
				}
			}
		);

		update_site_option( self::SIGNATURES, $sigs );
	}

	/**
	 * Level and kind of backup a plan makes.
	 *
	 * @param string $plan "db", "files" or "long".
	 * @return array{0:string,1:string} The level ("frequent" or "long") and the kind ("full", "db" or "files").
	 */
	public static function plan_target( $plan ) {
		if ( 'long' === $plan ) {
			return array( 'long', (string) VEFBR_Settings::get( 'long_scope' ) );
		}

		return array( 'frequent', 'files' === $plan ? 'files' : 'db' );
	}

	/**
	 * When the last complete backup of a plan finished, to count "every N days" from it.
	 *
	 * @param string $plan "db", "files" or "long".
	 * @return int UTC timestamp, 0 when there is none.
	 */
	public static function last_done( $plan ) {
		list( $tier, $scope ) = self::plan_target( $plan );

		$last = 0;

		foreach ( VEFBR_Paths::list_ids() as $id ) {
			$state = VEFBR_State::load( $id );

			if ( null === $state || 'done' !== $state['status'] || ! empty( $state['imported'] ) || $scope !== $state['scope'] || VEFBR_Retention::tier_of( $state ) !== $tier ) {
				continue;
			}

			$last = max( $last, (int) $state['finished'] );
		}

		return $last;
	}

	/**
	 * Makes sure a schedule that is on has its event (another plugin may have emptied the cron list), and
	 * that a changed schedule is planned again.
	 *
	 * @return void
	 */
	public static function ensure_scheduled() {
		if ( ! VEFBR_Context::ui_available() || wp_doing_ajax() ) {
			return;
		}

		$settings = VEFBR_Settings::all();
		$sigs     = (array) get_site_option( self::SIGNATURES, array() );

		$missing = self::on_main_site(
			static function () use ( $settings, $sigs ) {
				foreach ( self::SCHEDULES as $scope => $key ) {
					$on = 'off' !== $settings[ $key ]['frequency'];

					if ( ( $sigs[ $scope ] ?? '' ) !== self::signature( $settings[ $key ] ) ) {
						return true;
					}

					if ( $on && ! self::has_event( $scope ) ) {
						return true;
					}
				}

				return false;
			}
		);

		if ( $missing ) {
			self::reschedule_all();
		}
	}

	/**
	 * Removes every planned backup and the resume event (deactivation, uninstall).
	 *
	 * @return void
	 */
	public static function clear_all() {
		self::on_main_site(
			static function () {
				wp_unschedule_hook( self::HOOK );
				wp_unschedule_hook( VEFBR_Job::RESUME_HOOK );
			}
		);

		delete_site_option( self::SIGNATURES );
	}

	/**
	 * Timestamp of the next planned backup of a schedule, or 0.
	 *
	 * @param string $scope "db", "files" or "long".
	 * @return int
	 */
	public static function next_planned( $scope ) {
		return (int) self::on_main_site(
			static function () use ( $scope ) {
				$next = 0;

				foreach ( _get_cron_array() as $time => $hooks ) {
					if ( empty( $hooks[ self::HOOK ] ) ) {
						continue;
					}

					foreach ( $hooks[ self::HOOK ] as $event ) {
						if ( isset( $event['args'][0] ) && $scope === $event['args'][0] && ( 0 === $next || $time < $next ) ) {
							$next = (int) $time;
						}
					}
				}

				return $next;
			}
		);
	}

	/**
	 * Whether an event is planned for a schedule (call it on the main site).
	 *
	 * @param string $scope "db" or "files".
	 * @return bool
	 */
	private static function has_event( $scope ) {
		foreach ( _get_cron_array() as $hooks ) {
			if ( empty( $hooks[ self::HOOK ] ) ) {
				continue;
			}

			foreach ( $hooks[ self::HOOK ] as $event ) {
				if ( isset( $event['args'][0] ) && $scope === $event['args'][0] ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Removes the events of a schedule, including their retries (call it on the main site).
	 *
	 * @param string $scope "db" or "files".
	 * @return void
	 */
	private static function clear_scope( $scope ) {
		foreach ( _get_cron_array() as $time => $hooks ) {
			if ( empty( $hooks[ self::HOOK ] ) ) {
				continue;
			}

			foreach ( $hooks[ self::HOOK ] as $event ) {
				if ( isset( $event['args'][0] ) && $scope === $event['args'][0] ) {
					wp_unschedule_event( $time, self::HOOK, $event['args'] );
				}
			}
		}
	}

	/**
	 * Fingerprint of a schedule.
	 *
	 * @param array<string,mixed> $schedule Schedule.
	 * @return string
	 */
	private static function signature( array $schedule ) {
		return md5( (string) wp_json_encode( array( $schedule, wp_timezone_string() ) ) );
	}

	/**
	 * The event: plans the next run, then makes the backup.
	 *
	 * @param string $scope   "db" or "files".
	 * @param int    $attempt 1 for the planned run, more for retries.
	 * @return void
	 */
	public static function run( $scope = '', $attempt = 1 ) {
		if ( ! isset( self::SCHEDULES[ $scope ] ) ) {
			return;
		}

		$schedule = VEFBR_Settings::get( self::SCHEDULES[ $scope ] );
		$attempt  = max( 1, (int) $attempt );

		if ( 1 === $attempt ) {
			// The next run is planned first: whatever happens below, the schedule goes on. "Every N days" counts from now.
			$next = self::next_run( $schedule, time(), time() );

			if ( $next > 0 ) {
				wp_schedule_single_event( $next, self::HOOK, array( $scope, 1 ) );
			}
		}

		if ( ! is_array( $schedule ) || 'off' === ( $schedule['frequency'] ?? 'off' ) ) {
			return;
		}

		list( $tier, $kind ) = self::plan_target( $scope );

		$state = VEFBR_Job::start( $kind, 'schedule', array( 'tier' => $tier ) );

		if ( is_wp_error( $state ) ) {
			if ( 'vefbr_busy' === $state->get_error_code() && $attempt < self::MAX_ATTEMPTS ) {
				wp_schedule_single_event( time() + self::RETRY_MINUTES * MINUTE_IN_SECONDS, self::HOOK, array( $scope, $attempt + 1 ) );
				return;
			}

			VEFBR_Notifier::start_failed( $kind, $state->get_error_message() );
			return;
		}

		VEFBR_Job::drive();
	}

	/**
	 * On a site that is not the main site: at most every five minutes, checks whether an event of the
	 * main site is overdue and, if so, calls the cron of the main site without waiting for the answer.
	 *
	 * @return void
	 */
	public static function wake_main_site() {
		if ( wp_doing_cron() || wp_doing_ajax() || ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ) {
			return;
		}

		if ( false !== get_site_transient( 'vefbr_wake' ) ) {
			return;
		}

		set_site_transient( 'vefbr_wake', 1, 5 * MINUTE_IN_SECONDS );

		$overdue = self::on_main_site(
			static function () {
				foreach ( _get_cron_array() as $time => $hooks ) {
					if ( $time <= time() && ( ! empty( $hooks[ self::HOOK ] ) || ! empty( $hooks[ VEFBR_Job::RESUME_HOOK ] ) ) ) {
						return true;
					}
				}

				return false;
			}
		);

		if ( $overdue ) {
			wp_remote_post(
				add_query_arg( 'doing_wp_cron', sprintf( '%.22F', microtime( true ) ), get_home_url( get_main_site_id(), 'wp-cron.php' ) ),
				array(
					'timeout'   => 0.01,
					'blocking'  => false,
					'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, same as spawn_cron().
				)
			);
		}
	}
}
