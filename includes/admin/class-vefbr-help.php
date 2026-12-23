<?php
/**
 * The "Help" tab of the WordPress screen, on each screen of the plugin.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Help {

	/**
	 * Adds the help tabs once the screen is known.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'current_screen', array( __CLASS__, 'add_tabs' ) );
	}

	/**
	 * Adds the help tabs.
	 *
	 * @param WP_Screen $screen Current screen.
	 * @return void
	 */
	public static function add_tabs( $screen ) {
		$screen->add_help_tab(
			array(
				'id'      => 'vefbr-help-overview',
				'title'   => __( 'Overview', 'vefbackuprestore' ),
				'content' => '<p>' . esc_html__( 'VEFbackupRestore saves the database and all the files of this WordPress, in short steps that never block the site. It keeps the copies on your server and, if you wish, sends them to Google Drive, Dropbox, a WebDAV folder or an SFTP server.', 'vefbackuprestore' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'vefbr-help-trust',
				'title'   => __( 'Can I trust a backup?', 'vefbackuprestore' ),
				'content' => '<p>' . esc_html__( 'Each piece is read back and checksummed before the backup is called complete, and a copy sent online is compared with the original. Still, download a backup now and then and open it: that is the only real proof.', 'vefbackuprestore' ) . '</p>',
			)
		);
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'More', 'vefbackuprestore' ) . '</strong></p><p><a href="' . esc_url( VEFBR_Context::page_url( 'vefbackuprestore-guide' ) ) . '">' . esc_html__( 'Guide', 'vefbackuprestore' ) . '</a></p><p><a href="' . esc_url( VEFBR_Context::page_url( 'vefbackuprestore-guide', array( 'tab' => 'diagnostic' ) ) ) . '">' . esc_html__( 'Diagnostic and support', 'vefbackuprestore' ) . '</a></p>'
		);
	}
}
