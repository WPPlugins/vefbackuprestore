<?php
/**
 * Address of the plugin stylesheets.
 *
 * Each stylesheet exists twice in assets/css/: the readable source (admin.css) and its minified copy (admin.min.css,
 * same rules without comments or indentation). The minified copy is served, unless SCRIPT_DEBUG is on or the copy is
 * missing: the readable source is then served.
 *
 * @package VEFbackupRestore
 */

defined( 'ABSPATH' ) || exit;

class VEFBR_Assets {

	/**
	 * Files already worked out during this request.
	 *
	 * @var array<string,string>
	 */
	private static $files = array();

	/**
	 * Address of a stylesheet of assets/css/.
	 *
	 * @param string $file Readable source name, e.g. 'admin.css'.
	 * @param string $dir  Plugin folder (with trailing slash); VEFbackupRestore by default.
	 * @param string $url  Plugin address (with trailing slash); VEFbackupRestore by default.
	 * @return string
	 */
	public static function css_url( $file, $dir = '', $url = '' ) {
		$dir = '' === $dir ? VEFBR_PLUGIN_DIR : $dir;
		$url = '' === $url ? VEFBR_PLUGIN_URL : $url;
		$key = $dir . $file;

		if ( ! isset( self::$files[ $key ] ) ) {
			$name = $file;

			if ( ! ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) && '.css' === substr( $file, -4 ) ) {
				$min = substr( $file, 0, -4 ) . '.min.css';

				if ( file_exists( $dir . 'assets/css/' . $min ) ) {
					$name = $min;
				}
			}

			self::$files[ $key ] = $name;
		}

		return $url . 'assets/css/' . self::$files[ $key ];
	}
}
