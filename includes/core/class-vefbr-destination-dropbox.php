<?php
/**
 * The Dropbox destination: one sub-folder per backup, inside the app folder (Apps / VEFbackupRestore).
 *
 * The sub-folder holds a small file, written last, that says "this folder is a complete backup of this site":
 * the retention counts only the complete folders of this site and never touches anything else. Old backups are
 * deleted from the app folder; Dropbox keeps them in its deleted files for 30 days.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Destination_Dropbox implements VEFBR_Destination {

	/**
	 * Name of the file that marks a folder as a complete backup.
	 */
	const MARKER = 'vefbr-backup.json';

	/**
	 * Identifier.
	 *
	 * @return string
	 */
	public function id() {
		return 'dropbox';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Dropbox', 'vefbackuprestore' );
	}

	/**
	 * Whether backups are sent to Dropbox: switched on and connected.
	 *
	 * @return bool
	 */
	public function is_ready() {
		return (bool) VEFBR_Settings::get( 'dropbox_enabled' )
			&& VEFBR_Dropbox_Client::is_connected()
			&& ! VEFBR_Dropbox_Client::needs_reconnect();
	}

	/**
	 * Where the backups go.
	 *
	 * @return string
	 */
	public function describe() {
		return sprintf(
			/* translators: %s: name of the app folder */
			__( 'Dropbox: Apps / %s', 'vefbackuprestore' ),
			VEFBR_Dropbox_Client::APP_FOLDER
		);
	}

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
			$folder = '/' . VEFBR_Paths::file_stem( $state['id'] );
			$made   = VEFBR_Dropbox_Client::make_folder( $folder );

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

			$result = VEFBR_Dropbox_Uploader::step( $progress['up'], $dir . '/' . $name, $name, (int) $piece['size'], $progress['folder'] . '/' . $name, $deadline );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			if ( false === $result ) {
				$progress['bytes'] = $this->bytes_sent( $pieces, $progress );

				return false;
			}

			$progress['sent'][ $name ] = (string) ( $progress['up']['remote'] ?? '' );
			$progress['up']            = array();
			++$progress['i'];
		}

		// The folder is complete only now: the retention counts the folders that carry this file.
		$marked = VEFBR_Dropbox_Client::write_small(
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

		$progress['bytes'] = $this->bytes_sent( $pieces, $progress );

		return true;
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
	private function bytes_sent( array $pieces, array $progress ) {
		$bytes = 0;

		foreach ( $pieces as $i => $piece ) {
			if ( $i < (int) $progress['i'] ) {
				$bytes += (int) $piece['size'];
			}
		}

		return $bytes + (int) ( $progress['up']['offset'] ?? 0 );
	}

	/**
	 * Deletes the oldest backup folders of this site.
	 *
	 * @param array<string,mixed> $state State of the backup that just finished.
	 * @param int                 $keep  Complete backups to keep for each kind.
	 * @return true|WP_Error
	 */
	public function apply_retention( array $state, $keep ) {
		$entries = VEFBR_Dropbox_Client::list_folder( '' );

		if ( is_wp_error( $entries ) ) {
			return $entries;
		}

		$by_scope = array();
		$stale    = array();
		$limit    = gmdate( 'Ymd-His', time() - 3 * DAY_IN_SECONDS );

		foreach ( $entries as $entry ) {
			if ( 'folder' !== ( $entry['.tag'] ?? '' ) || empty( $entry['name'] ) || empty( $entry['path_display'] ) ) {
				continue;
			}

			if ( ! VEFBR_Paths::is_stem( (string) $entry['name'] ) ) {
				continue;
			}

			$set = VEFBR_Paths::id_in_name( (string) $entry['name'] );

			if ( ! VEFBR_Paths::valid_id( $set ) || $set === $state['id'] ) {
				continue;
			}

			$path   = (string) $entry['path_display'];
			$marker = VEFBR_Dropbox_Client::read_small( $path . '/' . self::MARKER );
			$info   = is_wp_error( $marker ) ? null : json_decode( $marker, true );

			if ( is_array( $info ) && 1 === (int) ( $info['vefbr'] ?? 0 ) && VEFBR_Context::site_key() === ( $info['site'] ?? '' ) && ! empty( $info['done'] ) ) {
				$by_scope[ VEFBR_Retention::pool( VEFBR_Retention::tier_of( $info ), (string) ( $info['scope'] ?? 'full' ) ) ][ $set ] = $path;
			} elseif ( is_wp_error( $marker ) && VEFBR_Dropbox_Client::is_not_found( $marker ) && VEFBR_Paths::starts_with_site( (string) $entry['name'] ) && strcmp( $set, $limit ) < 0 ) {
				// An upload of this site that never finished and is older than three days.
				$stale[] = $path;
			}
		}

		$error = null;

		foreach ( VEFBR_Retention::expired( $by_scope, $state, $keep ) as $path ) {
			$deleted = VEFBR_Dropbox_Client::delete( $path );

			if ( is_wp_error( $deleted ) ) {
				$error = $deleted;
			}
		}

		foreach ( $stale as $path ) {
			VEFBR_Dropbox_Client::delete( $path );
		}

		return null === $error ? true : $error;
	}

	/**
	 * Link to the folder of a backup on Dropbox.
	 *
	 * @param array<string,mixed> $progress Progress of this destination.
	 * @return string
	 */
	public function link( array $progress ) {
		if ( empty( $progress['folder'] ) ) {
			return '';
		}

		return 'https://www.dropbox.com/home/Apps/' . rawurlencode( VEFBR_Dropbox_Client::APP_FOLDER ) . '/' . rawurlencode( ltrim( (string) $progress['folder'], '/' ) );
	}
}
