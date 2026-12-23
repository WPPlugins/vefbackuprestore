<?php
/**
 * Activation and deactivation.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Installer {

	/**
	 * Option that remembers the installed version.
	 */
	const VERSION_OPTION = 'vefbr_version';

	/**
	 * Activation: prepares the private backup folder and plans the automatic backups.
	 *
	 * Nothing is sent anywhere and no backup is made until the webmaster asks for it or switches a schedule on.
	 *
	 * @return void
	 */
	public static function activate() {
		if ( false === get_site_option( VEFBR_Settings::OPTION, false ) ) {
			add_site_option( VEFBR_Settings::OPTION, VEFBR_Settings::defaults() );
		}

		// Creates the folder and its protection files now, so a problem shows on the first screen.
		VEFBR_Paths::root();

		update_site_option( self::VERSION_OPTION, VEFBR_VERSION );
		VEFBR_Scheduler::reschedule_all();
	}

	/**
	 * Deactivation: stops the automatic backups. Backups, settings and the Google connection stay.
	 *
	 * A backup that is running is stopped where it is; it can be started again from the Backups screen.
	 *
	 * @return void
	 */
	public static function deactivate() {
		VEFBR_Scheduler::clear_all();
	}
}
