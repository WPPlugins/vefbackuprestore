<?php
/**
 * A place where a finished backup is sent, besides the folder of the server.
 *
 * Google Drive is the first one. The job knows nothing about Google: it asks each destination that is ready
 * to send the pieces of the backup, one step at a time, and to apply its own retention. Another plugin or a
 * later version adds a destination (S3...) by implementing this interface and registering it
 * with the filter `vefbr_destinations`, without touching the engine.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

interface VEFBR_Destination {

	/**
	 * Short identifier (lower case letters, digits and dashes), stable: it is stored in the state of the backups.
	 *
	 * @return string
	 */
	public function id();

	/**
	 * Name shown to the webmaster.
	 *
	 * @return string
	 */
	public function label();

	/**
	 * Whether the destination is set up and switched on, so that backups are sent to it.
	 *
	 * @return bool
	 */
	public function is_ready();

	/**
	 * One line telling where the backups go (shown in the screens and in the emails).
	 *
	 * @return string
	 */
	public function describe();

	/**
	 * Sends the pieces of a backup, as far as the time allows.
	 *
	 * @param array<string,mixed> $state    State of the backup (read only here).
	 * @param array<string,mixed> $progress Progress of this destination, saved by the job between steps.
	 * @param string              $dir      Folder of the backup on the server.
	 * @param float               $deadline Time limit (microtime).
	 * @return bool|WP_Error True when every piece is sent and verified, false to be called again, WP_Error
	 *                       when the destination gives up.
	 */
	public function send( array $state, array &$progress, $dir, $deadline );

	/**
	 * Removes the oldest copies, according to the number of copies to keep.
	 *
	 * @param array<string,mixed> $state    State of the backup that just finished.
	 * @param int                 $keep     Number of copies to keep for each kind of backup.
	 * @return true|WP_Error
	 */
	public function apply_retention( array $state, $keep );

	/**
	 * Link to the copy of a backup on this destination, if there is one.
	 *
	 * @param array<string,mixed> $progress Progress saved for this destination.
	 * @return string Address, or an empty string.
	 */
	public function link( array $progress );
}
