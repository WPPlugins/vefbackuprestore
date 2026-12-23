<?php
/**
 * Lists the files to save, one list per group, in small resumable steps.
 *
 * The scan walks the folders with an explicit stack that is saved in the state of the backup, so it can stop
 * at any folder and continue on the next request, whatever the number of files. It does not archive anything:
 * it writes the lists (`list-<group>.lst`) that the archiver reads.
 *
 * Groups: core (WordPress itself and every other file of the site folder), plugins, themes, uploads, others
 * (the rest of wp-content: mu-plugins, languages, drop-ins...). The folders of WordPress may be anywhere: when
 * wp-content, uploads, plugins or themes live outside the site folder (Bedrock-like layouts) they become
 * extra roots and are stored under "__external__/<name>/" in the archive.
 *
 * A line of a list: type (F file, D empty folder), size, modification time, permissions (octal), root key,
 * path relative to that root. Names that contain a tab or a line break cannot be listed and are skipped
 * with a warning.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- directory walk and list files: WP_Filesystem cannot be resumed.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for the journal; they are escaped where they are displayed.

final class VEFBR_File_Scanner {

	/**
	 * Largest file the archive format used here can hold (ZIP without the 64-bit extension).
	 */
	const MAX_FILE_BYTES = 4000000000;

	/**
	 * Folder of the backup, where the lists are written.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Exclusion matcher.
	 *
	 * @var VEFBR_Exclusions
	 */
	private $exclusions;

	/**
	 * Handles of the list files, per group, for the current step.
	 *
	 * @var array<string,resource>
	 */
	private $handles = array();

	/**
	 * Constructor.
	 *
	 * @param string $dir        Absolute path of the folder of the backup.
	 * @param string $exclusions Exclusion patterns, one per line.
	 */
	public function __construct( $dir, $exclusions ) {
		$this->dir        = $dir;
		$this->exclusions = new VEFBR_Exclusions( $exclusions );
	}

	/**
	 * The state of a scan that has not started.
	 *
	 * @param array<int,string> $groups Groups to save.
	 * @param bool              $follow Whether symbolic links are followed.
	 * @return array<string,mixed>
	 */
	public static function initial_state( array $groups, $follow = false ) {
		$roots = array();
		$map   = array();

		$abs = self::real( VEFBR_Paths::site_root() );

		if ( '' !== $abs ) {
			$roots[] = array(
				'k' => 'abs',
				'p' => $abs,
			);
		}

		// Files that sit next to the WordPress folder: the index.php and .htaccess of a site whose address
		// differs from the WordPress folder. Only the files of that folder are saved, never its other sub-folders.
		if ( ! function_exists( 'get_home_path' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		$flat_candidates = array();
		$home            = self::real( get_home_path() );

		if ( '' !== $home && $home !== $abs ) {
			$flat_candidates[ $home ] = null;
		}

		$flat_index = 0;

		foreach ( $flat_candidates as $flat_path => $only ) {
			if ( self::root_of( $roots, $flat_path ) ) {
				continue;
			}

			$roots[] = array(
				'k'    => 0 === $flat_index ? 'parent' : 'parent' . $flat_index,
				'p'    => $flat_path,
				'flat' => 1,
				'only' => $only,
			);
			++$flat_index;
		}

		// Folders of WordPress that live outside the site folder become roots of their own.
		$candidates = array(
			'content' => VEFBR_Paths::content_dir(),
			'uploads' => VEFBR_Paths::uploads_base(),
			'plugins' => VEFBR_Paths::plugins_dir(),
			'themes'  => get_theme_root(),
		);

		foreach ( $candidates as $key => $path ) {
			$real = self::real( $path );

			if ( '' === $real || self::root_of( $roots, $real ) ) {
				continue;
			}

			$roots[] = array(
				'k' => $key,
				'p' => $real,
			);
		}

		// Which group a folder belongs to: the longest matching prefix wins.
		$map[] = array( self::real( VEFBR_Paths::uploads_base() ), 'uploads' );
		$map[] = array( self::real( VEFBR_Paths::plugins_dir() ), 'plugins' );
		$map[] = array( self::real( get_theme_root() ), 'themes' );
		$map[] = array( self::real( VEFBR_Paths::content_dir() ), 'others' );

		$map = array_values(
			array_filter(
				$map,
				static function ( $entry ) {
					return '' !== $entry[0];
				}
			)
		);

		usort(
			$map,
			static function ( $a, $b ) {
				return strlen( $b[0] ) <=> strlen( $a[0] );
			}
		);

		$stack = array();

		foreach ( $roots as $root ) {
			$stack[] = $root['p'];
		}

		return array(
			'groups'  => array_values( $groups ),
			'roots'   => $roots,
			'map'     => $map,
			'stack'   => $stack,
			'sizes'   => array(),
			'files'   => array(),
			'bytes'   => array(),
			'dirs'    => 0,
			'skipped' => array(
				'links'   => 0,
				'unread'  => 0,
				'names'   => 0,
				'big'     => 0,
				'special' => 0,
			),
			'seen'    => array(),
			'follow'  => $follow ? 1 : 0,
		);
	}

	/**
	 * Normalised real path, without trailing slash; an empty string when the path does not exist.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function real( $path ) {
		if ( '' === (string) $path ) {
			return '';
		}

		$real = realpath( $path );

		return false === $real ? '' : untrailingslashit( wp_normalize_path( $real ) );
	}

	/**
	 * The root that contains a path.
	 *
	 * @param array<int,array<string,string>> $roots Roots (key "k", path "p").
	 * @param string                          $path  Absolute normalised path.
	 * @return array<string,string>|null
	 */
	private static function root_of( array $roots, $path ) {
		$best = null;

		foreach ( $roots as $root ) {
			if ( $path === $root['p'] || 0 === strpos( $path, $root['p'] . '/' ) ) {
				if ( null === $best || strlen( $root['p'] ) > strlen( $best['p'] ) ) {
					$best = $root;
				}
			}
		}

		return $best;
	}

	/**
	 * Group of a folder.
	 *
	 * @param array<int,array<int,string>> $map  Prefix map.
	 * @param string                       $path Absolute normalised path.
	 * @return string
	 */
	private static function group_of( array $map, $path ) {
		foreach ( $map as $entry ) {
			if ( $path === $entry[0] || 0 === strpos( $path, $entry[0] . '/' ) ) {
				return $entry[1];
			}
		}

		return 'core';
	}

	/**
	 * Whether a folder must be entered: its own group is saved, or a saved group lives below it.
	 *
	 * @param array<string,mixed> $scan Scan state.
	 * @param string              $path Folder.
	 * @return bool
	 */
	private static function worth_entering( array $scan, $path ) {
		if ( in_array( self::group_of( $scan['map'], $path ), $scan['groups'], true ) ) {
			return true;
		}

		foreach ( $scan['map'] as $entry ) {
			if ( 0 === strpos( $entry[0], $path . '/' ) && in_array( $entry[1], $scan['groups'], true ) ) {
				return true;
			}
		}

		foreach ( $scan['roots'] as $root ) {
			if ( 0 === strpos( $root['p'], $path . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Runs one step of the scan.
	 *
	 * @param array<string,mixed> $scan     Scan state, updated in place.
	 * @param float               $deadline Time limit (microtime).
	 * @return bool True when every folder has been walked.
	 * @throws RuntimeException When a list cannot be written.
	 */
	public function step( array &$scan, $deadline ) {
		$this->truncate_lists( $scan );

		try {
			while ( ! empty( $scan['stack'] ) ) {
				$path = array_pop( $scan['stack'] );
				$this->walk_folder( $scan, $path );

				if ( microtime( true ) >= $deadline ) {
					break;
				}
			}
		} finally {
			foreach ( $this->handles as $handle ) {
				fclose( $handle );
			}

			$this->handles = array();
			clearstatcache();

			foreach ( $scan['groups'] as $group ) {
				$file                    = $this->list_path( $group );
				$scan['sizes'][ $group ] = is_file( $file ) ? (int) filesize( $file ) : 0;
			}
		}

		return empty( $scan['stack'] );
	}

	/**
	 * Path of the list of a group.
	 *
	 * @param string $group Group.
	 * @return string
	 */
	public function list_path( $group ) {
		return $this->dir . '/list-' . $group . '.lst';
	}

	/**
	 * Cuts every list back to the size recorded by the previous step, so a step that died leaves no half lines.
	 *
	 * @param array<string,mixed> $scan Scan state.
	 * @return void
	 */
	private function truncate_lists( array $scan ) {
		foreach ( $scan['groups'] as $group ) {
			$file = $this->list_path( $group );
			$size = isset( $scan['sizes'][ $group ] ) ? (int) $scan['sizes'][ $group ] : 0;

			if ( is_file( $file ) && filesize( $file ) > $size ) {
				$handle = fopen( $file, 'r+b' );

				if ( false !== $handle ) {
					ftruncate( $handle, $size );
					fclose( $handle );
				}
			}
		}
	}

	/**
	 * Reads one folder: lists its files, stacks its sub-folders.
	 *
	 * @param array<string,mixed> $scan Scan state.
	 * @param string              $path Folder.
	 * @return void
	 */
	private function walk_folder( array &$scan, $path ) {
		$names = scandir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $names ) {
			++$scan['skipped']['unread'];
			return;
		}

		++$scan['dirs'];

		$root    = self::root_of( $scan['roots'], $path );
		$group   = self::group_of( $scan['map'], $path );
		$enabled = in_array( $group, $scan['groups'], true );
		$kept    = 0;

		foreach ( $names as $name ) {
			if ( '.' === $name || '..' === $name ) {
				continue;
			}

			$child = $path . '/' . $name;
			$rel   = null === $root ? $name : ltrim( substr( $child, strlen( $root['p'] ) ), '/' );

			if ( $this->exclusions->matches( $rel ) || VEFBR_Paths::is_inside_root( $child ) ) {
				continue;
			}

			// The configuration file holds the database password and the keys that sign the logins: it is never
			// packed, because a backup can leave the site (remote storage, a download).
			if ( 'wp-config.php' === $name && ! is_dir( $child ) ) {
				continue;
			}

			if ( null !== $root && ! empty( $root['flat'] ) ) {
				// A folder that only contributes its own files.
				if ( is_dir( $child ) || ( is_array( $root['only'] ) && ! in_array( $name, $root['only'], true ) ) ) {
					continue;
				}
			}

			if ( is_link( $child ) ) {
				// A link is a way out of the site (to another account, to a system file): it is followed only
				// when the webmaster switched that on, and never in a loop.
				if ( empty( $scan['follow'] ) ) {
					++$scan['skipped']['links'];
					continue;
				}

				if ( is_dir( $child ) ) {
					$real = self::real( $child );

					if ( '' === $real || isset( $scan['seen'][ $real ] ) ) {
						++$scan['skipped']['links'];
						continue;
					}

					$scan['seen'][ $real ] = 1;
				}
			}

			if ( is_dir( $child ) ) {
				if ( self::worth_entering( $scan, $child ) ) {
					$scan['stack'][] = $child;
				}

				++$kept;
				continue;
			}

			if ( ! $enabled ) {
				continue;
			}

			if ( ! is_file( $child ) ) {
				++$scan['skipped']['special'];
				continue;
			}

			if ( false !== strpbrk( $name, "\t\r\n" ) ) {
				++$scan['skipped']['names'];
				continue;
			}

			$size = filesize( $child ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$time = filemtime( $child ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			if ( false === $size || false === $time ) {
				++$scan['skipped']['unread'];
				continue;
			}

			if ( $size > self::MAX_FILE_BYTES ) {
				++$scan['skipped']['big'];
				continue;
			}

			$perms = fileperms( $child ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

			$this->emit( $group, 'F', $size, $time, false === $perms ? 0644 : $perms & 0777, null === $root ? 'abs' : $root['k'], $rel );
			++$kept;

			$scan['files'][ $group ] = ( $scan['files'][ $group ] ?? 0 ) + 1;
			$scan['bytes'][ $group ] = ( $scan['bytes'][ $group ] ?? 0 ) + $size;
		}

		// An empty folder is kept in the archive (WordPress and plugins sometimes expect it to exist).
		if ( $enabled && 0 === $kept && null !== $root && $path !== $root['p'] ) {
			$rel = ltrim( substr( $path, strlen( $root['p'] ) ), '/' );

			if ( false === strpbrk( $rel, "\t\r\n" ) ) {
				$perms = fileperms( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				$this->emit( $group, 'D', 0, (int) filemtime( $path ), false === $perms ? 0755 : $perms & 0777, $root['k'], $rel ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
		}
	}

	/**
	 * Appends a line to the list of a group.
	 *
	 * @param string $group Group.
	 * @param string $type  "F" or "D".
	 * @param int    $size  Size in bytes.
	 * @param int    $time  Modification time.
	 * @param int    $perms Permissions.
	 * @param string $key   Root key.
	 * @param string $rel   Path relative to the root.
	 * @return void
	 * @throws RuntimeException When the list cannot be written.
	 */
	private function emit( $group, $type, $size, $time, $perms, $key, $rel ) {
		if ( ! isset( $this->handles[ $group ] ) ) {
			$handle = fopen( $this->list_path( $group ), 'ab' );

			if ( false === $handle ) {
				throw new RuntimeException( 'Cannot write the list of files (' . $group . ').' );
			}

			$this->handles[ $group ] = $handle;
		}

		$line = $type . "\t" . $size . "\t" . $time . "\t" . decoct( $perms ) . "\t" . $key . "\t" . $rel . "\n";

		if ( fwrite( $this->handles[ $group ], $line ) !== strlen( $line ) ) {
			throw new RuntimeException( 'Cannot write the list of files (is the disk full?).' );
		}
	}
}
