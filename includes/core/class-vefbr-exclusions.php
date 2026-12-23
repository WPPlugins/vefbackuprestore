<?php
/**
 * The list of paths left out of a backup.
 *
 * One pattern per line, written with forward slashes:
 * - without a slash ("error_log", "*.log", "node_modules"): matches a file or folder of that name anywhere;
 * - with a slash ("wp-content/cache", "wp-content/uploads/*-tmp"): matches from the root of the site; the
 *   asterisk never crosses a slash, and a matching folder is left out with everything in it.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Exclusions {

	/**
	 * Patterns that match a name anywhere.
	 *
	 * @var array<int,string>
	 */
	private $names = array();

	/**
	 * Patterns anchored at the root of the site.
	 *
	 * @var array<int,string>
	 */
	private $paths = array();

	/**
	 * Builds the matcher from the text of the setting.
	 *
	 * @param string $text One pattern per line.
	 */
	public function __construct( $text ) {
		foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
			$line = trim( str_replace( '\\', '/', $line ), "/ \t" );

			if ( '' === $line ) {
				continue;
			}

			if ( str_contains( $line, '/' ) ) {
				$this->paths[] = $line;
			} else {
				$this->names[] = $line;
			}
		}
	}

	/**
	 * Whether a file or folder is left out.
	 *
	 * @param string $relative Path from the root of the site, forward slashes, no leading slash.
	 * @return bool
	 */
	public function matches( $relative ) {
		$relative = trim( $relative, '/' );
		$base     = basename( $relative );

		foreach ( $this->names as $pattern ) {
			if ( fnmatch( $pattern, $base ) ) {
				return true;
			}
		}

		foreach ( $this->paths as $pattern ) {
			if ( fnmatch( $pattern, $relative, FNM_PATHNAME ) ) {
				return true;
			}
		}

		return false;
	}
}
