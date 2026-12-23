<?php
/**
 * Keeps the number of copies under control, on the server and on every destination.
 *
 * Rules that never bend:
 * - the newest complete backup of each kind is never deleted;
 * - the two levels (frequent, long-term) are counted apart: a backup of one level never removes one of the other;
 * - a backup that is not yet sent to a destination switched on stays on the server;
 * - a running backup is never touched;
 * - failed or cancelled backups are cleaned after three days.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Retention {

	/**
	 * Level of a backup: "long" for a long-term backup, "frequent" for everything else (including the backups
	 * made before the two levels existed).
	 *
	 * @param array<string,mixed> $data State of a backup, or the marker read on a destination.
	 * @return string
	 */
	public static function tier_of( array $data ) {
		$tier = isset( $data['tier'] ) ? $data['tier'] : ( $data['config']['tier'] ?? '' );

		return 'long' === $tier ? 'long' : 'frequent';
	}

	/**
	 * Name of the group of backups that are counted together: same level, same kind.
	 *
	 * @param string $tier  Level.
	 * @param string $scope Kind ("full", "db" or "files").
	 * @return string
	 */
	public static function pool( $tier, $scope ) {
		return ( 'long' === $tier ? 'long' : 'frequent' ) . '|' . $scope;
	}

	/**
	 * Picks what an online destination must delete after a backup finished. Only the groups of the level of
	 * the backup that just finished are touched: a frequent backup never removes a long-term one, and the
	 * other way round.
	 *
	 * @param array<string,array<string,string>> $pools Complete backups found on the destination: group => set id => handle.
	 * @param array<string,mixed>               $state State of the backup that just finished.
	 * @param int                               $keep  Number of backups to keep in each group.
	 * @return array<int,string> Handles (path, folder id…) to delete.
	 */
	public static function expired( array $pools, array $state, $keep ) {
		$tier = self::tier_of( $state );
		$out  = array();

		foreach ( $pools as $pool => $items ) {
			list( $pool_tier, $pool_scope ) = array_pad( explode( '|', (string) $pool, 2 ), 2, 'full' );

			if ( $pool_tier !== $tier ) {
				continue;
			}

			krsort( $items, SORT_STRING );

			// The backup that just finished counts as one of the copies to keep.
			$allowed = max( 0, (int) $keep - ( $pool_scope === $state['scope'] ? 1 : 0 ) );

			foreach ( array_slice( $items, $allowed, null, true ) as $handle ) {
				$out[] = $handle;
			}
		}

		return $out;
	}

	/**
	 * Applies the retention after a backup finished.
	 *
	 * @param array<string,mixed> $state State of the backup that just finished.
	 * @return array<int,string> Messages about what could not be done (empty when all went well).
	 */
	public static function apply( array $state ) {
		$problems = array();

		self::apply_local( $state );

		foreach ( $state['config']['destinations'] as $id ) {
			$destination = VEFBR_Destinations::get( $id );

			if ( ! $destination || empty( $state['upload'][ $id ]['status'] ) || 'done' !== $state['upload'][ $id ]['status'] ) {
				continue;
			}

			$result = $destination->apply_retention( $state, (int) $state['config']['keep_remote'] );

			if ( is_wp_error( $result ) ) {
				$problems[] = $destination->label() . ': ' . $result->get_error_message();
			}
		}

		return $problems;
	}

	/**
	 * Deletes the oldest backups of the server folder, in the level of the backup that just finished only.
	 *
	 * @param array<string,mixed> $state State of the backup that just finished.
	 * @return void
	 */
	private static function apply_local( array $state ) {
		$tier      = self::tier_of( $state );
		$keep      = max( 1, (int) $state['config']['keep_local'] );
		$keep_logs = max( $keep, (int) $state['config']['keep_remote'] );
		$old       = gmdate( 'Ymd-His', time() - 3 * DAY_IN_SECONDS );
		$by_scope  = array();
		$records   = array();

		foreach ( VEFBR_Paths::list_ids() as $id ) {
			$other = VEFBR_State::load( $id );

			if ( null !== $other && ! empty( $other['imported'] ) ) {
				continue; // A backup brought from another computer is kept until the webmaster removes it.
			}

			if ( null === $other || $id === $state['id'] ) {
				if ( null === $other && strcmp( $id, $old ) < 0 ) {
					VEFBR_Paths::delete_set( $id );
				}

				continue;
			}

			if ( 'running' === $other['status'] ) {
				continue;
			}

			if ( 'done' !== $other['status'] ) {
				if ( strcmp( $id, $old ) < 0 ) {
					VEFBR_Paths::delete_set( $id );
				}

				continue;
			}

			if ( self::tier_of( $other ) !== $tier ) {
				continue;
			}

			if ( ! empty( $other['local_deleted'] ) ) {
				$records[ $other['scope'] ][] = $id;
				continue;
			}

			if ( ! self::is_safe_to_delete( $other ) ) {
				continue;
			}

			$by_scope[ $other['scope'] ][] = $id;
		}

		// The backup that just finished is one of the copies to keep.
		foreach ( $by_scope as $scope => $ids ) {
			rsort( $ids, SORT_STRING );
			$allowed = max( 0, $keep - ( $scope === $state['scope'] && empty( $state['local_deleted'] ) ? 1 : 0 ) );

			foreach ( array_slice( $ids, $allowed ) as $id ) {
				VEFBR_Paths::delete_set( $id );
			}
		}

		// Records of backups whose files were deleted after the upload: kept for the history, but bounded.
		foreach ( $records as $ids ) {
			rsort( $ids, SORT_STRING );

			foreach ( array_slice( $ids, $keep_logs ) as $id ) {
				VEFBR_Paths::delete_set( $id );
			}
		}
	}

	/**
	 * Whether the files of a finished backup may be deleted: every destination that was switched on for
	 * it holds a verified copy.
	 *
	 * @param array<string,mixed> $state State of the backup.
	 * @return bool
	 */
	private static function is_safe_to_delete( array $state ) {
		foreach ( $state['config']['destinations'] as $id ) {
			if ( empty( $state['upload'][ $id ]['status'] ) || 'done' !== $state['upload'][ $id ]['status'] ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Deletes the files of a backup but keeps its record (state, journal, manifest).
	 *
	 * @param array<string,mixed> $state State of the backup.
	 * @return void
	 */
	public static function delete_files_keep_record( array $state ) {
		$dir = VEFBR_Paths::set_dir( $state['id'] );

		if ( '' === $dir ) {
			return;
		}

		foreach ( $state['files'] as $file ) {
			if ( 'manifest' === $file['kind'] ) {
				continue;
			}

			$path = $dir . '/' . basename( $file['name'] );

			if ( is_file( $path ) ) {
				unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- inside the backup folder.
			}
		}
	}
}
