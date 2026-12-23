<?php
/**
 * The list of destinations.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Destinations {

	/**
	 * Every known destination, by identifier.
	 *
	 * @return array<string,VEFBR_Destination>
	 */
	public static function all() {
		$list = array( new VEFBR_Destination_GDrive(), new VEFBR_Destination_Dropbox(), new VEFBR_Destination_Webdav(), new VEFBR_Destination_Sftp() );

		/**
		 * Adds destinations. Each item implements VEFBR_Destination.
		 *
		 * @param array<int,VEFBR_Destination> $list Destinations.
		 */
		$list = apply_filters( 'vefbr_destinations', $list );

		$all = array();

		foreach ( (array) $list as $destination ) {
			if ( $destination instanceof VEFBR_Destination ) {
				$all[ $destination->id() ] = $destination;
			}
		}

		return $all;
	}

	/**
	 * One destination.
	 *
	 * @param string $id Identifier.
	 * @return VEFBR_Destination|null
	 */
	public static function get( $id ) {
		$all = self::all();

		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * The destinations that are set up and switched on.
	 *
	 * @return array<string,VEFBR_Destination>
	 */
	public static function ready() {
		return array_filter(
			self::all(),
			static function ( $destination ) {
				return $destination->is_ready();
			}
		);
	}
}
