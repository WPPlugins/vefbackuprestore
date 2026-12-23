<?php
/**
 * Writes the files of the lists into ZIP parts, in resumable steps.
 *
 * For every group (core, plugins, themes, uploads, others) the archiver reads the list made by the scanner
 * line by line and appends each file to the current part. A part is closed when it reaches the size chosen in
 * the settings (or 60,000 entries, the limit of the ZIP format without extension) and the next one starts.
 * The position in the list moves forward only when an entry is complete, so after any interruption the step
 * simply starts again from the last complete entry.
 *
 * Small files are compressed; files that are already compressed (images, video, archives...) and big files
 * are stored, which keeps a step short on a slow host.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads the list files with an offset: WP_Filesystem cannot seek.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Archiver {

	/**
	 * Files bigger than this are stored instead of compressed (they may take several steps).
	 */
	const DEFLATE_MAX = 33554432;

	/**
	 * Entries per part (the ZIP format without extension holds 65,535).
	 */
	const MAX_ENTRIES = 60000;

	/**
	 * Warnings written to the journal per backup for unreadable files (the count keeps going).
	 */
	const MAX_WARNINGS = 25;

	/**
	 * Extensions of files that do not shrink when compressed.
	 */
	const STORED_EXTENSIONS = array( 'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'mp3', 'm4a', 'aac', 'ogg', 'oga', 'flac', 'opus', 'mp4', 'm4v', 'mov', 'webm', 'mkv', 'avi', 'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'woff', 'woff2', 'pdf', 'docx', 'xlsx', 'pptx', 'odt', 'ods' );

	/**
	 * Identifier of the backup.
	 *
	 * @var string
	 */
	private $id;

	/**
	 * Folder of the backup.
	 *
	 * @var string
	 */
	private $dir;

	/**
	 * Start of the names of the parts: host and identifier.
	 *
	 * @var string
	 */
	private $stem;

	/**
	 * Constructor.
	 *
	 * @param string $id Backup identifier.
	 */
	public function __construct( $id ) {
		$this->id   = $id;
		$this->dir  = VEFBR_Paths::set_dir( $id );
		$this->stem = VEFBR_Paths::file_stem( $id );
	}

	/**
	 * The state of an archive that has not started.
	 *
	 * @param array<int,string> $groups Groups to archive, in order.
	 * @return array<string,mixed>
	 */
	public static function initial_state( array $groups ) {
		return array(
			'groups'  => array_values( $groups ),
			'gi'      => 0,
			'pos'     => 0,
			'n'       => 0,
			'part'    => array(),
			'prog'    => array(),
			'skipped' => 0,
			'count'   => 0,
			'bytes'   => 0,
		);
	}

	/**
	 * Runs one step.
	 *
	 * @param array<string,mixed> $archive    Archive state, updated in place.
	 * @param array<string,mixed> $scan       Scan state (for the roots).
	 * @param array<int,array>    $files      List of the pieces of the backup, completed with each closed part.
	 * @param int                 $part_bytes Size at which a part is closed.
	 * @param float               $deadline   Time limit (microtime).
	 * @return bool True when every group is archived.
	 * @throws RuntimeException On a write error.
	 */
	public function step( array &$archive, array $scan, array &$files, $part_bytes, $deadline ) {
		$roots = array();

		foreach ( $scan['roots'] as $root ) {
			$roots[ $root['k'] ] = $root['p'];
		}

		$writer = null;

		// Side files of parts closed by an earlier step, whose closing is now safely recorded.
		foreach ( (array) ( $archive['trash'] ?? array() ) as $leftover ) {
			if ( is_file( $this->dir . '/' . basename( $leftover ) ) ) {
				unlink( $this->dir . '/' . basename( $leftover ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- side file of a closed part.
			}
		}

		$archive['trash'] = array();

		try {
			$group_count = count( $archive['groups'] );

			while ( $archive['gi'] < $group_count ) {
				$group = $archive['groups'][ $archive['gi'] ];
				$list  = $this->dir . '/list-' . $group . '.lst';

				if ( ! is_file( $list ) || 0 === (int) filesize( $list ) ) {
					$this->next_group( $archive );
					continue;
				}

				$in = fopen( $list, 'rb' );

				if ( false === $in ) {
					throw new RuntimeException( 'Cannot read the list of files (' . $group . ').' );
				}

				fseek( $in, (int) $archive['pos'] );

				$stopped = false;

				while ( true ) {
					$line = fgets( $in );

					if ( false === $line ) {
						break;
					}

					$fields = explode( "\t", rtrim( $line, "\n" ), 6 );

					if ( 6 !== count( $fields ) || ! isset( $roots[ $fields[4] ] ) ) {
						$archive['pos'] += strlen( $line );
						continue;
					}

					list( $type, $size, $mtime, $perms, $key, $rel ) = $fields;

					$size  = (int) $size;
					$perms = octdec( $perms );

					// Close the part when this entry would not fit, then start the next one.
					if ( empty( $archive['prog'] ) && ! empty( $archive['part'] ) && ( $archive['part']['entries'] >= self::MAX_ENTRIES || ( $archive['part']['entries'] > 0 && $archive['part']['size'] + $size + 1024 > $part_bytes ) ) ) {
						$writer = $this->ensure_writer( $archive, $writer );
						$this->close_part( $archive, $writer, $group, $files );
						$writer = null;
					}

					$writer = $this->ensure_writer( $archive, $writer, $group );
					$name   = 'abs' === $key ? $rel : '__external__/' . $key . '/' . $rel;

					if ( 'D' === $type ) {
						$writer->add_dir( $name, (int) $mtime, $perms );
						$result = true;
					} else {
						$source = $roots[ $key ] . '/' . $rel;
						$result = $this->add_file( $writer, $archive, $source, $name, $size, (int) $mtime, $perms, $deadline );
					}

					if ( false === $result ) {
						// A big file is not finished: keep the progress and stop here.
						$stopped = true;
						break;
					}

					$archive['pos'] += strlen( $line );
					$this->sync_part( $archive, $writer );

					if ( microtime( true ) >= $deadline ) {
						$stopped = true;
						break;
					}
				}

				fclose( $in );

				if ( $stopped ) {
					$this->sync_part( $archive, $writer );
					$writer->close();
					return false;
				}

				// The list is finished: close the last part of the group.
				if ( ! empty( $archive['part'] ) ) {
					$writer = $this->ensure_writer( $archive, $writer, $group );
					$this->close_part( $archive, $writer, $group, $files );
					$writer = null;
				}

				$this->next_group( $archive );
			}
		} catch ( RuntimeException $e ) {
			if ( null !== $writer ) {
				$writer->close();
			}

			throw $e;
		}

		return true;
	}

	/**
	 * Moves to the next group.
	 *
	 * @param array<string,mixed> $archive Archive state.
	 * @return void
	 */
	private function next_group( array &$archive ) {
		++$archive['gi'];
		$archive['pos']  = 0;
		$archive['n']    = 0;
		$archive['part'] = array();
		$archive['prog'] = array();
	}

	/**
	 * The writer of the current part, opened (and the part created when none is open).
	 *
	 * @param array<string,mixed>   $archive Archive state.
	 * @param VEFBR_Zip_Writer|null $writer  Writer already open, if any.
	 * @param string                $group   Group being archived.
	 * @return VEFBR_Zip_Writer
	 */
	private function ensure_writer( array &$archive, $writer, $group = '' ) {
		if ( null !== $writer ) {
			return $writer;
		}

		if ( empty( $archive['part'] ) ) {
			++$archive['n'];
			$archive['part'] = array(
				'name'    => sprintf( '%s-%s-%03d.zip', $this->stem, $group, $archive['n'] ),
				'size'    => 0,
				'cd'      => 0,
				'entries' => 0,
				'bytes'   => 0,
			);
		}

		$part   = $archive['part'];
		$writer = new VEFBR_Zip_Writer( $this->dir . '/' . $part['name'], $this->dir . '/' . $part['name'] . '.cd' );
		$writer->open( (int) $part['size'], (int) $part['cd'], (int) $part['entries'] );

		return $writer;
	}

	/**
	 * Copies the position of the writer into the state.
	 *
	 * @param array<string,mixed>   $archive Archive state.
	 * @param VEFBR_Zip_Writer|null $writer  Writer.
	 * @return void
	 */
	private function sync_part( array &$archive, $writer ) {
		if ( null === $writer || empty( $archive['part'] ) ) {
			return;
		}

		$archive['part']['size']    = $writer->size();
		$archive['part']['cd']      = $writer->cd_size();
		$archive['part']['entries'] = $writer->entries();
	}

	/**
	 * Finishes the current part and records it in the list of the pieces of the backup.
	 *
	 * @param array<string,mixed> $archive Archive state.
	 * @param VEFBR_Zip_Writer    $writer  Open writer.
	 * @param string              $group   Group.
	 * @param array<int,array>    $files   Pieces of the backup.
	 * @return void
	 */
	private function close_part( array &$archive, VEFBR_Zip_Writer $writer, $group, array &$files ) {
		$entries = $writer->entries();
		$size    = $writer->finish();

		$files[] = array(
			'name'    => $archive['part']['name'],
			'kind'    => 'files',
			'group'   => $group,
			'size'    => $size,
			'entries' => $entries,
		);

		$archive['trash'][] = $archive['part']['name'] . '.cd';
		$archive['part']    = array();
	}

	/**
	 * Adds one file to the part.
	 *
	 * @param VEFBR_Zip_Writer    $writer   Writer.
	 * @param array<string,mixed> $archive  Archive state.
	 * @param string              $source   Absolute path of the file.
	 * @param string              $name     Name in the archive.
	 * @param int                 $size     Size read by the scan.
	 * @param int                 $mtime    Modification time.
	 * @param int                 $perms    Permissions.
	 * @param float               $deadline Time limit.
	 * @return bool False only when a big file stopped before its end (call again).
	 */
	private function add_file( VEFBR_Zip_Writer $writer, array &$archive, $source, $name, $size, $mtime, $perms, $deadline ) {
		$extension = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$store     = $size > self::DEFLATE_MAX || in_array( $extension, self::STORED_EXTENSIONS, true );

		if ( $store ) {
			// True when complete, false when the step stopped inside the file, null when unreadable.
			$result = $writer->add_stored( $source, $name, $mtime, $perms, $archive['prog'], $deadline );
		} else {
			$result = $writer->add_deflated( $source, $name, $mtime, $perms ) ? true : null;
		}

		if ( null === $result ) {
			// Unreadable (deleted since the scan, permission denied): the backup goes on without it.
			++$archive['skipped'];

			if ( $archive['skipped'] <= self::MAX_WARNINGS ) {
				VEFBR_Log::add( $this->id, 'warning', 'File skipped (cannot be read): ' . $name );
			}

			return true;
		}

		if ( true === $result ) {
			++$archive['count'];
			$archive['bytes'] += $size;
		}

		return $result;
	}
}
