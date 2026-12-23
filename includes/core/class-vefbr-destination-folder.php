<?php
/**
 * A destination that keeps one folder per backup on a file server (WebDAV, SFTP).
 *
 * The folder of a backup holds the pieces of the backup and, written last, a small file that says "this folder
 * is a complete backup of this site": the retention counts only the complete folders of this site and never
 * touches anything else in the folder the webmaster chose. Old backups are deleted; a server may keep a trash
 * of its own.
 *
 * The subclasses only know how to talk to their protocol (create a folder, send a file in steps, read and write
 * a small file, list and delete folders). The order of the pieces, the marker, the retention and the progress
 * are the same for all of them.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

abstract class VEFBR_Destination_Folder implements VEFBR_Destination {

	/**
	 * Name of the file that marks a folder as a complete backup.
	 */
	const MARKER = 'vefbr-backup.json';

	/**
	 * Creates a folder inside the folder chosen by the webmaster. Does nothing when it already exists.
	 *
	 * @param string $name Name of the folder.
	 * @return true|WP_Error
	 */
	abstract protected function make_folder( $name );

	/**
	 * Sends one file, as far as the time allows, and checks that the server holds the whole of it.
	 *
	 * @param array<string,mixed> $up       Progress of this file (empty to start); updated in place.
	 * @param string              $path     Absolute path of the local file.
	 * @param string              $name     Name of the file (for the messages).
	 * @param int                 $size     Size of the local file.
	 * @param string              $remote   Path of the file inside the folder chosen by the webmaster.
	 * @param float               $deadline Time limit (microtime).
	 * @return bool|WP_Error True when the file is on the server and verified, false to be called again.
	 */
	abstract protected function send_file( array &$up, $path, $name, $size, $remote, $deadline );

	/**
	 * Writes a small text file.
	 *
	 * @param string $remote  Path inside the folder chosen by the webmaster.
	 * @param string $content Content.
	 * @return true|WP_Error
	 */
	abstract protected function write_text( $remote, $content );

	/**
	 * Reads a small text file.
	 *
	 * @param string $remote Path inside the folder chosen by the webmaster.
	 * @return string|null|WP_Error Null when the file does not exist.
	 */
	abstract protected function read_text( $remote );

	/**
	 * Names of the folders directly inside the folder chosen by the webmaster.
	 *
	 * @return array<int,string>|WP_Error
	 */
	abstract protected function list_folders();

	/**
	 * Deletes a folder and what it holds.
	 *
	 * @param string $name Name of the folder, inside the folder chosen by the webmaster.
	 * @return true|WP_Error
	 */
	abstract protected function delete_folder( $name );

	/**
	 * Sends the pieces of a backup.
	 *
	 * @param array<string,mixed> $state    State of the backup.
	 * @param array<string,mixed> $progress Progress of this destination.
	 * @param string              $dir      Folder of the backup on the server.
	 * @param float               $deadline Time limit.
	 * @return bool|WP_Error
	 */
	public function send( array $state, array &$progress, $dir, $deadline ) {
		if ( empty( $progress['folder'] ) ) {
			$folder = VEFBR_Paths::file_stem( $state['id'] );
			$made   = $this->make_folder( $folder );

			if ( is_wp_error( $made ) ) {
				return $made;
			}

			$progress['folder'] = $folder;
			$progress['i']      = 0;
			$progress['up']     = array();
			$progress['sent']   = array();
		}

		$pieces = self::ordered_pieces( $state['files'] );
		$total  = count( $pieces );

		while ( (int) $progress['i'] < $total ) {
			$piece = $pieces[ (int) $progress['i'] ];
			$name  = (string) $piece['name'];

			if ( (int) $piece['size'] <= 0 ) {
				++$progress['i'];
				continue;
			}

			if ( microtime( true ) >= $deadline ) {
				$progress['bytes'] = self::bytes_sent( $pieces, $progress );

				return false;
			}

			$result = $this->send_file( $progress['up'], $dir . '/' . $name, $name, (int) $piece['size'], $progress['folder'] . '/' . $name, $deadline );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( false === $result ) {
				$progress['bytes'] = self::bytes_sent( $pieces, $progress );

				return false;
			}

			$progress['sent'][ $name ] = (int) $piece['size'];
			$progress['up']            = array();
			++$progress['i'];
		}

		// The folder is complete only now: the retention counts the folders that carry this file.
		$marked = $this->write_text(
			$progress['folder'] . '/' . self::MARKER,
			(string) wp_json_encode(
				array(
					'vefbr'   => 1,
					'site'    => VEFBR_Context::site_key(),
					'host'    => VEFBR_Context::site_label(),
					'set'     => $state['id'],
					'scope'   => $state['scope'],
					'tier'    => VEFBR_Retention::tier_of( $state ),
					'done'    => 1,
					'created' => time(),
				)
			)
		);

		if ( is_wp_error( $marked ) ) {
			return $marked;
		}

		$progress['bytes'] = self::bytes_sent( $pieces, $progress );

		return true;
	}

	/**
	 * Deletes the oldest backup folders of this site.
	 *
	 * @param array<string,mixed> $state State of the backup that just finished.
	 * @param int                 $keep  Complete backups to keep for each kind, in the level of this backup.
	 * @return true|WP_Error
	 */
	public function apply_retention( array $state, $keep ) {
		$names = $this->list_folders();

		if ( is_wp_error( $names ) ) {
			return $names;
		}

		$by_scope = array();
		$stale    = array();
		$limit    = gmdate( 'Ymd-His', time() - 3 * DAY_IN_SECONDS );

		foreach ( $names as $name ) {
			if ( ! self::is_backup_folder( $name ) ) {
				continue;
			}

			$set = VEFBR_Paths::id_in_name( $name );

			if ( ! VEFBR_Paths::valid_id( $set ) || $set === $state['id'] ) {
				continue;
			}

			$marker = $this->read_text( $name . '/' . self::MARKER );
			$info   = is_string( $marker ) ? json_decode( $marker, true ) : null;

			if ( is_array( $info ) && 1 === (int) ( $info['vefbr'] ?? 0 ) && VEFBR_Context::site_key() === ( $info['site'] ?? '' ) && ! empty( $info['done'] ) ) {
				$by_scope[ VEFBR_Retention::pool( VEFBR_Retention::tier_of( $info ), (string) ( $info['scope'] ?? 'full' ) ) ][ $set ] = $name;
			} elseif ( null === $marker && VEFBR_Paths::starts_with_site( $name ) && strcmp( $set, $limit ) < 0 ) {
				// An upload of this site that never finished and is older than three days.
				$stale[] = $name;
			}
		}

		$error = null;

		foreach ( VEFBR_Retention::expired( $by_scope, $state, $keep ) as $name ) {
			$deleted = $this->delete_folder( $name );

			if ( is_wp_error( $deleted ) ) {
				$error = $deleted;
			}
		}

		foreach ( $stale as $name ) {
			$this->delete_folder( $name );
		}

		return null === $error ? true : $error;
	}

	/**
	 * No address opens the folder of a backup in a browser.
	 *
	 * @param array<string,mixed> $progress Progress of this destination.
	 * @return string
	 */
	public function link( array $progress ) {
		return '';
	}

	/**
	 * Whether a name looks like the folder of a backup made by this plugin: the only folders this plugin deletes.
	 *
	 * @param string $name Folder name.
	 * @return bool
	 */
	protected static function is_backup_folder( $name ) {
		return VEFBR_Paths::is_stem( $name );
	}

	/**
	 * The pieces in the order they are sent: the manifest comes last.
	 *
	 * @param array<int,array<string,mixed>> $files Pieces.
	 * @return array<int,array<string,mixed>>
	 */
	private static function ordered_pieces( array $files ) {
		$others   = array();
		$manifest = array();

		foreach ( $files as $file ) {
			if ( 'manifest' === $file['kind'] ) {
				$manifest[] = $file;
			} else {
				$others[] = $file;
			}
		}

		return array_merge( $others, $manifest );
	}

	/**
	 * Bytes sent so far (complete pieces plus the current one).
	 *
	 * @param array<int,array<string,mixed>> $pieces   Pieces in sending order.
	 * @param array<string,mixed>            $progress Progress.
	 * @return int
	 */
	private static function bytes_sent( array $pieces, array $progress ) {
		$bytes = 0;

		foreach ( $pieces as $i => $piece ) {
			if ( $i < (int) $progress['i'] ) {
				$bytes += (int) $piece['size'];
			}
		}

		return $bytes + (int) ( $progress['up']['offset'] ?? 0 );
	}
}
