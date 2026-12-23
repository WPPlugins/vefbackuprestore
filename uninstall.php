<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * By default nothing is removed: the backups, the settings and the connections to the online storage stay, because a backup
 * is exactly the thing a webmaster wants to find again after a mistake. The setting "Delete all data when
 * the plugin is deleted" (off by default) changes that.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

define( 'VEFBR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'VEFBR_PLUGIN_FILE', __FILE__ );
define( 'VEFBR_VERSION', '0.0.0' );

foreach ( array( 'settings', 'crypto', 'context', 'paths', 'relay', 'google-client', 'dropbox-client', 'webdav-client', 'sftp-client' ) as $vefbr_class_file ) {
	require_once VEFBR_PLUGIN_DIR . 'includes/core/class-vefbr-' . $vefbr_class_file . '.php';
}

// Planned events never survive the plugin, whatever the setting.
$vefbr_main = is_multisite() ? get_main_site_id() : get_current_blog_id();

if ( is_multisite() ) {
	switch_to_blog( $vefbr_main );
}

wp_unschedule_hook( 'vefbr_scheduled_backup' );
wp_unschedule_hook( 'vefbr_cron_resume' );

if ( is_multisite() ) {
	restore_current_blog();
}

if ( ! VEFBR_Settings::get( 'delete_data' ) ) {
	return;
}

// 1. Online storage: revoke the accesses and forget the accounts and the keys.
VEFBR_Google_Client::forget_all();
VEFBR_Dropbox_Client::forget_all();
VEFBR_Webdav_Client::forget_all();
VEFBR_Sftp_Client::forget_all();

// 2. The backups of the server folder: only the folders this plugin made, never the rest of a folder the
// webmaster chose.
$vefbr_root = VEFBR_Paths::root();

if ( ! is_wp_error( $vefbr_root ) ) {
	foreach ( VEFBR_Paths::list_ids() as $vefbr_id ) {
		VEFBR_Paths::delete_set( $vefbr_id );
	}

	if ( '' === VEFBR_Settings::get( 'backup_dir' ) ) {
		foreach ( array( '.htaccess', 'index.php', 'web.config' ) as $vefbr_protection ) {
			if ( is_file( $vefbr_root . '/' . $vefbr_protection ) ) {
				unlink( $vefbr_root . '/' . $vefbr_protection ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- our own protection files.
			}
		}

		rmdir( $vefbr_root ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rmdir_rmdir,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir,WordPress.PHP.NoSilencedErrors.Discouraged -- removes the folder only if it is empty.
	}
}

// 3. Options (network-wide on a network).
foreach ( array( 'vefbr_settings', 'vefbr_google', 'vefbr_dropbox', 'vefbr_webdav', 'vefbr_sftp', 'vefbr_crypto', 'vefbr_dir', 'vefbr_current', 'vefbr_cancel', 'vefbr_version', 'vefbr_sched_sig' ) as $vefbr_option ) {
	delete_site_option( $vefbr_option );
}

delete_site_transient( 'vefbr_wake' );
delete_transient( 'vefbr_gat' );

global $wpdb;

// The lock row lives in the table of options shared by the network, and the per-user notices are transients.
$wpdb->delete( $wpdb->base_prefix . 'options', array( 'option_name' => 'vefbr_lock' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
$wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->prepare(
		'DELETE FROM %i WHERE option_name LIKE %s OR option_name LIKE %s',
		$wpdb->options,
		$wpdb->esc_like( '_transient_vefbr_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_vefbr_' ) . '%'
	)
);
