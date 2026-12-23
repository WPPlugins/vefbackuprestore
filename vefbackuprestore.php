<?php
/**
 * Plugin Name:       VEFbackupRestore
 * Description:       Back up the database and all files of your WordPress to your server and, if you wish, to Google Drive, Dropbox, WebDAV (Nextcloud, kDrive…) or SFTP.
 * Version:           1.0.0
 * Requires at least: 6.4
 * Requires PHP:      8.3
 * Author:            V-IMAGES.com (Eric Fabre)
 * Author URI:        https://v-images.com
 * Text Domain:       vefbackuprestore
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 *
 * Technical prefix: VEFBR_ (constants, classes) / vefbr_ (functions, hooks, options).
 *
 * The engine is plain PHP: it runs no external program (no exec, no shell). The database is written as SQL
 * by small batches, the files are written into ZIP parts by a streaming writer, and each step stops before
 * the time limit of the server and resumes where it stopped. The only network requests go to Google, to
 * Dropbox, to the connection service of the author, and to the WebDAV or SFTP server that the webmaster
 * entered, and only after the webmaster connected them (see readme.txt, "External services"). SFTP uses
 * the bundled phpseclib library (vendor-prefixed folder, MIT license), loaded only when an SFTP server is used.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'VEFBR_VERSION', '1.0.0' );
define( 'VEFBR_PLUGIN_FILE', __FILE__ );
define( 'VEFBR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'VEFBR_PLUGIN_URL', plugin_dir_url( __FILE__ ) );
// Level of the extension points (the "vefbr_*" hooks): an add-on checks it instead of the version number.
define( 'VEFBR_API_VERSION', 5 );
define( 'VEFBR_MIN_WP_VERSION', '6.4' );
define( 'VEFBR_MIN_PHP_VERSION', '8.3' );
// Address that receives the key when the webmaster opens a support access.
define( 'VEFBR_SUPPORT_EMAIL', 'efabre@v-images.com' );

/**
 * Whether the server meets the minimum versions. Checked before anything else is loaded, so an old host
 * gets a clear message instead of a fatal error.
 *
 * @return bool
 */
function vefbr_environment_ok() {
	global $wp_version;

	return version_compare( PHP_VERSION, VEFBR_MIN_PHP_VERSION, '>=' ) && version_compare( $wp_version, VEFBR_MIN_WP_VERSION, '>=' );
}

if ( ! vefbr_environment_ok() ) {
	add_action(
		'admin_notices',
		static function () {
			echo '<div class="notice notice-error"><p>';
			printf(
				/* translators: 1: minimum PHP version, 2: minimum WordPress version */
				esc_html__( 'VEFbackupRestore requires PHP %1$s+ and WordPress %2$s+. The plugin is disabled until these requirements are met.', 'vefbackuprestore' ),
				esc_html( VEFBR_MIN_PHP_VERSION ),
				esc_html( VEFBR_MIN_WP_VERSION )
			);
			echo '</p></div>';
		}
	);

	return;
}

$vefbr_core = array(
	'class-vefbr-context.php',
	'class-vefbr-settings.php',
	'class-vefbr-crypto.php',
	'class-vefbr-paths.php',
	'class-vefbr-environment.php',
	'class-vefbr-lock.php',
	'class-vefbr-log.php',
	'class-vefbr-state.php',
	'class-vefbr-exclusions.php',
	'class-vefbr-db-dumper.php',
	'class-vefbr-file-scanner.php',
	'class-vefbr-zip-writer.php',
	'class-vefbr-archiver.php',
	'class-vefbr-package.php',
	'class-vefbr-manifest.php',
	'class-vefbr-notices.php',
	'class-vefbr-relay.php',
	'class-vefbr-google-client.php',
	'class-vefbr-dropbox-client.php',
	'class-vefbr-uploader.php',
	'class-vefbr-dropbox-uploader.php',
	'class-vefbr-webdav-client.php',
	'class-vefbr-sftp-client.php',
	'interface-vefbr-destination.php',
	'class-vefbr-destination-folder.php',
	'class-vefbr-destination-gdrive.php',
	'class-vefbr-destination-dropbox.php',
	'class-vefbr-destination-webdav.php',
	'class-vefbr-destination-sftp.php',
	'class-vefbr-destinations.php',
	'class-vefbr-retention.php',
	'class-vefbr-notifier.php',
	'class-vefbr-scheduler.php',
	'class-vefbr-job.php',
	'class-vefbr-zip-reader.php',
	'class-vefbr-restore-files.php',
	'class-vefbr-restore.php',
	'class-vefbr-free-license.php',
	'class-vefbr-assets.php',
);

foreach ( $vefbr_core as $vefbr_file ) {
	require_once VEFBR_PLUGIN_DIR . 'includes/core/' . $vefbr_file;
}

require_once VEFBR_PLUGIN_DIR . 'includes/class-vefbr-installer.php';

if ( is_admin() ) {
	foreach ( array( 'admin-ui', 'help', 'screen-settings', 'screen-google', 'screen-dropbox', 'screen-webdav', 'screen-sftp', 'screen-diagnostic', 'screen-docs', 'screens', 'free-license-admin', 'rollback', 'admin' ) as $vefbr_admin_file ) {
		require_once VEFBR_PLUGIN_DIR . 'includes/admin/class-vefbr-' . $vefbr_admin_file . '.php';
	}

	require_once VEFBR_PLUGIN_DIR . 'includes/core/class-vefbr-menu-family.php';
	VEFBR_Menu_Family::init();
	VEFBR_Admin::init();
}

/**
 * Starts the modules once WordPress has loaded every plugin.
 *
 * @return void
 */
function vefbr_bootstrap() {
	VEFBR_Scheduler::hooks();
	VEFBR_Job::hooks();
	VEFBR_Restore::hooks();
	VEFBR_Google_Client::hooks();
	VEFBR_Relay::hooks();

	/**
	 * The core of VEFbackupRestore is loaded. Other plugins check for it after this hook, never before.
	 */
	do_action( 'vefbr_loaded' );
}
add_action( 'plugins_loaded', 'vefbr_bootstrap' );

register_activation_hook( VEFBR_PLUGIN_FILE, array( 'VEFBR_Installer', 'activate' ) );
register_deactivation_hook( VEFBR_PLUGIN_FILE, array( 'VEFBR_Installer', 'deactivate' ) );
