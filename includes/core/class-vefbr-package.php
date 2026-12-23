<?php
/**
 * A whole backup in one file.
 *
 * The package is an ordinary ZIP file whose entries are the files of the backup (manifest, database, ZIP parts),
 * stored as they are: nothing is compressed again and nothing is written to the disk, the file is built while it is
 * sent. Each entry is followed by a data descriptor, so the checksum is computed on the way and the first byte leaves
 * at once, even for a backup of several gigabytes. The size of the whole is known in advance (nothing is
 * compressed), so the browser shows a real progress and notices a cut connection. ZIP64 records are written for what
 * does not fit the classic format (an entry or an offset beyond 4 GB, more than 65,535 entries).
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- streams big files to the browser: WP_Filesystem cannot stream.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Package {

	/**
	 * Ending of the name of a package, after the common part of the names of the backup.
	 */
	const SUFFIX = '-package.zip';

	/**
	 * A 32-bit field that would hold this value or more is written as the marker below, and the real value goes into
	 * a ZIP64 record. Same for a 16-bit field.
	 */
	const LIMIT32 = 0xFFFFFFFF;
	const LIMIT16 = 0xFFFF;

	/**
	 * What readers recognise as "look in the ZIP64 record".
	 */
	const MARK32 = 0xFFFFFFFF;
	const MARK16 = 0xFFFF;

	/**
	 * Bytes read from a file at a time.
	 */
	const CHUNK = 1048576;

	/**
	 * Name of the package of a backup: the common part of the names of its files, then "-package.zip".
	 *
	 * @param array<string,mixed> $state State of the backup.
	 * @return string
	 */
	public static function file_name( array $state ) {
		foreach ( $state['files'] as $file ) {
			if ( 'manifest' === $file['kind'] && str_ends_with( (string) $file['name'], '-manifest.json' ) ) {
				return substr( (string) $file['name'], 0, -strlen( '-manifest.json' ) ) . self::SUFFIX;
			}
		}

		return sanitize_file_name( $state['id'] . self::SUFFIX );
	}

	/**
	 * Lists what goes into the package and where each part of it starts, and gives the exact size of the whole.
	 *
	 * Every file must be where the backup says it is, with the size it was verified at: nothing is announced to the
	 * browser before that is known.
	 *
	 * @param string                           $dir   Folder of the backup.
	 * @param array<int,array<string,mixed>>   $files Files of the backup, as the state lists them.
	 * @return array<string,mixed>|WP_Error entries, size, zip64.
	 */
	public static function plan( $dir, array $files ) {
		$ordered = array();

		// The manifest first: whoever reads the package from the start sees what it holds.
		foreach ( array( true, false ) as $manifest ) {
			foreach ( $files as $file ) {
				if ( ( 'manifest' === $file['kind'] ) === $manifest ) {
					$ordered[] = $file;
				}
			}
		}

		$entries = array();
		$offset  = 0;

		foreach ( $ordered as $file ) {
			$name = (string) $file['name'];
			$path = $dir . '/' . $name;

			if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,180}$/', $name ) || ! is_file( $path ) || filesize( $path ) !== (int) $file['size'] ) {
				return new WP_Error( 'vefbr_package_file', __( 'A file of this backup is missing or has changed. The backup cannot be downloaded as one file.', 'vefbackuprestore' ) );
			}

			$size  = (int) $file['size'];
			$big   = $size >= self::LIMIT32;
			$mtime = (int) filemtime( $path );

			$entries[] = array(
				'name'   => $name,
				'path'   => $path,
				'size'   => $size,
				'big'    => $big,
				'offset' => $offset,
				'mtime'  => $mtime,
				'crc'    => 0,
			);

			$offset += self::local_header_size( $name, $big ) + $size + ( $big ? 24 : 16 );
		}

		$central = 0;

		foreach ( $entries as $entry ) {
			$central += 46 + strlen( $entry['name'] ) + strlen( self::central_extra( $entry ) );
		}

		$zip64 = count( $entries ) >= self::LIMIT16 || $offset >= self::LIMIT32 || $central >= self::LIMIT32;

		return array(
			'entries'   => $entries,
			'zip64'     => $zip64,
			'cd_offset' => $offset,
			'cd_size'   => $central,
			'size'      => $offset + $central + ( $zip64 ? 76 : 0 ) + 22,
		);
	}

	/**
	 * Sends the package to the browser. Nothing is sent before the whole plan is checked (see plan()).
	 *
	 * @param array<string,mixed> $plan Result of plan().
	 * @param string              $name Name of the downloaded file.
	 * @return void
	 */
	public static function send( array $plan, $name ) {
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . $plan['size'] );
		header( 'X-Content-Type-Options: nosniff' );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a big backup takes time to send.
		}

		$entries = $plan['entries'];

		foreach ( $entries as $index => $entry ) {
			self::out( self::local_header( $entry ) );

			if ( ! self::stream_file( $entry, $crc ) ) {
				// A file that cannot be read to its end cannot be repaired from here: cutting the transfer short
				// makes the browser report a failed download, which is better than a package that looks complete.
				exit;
			}

			$entries[ $index ]['crc'] = $crc;

			self::out( $entry['big'] ? pack( 'VVPP', 0x08074b50, $crc, $entry['size'], $entry['size'] ) : pack( 'VVVV', 0x08074b50, $crc, $entry['size'], $entry['size'] ) );
		}

		foreach ( $entries as $entry ) {
			self::out( self::central_record( $entry ) );
		}

		self::out( self::end_records( $plan, count( $entries ) ) );

		exit;
	}

	/**
	 * Sends the content of one file and computes its CRC-32 on the way.
	 *
	 * @param array<string,mixed> $entry Entry of the plan.
	 * @param int|null            $crc   Receives the CRC-32.
	 * @return bool Whether the whole file was sent.
	 */
	private static function stream_file( array $entry, &$crc ) {
		$in = fopen( $entry['path'], 'rb' );

		if ( false === $in ) {
			return false;
		}

		$hash = hash_init( 'crc32b' );
		$left = $entry['size'];

		while ( $left > 0 && 0 === connection_aborted() ) {
			$data = fread( $in, (int) min( self::CHUNK, $left ) );

			if ( false === $data || '' === $data ) {
				break;
			}

			hash_update( $hash, $data );
			self::out( $data );
			$left -= strlen( $data );
		}

		fclose( $in );

		$crc = (int) unpack( 'N', hash_final( $hash, true ) )[1];

		return 0 === $left;
	}

	/**
	 * Writes bytes to the browser.
	 *
	 * @param string $bytes Binary data.
	 * @return void
	 */
	private static function out( $bytes ) {
		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- binary ZIP data.
		flush();
	}

	/**
	 * Size of the local header of an entry.
	 *
	 * @param string $name Name of the entry.
	 * @param bool   $big  Whether the entry needs ZIP64.
	 * @return int
	 */
	private static function local_header_size( $name, $big ) {
		return 30 + strlen( $name ) + ( $big ? 20 : 0 );
	}

	/**
	 * Local header of an entry: sizes and checksum are zero, they follow the data.
	 *
	 * @param array<string,mixed> $entry Entry of the plan.
	 * @return string
	 */
	private static function local_header( array $entry ) {
		$extra = $entry['big'] ? pack( 'vvPP', 0x0001, 16, 0, 0 ) : '';

		return pack( 'VvvvvvVVVvv', 0x04034b50, $entry['big'] ? 45 : 20, 0x0008, 0, self::dos_time( $entry['mtime'] ), self::dos_date( $entry['mtime'] ), 0, 0, 0, strlen( $entry['name'] ), strlen( $extra ) ) . $entry['name'] . $extra;
	}

	/**
	 * Extra field of the central record of an entry: what does not fit 32 bits.
	 *
	 * @param array<string,mixed> $entry Entry of the plan.
	 * @return string
	 */
	private static function central_extra( array $entry ) {
		$data = '';

		if ( $entry['big'] ) {
			$data .= pack( 'PP', $entry['size'], $entry['size'] );
		}

		if ( $entry['offset'] >= self::LIMIT32 ) {
			$data .= pack( 'P', $entry['offset'] );
		}

		return '' === $data ? '' : pack( 'vv', 0x0001, strlen( $data ) ) . $data;
	}

	/**
	 * Central record of an entry, once its checksum is known.
	 *
	 * @param array<string,mixed> $entry Entry of the plan, with its "crc".
	 * @return string
	 */
	private static function central_record( array $entry ) {
		$extra = self::central_extra( $entry );
		$need  = ( $entry['big'] || $entry['offset'] >= self::LIMIT32 ) ? 45 : 20;
		$size  = $entry['big'] ? self::MARK32 : $entry['size'];
		$off   = $entry['offset'] >= self::LIMIT32 ? self::MARK32 : $entry['offset'];

		return pack( 'VvvvvvvVVVvvvvvVV', 0x02014b50, ( 3 << 8 ) | $need, $need, 0x0008, 0, self::dos_time( $entry['mtime'] ), self::dos_date( $entry['mtime'] ), $entry['crc'], $size, $size, strlen( $entry['name'] ), strlen( $extra ), 0, 0, 0, 0100644 << 16, $off ) . $entry['name'] . $extra;
	}

	/**
	 * End of the central directory, with the ZIP64 records when a field does not fit.
	 *
	 * @param array<string,mixed> $plan  Result of plan().
	 * @param int                 $count Number of entries.
	 * @return string
	 */
	private static function end_records( array $plan, $count ) {
		$out = '';

		if ( $plan['zip64'] ) {
			$out .= pack( 'VPvvVVPPPP', 0x06064b50, 44, 45, 45, 0, 0, $count, $count, $plan['cd_size'], $plan['cd_offset'] );
			$out .= pack( 'VVPV', 0x07064b50, 0, $plan['cd_offset'] + $plan['cd_size'], 1 );
		}

		return $out . pack( 'VvvvvVVv', 0x06054b50, 0, 0, self::field16( $count ), self::field16( $count ), self::field32( $plan['cd_size'] ), self::field32( $plan['cd_offset'] ), 0 );
	}

	/**
	 * Value of a 32-bit field of the end record: the marker when the real value is in the ZIP64 record.
	 *
	 * @param int $value Real value.
	 * @return int
	 */
	private static function field32( $value ) {
		return $value >= self::LIMIT32 ? self::MARK32 : $value;
	}

	/**
	 * Same for a 16-bit field.
	 *
	 * @param int $value Real value.
	 * @return int
	 */
	private static function field16( $value ) {
		return $value >= self::LIMIT16 ? self::MARK16 : $value;
	}

	/**
	 * Time of a file in the DOS format of ZIP files (two-second steps).
	 *
	 * @param int $timestamp Unix time.
	 * @return int
	 */
	private static function dos_time( $timestamp ) {
		$t = max( 315532800, (int) $timestamp );

		return ( (int) gmdate( 'G', $t ) << 11 ) | ( (int) gmdate( 'i', $t ) << 5 ) | ( (int) gmdate( 's', $t ) >> 1 );
	}

	/**
	 * Date of a file in the DOS format of ZIP files (from 1980).
	 *
	 * @param int $timestamp Unix time.
	 * @return int
	 */
	private static function dos_date( $timestamp ) {
		$t = max( 315532800, (int) $timestamp );

		return ( ( (int) gmdate( 'Y', $t ) - 1980 ) << 9 ) | ( (int) gmdate( 'n', $t ) << 5 ) | (int) gmdate( 'j', $t );
	}
}
