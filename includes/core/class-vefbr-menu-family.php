<?php
/**
 * Keeps the admin menus of the VEF plugins side by side.
 *
 * Every VEF plugin adds its own entry to the WordPress admin menu, at its own position, so on a site
 * that runs several of them the entries end up scattered between the other plugins. This class puts
 * them one after the other, between two separators, where the first of them was. It only moves
 * entries that already exist: no page is added, removed or renamed and every address keeps working.
 *
 * The same logic is carried by every VEF plugin under its own prefix. The first one to run does the
 * work; the others find it done. It is a default, not a constraint: a menu editor plugin that saves
 * its own order has the last word, and the `vefamily_group_admin_menu` filter turns the grouping off.
 *
 * The shared hooks and the flag carry the prefix `vefamily_`. The first versions of the VEF plugins used `vef_`:
 * until they are all updated this class still answers the former filter of the slugs and still reads the former flag.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class VEFBR_Menu_Family {

	/**
	 * Slug of the top-level menu entry of this plugin.
	 */
	const MENU_SLUG = 'vefbackuprestore';

	/**
	 * Hooks the class: declares the entry of this plugin and groups the entries once all of them exist.
	 *
	 * The entry of this plugin lives in the network admin when the plugin is network-activated, so the grouping
	 * runs there too.
	 *
	 * @return void
	 */
	public static function init() {
		add_filter( 'vefamily_menu_slugs', array( __CLASS__, 'declare_slug' ) );
		// A VEF plugin not yet updated still asks for the slugs on its former filter. Only a callback is
		// registered there; nothing is declared under the former name.
		add_filter( 'vef_family_menu_slugs', array( __CLASS__, 'declare_slug' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- former name of the shared filter, answered while the other VEF plugins are updated.
		// After the other VEF plugins (9999): one that still uses the former flag has then already done the work.
		add_action( 'admin_menu', array( __CLASS__, 'group' ), 10000 );
		add_action( 'network_admin_menu', array( __CLASS__, 'group' ), 10000 );
	}

	/**
	 * Adds the slug of this plugin to the list of the entries to keep together.
	 *
	 * @param array<int,string> $slugs Slugs declared so far by the VEF plugins.
	 * @return array<int,string>
	 */
	public static function declare_slug( $slugs ) {
		$slugs   = is_array( $slugs ) ? $slugs : array();
		$slugs[] = self::MENU_SLUG;

		return $slugs;
	}

	/**
	 * Moves the entries of the VEF plugins next to each other, framed by two separators.
	 *
	 * Nothing happens when fewer than two VEF plugins have an entry, or when the filter
	 * `vefamily_group_admin_menu` returns false.
	 *
	 * @return void
	 */
	public static function group() {
		global $menu;

		// The former flag is only read: a VEF plugin that is not updated yet may have grouped the entries already.
		if ( ! empty( $GLOBALS['vefamily_menu_grouped'] ) || ! empty( $GLOBALS['vef_family_menu_grouped'] ) || ! is_array( $menu ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- former flag of the V-IMAGES family, read only.
			return;
		}

		/**
		 * Lets a site keep the menu entries of the VEF plugins where each plugin puts them.
		 *
		 * @param bool $group True to group them (default).
		 */
		if ( ! apply_filters( 'vefamily_group_admin_menu', true ) ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- shared on purpose by all the V-IMAGES plugins, so that one filter acts on the whole family menu.
			return;
		}

		$slugs = array_unique( array_map( 'strval', (array) apply_filters( 'vefamily_menu_slugs', array() ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- shared on purpose: each V-IMAGES plugin adds its own menu slug to this list.
		$found = array();

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited -- the whole purpose of this class is to regroup the entries of the admin menu.
		foreach ( $menu as $key => $item ) {
			if ( isset( $item[2] ) && in_array( (string) $item[2], $slugs, true ) ) {
				$found[ $key ] = $item;
			}
		}

		if ( count( $found ) < 2 ) {
			return;
		}

		$GLOBALS['vefamily_menu_grouped'] = true; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- shared on purpose: the first V-IMAGES plugin to group the menu tells the others that it is done.

		// The group takes the place of the first entry; the entries keep their relative order.
		uksort(
			$found,
			static function ( $a, $b ) {
				return (float) $a <=> (float) $b;
			}
		);

		$start = (float) array_key_first( $found );

		foreach ( array_keys( $found ) as $key ) {
			unset( $menu[ $key ] );
		}

		$separator = array( '', 'read', 'separator-vef-plugins', '', 'wp-menu-separator' );
		$step      = 0;

		$menu[ sprintf( '%.3f', $start + 0.001 * $step++ ) ] = $separator;

		foreach ( $found as $item ) {
			$menu[ sprintf( '%.3f', $start + 0.001 * $step++ ) ] = $item;
		}

		$separator[2]                                      = 'separator-vef-plugins-end';
		$menu[ sprintf( '%.3f', $start + 0.001 * $step ) ] = $separator;
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited
	}
}
