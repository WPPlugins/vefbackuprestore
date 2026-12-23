<?php
/**
 * The files part of a restore: puts back the files of the chosen groups from the ZIP parts of a backup.
 *
 * Rules that keep it safe:
 *  - the ZIP parts are checked against the checksums of the manifest before anything is written;
 *  - an entry is written to a temporary file next to its destination, checked (size and CRC-32), then renamed in
 *    place; a file is never half written;
 *  - the file it replaces is not deleted but copied into one data file of the private "previous" folder (never
 *    kept as a loose file), and every change is noted in a journal before it is made: the restore of the files
 *    can be undone, also after a crash;
 *  - names that are absolute, contain "..", or point outside the site folder are refused; only files and folders
 *    are created (never a link); nothing is written, replaced or removed through a link, whether the link is the
 *    file itself or one of the folders that lead to it;
 *  - wp-config.php, the folder of this plugin and the folder of the backups are never touched;
 *  - files that are in the site but not in the backup are left alone.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming reader and writer with offsets: WP_Filesystem cannot seek.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for the journal; they are escaped where they are displayed.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Restore_Files {

	/**
	 * Groups of files a backup can hold.
	 */
	const GROUPS = array( 'core', 'plugins', 'themes', 'uploads', 'others' );

	/**
	 * Warnings written to the journal per restore (the count keeps going).
	 */
	const MAX_WARNINGS = 25;

	/**
	 * Entries read from the directory of a ZIP part at a time.
	 */
	const BATCH = 200;

	/**
	 * Name of the data file that holds the files a restore replaced (inside the private "previous" folder).
	 */
	const DATA_FILE = 'originals.vefbr';

	/**
	 * Names already in the journal of a restore, by backup identifier (filled by journal_names()).
	 *
	 * @var array<string,array<string,bool>>
	 */
	private static $names = array();

	/**
	 * Groups of files that a backup holds and that can be restored.
	 *
	 * @param array<string,mixed> $manifest Manifest.
	 * @return array<int,string>
	 */
	public static function available_groups( array $manifest ) {
		$groups = array();

		foreach ( $manifest['pieces'] as $piece ) {
			if ( 'files' === $piece['kind'] && in_array( $piece['group'], self::GROUPS, true ) ) {
				$groups[ $piece['group'] ] = true;
			}
		}

		return array_values( array_intersect( self::GROUPS, array_keys( $groups ) ) );
	}

	/**
	 * Prepares the state of the files part.
	 *
	 * @param array<string,mixed> $manifest Manifest.
	 * @param string              $dir      Folder of the backup.
	 * @param array<int,string>   $groups   Groups chosen.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function prepare( array $manifest, $dir, array $groups ) {
		$groups = array_values( array_intersect( self::GROUPS, $groups ) );
		$pieces = array();
		$total  = 0;
		$count  = 0;

		foreach ( $manifest['pieces'] as $piece ) {
			if ( 'files' !== $piece['kind'] || ! in_array( $piece['group'], $groups, true ) ) {
				continue;
			}

			if ( ! is_file( $dir . '/' . $piece['name'] ) || (int) filesize( $dir . '/' . $piece['name'] ) !== (int) $piece['size'] ) {
				return new WP_Error( 'vefbr_restore_piece', __( 'A file of this backup is missing or does not have the size recorded when it was made. It cannot be restored.', 'vefbackuprestore' ) );
			}

			$pieces[] = array(
				'name'    => $piece['name'],
				'group'   => $piece['group'],
				'size'    => (int) $piece['size'],
				'sha256'  => $piece['sha256'],
				'entries' => (int) $piece['entries'],
			);
			$total   += (int) $piece['size'];
			$count   += (int) $piece['entries'];
		}

		if ( empty( $pieces ) ) {
			return new WP_Error( 'vefbr_restore_nofiles', __( 'This backup does not contain the files you chose.', 'vefbackuprestore' ) );
		}

		return array(
			'groups'    => $groups,
			'pieces'    => $pieces,
			'bytes'     => $total,
			'entries'   => $count,
			'idx'       => 0,
			'verify'    => array(
				'offset' => 0,
				'ctx'    => '',
				'done'   => 0,
			),
			'x'         => array(
				'cd'       => null,
				'next'     => 0,
				'index'    => 0,
				'progress' => array(
					'written' => 0,
					'ctx'     => '',
				),
				'done'     => 0,
			),
			'extracted' => 0,
			'skipped'   => 0,
			'failed'    => 0,
			'warned'    => 0,
			'discarded' => false,
		);
	}

	/**
	 * Folder where the files being restored are written before they are put in place (inside the protected backup folder).
	 *
	 * @param string $id Backup identifier.
	 * @return string Empty when the backup folder is not available.
	 */
	public static function staging_root( $id ) {
		$root = VEFBR_Paths::root();

		return is_wp_error( $root ) ? '' : $root . '/restore-staging/' . $id;
	}

	/**
	 * Folders that WordPress itself declares. One of them may be a link set up by the host (a shared uploads folder,
	 * for instance); below them, no link is followed.
	 *
	 * @return array<int,string>
	 */
	private static function write_roots() {
		$plugins = VEFBR_Paths::plugins_dir();
		$roots   = array(
			VEFBR_Paths::site_root(),
			VEFBR_Paths::content_dir(),
			VEFBR_Paths::uploads_base(),
			$plugins,
			untrailingslashit( wp_normalize_path( get_theme_root() ) ),
		);

		// When the plugins folder is itself a link, this file knows it by its resolved path: the usual path counts too.
		$usual = VEFBR_Paths::content_dir() . '/' . basename( $plugins );

		if ( realpath( $usual ) === realpath( $plugins ) ) {
			$roots[] = $usual;
		}

		return array_filter( $roots );
	}

	/**
	 * Whether a path is inside the folders of WordPress and is reached without going through any link.
	 *
	 * @param string $path Absolute path of a file or folder, which may not exist yet.
	 * @return bool
	 */
	private static function reached_without_link( $path ) {
		$path = untrailingslashit( wp_normalize_path( $path ) );
		$root = '';

		foreach ( self::write_roots() as $candidate ) {
			if ( ( $path === $candidate || 0 === strpos( $path, $candidate . '/' ) ) && strlen( $candidate ) > strlen( $root ) ) {
				$root = $candidate;
			}
		}

		if ( '' === $root ) {
			return false;
		}

		for ( $step = $path; $step !== $root; $step = dirname( $step ) ) {
			if ( is_link( $step ) ) {
				return false;
			}
		}

		$there = $path;

		while ( $there !== $root && ! file_exists( $there ) ) {
			$there = dirname( $there );
		}

		$real_root = realpath( $root );

		if ( false === $real_root ) {
			return true; // The WordPress folder does not exist yet: there is nothing below it to follow.
		}

		// Some redirections (Windows junctions) are not reported by is_link(): the resolved path must be the written one.
		$real     = realpath( $there );
		$expected = untrailingslashit( wp_normalize_path( $real_root ) ) . substr( $there, strlen( $root ) );

		if ( false === $real ) {
			return false;
		}

		$real = untrailingslashit( wp_normalize_path( $real ) );

		return '\\' === DIRECTORY_SEPARATOR ? 0 === strcasecmp( $real, $expected ) : $real === $expected;
	}

	/**
	 * Puts a checked file in place: a rename, or a copy when the two folders are on different disks.
	 *
	 * @param string $from Source.
	 * @param string $to   Destination.
	 * @return bool
	 */
	private static function move( $from, $to ) {
		if ( is_link( $to ) || ! self::reached_without_link( dirname( $to ) ) ) {
			return false;
		}

		if ( rename( $from, $to ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- puts the checked file in place.
			return true;
		}

		if ( copy( $from, $to ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.copy_copy -- the folders are on different disks.
			wp_delete_file( $from );

			return true;
		}

		return false;
	}

	/**
	 * Folder where the files that are replaced are kept.
	 *
	 * @param string $id Backup identifier.
	 * @return string Empty when the backup folder is not available.
	 */
	public static function previous_root( $id ) {
		$root = VEFBR_Paths::root();

		return is_wp_error( $root ) ? '' : $root . '/restore-previous/' . $id;
	}

	/**
	 * File that lists what the restore changed.
	 *
	 * @param string $id Backup identifier.
	 * @return string
	 */
	public static function journal_path( $id ) {
		$root = VEFBR_Paths::root();

		return is_wp_error( $root ) ? '' : $root . '/restore-journal-' . $id . '.jsonl';
	}

	/**
	 * Path of a folder of WordPress, relative to the site folder.
	 *
	 * @param string $path Absolute path.
	 * @return string Empty when the folder is not inside the site folder.
	 */
	public static function relative( $path ) {
		$path = (string) $path;
		$base = '' === $path ? false : realpath( VEFBR_Paths::site_root() );

		if ( false === $base ) {
			return '';
		}

		// A folder that does not exist yet (the upgrade folder, for instance) is compared by its written path.
		$real = realpath( $path );
		$real = untrailingslashit( wp_normalize_path( false === $real ? $path : $real ) );
		$base = untrailingslashit( wp_normalize_path( $base ) );

		return 0 === strpos( $real, $base . '/' ) ? substr( $real, strlen( $base ) + 1 ) : '';
	}

	/**
	 * Folders whose content a group replaces, relative to the site folder.
	 *
	 * @param string $group Group.
	 * @return array<int,string>
	 */
	public static function areas( $group ) {
		switch ( $group ) {
			case 'plugins':
				return array( self::relative( VEFBR_Paths::plugins_dir() ) );
			case 'themes':
				return array( self::relative( get_theme_root() ) );
			case 'uploads':
				return array( self::relative( VEFBR_Paths::uploads_base() ) );
			case 'others':
				return array( self::relative( VEFBR_Paths::content_dir() ) );
		}

		return array();
	}

	/**
	 * Whether a path is one of the entries set aside, or inside one.
	 *
	 * @param string              $path Path relative to the site folder.
	 * @param array<string,mixed> $set  Entries set aside, as keys.
	 * @return bool
	 */
	public static function under( $path, array $set ) {
		$path = rtrim( $path, '/' );

		while ( '' !== $path && '.' !== $path ) {
			if ( isset( $set[ $path ] ) ) {
				return true;
			}

			$path = dirname( $path );
		}

		return false;
	}

	/**
	 * Verifies the checksum of each ZIP part, in steps.
	 *
	 * @param array<string,mixed> $state    Restore state.
	 * @param float               $deadline Time limit.
	 * @return bool True when every part matches.
	 * @throws RuntimeException When a part does not match its checksum.
	 */
	public static function verify( array &$state, $deadline ) {
		$files = &$state['files'];

		$last = count( $files['pieces'] );

		while ( $files['idx'] < $last && microtime( true ) < $deadline ) {
			$piece = $files['pieces'][ $files['idx'] ];
			$hash  = VEFBR_Restore::hash_step( $files['verify'], VEFBR_Paths::set_dir( $state['id'] ) . '/' . $piece['name'], $piece['size'], $deadline );

			if ( null === $hash ) {
				return false;
			}

			if ( ! hash_equals( (string) $piece['sha256'], $hash ) ) {
				throw new RuntimeException(
					sprintf(
						/* translators: %s: file name */
						__( 'The file %s of this backup does not match its checksum: it was changed or damaged since the backup was made. It cannot be restored.', 'vefbackuprestore' ),
						$piece['name']
					)
				);
			}

			$files['verify'] = array(
				'offset' => 0,
				'ctx'    => '',
				'done'   => $files['verify']['done'] + $piece['size'],
			);
			++$files['idx'];
		}

		if ( $files['idx'] < count( $files['pieces'] ) ) {
			return false;
		}

		$files['idx'] = 0;
		VEFBR_Log::add( $state['id'], 'info', 'The files of the backup match their checksums.' );

		return true;
	}

	/**
	 * Extracts the entries of the ZIP parts, in steps.
	 *
	 * @param array<string,mixed> $state    Restore state.
	 * @param float               $deadline Time limit.
	 * @return bool True when every part is done.
	 * @throws RuntimeException When a file cannot be written (disk full) or an archive is damaged.
	 */
	public static function extract( array &$state, $deadline ) {
		$files = &$state['files'];
		$id    = (string) $state['id'];

		if ( ! $files['discarded'] ) {
			VEFBR_Restore::make_room( $id ); // Only one restore can be undone: the earlier one makes room.
			$files['discarded'] = true;
		}

		$last = count( $files['pieces'] );

		while ( $files['idx'] < $last ) {
			if ( microtime( true ) >= $deadline ) {
				return false;
			}

			$piece  = $files['pieces'][ $files['idx'] ];
			$handle = fopen( VEFBR_Paths::set_dir( $id ) . '/' . $piece['name'], 'rb' );

			if ( false === $handle ) {
				throw new RuntimeException( __( 'A file of the backup cannot be read.', 'vefbackuprestore' ) );
			}

			try {
				if ( null === $files['x']['cd'] ) {
					$files['x']['cd']   = VEFBR_Zip_Reader::directory( $handle, $piece['size'] );
					$files['x']['next'] = $files['x']['cd']['offset'];
				}

				$cd_end = $files['x']['cd']['offset'] + $files['x']['cd']['size'];

				while ( $files['x']['next'] < $cd_end ) {
					if ( microtime( true ) >= $deadline ) {
						return false;
					}

					$batch = VEFBR_Zip_Reader::records( $handle, $files['x']['next'], $cd_end, self::BATCH );

					if ( empty( $batch['entries'] ) ) {
						throw new RuntimeException( 'The ZIP directory could not be read.' );
					}

					foreach ( array_slice( $batch['entries'], $files['x']['index'] ) as $entry ) {
						if ( ! self::entry( $state, $handle, $entry, $deadline ) ) {
							return false; // A big file goes on in the next step.
						}

						++$files['x']['index'];
						++$files['x']['done'];

						if ( microtime( true ) >= $deadline ) {
							return false;
						}
					}

					$files['x']['next']  = $batch['next'];
					$files['x']['index'] = 0;
				}
			} finally {
				fclose( $handle );
			}

			$files['x']['cd']    = null;
			$files['x']['index'] = 0;
			++$files['idx'];
		}

		VEFBR_Log::add( $id, 'info', sprintf( 'Files restored: %1$d written, %2$d skipped, %3$d failed.', (int) $files['extracted'], (int) $files['skipped'], (int) $files['failed'] ) );

		return true;
	}

	/**
	 * Restores one entry.
	 *
	 * @param array<string,mixed> $state    Restore state.
	 * @param resource            $handle   ZIP part.
	 * @param array<string,mixed> $entry    Entry.
	 * @param float               $deadline Time limit.
	 * @return bool False when the entry goes on in the next step.
	 * @throws RuntimeException When the disk is full or the archive is damaged.
	 */
	private static function entry( array &$state, $handle, array $entry, $deadline ) {
		$files = &$state['files'];
		$id    = (string) $state['id'];
		$dest  = self::destination( (string) $entry['name'] );

		if ( null === $dest ) {
			++$files['skipped'];
			return true;
		}

		// Checked before anything is created or read: a folder that is a link would lead the write somewhere else.
		if ( ! self::reached_without_link( $entry['is_dir'] ? $dest : dirname( $dest ) ) ) {
			self::warn( $state, 'Skipped (the destination is reached through a link): ' . $entry['name'] );
			++$files['failed'];
			return true;
		}

		if ( $entry['is_dir'] ) {
			if ( ! is_dir( $dest ) && ! is_link( $dest ) && ! file_exists( $dest ) ) {
				wp_mkdir_p( $dest );
			}

			return true;
		}

		if ( is_link( $dest ) || is_dir( $dest ) ) {
			self::warn( $state, 'Skipped (the destination is a link or a folder): ' . $entry['name'] );
			++$files['failed'];
			return true;
		}

		$parent = dirname( $dest );

		if ( ! is_dir( $parent ) && ! wp_mkdir_p( $parent ) ) {
			self::warn( $state, 'Skipped (the folder cannot be created): ' . $entry['name'] );
			++$files['failed'];
			return true;
		}

		$stage = self::staging_root( $id );

		if ( '' === $stage || ( ! is_dir( $stage ) && ! wp_mkdir_p( $stage ) ) ) {
			self::warn( $state, 'Skipped (the working folder cannot be created): ' . $entry['name'] );
			++$files['failed'];
			return true;
		}

		$tmp      = $stage . '/' . md5( (string) $entry['name'] ) . '.tmp';
		$progress = &$files['x']['progress'];
		$resume   = 0 === $entry['method'] ? (int) $progress['written'] : 0;

		if ( 0 === $resume ) {
			$progress = array(
				'written' => 0,
				'ctx'     => '',
			);
		}

		$out = fopen( $tmp, $resume > 0 && is_file( $tmp ) ? 'r+b' : 'wb' );

		if ( false === $out ) {
			self::warn( $state, 'Skipped (cannot write here): ' . $entry['name'] );
			++$files['failed'];
			$progress = array(
				'written' => 0,
				'ctx'     => '',
			);
			return true;
		}

		if ( $resume > 0 ) {
			ftruncate( $out, $resume );
			fseek( $out, $resume );
		}

		try {
			$done = VEFBR_Zip_Reader::copy( $handle, $entry, $out, $progress, $deadline );
		} catch ( RuntimeException $e ) {
			fclose( $out );
			wp_delete_file( $tmp );
			$progress = array(
				'written' => 0,
				'ctx'     => '',
			);
			throw $e;
		}

		fclose( $out );

		if ( ! $done ) {
			return false;
		}

		$progress = array(
			'written' => 0,
			'ctx'     => '',
		);
		$perms    = $entry['unix'] && $entry['perms'] > 0 ? ( $entry['perms'] & 0777 ) | 0600 : 0644;

		chmod( $tmp, $perms ); // phpcs:ignore WordPress.WP.AlternativeFunctions.chmod_chmod -- keeps the permissions the file had when it was backed up.
		touch( $tmp, (int) $entry['mtime'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- keeps the date of the file.

		$name = (string) $entry['name'];

		// A name already in the journal was handled by an earlier pass of this restore: the file in place is then
		// the restored one, and the original is already kept.
		if ( ! self::journaled( $id, $name ) ) {
			$kept = file_exists( $dest ) ? self::keep_original( $id, $dest ) : array();

			if ( false === $kept ) {
				wp_delete_file( $tmp );
				self::warn( $state, 'Skipped (the current file cannot be kept aside): ' . $name );
				++$files['failed'];
				return true;
			}

			self::journal( $id, $name, $kept );
		}

		if ( ! self::move( $tmp, $dest ) ) {
			throw new RuntimeException( sprintf( 'Cannot put the file in place: %s', $entry['name'] ) );
		}

		++$files['extracted'];

		return true;
	}

	/**
	 * Names already written to the journal of a restore, read once per request.
	 *
	 * @param string $id Backup identifier.
	 * @return array<string,bool>
	 */
	private static function journal_names( $id ) {
		if ( ! isset( self::$names[ $id ] ) ) {
			self::$names[ $id ] = array();
			$path               = self::journal_path( $id );
			$lines              = '' !== $path && is_file( $path ) ? file( $path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();

			foreach ( false === $lines ? array() : $lines as $line ) {
				$item = json_decode( $line, true );

				if ( is_array( $item ) && isset( $item[0] ) ) {
					self::$names[ $id ][ (string) $item[0] ] = true;
				}
			}
		}

		return self::$names[ $id ];
	}

	/**
	 * Whether a file is already in the journal of the restore.
	 *
	 * @param string $id   Backup identifier.
	 * @param string $name Name of the file, relative to the site folder.
	 * @return bool
	 */
	private static function journaled( $id, $name ) {
		return isset( self::journal_names( $id )[ $name ] );
	}

	/**
	 * Copies a file that the restore is about to replace into the data file of the restore. The data file has no
	 * PHP extension and sits in the private backup folder, so the kept code is never loaded or served.
	 *
	 * @param string $id   Backup identifier.
	 * @param string $dest File that is replaced.
	 * @return array<int,int>|false Offset, size, permissions and date of the kept file, or false.
	 */
	private static function keep_original( $id, $dest ) {
		$dir = self::previous_root( $id );

		if ( '' === $dir || ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) ) {
			return false;
		}

		$data   = $dir . '/' . self::DATA_FILE;
		$source = fopen( $dest, 'rb' );

		if ( false === $source ) {
			return false;
		}

		clearstatcache( true, $data );

		$offset = is_file( $data ) ? (int) filesize( $data ) : 0;
		$target = fopen( $data, 'ab' );

		if ( false === $target ) {
			fclose( $source );
			return false;
		}

		$stat   = fstat( $source );
		$size   = false === $stat ? -1 : (int) $stat['size'];
		$copied = stream_copy_to_stream( $source, $target );

		fflush( $target );
		fclose( $source );
		fclose( $target );

		if ( false === $copied || $copied !== $size ) {
			$trim = fopen( $data, 'r+b' );

			if ( false !== $trim ) {
				ftruncate( $trim, $offset );
				fclose( $trim );
			}

			return false;
		}

		return array( $offset, $size, (int) ( $stat['mode'] & 0777 ), (int) $stat['mtime'] );
	}

	/**
	 * Adds a line to the journal of the restore (before the change it describes).
	 *
	 * @param string         $id   Backup identifier.
	 * @param string         $name Name of the file, relative to the site folder.
	 * @param array<int,int> $kept Where the original is kept (see keep_original()), empty when no file was there.
	 * @return void
	 */
	private static function journal( $id, $name, array $kept ) {
		$line = array_merge( array( $name, $kept ? 1 : 0 ), $kept );

		file_put_contents( self::journal_path( $id ), wp_json_encode( $line, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n", FILE_APPEND ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- one line per file changed.
		self::journal_names( $id ); // Load the cache before it is completed.

		self::$names[ $id ][ $name ] = true;
		VEFBR_Restore::note_files_changed( $id );
	}

	/**
	 * Writes a warning to the journal of the backup (the count is kept in the state).
	 *
	 * @param array<string,mixed> $state   State.
	 * @param string              $message Message.
	 * @return void
	 */
	private static function warn( array &$state, $message ) {
		++$state['files']['warned'];

		if ( $state['files']['warned'] <= self::MAX_WARNINGS ) {
			VEFBR_Log::add( (string) $state['id'], 'warning', $message );
			++$state['warnings'];
		}
	}

	/**
	 * Absolute path where an entry goes, or null when it must not be written.
	 *
	 * @param string $name Name in the archive.
	 * @return string|null
	 */
	public static function destination( $name ) {
		if ( '' === $name || false !== strpos( $name, "\0" ) || false !== strpos( $name, '\\' ) || '/' === $name[0] || 1 === preg_match( '#(^|/)\.\.?(/|$)#', $name ) || 1 === preg_match( '#^[A-Za-z]:#', $name ) ) {
			return null;
		}

		$base = VEFBR_Paths::site_root();

		if ( 0 === strpos( $name, '__external__/' ) ) {
			// Folders of WordPress that live outside the site folder go back to where this site keeps them.
			$parts = explode( '/', substr( $name, 13 ), 2 );
			$roots = array(
				'content' => VEFBR_Paths::content_dir(),
				'uploads' => VEFBR_Paths::uploads_base(),
				'plugins' => VEFBR_Paths::plugins_dir(),
				'themes'  => wp_normalize_path( get_theme_root() ),
			);

			if ( 2 !== count( $parts ) || ! isset( $roots[ $parts[0] ] ) || '' === (string) $roots[ $parts[0] ] || '' === rtrim( $parts[1], '/' ) ) {
				return null; // Unknown root: not restored.
			}

			$target = untrailingslashit( (string) $roots[ $parts[0] ] ) . '/' . rtrim( $parts[1], '/' );

			$never = array( VEFBR_Paths::content_dir() . '/upgrade', untrailingslashit( wp_normalize_path( VEFBR_PLUGIN_DIR ) ), VEFBR_Paths::root() );

			foreach ( self::reserved() as $reserved ) {
				$never[] = $base . '/' . $reserved;
			}

			foreach ( $never as $abs ) {
				if ( is_wp_error( $abs ) || '' === (string) $abs ) {
					continue;
				}

				$abs = untrailingslashit( wp_normalize_path( $abs ) );

				if ( $target === $abs || 0 === strpos( $target, $abs . '/' ) ) {
					return null;
				}
			}

			return $target;
		}

		$rel = rtrim( $name, '/' );

		if ( '' === $rel || in_array( $rel, array( 'wp-config.php', '.maintenance' ), true ) ) {
			return null;
		}

		foreach ( self::reserved() as $reserved ) {
			if ( $rel === $reserved || 0 === strpos( $rel, $reserved . '/' ) ) {
				return null;
			}
		}

		return $base . '/' . $rel;
	}

	/**
	 * Folders (relative to the site folder) that a restore never writes: this plugin and the backups.
	 *
	 * @return array<int,string>
	 */
	public static function reserved() {
		$base = trailingslashit( VEFBR_Paths::site_root() );
		$out  = array_filter( array( self::relative( VEFBR_Paths::content_dir() . '/upgrade' ) ) );

		/**
		 * Filters the folders that a restore never writes (an add-on adds its own folder: its code is running).
		 *
		 * @param array<int,string> $paths Absolute paths.
		 */
		$more = array_filter( (array) apply_filters( 'vefbr_reserved_paths', array() ), 'is_string' );

		foreach ( array_merge( array( untrailingslashit( VEFBR_PLUGIN_DIR ), VEFBR_Paths::root() ), $more ) as $path ) {
			if ( is_wp_error( $path ) ) {
				continue;
			}

			$path = wp_normalize_path( $path );

			if ( 0 === strpos( $path, $base ) ) {
				$out[] = trim( substr( $path, strlen( $base ) ), '/' );
			}
		}

		return $out;
	}

	/**
	 * Undoes the restore of the files: the files that were replaced come back, the files that were added go.
	 *
	 * @param string $id Backup identifier.
	 * @return int|WP_Error Number of files put back.
	 */
	public static function undo( $id ) {
		$journal = self::journal_path( $id );
		$lines   = is_file( $journal ) ? file( $journal, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();
		$base    = VEFBR_Paths::site_root();

		/**
		 * Filters the entries (relative to the site folder) that another plugin set aside during this restore: what is inside them is put back with the entry, not one file at a time.
		 *
		 * @param array<int,string> $entries Entries.
		 * @param string            $id      Backup identifier.
		 */
		$aside = array_flip( (array) apply_filters( 'vefbr_undo_set_aside', array(), $id ) );
		$count  = 0;
		$missed = 0;

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged, WordPress.PHP.NoSilencedErrors.Discouraged -- renaming many files takes a while on a slow disk.
		}

		foreach ( array_reverse( false === $lines ? array() : $lines ) as $line ) {
			$item = json_decode( $line, true );
			$dest = is_array( $item ) && isset( $item[0], $item[1] ) ? self::destination( (string) $item[0] ) : null;

			if ( null === $dest || self::under( (string) $item[0], $aside ) ) {
				continue; // What is inside an entry set aside comes back with the entry.
			}

			if ( 1 === (int) $item[1] && isset( $item[2], $item[3] ) ) {
				if ( self::put_back( $id, $dest, $item ) ) {
					++$count;
				} else {
					++$missed;
					VEFBR_Log::add( $id, 'warning', 'Not put back: ' . $item[0] );
				}
			} elseif ( 0 === (int) $item[1] && is_file( $dest ) && ! is_link( $dest ) ) {
				if ( self::reached_without_link( dirname( $dest ) ) ) {
					wp_delete_file( $dest );
					self::prune_empty( dirname( $dest ), $base );
					++$count;
				} else {
					++$missed;
					VEFBR_Log::add( $id, 'warning', 'Not removed (reached through a link): ' . $item[0] );
				}
			}
		}

		/**
		 * Filters the number of items another plugin put back when it undoes what it did to the files in this restore (a WP_Error stops the undo).
		 *
		 * @param int|WP_Error $count Number of items put back.
		 * @param string       $id    Backup identifier.
		 */
		$more = apply_filters( 'vefbr_undo_other_files', 0, $id );

		if ( is_wp_error( $more ) ) {
			return $more;
		}

		$count += (int) $more;

		if ( $missed > 0 ) {
			// What was kept stays, so the undo can be tried again once the cause is fixed.
			return new WP_Error(
				'vefbr_undo_incomplete',
				sprintf(
					/* translators: %d: number of files */
					_n( '%d file could not be put back. What was kept for undoing is still there: read the journal, then try again.', '%d files could not be put back. What was kept for undoing is still there: read the journal, then try again.', $missed, 'vefbackuprestore' ),
					$missed
				)
			);
		}

		self::discard( $id );

		return $count;
	}

	/**
	 * Puts a kept file back where it was, from the data file of the restore.
	 *
	 * @param string           $id   Backup identifier.
	 * @param string           $dest Absolute path of the file.
	 * @param array<int,mixed> $item Journal line: name, 1, offset, size, permissions, date.
	 * @return bool
	 */
	private static function put_back( $id, $dest, array $item ) {
		$data  = self::previous_root( $id ) . '/' . self::DATA_FILE;
		$stage = self::staging_root( $id );
		$size  = (int) $item[3];

		if ( ! is_file( $data ) || '' === $stage || ( ! is_dir( $stage ) && ! wp_mkdir_p( $stage ) ) || is_link( $dest ) ) {
			return false;
		}

		$tmp    = $stage . '/undo-' . md5( (string) $item[0] ) . '.tmp';
		$source = fopen( $data, 'rb' );
		$target = fopen( $tmp, 'wb' );

		if ( false === $source || false === $target ) {
			if ( false !== $source ) {
				fclose( $source );
			}

			if ( false !== $target ) {
				fclose( $target );
			}

			return false;
		}

		$copied = 0 === fseek( $source, (int) $item[2] ) ? stream_copy_to_stream( $source, $target, $size ) : false;

		fclose( $source );
		fclose( $target );

		if ( $copied !== $size ) {
			wp_delete_file( $tmp );
			return false;
		}

		chmod( $tmp, isset( $item[4] ) ? ( (int) $item[4] & 0777 ) | 0600 : 0644 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.chmod_chmod -- the file gets back the permissions it had.

		if ( isset( $item[5] ) ) {
			touch( $tmp, (int) $item[5] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the file gets back its date.
		}

		if ( ! self::move( $tmp, $dest ) ) {
			wp_delete_file( $tmp );
			return false;
		}

		return true;
	}

	/**
	 * Removes the folders that a restore created and that undoing it left empty (never the folders at the top of the site).
	 *
	 * @param string $dir  Folder that held a file the restore added.
	 * @param string $base Site folder, without trailing slash.
	 * @return void
	 */
	private static function prune_empty( $dir, $base ) {
		$dir    = untrailingslashit( wp_normalize_path( $dir ) );
		$offset = strlen( $base ) + 1;

		// Three levels below the site folder at least (wp-content/plugins/folder): wp-content, plugins and uploads stay.
		while ( 0 === strpos( $dir, $base . '/' ) && substr_count( substr( $dir, $offset ), '/' ) >= 2 && is_dir( $dir ) && self::reached_without_link( $dir ) ) {
			$items = scandir( $dir );

			if ( false === $items || count( $items ) > 2 || ! rmdir( $dir ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.rmdir_rmdir -- removes an empty folder that the restore created.
				return;
			}

			$dir = dirname( $dir );
		}
	}

	/**
	 * Removes the working files of a restore (what is left once it is over).
	 *
	 * @param string $id Backup identifier.
	 * @return void
	 */
	public static function clear_staging( $id ) {
		$dir  = self::staging_root( $id );
		$root = VEFBR_Paths::root();

		if ( '' !== $dir && ! is_wp_error( $root ) && is_dir( $dir ) && 0 === strpos( wp_normalize_path( (string) realpath( $dir ) ), wp_normalize_path( (string) realpath( $root ) ) . '/restore-staging/' ) ) {
			self::remove_tree( $dir );
		}
	}

	/**
	 * Removes the files kept aside and the journal.
	 *
	 * @param string $id Backup identifier.
	 * @return void
	 */
	public static function discard( $id ) {
		$dir  = self::previous_root( $id );
		$root = VEFBR_Paths::root();

		if ( '' !== $dir && ! is_wp_error( $root ) && is_dir( $dir ) && 0 === strpos( wp_normalize_path( (string) realpath( $dir ) ), wp_normalize_path( (string) realpath( $root ) ) . '/restore-previous/' ) ) {
			self::remove_tree( $dir );
		}

		self::clear_staging( $id );

		$journal = self::journal_path( $id );

		if ( '' !== $journal && is_file( $journal ) ) {
			wp_delete_file( $journal );
		}

		/**
		 * Fires when what a restore kept for undoing it is removed.
		 *
		 * @param string $id Backup identifier.
		 */
		do_action( 'vefbr_restore_discarded', $id );
	}

	/**
	 * Removes a folder and what is in it (only ever called on a folder inside "restore-previous").
	 *
	 * @param string $dir Folder.
	 * @return void
	 */
	private static function remove_tree( $dir ) {
		$items = scandir( $dir );

		foreach ( false === $items ? array() : $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}

			$path = $dir . '/' . $item;

			if ( is_dir( $path ) && ! is_link( $path ) ) {
				self::remove_tree( $path );
			} else {
				wp_delete_file( $path );
			}
		}

		rmdir( $dir ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rmdir_rmdir -- empties a folder of this plugin.
	}
}
