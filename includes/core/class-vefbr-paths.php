<?php
/**
 * Where the backups are kept on the server, and the file operations that stay inside that folder.
 *
 * The folder lives in the uploads folder under a random name, holds an `.htaccess`, a `web.config` and an
 * empty `index.php`, and every backup is a sub-folder named after its identifier. Nothing outside the folder
 * is ever read or deleted through this class.
 *
 * Plain PHP file functions are used on purpose: the archive is written as a stream and in several steps,
 * which the WP_Filesystem API cannot do.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming and resumable archive writer: WP_Filesystem cannot append, seek or stream.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Paths {

	/**
	 * Option that remembers the folder created by default (so the random name never changes).
	 */
	const DIR_OPTION = 'vefbr_dir';

	/**
	 * Pattern of a backup identifier: date, time (UTC), six random hexadecimal characters.
	 */
	const ID_PATTERN = '/^\d{8}-\d{6}-[0-9a-f]{6}$/';

	/**
	 * Builds a new backup identifier.
	 *
	 * @return string
	 */
	public static function new_id() {
		return gmdate( 'Ymd-His' ) . '-' . bin2hex( random_bytes( 3 ) );
	}

	/**
	 * Whether a string is a valid backup identifier.
	 *
	 * @param mixed $id Candidate.
	 * @return bool
	 */
	public static function valid_id( $id ) {
		return is_string( $id ) && 1 === preg_match( self::ID_PATTERN, $id );
	}

	/**
	 * Base of the uploads folder for the whole installation. On a network the uploads of a site live in
	 * ".../uploads/sites/N", but the backup works at the level of the installation.
	 *
	 * @return string Absolute path without trailing slash, or an empty string.
	 */
	public static function uploads_base() {
		$upload = wp_get_upload_dir();

		if ( empty( $upload['basedir'] ) ) {
			return '';
		}

		$base = wp_normalize_path( $upload['basedir'] );

		if ( is_multisite() ) {
			$base = (string) preg_replace( '#/sites/\d+$#', '', $base );
		}

		return untrailingslashit( $base );
	}

	/**
	 * The folder of WordPress itself (the one that holds wp-admin and wp-includes): the starting point of what a
	 * backup copies and of what a restore puts back. It is read here and nowhere else in the plugin.
	 *
	 * @return string Absolute path, normalised, without trailing slash.
	 */
	public static function site_root() {
		return untrailingslashit( wp_normalize_path( ABSPATH ) );
	}

	/**
	 * The plugins folder, found from the folder of this plugin.
	 *
	 * @return string Absolute path, normalised, without trailing slash.
	 */
	public static function plugins_dir() {
		return untrailingslashit( wp_normalize_path( dirname( untrailingslashit( VEFBR_PLUGIN_DIR ) ) ) );
	}

	/**
	 * The content folder (the one that holds the themes), found from the themes folder.
	 *
	 * @return string Absolute path, normalised, without trailing slash.
	 */
	public static function content_dir() {
		return untrailingslashit( wp_normalize_path( dirname( untrailingslashit( get_theme_root() ) ) ) );
	}

	/**
	 * The folder that holds all the backups. Created and protected when missing.
	 *
	 * @return string|WP_Error Absolute path without trailing slash.
	 */
	public static function root() {
		$custom = (string) VEFBR_Settings::get( 'backup_dir' );

		if ( '' !== $custom ) {
			$dir = $custom;

			$allowed = self::check_custom_location( $dir );

			// Checked again at each use: a folder accepted when it was saved may have been turned into a link since.
			$allowed = is_wp_error( $allowed ) ? $allowed : self::check_resolved_location( $dir );

			if ( is_wp_error( $allowed ) ) {
				return $allowed;
			}

			$dir = self::private_subdir( $dir );

			if ( is_link( $dir ) ) {
				return new WP_Error( 'vefbr_dir_reserved', __( 'This folder belongs to the system or to WordPress itself and cannot hold backups. Choose another one.', 'vefbackuprestore' ) );
			}
		} else {
			$dir = (string) get_site_option( self::DIR_OPTION, '' );

			if ( '' === $dir ) {
				$base = self::uploads_base();

				if ( '' === $base ) {
					return new WP_Error( 'vefbr_no_uploads', __( 'The uploads folder of this site cannot be found.', 'vefbackuprestore' ) );
				}

				$dir = $base . '/vefbackuprestore-' . bin2hex( random_bytes( 8 ) );
				update_site_option( self::DIR_OPTION, $dir );
			}
		}

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'vefbr_dir_create', __( 'The backup folder cannot be created. Check the permissions of the folder that contains it.', 'vefbackuprestore' ) );
		}

		if ( ! wp_is_writable( $dir ) ) {
			return new WP_Error( 'vefbr_dir_write', __( 'The backup folder is not writable by the web server.', 'vefbackuprestore' ) );
		}

		self::protect( $dir );

		return untrailingslashit( wp_normalize_path( $dir ) );
	}

	/**
	 * Folder with an unguessable name inside the folder chosen by the webmaster, so the backups never sit at an
	 * address that can be guessed. Backups that an earlier version left directly in the chosen folder are moved
	 * into it, so that nothing stays at a predictable place.
	 *
	 * @param string $dir Folder chosen in the settings.
	 * @return string
	 */
	private static function private_subdir( $dir ) {
		$dir = untrailingslashit( wp_normalize_path( $dir ) );
		$key = 'vefbr_private_' . md5( $dir );
		$sub = (string) get_site_option( $key, '' );

		if ( 1 === preg_match( '/^vefbackuprestore-[a-f0-9]{16}$/', $sub ) ) {
			return $dir . '/' . $sub;
		}

		$sub = 'vefbackuprestore-' . bin2hex( random_bytes( 8 ) );
		update_site_option( $key, $sub );

		self::adopt_earlier_backups( $dir, $dir . '/' . $sub );

		return $dir . '/' . $sub;
	}

	/**
	 * Moves the backups and restore files that sit directly in the chosen folder into the private sub-folder.
	 *
	 * @param string $dir Folder chosen in the settings.
	 * @param string $sub Private sub-folder (created here when missing).
	 * @return void
	 */
	private static function adopt_earlier_backups( $dir, $sub ) {
		if ( ! is_dir( $dir ) || is_link( $sub ) || ( ! is_dir( $sub ) && ! wp_mkdir_p( $sub ) ) ) {
			return;
		}

		foreach ( (array) scandir( $dir ) as $entry ) {
			if ( ! is_string( $entry ) || '.' === $entry[0] ) {
				continue;
			}

			$earlier = ( self::valid_id( $entry ) && is_dir( $dir . '/' . $entry ) )
				|| in_array( $entry, array( 'restore-staging', 'restore-previous' ), true )
				|| 1 === preg_match( '/^restore-journal-[A-Za-z0-9-]+\.jsonl$/', $entry );

			if ( $earlier && ! file_exists( $sub . '/' . $entry ) ) {
				rename( $dir . '/' . $entry, $sub . '/' . $entry ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename,WordPress.PHP.NoSilencedErrors.Discouraged -- moved inside the same folder, nothing is deleted.
			}
		}
	}

	/**
	 * Checks a folder chosen by the webmaster in the settings.
	 *
	 * @param string $dir Absolute path.
	 * @return true|WP_Error
	 */
	public static function validate_custom_dir( $dir ) {
		$raw = trim( (string) $dir );
		$dir = wp_normalize_path( untrailingslashit( $raw ) );

		if ( '' === $raw ) {
			return true; // Empty means "the automatic folder".
		}

		if ( '' === $dir ) {
			$dir = '/'; // The raw value was only slashes: the root of the disk.
		}

		if ( ! path_is_absolute( $dir ) || str_contains( $dir, '..' ) ) {
			return new WP_Error( 'vefbr_dir_relative', __( 'The backup folder must be an absolute path, without "..".', 'vefbackuprestore' ) );
		}

		$allowed = self::check_custom_location( $dir );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		// Where the folder really is, checked before anything is created.
		$allowed = self::check_resolved_location( $dir );

		if ( is_wp_error( $allowed ) ) {
			return $allowed;
		}

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'vefbr_dir_create', __( 'The backup folder cannot be created. Check the permissions of the folder that contains it.', 'vefbackuprestore' ) );
		}

		if ( ! wp_is_writable( $dir ) ) {
			return new WP_Error( 'vefbr_dir_write', __( 'The backup folder is not writable by the web server.', 'vefbackuprestore' ) );
		}

		$real = realpath( $dir );

		$abs = realpath( self::site_root() );

		if ( false !== $real && false !== $abs && wp_normalize_path( $real ) === wp_normalize_path( $abs ) ) {
			return new WP_Error( 'vefbr_dir_root', __( 'The backup folder cannot be the folder of WordPress itself.', 'vefbackuprestore' ) );
		}

		return true;
	}

	/**
	 * Checks where a chosen folder really is, links followed: the nearest existing parent decides.
	 *
	 * @param string $dir Absolute path, normalised.
	 * @return true|WP_Error
	 */
	private static function check_resolved_location( $dir ) {
		$parent = untrailingslashit( wp_normalize_path( $dir ) );
		$dir    = $parent;

		while ( '' !== $parent && ! file_exists( $parent ) && dirname( $parent ) !== $parent ) {
			$parent = dirname( $parent );
		}

		$resolved = realpath( $parent );

		return false === $resolved ? true : self::check_custom_location( wp_normalize_path( $resolved ) . substr( $dir, strlen( $parent ) ) );
	}

	/**
	 * Whether a folder chosen by the webmaster is an acceptable place for the backups: inside wp-content (the
	 * uploads folder included) and outside the folders that WordPress manages itself (plugins, themes,
	 * must-use plugins, languages, upgrade), or a system or core folder.
	 *
	 * @param string $dir Absolute path.
	 * @return true|WP_Error
	 */
	private static function check_custom_location( $dir ) {
		$dir = untrailingslashit( wp_normalize_path( $dir ) );

		// A path that was resolved through links is brought back to the way WordPress writes its own folders.
		foreach ( array( self::content_dir(), self::uploads_base(), self::site_root() ) as $known ) {
			$real = '' === $known ? false : realpath( $known );
			$real = false === $real ? '' : untrailingslashit( wp_normalize_path( $real ) );

			if ( '' !== $real && $real !== $known && ( $dir === $real || str_starts_with( $dir, $real . '/' ) ) ) {
				$dir = $known . substr( $dir, strlen( $real ) );
				break;
			}
		}

		if ( self::is_reserved( $dir ) ) {
			return new WP_Error( 'vefbr_dir_reserved', __( 'This folder belongs to the system or to WordPress itself and cannot hold backups. Choose another one.', 'vefbackuprestore' ) );
		}

		$lower = strtolower( $dir );

		foreach ( array_filter( array( self::content_dir(), self::uploads_base() ) ) as $area ) {
			if ( str_starts_with( $lower, strtolower( untrailingslashit( $area ) ) . '/' ) ) {
				return true;
			}
		}

		return new WP_Error( 'vefbr_dir_outside', __( 'The backup folder must be a sub-folder of wp-content (for example wp-content/my-backups) and not one of the folders that WordPress manages. Choose another one.', 'vefbackuprestore' ) );
	}

	/**
	 * Whether a folder is one that must never receive backups: the root of the disk, the system folders, the
	 * folders of WordPress core, the content folder itself, the plugins, themes, must-use plugins, languages and
	 * upgrade folders.
	 *
	 * @param string $dir Absolute path, normalised.
	 * @return bool
	 */
	private static function is_reserved( $dir ) {
		$dir = strtolower( untrailingslashit( wp_normalize_path( $dir ) ) );

		if ( '' === $dir || 1 === preg_match( '#^[a-z]:$#', $dir ) ) {
			return true; // The root of a disk.
		}

		$trees = array( '/bin', '/sbin', '/boot', '/dev', '/etc', '/lib', '/lib32', '/lib64', '/proc', '/sys', '/usr', '/run' );
		$trees = array_merge( $trees, array( 'c:/windows', 'c:/program files', 'c:/program files (x86)' ) );

		foreach ( $trees as $tree ) {
			if ( $dir === $tree || str_starts_with( $dir, $tree . '/' ) ) {
				return true;
			}
		}

		$abspath = self::site_root();
		$exact   = array( $abspath, self::content_dir(), self::plugins_dir(), wp_normalize_path( get_theme_root() ) );
		$trees   = array( $abspath . '/wp-admin', $abspath . '/wp-includes', self::plugins_dir(), wp_normalize_path( get_theme_root() ), self::content_dir() . '/upgrade', self::content_dir() . '/upgrade-temp-backup', self::content_dir() . '/languages', self::content_dir() . '/mu-plugins' );

		foreach ( array( 'WP_LANG_DIR', 'WPMU_PLUGIN_DIR' ) as $constant ) {
			if ( defined( $constant ) ) {
				$trees[] = wp_normalize_path( (string) constant( $constant ) );
			}
		}

		foreach ( $exact as $path ) {
			if ( strtolower( untrailingslashit( $path ) ) === $dir ) {
				return true;
			}
		}

		foreach ( $trees as $tree ) {
			$tree = strtolower( untrailingslashit( $tree ) );

			if ( $dir === $tree || str_starts_with( $dir, $tree . '/' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Writes the files that keep the folder from being listed or downloaded from the web.
	 *
	 * @param string $dir Absolute path.
	 * @return void
	 */
	public static function protect( $dir ) {
		$dir = untrailingslashit( $dir );

		$files = array(
			'.htaccess'  => "# Backups are private.\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\nOptions -Indexes\n",
			'index.php'  => "<?php\n// Silence is golden.\n",
			'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);

		foreach ( $files as $name => $content ) {
			if ( ! file_exists( $dir . '/' . $name ) ) {
				file_put_contents( $dir . '/' . $name, $content ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- best effort, the diagnostic reports a folder that stays reachable.
			}
		}
	}

	/**
	 * Folder of one backup.
	 *
	 * @param string $id Backup identifier.
	 * @return string Absolute path, or an empty string when the identifier or the root is invalid.
	 */
	public static function set_dir( $id ) {
		if ( ! self::valid_id( $id ) ) {
			return '';
		}

		$root = self::root();

		return is_wp_error( $root ) ? '' : $root . '/' . $id;
	}

	/**
	 * Creates the folder of one backup.
	 *
	 * @param string $id Backup identifier.
	 * @return string|WP_Error Absolute path.
	 */
	public static function make_set_dir( $id ) {
		$dir = self::set_dir( $id );

		if ( '' === $dir ) {
			return new WP_Error( 'vefbr_bad_id', __( 'The backup identifier is not valid.', 'vefbackuprestore' ) );
		}

		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'vefbr_set_create', __( 'The folder of this backup cannot be created.', 'vefbackuprestore' ) );
		}

		file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors

		return $dir;
	}

	/**
	 * Identifiers of the backups found on disk, newest first.
	 *
	 * @return array<int,string>
	 */
	public static function list_ids() {
		$root = self::root();

		if ( is_wp_error( $root ) ) {
			return array();
		}

		$ids = array();
		$all = scandir( $root );

		foreach ( false === $all ? array() : $all as $name ) {
			if ( self::valid_id( $name ) && is_dir( $root . '/' . $name ) ) {
				$ids[] = $name;
			}
		}

		rsort( $ids, SORT_STRING );

		return $ids;
	}

	/**
	 * Deletes the folder of one backup, and only that folder.
	 *
	 * @param string $id Backup identifier.
	 * @return bool
	 */
	public static function delete_set( $id ) {
		$dir = self::set_dir( $id );

		if ( '' === $dir || ! is_dir( $dir ) ) {
			return false;
		}

		$real_root = realpath( (string) self::root() );
		$real_dir  = realpath( $dir );

		// Never follow a link out of the backup folder.
		if ( false === $real_root || false === $real_dir || 0 !== strpos( wp_normalize_path( $real_dir ), wp_normalize_path( $real_root ) . '/' ) ) {
			return false;
		}

		return self::delete_tree( $real_dir );
	}

	/**
	 * Removes a folder and everything in it. Links are removed, never followed.
	 *
	 * @param string $dir Absolute path.
	 * @return bool
	 */
	private static function delete_tree( $dir ) {
		$items = scandir( $dir );

		foreach ( false === $items ? array() : $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}

			$path = $dir . '/' . $item;

			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::delete_tree( $path );
			} else {
				unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- best effort inside the backup folder.
			}
		}

		return rmdir( $dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}

	/**
	 * Free disk space where the backups are written.
	 *
	 * @return int|null Bytes, or null when the server does not say.
	 */
	public static function free_space() {
		$root = self::root();

		if ( is_wp_error( $root ) ) {
			return null;
		}

		// Some hosts list the function in disable_functions, which makes it undefined.
		if ( ! function_exists( 'disk_free_space' ) ) {
			return null;
		}

		$free = disk_free_space( $root ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		return false === $free ? null : (int) $free;
	}

	/**
	 * Whether a path is inside the folder of the backups (used by the scanner to leave it out).
	 *
	 * @param string $path Absolute path.
	 * @return bool
	 */
	public static function is_inside_root( $path ) {
		$root = self::root();

		if ( is_wp_error( $root ) ) {
			return false;
		}

		$path = wp_normalize_path( $path );

		return $path === $root || 0 === strpos( $path, $root . '/' );
	}

	/**
	 * The backup identifier found at the end of a file stem, in the current form (2026-11-13-203012-a1b2c3) or in
	 * the earlier one (20261113-203012-a1b2c3).
	 *
	 * @param string $name File or folder name.
	 * @return string The identifier, or an empty string when the name does not end with one.
	 */
	public static function id_in_name( $name ) {
		if ( 1 === preg_match( '/(?:^|-)(\d{4})-(\d{2})-(\d{2})-(\d{6})-([0-9a-f]{6})$/', (string) $name, $found ) ) {
			return $found[1] . $found[2] . $found[3] . '-' . $found[4] . '-' . $found[5];
		}

		if ( 1 === preg_match( '/(\d{8}-\d{6}-[0-9a-f]{6})$/', (string) $name, $found ) ) {
			return $found[1];
		}

		return '';
	}

	/**
	 * Whether a name looks like the stem of a backup made by this plugin (site name, date, identifier).
	 *
	 * @param string $name File or folder name.
	 * @return bool
	 */
	public static function is_stem( $name ) {
		return 1 === preg_match( '/^[\p{L}\p{N}.-]+-(?:\d{4}-\d{2}-\d{2}|\d{8})-\d{6}-[0-9a-f]{6}$/u', (string) $name );
	}

	/**
	 * Name used for the files and the sub-folder of a backup: the name of the site, then the date with the year
	 * first (2026-11-13-203012, UTC) so that the backups sort in the order they were made, then the identifier.
	 *
	 * @param string $id Backup identifier.
	 * @return string
	 */
	public static function file_stem( $id ) {
		$when = (string) preg_replace( '/^(\d{4})(\d{2})(\d{2})-(\d{6})-/', '$1-$2-$3-$4-', $id );

		return self::site_slug() . '-' . $when;
	}

	/**
	 * The site name as it is written at the start of a backup name: accents removed, no spaces or symbols.
	 *
	 * @return string
	 */
	public static function site_slug() {
		$site = trim( wp_strip_all_tags( (string) get_bloginfo( 'name' ) ) );
		$site = trim( (string) preg_replace( '/[^\p{L}\p{N}.]+/u', '-', remove_accents( $site ) ), '-.' );

		if ( '' === $site ) {
			$site = trim( (string) preg_replace( '/[^a-z0-9.-]+/i', '-', VEFBR_Context::site_label() ), '-.' );
		}

		return mb_substr( $site, 0, 60 );
	}

	/**
	 * Whether a backup name starts with the name of this site: the site name used now, or the address of the site
	 * (the name given before the site name was used).
	 *
	 * @param string $name File or folder name.
	 * @return bool
	 */
	public static function starts_with_site( $name ) {
		$name = strtolower( (string) $name );
		$host = strtolower( trim( (string) preg_replace( '/[^a-z0-9.-]+/i', '-', VEFBR_Context::site_label() ), '-.' ) );

		return 0 === strpos( $name, strtolower( self::site_slug() ) . '-' ) || 0 === strpos( $name, $host . '-' );
	}
}
