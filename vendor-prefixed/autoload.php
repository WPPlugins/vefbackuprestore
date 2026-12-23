<?php
/**
 * Loads the bundled SFTP library when it is first needed.
 *
 * phpseclib 3 and constant_time_encoding, both MIT licensed (see the LICENSE file of each), with their
 * namespaces prefixed so that they never clash with another plugin that bundles the same libraries.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

spl_autoload_register(
	static function ( $class_name ) {
		$maps = array(
			'VEFBR_Vendor\\phpseclib3\\'            => __DIR__ . '/phpseclib/',
			'VEFBR_Vendor\\ParagonIE\\ConstantTime\\' => __DIR__ . '/constant-time-encoding/',
		);

		foreach ( $maps as $prefix => $directory ) {
			if ( 0 === strpos( $class_name, $prefix ) ) {
				$file = $directory . str_replace( '\\', '/', substr( $class_name, strlen( $prefix ) ) ) . '.php';

				if ( is_file( $file ) ) {
					require_once $file;
				}

				return;
			}
		}
	}
);
