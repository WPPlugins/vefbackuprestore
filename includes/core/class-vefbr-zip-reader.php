<?php
/**
 * A small, strict ZIP reader for the archives written by VEFBR_Zip_Writer.
 *
 * It reads the central directory (the list of entries) a few records at a time and copies one entry to a file in
 * chunks, checking the CRC-32 and the size. It supports the two methods the writer uses (stored and deflated) and
 * nothing else: no encryption, no ZIP64, no multi-disk archives. An entry that does not fit these limits is
 * reported, never guessed.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- streaming reader with offsets: WP_Filesystem cannot seek.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are plain text for the journal; they are escaped where they are displayed.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Zip_Reader {

	/**
	 * Bytes copied at a time.
	 */
	const CHUNK = 524288;

	/**
	 * Largest size an entry may declare once unpacked (guards against a damaged or hostile archive).
	 */
	const MAX_ENTRY = 8589934592;

	/**
	 * Locates the central directory.
	 *
	 * @param resource $handle Archive, opened for reading.
	 * @param int      $size   Size of the archive.
	 * @return array{offset:int,size:int,entries:int}
	 * @throws RuntimeException When the end of the archive is missing or uses a feature that is not supported.
	 */
	public static function directory( $handle, $size ) {
		$read = (int) min( $size, 65557 );

		fseek( $handle, $size - $read );

		$tail = (string) fread( $handle, $read );
		$pos  = strrpos( $tail, "PK\x05\x06" );

		if ( false === $pos || strlen( $tail ) - $pos < 22 ) {
			throw new RuntimeException( 'The end of the ZIP archive is missing.' );
		}

		$end = unpack( 'Vsig/vdisk/vcd_disk/ventries_disk/ventries/Vcd_size/Vcd_offset/vcomment', substr( $tail, $pos, 22 ) );

		if ( 0 !== $end['disk'] || 0 !== $end['cd_disk'] || 0xFFFF === $end['entries'] || 0xFFFFFFFF === $end['cd_offset'] ) {
			throw new RuntimeException( 'This ZIP archive uses a feature that is not supported (ZIP64 or several disks).' );
		}

		if ( $end['cd_offset'] + $end['cd_size'] > $size ) {
			throw new RuntimeException( 'The list of entries of the ZIP archive is outside the file.' );
		}

		return array(
			'offset'  => (int) $end['cd_offset'],
			'size'    => (int) $end['cd_size'],
			'entries' => (int) $end['entries'],
		);
	}

	/**
	 * Reads entries of the central directory.
	 *
	 * @param resource $handle Archive.
	 * @param int      $offset Where to read (an entry boundary inside the directory).
	 * @param int      $end    End of the directory.
	 * @param int      $max    Most entries to return.
	 * @return array{entries:array<int,array<string,mixed>>,next:int}
	 * @throws RuntimeException When a record is damaged.
	 */
	public static function records( $handle, $offset, $end, $max ) {
		$entries = array();
		$want    = 65536;
		$count   = 0;

		while ( $offset < $end && $count < $max ) {
			fseek( $handle, $offset );

			$buffer = (string) fread( $handle, (int) min( $want, $end - $offset ) );
			$pos    = 0;
			$length = strlen( $buffer );

			while ( $count < $max && $pos + 46 <= $length ) {
				$head = unpack( 'Vsig/vmade/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen/vclen/vdisk/viattr/Vexattr/Voffset', substr( $buffer, $pos, 46 ) );

				if ( 0x02014b50 !== $head['sig'] ) {
					throw new RuntimeException( 'A record of the ZIP directory is damaged.' );
				}

				$total = 46 + $head['nlen'] + $head['elen'] + $head['clen'];

				if ( $pos + $total > $length ) {
					break;
				}

				$name  = substr( $buffer, $pos + 46, $head['nlen'] );
				$extra = substr( $buffer, $pos + 46 + $head['nlen'], $head['elen'] );

				$entries[] = array(
					'name'    => $name,
					'method'  => (int) $head['method'],
					'flags'   => (int) $head['flags'],
					'crc'     => (int) $head['crc'],
					'csize'   => (int) $head['csize'],
					'usize'   => (int) $head['usize'],
					'offset'  => (int) $head['offset'],
					'mtime'   => self::mtime( $extra, (int) $head['date'], (int) $head['time'] ),
					'perms'   => ( (int) $head['exattr'] >> 16 ) & 0777,
					'is_dir'  => '/' === substr( $name, -1 ),
					'unix'    => 3 === ( (int) $head['made'] >> 8 ),
					'encrypt' => 0 !== ( (int) $head['flags'] & 1 ),
				);

				$pos += $total;
			}

			if ( $pos > 0 ) {
				$offset += $pos;
				continue;
			}

			if ( $want >= 4194304 || $length < $want ) {
				throw new RuntimeException( 'A record of the ZIP directory is damaged or too large.' );
			}

			$want *= 4; // One record is larger than the buffer: read more.
		}

		return array(
			'entries' => $entries,
			'next'    => $offset,
		);
	}

	/**
	 * Modification time of an entry: the exact UTC time of the extra field when there is one, else the DOS time.
	 *
	 * @param string $extra Extra field.
	 * @param int    $date  DOS date.
	 * @param int    $time  DOS time.
	 * @return int
	 */
	private static function mtime( $extra, $date, $time ) {
		$pos    = 0;
		$length = strlen( $extra );

		while ( $pos + 4 <= $length ) {
			$field = unpack( 'vid/vlen', substr( $extra, $pos, 4 ) );

			if ( 0x5455 === $field['id'] && $field['len'] >= 5 ) {
				$flag = ord( $extra[ $pos + 4 ] );

				if ( ( $flag & 1 ) && $pos + 9 <= $length ) {
					$stamp = unpack( 'V', substr( $extra, $pos + 5, 4 ) );

					return (int) $stamp[1];
				}
			}

			$pos += 4 + $field['len'];
		}

		$year = ( ( $date >> 9 ) & 0x7F ) + 1980;

		return (int) gmmktime( ( $time >> 11 ) & 0x1F, ( $time >> 5 ) & 0x3F, ( $time & 0x1F ) * 2, max( 1, ( $date >> 5 ) & 0x0F ), max( 1, $date & 0x1F ), $year );
	}

	/**
	 * Copies the content of an entry to a file, checking size and CRC-32.
	 *
	 * A stored entry can be copied over several steps (the position and the CRC context are kept in $progress);
	 * a deflated entry is always copied from its start.
	 *
	 * @param resource            $handle   Archive.
	 * @param array<string,mixed> $entry    Entry (see records()).
	 * @param resource            $out      Destination, positioned where the previous step stopped.
	 * @param array<string,mixed> $progress "written" (bytes of the entry already copied) and "ctx" (serialized CRC context); updated.
	 * @param float               $deadline Time limit.
	 * @return bool True when the entry is complete and verified.
	 * @throws RuntimeException When the entry is damaged, too large or not supported.
	 */
	public static function copy( $handle, array $entry, $out, array &$progress, $deadline ) {
		if ( $entry['encrypt'] || ! in_array( $entry['method'], array( 0, 8 ), true ) ) {
			throw new RuntimeException( 'This entry is encrypted or uses a compression method that is not supported.' );
		}

		if ( $entry['usize'] > self::MAX_ENTRY ) {
			throw new RuntimeException( 'This entry declares a size that is not plausible.' );
		}

		fseek( $handle, $entry['offset'] );

		$local = unpack( 'Vsig/vneed/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnlen/velen', (string) fread( $handle, 30 ) );

		if ( ! is_array( $local ) || 0x04034b50 !== $local['sig'] ) {
			throw new RuntimeException( 'A local header of the ZIP archive is damaged.' );
		}

		$start = $entry['offset'] + 30 + $local['nlen'] + $local['elen'];

		if ( 0 === $entry['method'] ) {
			$resume = (int) $progress['written'];
			$ctx    = '' === $progress['ctx'] ? hash_init( 'crc32b' ) : unserialize( base64_decode( $progress['ctx'] ), array( 'allowed_classes' => array( 'HashContext' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- a HashContext saved by this plugin between two steps.

			fseek( $handle, $start + $resume );

			while ( $resume < $entry['csize'] && ( $resume === $progress['written'] || microtime( true ) < $deadline ) ) {
				$data = fread( $handle, (int) min( self::CHUNK, $entry['csize'] - $resume ) );

				if ( false === $data || '' === $data ) {
					throw new RuntimeException( 'The ZIP archive ends before the end of an entry.' );
				}

				if ( strlen( $data ) !== fwrite( $out, $data ) ) {
					throw new RuntimeException( 'Cannot write the file (is the disk full?).' );
				}

				hash_update( $ctx, $data );
				$resume += strlen( $data );
			}

			$progress['written'] = $resume;
			$progress['ctx']     = base64_encode( serialize( $ctx ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize, WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- keeps the CRC context between two steps.

			if ( $resume < $entry['csize'] ) {
				return false;
			}

			self::check( hash_final( $ctx ), $entry, $resume );

			return true;
		}

		// Deflated: always from the start.
		$inflate = inflate_init( ZLIB_ENCODING_RAW );
		$ctx     = hash_init( 'crc32b' );
		$read    = 0;
		$total   = 0;

		fseek( $handle, $start );

		while ( $read < $entry['csize'] ) {
			$data = fread( $handle, (int) min( self::CHUNK, $entry['csize'] - $read ) );

			if ( false === $data || '' === $data ) {
				throw new RuntimeException( 'The ZIP archive ends before the end of an entry.' );
			}

			$read += strlen( $data );
			$text  = false === $inflate ? false : @inflate_add( $inflate, $data, ZLIB_NO_FLUSH ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a damaged stream is reported below.

			if ( false === $text ) {
				throw new RuntimeException( 'An entry of the ZIP archive cannot be decompressed.' );
			}

			$total += strlen( $text );

			if ( $total > $entry['usize'] ) {
				throw new RuntimeException( 'An entry of the ZIP archive is larger than it declares.' );
			}

			if ( '' !== $text ) {
				hash_update( $ctx, $text );

				if ( strlen( $text ) !== fwrite( $out, $text ) ) {
					throw new RuntimeException( 'Cannot write the file (is the disk full?).' );
				}
			}
		}

		self::check( hash_final( $ctx ), $entry, $total );

		return true;
	}

	/**
	 * Compares the CRC-32 and the size read with those of the directory.
	 *
	 * @param string              $crc   CRC-32 as hexadecimal text.
	 * @param array<string,mixed> $entry Entry.
	 * @param int                 $size  Bytes of content.
	 * @return void
	 * @throws RuntimeException When they differ.
	 */
	private static function check( $crc, array $entry, $size ) {
		if ( $size !== $entry['usize'] || sprintf( '%08x', $entry['crc'] ) !== $crc ) {
			throw new RuntimeException( 'An entry of the ZIP archive does not match its checksum.' );
		}
	}
}
