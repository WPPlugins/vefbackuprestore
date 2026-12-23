<?php
/**
 * Where the plugin lives and who may use it: a single site, a network, or the main site of a network.
 *
 * A backup always covers the WHOLE installation (every table, every file), so on a multisite network only
 * a super administrator may use it, and it appears in exactly one place: the network admin when the plugin
 * is network-activated, otherwise the admin of the main site. Settings are stored as network options.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Context {

	/**
	 * Whether the plugin is network-activated on a multisite network.
	 *
	 * @return bool
	 */
	public static function is_network_mode() {
		if ( ! is_multisite() ) {
			return false;
		}

		if ( ! function_exists( 'is_plugin_active_for_network' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		return is_plugin_active_for_network( plugin_basename( VEFBR_PLUGIN_FILE ) );
	}

	/**
	 * Whether the screens of the plugin exist in the admin being displayed.
	 *
	 * Single site: yes. Network mode: only in the network admin. Plugin activated on one site of a network:
	 * only on the main site (the other sites of the network get no screen).
	 *
	 * @return bool
	 */
	public static function ui_available() {
		if ( ! is_multisite() ) {
			return true;
		}

		if ( self::is_network_mode() ) {
			return is_network_admin();
		}

		return is_main_site() && ! is_network_admin();
	}

	/**
	 * The WordPress capability that opens the plugin.
	 *
	 * @return string
	 */
	public static function capability() {
		return is_multisite() ? 'manage_network_options' : 'manage_options';
	}

	/**
	 * Whether the current user may use the plugin.
	 *
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( self::capability() );
	}

	/**
	 * The action that adds the admin menu in this context.
	 *
	 * @return string
	 */
	public static function menu_hook() {
		return self::is_network_mode() ? 'network_admin_menu' : 'admin_menu';
	}

	/**
	 * Address of an admin file in the admin where the plugin lives.
	 *
	 * @param string $path Path relative to wp-admin, e.g. "admin.php".
	 * @return string
	 */
	public static function admin_url( $path = '' ) {
		return self::is_network_mode() ? network_admin_url( $path ) : admin_url( $path );
	}

	/**
	 * Address of a screen of the plugin.
	 *
	 * @param string              $page Menu slug of the page.
	 * @param array<string,mixed> $args Extra query arguments (the tab, for instance).
	 * @return string
	 */
	public static function page_url( $page, array $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => $page ), $args ), self::admin_url( 'admin.php' ) );
	}

	/**
	 * Short key that tells the backups of this installation from those of another (written on the copies sent online).
	 *
	 * @return string
	 */
	public static function site_key() {
		return substr( hash( 'sha256', network_home_url() ), 0, 16 );
	}

	/**
	 * Human name of the installation, used in file names and messages (the host of the home address).
	 *
	 * @return string
	 */
	public static function site_label() {
		$host = wp_parse_url( network_home_url(), PHP_URL_HOST );

		return is_string( $host ) && '' !== $host ? $host : 'WordPress';
	}
}
