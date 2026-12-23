<?php
/**
 * A streaming, append-only ZIP writer.
 *
 * Why not ZipArchive: it rewrites the whole archive every time it is closed, which is too slow for a backup
 * that stops and resumes many times. Here each entry is appended after the previous one and the central
 * directory (the list of entries) is written once, when the part is finished. Between two steps the
 * directory records live in a side file, so the part can be cut back to the last good entry after a crash.
 *
 * The result is an ordinary ZIP file (no ZIP64 extension: a part stays under 4 GB and 65,535 entries; the
 * archiver closes a part before it gets there). Sizes and checksum follow the data (data descriptor), names
 * are UTF-8, and Unix permissions are kept so an extraction restores them.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming and resumable ZIP writer: WP_Filesystem cannot append, seek or stream.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for the journal; they are escaped where they are displayed.

final class VEFBR_Zip_Writer {

	/**
	 * Bytes read from a source file at a time.
	 */
	const CHUNK = 524288;

	/**
	 * Path of the ZIP part.
	 *
	 * @var string
	 */
	private $path;

	/**
	 * Path of the side file that holds the central directory records.
	 *
	 * @var string
	 */
	private $cd_path;

	/**
	 * Handle on the part.
	 *
	 * @var resource|null
	 */
	private $zip = null;

	/**
	 * Handle on the side file.
	 *
	 * @var resource|null
	 */
	private $cd = null;

	/**
	 * Bytes in the part.
	 *
	 * @var int
	 */
	private $size = 0;

	/**
	 * Bytes in the side file.
	 *
	 * @var int
	 */
	private $cd_size = 0;

	/**
	 * Number of complete entries.
	 *
	 * @var int
	 */
	private $entries = 0;

	/**
	 * Constructor.
	 *
	 * @param string $path    Absolute path of the .zip part.
	 * @param string $cd_path Absolute path of the side file.
	 */
	public function __construct( $path, $cd_path ) {
		$this->path    = $path;
		$this->cd_path = $cd_path;
	}

	/**
	 * Opens the part for appending, after cutting both files back to the sizes recorded by the last step.
	 *
	 * @param int $size    Size of the part to keep.
	 * @param int $cd_size Size of the side file to keep.
	 * @param int $entries Number of complete entries recorded.
	 * @return void
	 * @throws RuntimeException When a file is shorter than recorded or cannot be opened.
	 */
	public function open( $size, $cd_size, $entries ) {
		foreach ( array(
			array( $this->path, $size ),
			array( $this->cd_path, $cd_size ),
		) as $pair ) {
			list( $file, $keep ) = $pair;

			if ( ! file_exists( $file ) ) {
				if ( $keep > 0 ) {
					throw new RuntimeException( 'A file of the archive disappeared: ' . basename( $file ) );
				}

				touch( $file );
			}

			clearstatcache( true, $file );
			$actual = (int) filesize( $file );

			if ( $actual < $keep ) {
				throw new RuntimeException( 'A file of the archive is shorter than recorded: ' . basename( $file ) );
			}

			if ( $actual > $keep ) {
				$handle = fopen( $file, 'r+b' );

				if ( false === $handle || ! ftruncate( $handle, $keep ) ) {
					throw new RuntimeException( 'Cannot cut back a file of the archive: ' . basename( $file ) );
				}

				fclose( $handle );
			}
		}

		$this->zip = fopen( $this->path, 'ab' );
		$this->cd  = fopen( $this->cd_path, 'ab' );

		if ( false === $this->zip || false === $this->cd ) {
			throw new RuntimeException( 'Cannot open the archive for writing.' );
		}

		$this->size    = (int) $size;
		$this->cd_size = (int) $cd_size;
		$this->entries = (int) $entries;
	}

	/**
	 * Closes both files.
	 *
	 * @return void
	 */
	public function close() {
		foreach ( array( $this->zip, $this->cd ) as $handle ) {
			if ( is_resource( $handle ) ) {
				fclose( $handle );
			}
		}

		$this->zip = null;
		$this->cd  = null;
	}

	/**
	 * Bytes in the part.
	 *
	 * @return int
	 */
	public function size() {
		return $this->size;
	}

	/**
	 * Bytes in the side file.
	 *
	 * @return int
	 */
	public function cd_size() {
		return $this->cd_size;
	}

	/**
	 * Complete entries.
	 *
	 * @return int
	 */
	public function entries() {
		return $this->entries;
	}

	/**
	 * Adds an empty folder.
	 *
	 * @param string $name  Name in the archive (without trailing slash).
	 * @param int    $mtime Modification time.
	 * @param int    $perms Unix permissions.
	 * @return void
	 */
	public function add_dir( $name, $mtime, $perms ) {
		$name   = rtrim( $name, '/' ) . '/';
		$offset = $this->size;

		$this->write( $this->local_header( $name, 0, $mtime, 0x0800 ) );
		$this->record( $name, 0, $mtime, 0x0800, 0, 0, 0, ( ( 040000 | $perms ) << 16 ) | 0x10, $offset );
	}

	/**
	 * Adds a file, compressed, in one go. For files small enough to be read within one step.
	 *
	 * @param string $source Absolute path of the file.
	 * @param string $name   Name in the archive.
	 * @param int    $mtime  Modification time.
	 * @param int    $perms  Unix permissions.
	 * @return bool False when the file cannot be read (nothing is left in the archive).
	 */
	public function add_deflated( $source, $name, $mtime, $perms ) {
		$in = fopen( $source, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $in ) {
			return false;
		}

		$offset  = $this->size;
		$context = hash_init( 'crc32b' );
		$deflate = deflate_init( ZLIB_ENCODING_RAW, array( 'level' => 6 ) );
		$usize   = 0;
		$csize   = 0;

		$this->write( $this->local_header( $name, 8, $mtime, 0x0808 ) );

		while ( ! feof( $in ) ) {
			$chunk = fread( $in, self::CHUNK );

			if ( false === $chunk ) {
				fclose( $in );
				$this->rollback( $offset );
				return false;
			}

			if ( '' === $chunk ) {
				continue;
			}

			hash_update( $context, $chunk );
			$usize += strlen( $chunk );
			$out    = deflate_add( $deflate, $chunk, ZLIB_NO_FLUSH );
			$csize += strlen( $out );
			$this->write( $out );
		}

		fclose( $in );

		$out    = deflate_add( $deflate, '', ZLIB_FINISH );
		$csize += strlen( $out );
		$this->write( $out );

		$this->finish_entry( $name, 8, $mtime, hexdec( hash_final( $context ) ), $csize, $usize, $perms, $offset );

		return true;
	}

	/**
	 * Adds a file without compression, possibly over several steps. For big files and for files that are
	 * already compressed (images, video, archives).
	 *
	 * @param string              $source   Absolute path of the file.
	 * @param string              $name     Name in the archive.
	 * @param int                 $mtime    Modification time.
	 * @param int                 $perms    Unix permissions.
	 * @param array<string,mixed> $progress Progress of this file: empty to start, filled when the step stops
	 *                                      before the end; give it back on the next step.
	 * @param float               $deadline Time limit (microtime).
	 * @return bool|null True when the file is complete, false when the step stopped (call again with
	 *                   $progress), null when the file cannot be read (nothing is left in the archive).
	 * @throws RuntimeException When the operation cannot continue.
	 */
	public function add_stored( $source, $name, $mtime, $perms, array &$progress, $deadline ) {
		$in = fopen( $source, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $in ) {
			if ( ! empty( $progress ) ) {
				$this->rollback( (int) $progress['hdr'] );
				$progress = array();
			}

			return null;
		}

		$retried = ! empty( $progress['retried'] );

		// The file changed while the backup was paused: start this entry again from the top, once.
		if ( ! empty( $progress ) && ! $retried && (int) filemtime( $source ) !== (int) $progress['mtime'] ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->rollback( (int) $progress['hdr'] );
			$progress = array();
			$retried  = true;
			$mtime    = (int) filemtime( $source ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		if ( empty( $progress ) ) {
			$progress = array(
				'hdr'     => $this->size,
				'read'    => 0,
				'ctx'     => serialize( hash_init( 'crc32b' ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- a PHP HashContext can only be saved this way; it never leaves the server.
				'mtime'   => $mtime,
				'retried' => $retried ? 1 : 0,
			);
			$this->write( $this->local_header( $name, 0, $mtime, 0x0808 ) );
		} else {
			fseek( $in, (int) $progress['read'] );
		}

		$context = unserialize( $progress['ctx'], array( 'allowed_classes' => array( 'HashContext' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- only HashContext is allowed, and the data was written by this plugin.

		if ( ! $context instanceof HashContext ) {
			fclose( $in );
			throw new RuntimeException( 'Cannot resume the checksum of a big file.' );
		}

		while ( ! feof( $in ) ) {
			$chunk = fread( $in, self::CHUNK );

			if ( false === $chunk ) {
				fclose( $in );
				$this->rollback( (int) $progress['hdr'] );
				$progress = array();
				return null;
			}

			if ( '' === $chunk ) {
				continue;
			}

			hash_update( $context, $chunk );
			$progress['read'] += strlen( $chunk );
			$this->write( $chunk );

			if ( microtime( true ) >= $deadline && ! feof( $in ) ) {
				$progress['ctx'] = serialize( $context ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- see above.
				fclose( $in );
				return false;
			}
		}

		fclose( $in );

		$length = (int) $progress['read'];
		$this->finish_entry( $name, 0, (int) $progress['mtime'], hexdec( hash_final( $context ) ), $length, $length, $perms, (int) $progress['hdr'] );
		$progress = array();

		return true;
	}

	/**
	 * Cuts the part back to the start of an entry that could not be completed.
	 *
	 * @param int $offset Offset of the local header of the entry.
	 * @return void
	 * @throws RuntimeException When the operation cannot continue.
	 */
	public function rollback( $offset ) {
		fclose( $this->zip );

		$handle = fopen( $this->path, 'r+b' );

		if ( false === $handle || ! ftruncate( $handle, $offset ) ) {
			throw new RuntimeException( 'Cannot remove a file that could not be read from the archive.' );
		}

		fclose( $handle );

		$this->zip  = fopen( $this->path, 'ab' );
		$this->size = (int) $offset;
	}

	/**
	 * Writes the central directory and the end record: the part becomes a valid ZIP file.
	 *
	 * @return int Size of the finished part.
	 * @throws RuntimeException When a write fails.
	 */
	public function finish() {
		$cd_offset = $this->size;

		fclose( $this->cd );
		$this->cd = null;

		$in = fopen( $this->cd_path, 'rb' );

		if ( false === $in ) {
			throw new RuntimeException( 'Cannot read the list of entries of the archive.' );
		}

		while ( ! feof( $in ) ) {
			$chunk = fread( $in, self::CHUNK );

			if ( false === $chunk ) {
				fclose( $in );
				throw new RuntimeException( 'Cannot read the list of entries of the archive.' );
			}

			$this->write( $chunk );
		}

		fclose( $in );

		$this->write( pack( 'VvvvvVVv', 0x06054b50, 0, 0, $this->entries, $this->entries, $this->cd_size, $cd_offset, 0 ) );

		fclose( $this->zip );
		$this->zip = null;

		// The side file is NOT deleted here: until the caller has saved that this part is closed, a step that
		// dies must still find it to finish the part again. The caller deletes it afterwards.
		return $this->size;
	}

	/**
	 * Appends bytes to the part.
	 *
	 * @param string $bytes Data.
	 * @return void
	 * @throws RuntimeException When the write fails (disk full).
	 */
	private function write( $bytes ) {
		$length = strlen( $bytes );

		if ( 0 === $length ) {
			return;
		}

		if ( fwrite( $this->zip, $bytes ) !== $length ) {
			throw new RuntimeException( 'Cannot write to the archive (is the disk full?).' );
		}

		$this->size += $length;
	}

	/**
	 * Writes the data descriptor and the directory record of an entry whose data was just written.
	 *
	 * @param string $name   Name.
	 * @param int    $method 0 stored, 8 deflated.
	 * @param int    $mtime  Modification time.
	 * @param int    $crc    CRC-32.
	 * @param int    $csize  Compressed size.
	 * @param int    $usize  Original size.
	 * @param int    $perms  Unix permissions.
	 * @param int    $offset Offset of the local header.
	 * @return void
	 */
	private function finish_entry( $name, $method, $mtime, $crc, $csize, $usize, $perms, $offset ) {
		$this->write( pack( 'VVVV', 0x08074b50, $crc, $csize, $usize ) );
		$this->record( $name, $method, $mtime, 0x0808, $crc, $csize, $usize, ( 0100000 | $perms ) << 16, $offset );
	}

	/**
	 * Local file header.
	 *
	 * @param string $name   Name.
	 * @param int    $method Method.
	 * @param int    $mtime  Modification time.
	 * @param int    $flags  General purpose flags.
	 * @return string
	 */
	private function local_header( $name, $method, $mtime, $flags ) {
		list( $time, $date ) = self::dos_time( $mtime );

		$extra = self::time_field( $mtime );

		return pack( 'VvvvvvVVVvv', 0x04034b50, 20, $flags, $method, $time, $date, 0, 0, 0, strlen( $name ), strlen( $extra ) ) . $name . $extra;
	}

	/**
	 * Appends the directory record of an entry to the side file.
	 *
	 * @param string $name     Name.
	 * @param int    $method   Method.
	 * @param int    $mtime    Modification time.
	 * @param int    $flags    Flags.
	 * @param int    $crc      CRC-32.
	 * @param int    $csize    Compressed size.
	 * @param int    $usize    Original size.
	 * @param int    $external External attributes.
	 * @param int    $offset   Offset of the local header.
	 * @return void
	 * @throws RuntimeException When the write fails.
	 */
	private function record( $name, $method, $mtime, $flags, $crc, $csize, $usize, $external, $offset ) {
		list( $time, $date ) = self::dos_time( $mtime );

		$extra  = self::time_field( $mtime );
		$record = pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, ( 3 << 8 ) | 20, 20, $flags, $method, $time, $date, $crc, $csize, $usize, strlen( $name ), strlen( $extra ), 0, 0, 0, $external, $offset ) . $name . $extra;

		if ( fwrite( $this->cd, $record ) !== strlen( $record ) ) {
			throw new RuntimeException( 'Cannot write the list of entries of the archive.' );
		}

		$this->cd_size += strlen( $record );
		++$this->entries;
	}

	/**
	 * The "extended timestamp" extra field (Info-ZIP, id 0x5455): the exact modification time in UTC, which
	 * extraction tools prefer to the DOS time (that carries no time zone).
	 *
	 * @param int $mtime Unix time.
	 * @return string
	 */
	private static function time_field( $mtime ) {
		return pack( 'vvCV', 0x5455, 5, 1, max( 0, min( 4294967295, (int) $mtime ) ) );
	}

	/**
	 * Converts a Unix time to the DOS time and date of the ZIP format (UTC, not before 1980).
	 *
	 * @param int $timestamp Unix time.
	 * @return array{0:int,1:int} Time, date.
	 */
	private static function dos_time( $timestamp ) {
		$parts = getdate( max( 315532800, (int) $timestamp ) );

		return array(
			( $parts['hours'] << 11 ) | ( $parts['minutes'] << 5 ) | (int) ( $parts['seconds'] / 2 ),
			( ( $parts['year'] - 1980 ) << 9 ) | ( $parts['mon'] << 5 ) | $parts['mday'],
		);
	}
}
