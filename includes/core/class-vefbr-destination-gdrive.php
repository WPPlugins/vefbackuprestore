<?php
/**
 * The Google Drive destination: one sub-folder per backup, inside the folder the webmaster chose.
 *
 * The sub-folder carries private properties (this plugin, this site, the kind of backup, "complete") so the
 * retention recognises its own folders and never touches anything else in the chosen folder. Old backups go
 * to the Drive trash, not to oblivion.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Destination_GDrive implements VEFBR_Destination {

	/**
	 * Identifier.
	 *
	 * @return string
	 */
	public function id() {
		return 'gdrive';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'Google Drive', 'vefbackuprestore' );
	}

	/**
	 * Whether backups are sent to Google Drive: switched on, connected, folder chosen.
	 *
	 * @return bool
	 */
	public function is_ready() {
		$data = VEFBR_Google_Client::data();

		return (bool) VEFBR_Settings::get( 'gdrive_enabled' )
			&& VEFBR_Google_Client::is_connected()
			&& ! VEFBR_Google_Client::needs_reconnect()
			&& ! empty( $data['folder_id'] );
	}

	/**
	 * Where the backups go.
	 *
	 * @return string
	 */
	public function describe() {
		$data = VEFBR_Google_Client::data();

		if ( empty( $data['folder_id'] ) ) {
			return __( 'Google Drive (no folder chosen)', 'vefbackuprestore' );
		}

		return sprintf(
			/* translators: %s: Drive folder path */
			__( 'Google Drive: %s', 'vefbackuprestore' ),
			(string) ( $data['folder_path'] ?? $data['folder_name'] ?? '' )
		);
	}

	/**
	 * Sends the pieces of a backup.
	 *
	 * @param array<string,mixed> $state    State of the backup.
	 * @param array<string,mixed> $progress Progress of this destination.
	 * @param string              $dir      Folder of the backup.
	 * @param float               $deadline Time limit.
	 * @return bool|WP_Error
	 */
	public function send( array $state, array &$progress, $dir, $deadline ) {
		if ( empty( $progress['folder_id'] ) ) {
			$data   = VEFBR_Google_Client::data();
			$parent = (string) ( $data['folder_id'] ?? '' );
			$check  = VEFBR_Google_Client::check_folder( $parent );

			if ( is_wp_error( $check ) ) {
				return $check;
			}

			$created = VEFBR_Google_Client::create_folder(
				VEFBR_Paths::file_stem( $state['id'] ),
				$parent,
				array(
					'vefbr' => '1',
					'site'  => VEFBR_Context::site_key(),
					'host'  => substr( VEFBR_Context::site_label(), 0, 90 ),
					'set'   => $state['id'],
					'scope' => $state['scope'],
					'tier'  => VEFBR_Retention::tier_of( $state ),
				)
			);

			if ( is_wp_error( $created ) ) {
				return $created;
			}

			$progress['folder_id'] = (string) $created['id'];
			$progress['i']         = 0;
			$progress['up']        = array();
			$progress['sent']      = array();
		}

		$pieces = self::ordered_pieces( $state['files'] );

		$total = count( $pieces );

		while ( (int) $progress['i'] < $total ) {
			$piece = $pieces[ (int) $progress['i'] ];
			$name  = (string) $piece['name'];

			if ( (int) $piece['size'] <= 0 ) {
				++$progress['i'];
				continue;
			}

			$result = VEFBR_Uploader::step( $progress['up'], $dir . '/' . $name, $name, (int) $piece['size'], (string) $piece['md5'], $progress['folder_id'], $deadline );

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

		// The folder is complete only now: the retention counts the complete folders.
		$marked = VEFBR_Google_Client::api(
			'PATCH',
			'/files/' . rawurlencode( $progress['folder_id'] ),
			array(
				'supportsAllDrives' => 'true',
				'fields'            => 'id',
			),
			array( 'appProperties' => array( 'done' => '1' ) )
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
	 * Moves the oldest backup folders of this site to the Drive trash.
	 *
	 * @param array<string,mixed> $state State of the backup that just finished.
	 * @param int                 $keep  Complete backups to keep for each kind.
	 * @return true|WP_Error
	 */
	public function apply_retention( array $state, $keep ) {
		$data   = VEFBR_Google_Client::data();
		$parent = (string) ( $data['folder_id'] ?? '' );

		if ( '' === $parent ) {
			return true;
		}

		$folders = array();
		$page    = '';

		do {
			$query = array(
				'q'                         => "'" . $parent . "' in parents and mimeType = '" . VEFBR_Google_Client::FOLDER_TYPE . "' and trashed = false and appProperties has { key='vefbr' and value='1' } and appProperties has { key='site' and value='" . VEFBR_Context::site_key() . "' }",
				'fields'                    => 'nextPageToken,files(id,name,appProperties)',
				'pageSize'                  => 200,
				'supportsAllDrives'         => 'true',
				'includeItemsFromAllDrives' => 'true',
			);

			if ( '' !== $page ) {
				$query['pageToken'] = $page;
			}

			$result = VEFBR_Google_Client::api( 'GET', '/files', $query );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			foreach ( $result['files'] ?? array() as $file ) {
				$folders[] = $file;
			}

			$page = (string) ( $result['nextPageToken'] ?? '' );
		} while ( '' !== $page );

		$by_scope = array();
		$stale    = array();
		$limit    = gmdate( 'Ymd-His', time() - 3 * DAY_IN_SECONDS );

		foreach ( $folders as $folder ) {
			$props = $folder['appProperties'] ?? array();
			$set   = (string) ( $props['set'] ?? '' );

			if ( ! VEFBR_Paths::valid_id( $set ) || $set === $state['id'] ) {
				continue;
			}

			if ( '1' === ( $props['done'] ?? '' ) ) {
				$by_scope[ VEFBR_Retention::pool( VEFBR_Retention::tier_of( $props ), (string) ( $props['scope'] ?? 'full' ) ) ][ $set ] = (string) $folder['id'];
			} elseif ( strcmp( $set, $limit ) < 0 ) {
				// An upload that never finished and is older than three days.
				$stale[] = (string) $folder['id'];
			}
		}

		$error = null;

		foreach ( VEFBR_Retention::expired( $by_scope, $state, $keep ) as $folder_id ) {
			$trashed = VEFBR_Google_Client::trash( $folder_id );

			if ( is_wp_error( $trashed ) ) {
				$error = $trashed;
			}
		}

		foreach ( $stale as $folder_id ) {
			VEFBR_Google_Client::trash( $folder_id );
		}

		return null === $error ? true : $error;
	}

	/**
	 * Link to the folder of a backup on Drive.
	 *
	 * @param array<string,mixed> $progress Progress of this destination.
	 * @return string
	 */
	public function link( array $progress ) {
		if ( empty( $progress['folder_id'] ) ) {
			return '';
		}

		return 'https://drive.google.com/drive/folders/' . rawurlencode( (string) $progress['folder_id'] );
	}
}
