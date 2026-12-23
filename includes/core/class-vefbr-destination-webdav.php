<?php
/**
 * The WebDAV destination: one sub-folder per backup, inside the folder whose address the webmaster gave.
 *
 * Each piece of the backup is sent with one request, streamed from the disk, then the server is asked for the
 * size of the file it holds: the piece counts as sent only when that size is exactly the local size. The folder
 * is marked complete by a small file written last (see VEFBR_Destination_Folder).
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Destination_Webdav extends VEFBR_Destination_Folder {

	/**
	 * Failures in a row after which a file is given up.
	 */
	const MAX_FAILURES = 4;

	/**
	 * Times a file is sent again from the beginning because the server holds another size.
	 */
	const MAX_RESTARTS = 2;

	/**
	 * Identifier.
	 *
	 * @return string
	 */
	public function id() {
		return 'webdav';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'WebDAV', 'vefbackuprestore' );
	}

	/**
	 * Whether backups are sent to the WebDAV server: switched on and set up.
	 *
	 * @return bool
	 */
	public function is_ready() {
		return (bool) VEFBR_Settings::get( 'webdav_enabled' ) && VEFBR_Webdav_Client::is_configured();
	}

	/**
	 * Where the backups go.
	 *
	 * @return string
	 */
	public function describe() {
		$data  = VEFBR_Webdav_Client::data();
		$parts = wp_parse_url( (string) ( $data['url'] ?? '' ) );
		$where = (string) ( $parts['host'] ?? '' ) . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) . rawurldecode( (string) ( $parts['path'] ?? '' ) );

		/* translators: %s: address of the WebDAV folder */
		return sprintf( __( 'WebDAV: %s', 'vefbackuprestore' ), $where );
	}

	/**
	 * Creates the folder of a backup.
	 *
	 * @param string $name Name.
	 * @return true|WP_Error
	 */
	protected function make_folder( $name ) {
		return VEFBR_Webdav_Client::make_folder( $name );
	}

	/**
	 * Sends one file with one request and checks its size on the server.
	 *
	 * @param array<string,mixed> $up       Progress of this file.
	 * @param string              $path     Local path.
	 * @param string              $name     File name.
	 * @param int                 $size     Local size.
	 * @param string              $remote   Path on the server.
	 * @param float               $deadline Time limit.
	 * @return bool|WP_Error
	 */
	protected function send_file( array &$up, $path, $name, $size, $remote, $deadline ) {
		clearstatcache( true, $path );

		if ( ! is_file( $path ) || (int) filesize( $path ) !== (int) $size ) {
			return new WP_Error( 'vefbr_local_changed', sprintf( /* translators: %s: file name */ __( 'The local file %s is missing or has changed since it was verified.', 'vefbackuprestore' ), $name ) );
		}

		if ( empty( $up['checked'] ) ) {
			// A copy of the right size may be there already: an attempt that finished just before a crash.
			$have = VEFBR_Webdav_Client::file_size( $remote );

			if ( is_wp_error( $have ) ) {
				return $this->failed( $up, $have, $name );
			}

			if ( (int) $have === (int) $size ) {
				$up = array( 'remote' => 'adopted' );

				return true;
			}

			$up['checked'] = 1;
		}

		$response = VEFBR_Webdav_Client::put_file( $remote, $path, $size );

		if ( is_wp_error( $response ) && 0 === strpos( (string) $response->get_error_code(), 'vefbr_' ) && 'vefbr_webdav_network' !== $response->get_error_code() ) {
			return $this->fail( $up, $response );
		}

		$code = VEFBR_Webdav_Client::status( $response );

		if ( $code < 200 || $code >= 300 ) {
			return $this->failed( $up, VEFBR_Webdav_Client::error( $response ), $name, VEFBR_Webdav_Client::is_temporary( $response ) );
		}

		$have = VEFBR_Webdav_Client::file_size( $remote );

		if ( is_wp_error( $have ) ) {
			return $this->failed( $up, $have, $name );
		}

		// A server that does not tell the size of its files (-1) cannot be checked: the answer 2xx of the upload stands.
		if ( (int) $have === (int) $size || -1 === $have ) {
			$up = array( 'remote' => 'ok' );

			return true;
		}

		// The server holds something else than what was sent: remove it and send the file again, a few times at most.
		VEFBR_Webdav_Client::delete( $remote, false );
		$restarts = (int) ( $up['restarts'] ?? 0 ) + 1;

		if ( $restarts > self::MAX_RESTARTS ) {
			return new WP_Error( 'vefbr_mismatch', sprintf( /* translators: %s: file name */ __( 'The server does not hold an identical copy of %s, even after several attempts.', 'vefbackuprestore' ), $name ) );
		}

		$up = array(
			'restarts' => $restarts,
			'checked'  => 1,
		);

		return false;
	}

	/**
	 * A failure: a temporary one is counted and tried again later, any other stops the sending.
	 *
	 * @param array<string,mixed> $up        Progress.
	 * @param WP_Error            $error     The error.
	 * @param string              $name      File name.
	 * @param bool|null           $temporary Whether trying again may help; null to ask the error itself.
	 * @return bool|WP_Error
	 */
	private function failed( array &$up, WP_Error $error, $name, $temporary = null ) {
		if ( null === $temporary ) {
			$data      = $error->get_error_data();
			$status    = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;
			$temporary = 'vefbr_webdav_network' === $error->get_error_code() || 408 === $status || 429 === $status || ( $status >= 500 && 507 !== $status );
		}

		if ( ! $temporary ) {
			return $this->fail( $up, $error );
		}

		$up['failures'] = (int) ( $up['failures'] ?? 0 ) + 1;

		if ( $up['failures'] >= self::MAX_FAILURES ) {
			return new WP_Error(
				'vefbr_upload_failed',
				sprintf(
					/* translators: 1: file name, 2: reason */
					__( 'The upload of %1$s keeps failing: %2$s If the parts are large for your connection, choose smaller parts in Settings → Performance.', 'vefbackuprestore' ),
					$name,
					$error->get_error_message()
				)
			);
		}

		return false;
	}

	/**
	 * A failure that trying again will not fix.
	 *
	 * @param array<string,mixed> $up    Progress.
	 * @param WP_Error            $error The error.
	 * @return WP_Error
	 */
	private function fail( array &$up, WP_Error $error ) {
		$up = array();

		return $error;
	}

	/**
	 * Writes a small file.
	 *
	 * @param string $remote  Path.
	 * @param string $content Content.
	 * @return true|WP_Error
	 */
	protected function write_text( $remote, $content ) {
		return VEFBR_Webdav_Client::write_small( $remote, $content );
	}

	/**
	 * Reads a small file.
	 *
	 * @param string $remote Path.
	 * @return string|null|WP_Error
	 */
	protected function read_text( $remote ) {
		return VEFBR_Webdav_Client::read_small( $remote );
	}

	/**
	 * The folders inside the folder of the backups.
	 *
	 * @return array<int,string>|WP_Error
	 */
	protected function list_folders() {
		$entries = VEFBR_Webdav_Client::propfind( '', true, 1 );

		if ( is_wp_error( $entries ) ) {
			return $entries;
		}

		if ( null === $entries ) {
			return array();
		}

		$data = VEFBR_Webdav_Client::data();
		$self = trim( rawurldecode( (string) wp_parse_url( (string) ( $data['url'] ?? '' ), PHP_URL_PATH ) ), '/' );
		$list = array();

		foreach ( $entries as $entry ) {
			if ( ! empty( $entry['folder'] ) && trim( (string) $entry['path'], '/' ) !== $self && '' !== (string) $entry['name'] ) {
				$list[] = (string) $entry['name'];
			}
		}

		return $list;
	}

	/**
	 * Deletes the folder of a backup.
	 *
	 * @param string $name Name.
	 * @return true|WP_Error
	 */
	protected function delete_folder( $name ) {
		return self::is_backup_folder( $name ) ? VEFBR_Webdav_Client::delete( $name, true ) : true;
	}
}
