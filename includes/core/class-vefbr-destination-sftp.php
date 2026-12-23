<?php
/**
 * The SFTP destination: one sub-folder per backup, inside the folder the webmaster chose on the server.
 *
 * A piece is written at an offset, a slice at a time: when the time of a step is over, or the connection drops,
 * the next step asks the server how much it holds and goes on from there. The piece counts as sent only when the
 * server reports exactly the local size. The folder is marked complete by a small file written last (see
 * VEFBR_Destination_Folder).
 *
 * @package VEFbackupRestore
 */

use VEFBR_Vendor\phpseclib3\Net\SFTP;

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads a large file at an offset to send it: WP_Filesystem cannot seek.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Destination_Sftp extends VEFBR_Destination_Folder {

	/**
	 * Failures in a row after which a file is given up.
	 */
	const MAX_FAILURES = 5;

	/**
	 * Times a file is sent again from the beginning.
	 */
	const MAX_RESTARTS = 3;

	/**
	 * Bytes compared at the end of what the server holds before going on after an interruption.
	 */
	const TAIL = 65536;

	/**
	 * Identifier.
	 *
	 * @return string
	 */
	public function id() {
		return 'sftp';
	}

	/**
	 * Name.
	 *
	 * @return string
	 */
	public function label() {
		return __( 'SFTP', 'vefbackuprestore' );
	}

	/**
	 * Whether backups are sent to the SFTP server: switched on, set up and the server confirmed.
	 *
	 * @return bool
	 */
	public function is_ready() {
		return (bool) VEFBR_Settings::get( 'sftp_enabled' ) && VEFBR_Sftp_Client::is_configured() && VEFBR_Sftp_Client::is_pinned();
	}

	/**
	 * Where the backups go.
	 *
	 * @return string
	 */
	public function describe() {
		$data = VEFBR_Sftp_Client::data();
		$port = (int) ( $data['port'] ?? 22 );

		return sprintf(
			/* translators: 1: user name, 2: server (with the port when it is not 22), 3: folder */
			__( 'SFTP: %1$s@%2$s:%3$s', 'vefbackuprestore' ),
			(string) ( $data['user'] ?? '' ),
			(string) ( $data['host'] ?? '' ) . ( 22 === $port ? '' : ':' . $port ),
			VEFBR_Sftp_Client::remote_path( '' )
		);
	}

	/**
	 * The open connection, or the error that keeps it closed.
	 *
	 * @return SFTP|WP_Error
	 */
	private function connection() {
		return VEFBR_Sftp_Client::session();
	}

	/**
	 * Creates the folder of a backup (and the folder of the backups the first time).
	 *
	 * @param string $name Name.
	 * @return true|WP_Error
	 */
	protected function make_folder( $name ) {
		$sftp = $this->connection();

		if ( is_wp_error( $sftp ) ) {
			return $sftp;
		}

		try {
			$base = VEFBR_Sftp_Client::ensure_base( $sftp );

			if ( is_wp_error( $base ) ) {
				return $base;
			}

			$path = VEFBR_Sftp_Client::remote_path( $name );

			if ( ! $sftp->is_dir( $path ) && ! $sftp->mkdir( $path ) ) {
				return new WP_Error( 'vefbr_sftp_write', __( 'The server does not let this account create a folder there.', 'vefbackuprestore' ) );
			}
		} catch ( Throwable $e ) {
			VEFBR_Sftp_Client::reset();

			return new WP_Error( 'vefbr_sftp_network', sprintf( /* translators: %s: technical error message */ __( 'The connection to the SFTP server failed: %s', 'vefbackuprestore' ), $e->getMessage() ) );
		}

		return true;
	}

	/**
	 * Sends one file, a slice at a time.
	 *
	 * @param array<string,mixed> $up       Progress of this file.
	 * @param string              $path     Local path.
	 * @param string              $name     File name.
	 * @param int                 $size     Local size.
	 * @param string              $remote   Path on the server, inside the folder of the backups.
	 * @param float               $deadline Time limit.
	 * @return bool|WP_Error
	 */
	protected function send_file( array &$up, $path, $name, $size, $remote, $deadline ) {
		clearstatcache( true, $path );

		if ( ! is_file( $path ) || (int) filesize( $path ) !== (int) $size ) {
			return new WP_Error( 'vefbr_local_changed', sprintf( /* translators: %s: file name */ __( 'The local file %s is missing or has changed since it was verified.', 'vefbackuprestore' ), $name ) );
		}

		$sftp = $this->connection();

		if ( is_wp_error( $sftp ) ) {
			return $this->failed( $up, $sftp, $name, 'vefbr_sftp_network' === $sftp->get_error_code() );
		}

		$target = VEFBR_Sftp_Client::remote_path( $remote );

		try {
			$sftp->clearStatCache();
			$held = $sftp->filesize( $target );
			$held = false === $held ? null : (int) $held;

			if ( null !== $held && $held === (int) $size && empty( $up['offset'] ) && empty( $up['checked'] ) ) {
				// A copy of the right size is there already: an attempt that finished just before a crash.
				$up = array( 'remote' => 'adopted' );

				return true;
			}

			$offset = $this->resume_point( $sftp, $up, $held, $path, $target );

			if ( null === $offset ) {
				return $this->restart( $up, $sftp, $target, $name );
			}

			$up['checked'] = 1;
			$up['offset']  = $offset;

			if ( $offset < $size ) {
				$sent = $this->write_slice( $sftp, $path, $target, $offset, $size, $deadline );

				if ( false === $sent ) {
					return $this->failed( $up, new WP_Error( 'vefbr_sftp_write', $this->write_error( $sftp ) ), $name, $this->is_temporary( $sftp ) );
				}

				$up['offset']   = $offset + $sent;
				$up['failures'] = 0;
			}

			if ( (int) $up['offset'] < $size ) {
				return false;
			}

			$sftp->clearStatCache();
			$held = $sftp->filesize( $target );

			if ( false !== $held && (int) $held === (int) $size ) {
				$up = array( 'remote' => 'ok' );

				return true;
			}

			return $this->restart( $up, $sftp, $target, $name );
		} catch ( Throwable $e ) {
			VEFBR_Sftp_Client::reset();

			return $this->failed( $up, new WP_Error( 'vefbr_sftp_network', sprintf( /* translators: %s: technical error message */ __( 'The connection to the SFTP server failed: %s', 'vefbackuprestore' ), $e->getMessage() ) ), $name, true );
		}
	}

	/**
	 * Where to go on: the size the server holds when it matches what this plugin wrote.
	 *
	 * @param SFTP                $sftp   Connection.
	 * @param array<string,mixed> $up     Progress.
	 * @param int|null            $held   Size on the server, null when there is no file.
	 * @param string              $path   Local path.
	 * @param string              $target Remote path.
	 * @return int|null Offset to write at; null when the file must be sent again from the beginning.
	 */
	private function resume_point( SFTP $sftp, array $up, $held, $path, $target ) {
		$known = (int) ( $up['offset'] ?? 0 );

		if ( null === $held ) {
			return 0;
		}

		// A file that exists while this plugin has not written anything to it is not ours: start over.
		if ( empty( $up['checked'] ) && 0 === $known ) {
			return null;
		}

		$size = (int) filesize( $path );

		// The server holds less than this plugin had written, or more than the whole file: something else happened.
		if ( $held < $known || $held > $size ) {
			return null;
		}

		// Writes are applied in order, so what is there is the beginning of the file. The end of it is compared
		// anyway before going on after an interruption, which would show a hole or foreign data.
		return $this->tail_matches( $sftp, $path, $target, $held ) ? $held : null;
	}

	/**
	 * Whether the last bytes the server holds are the same as the local file at the same place.
	 *
	 * @param SFTP   $sftp   Connection.
	 * @param string $path   Local path.
	 * @param string $target Remote path.
	 * @param int    $end    Number of bytes the server holds.
	 * @return bool
	 */
	private function tail_matches( SFTP $sftp, $path, $target, $end ) {
		if ( $end <= 0 ) {
			return true;
		}

		$length = (int) min( self::TAIL, $end );
		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			return false;
		}

		fseek( $handle, $end - $length );
		$local = (string) fread( $handle, $length );
		fclose( $handle );

		$remote = $sftp->get( $target, false, $end - $length, $length );

		return is_string( $remote ) && $remote === $local;
	}

	/**
	 * Writes the next slice of the file, until the time is over or the file is complete.
	 *
	 * @param SFTP   $sftp     Connection.
	 * @param string $path     Local path.
	 * @param string $target   Remote path.
	 * @param int    $offset   Where to start in the file.
	 * @param int    $size     Size of the file.
	 * @param float  $deadline Time limit.
	 * @return int|false Bytes written, false when the server refused.
	 */
	private function write_slice( SFTP $sftp, $path, $target, $offset, $size, $deadline ) {
		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			return false;
		}

		fseek( $handle, $offset );
		$read  = 0;
		$limit = $size - $offset;

		$source = static function ( $wanted ) use ( $handle, &$read, $limit, $deadline ) {
			if ( $read >= $limit || microtime( true ) >= $deadline ) {
				return null;
			}

			$data = fread( $handle, (int) min( $wanted, $limit - $read ) );

			if ( false === $data || '' === $data ) {
				return null;
			}

			$read += strlen( $data );

			return $data;
		};

		$done = $sftp->put( $target, $source, SFTP::SOURCE_CALLBACK, $offset );
		fclose( $handle );

		return $done ? $read : false;
	}

	/**
	 * The message for a write the server refused.
	 *
	 * @param SFTP $sftp Connection.
	 * @return string
	 */
	private function write_error( SFTP $sftp ) {
		$last = strtolower( (string) $sftp->getLastSFTPError() );

		if ( false !== strpos( $last, 'quota' ) || false !== strpos( $last, 'space' ) ) {
			return __( 'The storage is full or the quota of the account is reached.', 'vefbackuprestore' );
		}

		if ( false !== strpos( $last, 'permission' ) ) {
			return __( 'The server does not let this account write there.', 'vefbackuprestore' );
		}

		/* translators: %s: answer of the server */
		return sprintf( __( 'The server refused to write the file: %s', 'vefbackuprestore' ), '' === $last ? '?' : $last );
	}

	/**
	 * Whether a refused write is worth trying again.
	 *
	 * @param SFTP $sftp Connection.
	 * @return bool
	 */
	private function is_temporary( SFTP $sftp ) {
		$last = strtolower( (string) $sftp->getLastSFTPError() );

		return false === strpos( $last, 'quota' ) && false === strpos( $last, 'space' ) && false === strpos( $last, 'permission' );
	}

	/**
	 * Deletes what the server holds of the file and starts it again, a few times at most.
	 *
	 * @param array<string,mixed> $up     Progress.
	 * @param SFTP                $sftp   Connection.
	 * @param string              $target Remote path.
	 * @param string              $name   File name.
	 * @return bool|WP_Error
	 */
	private function restart( array &$up, SFTP $sftp, $target, $name ) {
		$sftp->delete( $target );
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
	 * @param bool                $temporary Whether trying again may help.
	 * @return bool|WP_Error
	 */
	private function failed( array &$up, WP_Error $error, $name, $temporary ) {
		if ( ! $temporary ) {
			$up = array();

			return $error;
		}

		$up['failures'] = (int) ( $up['failures'] ?? 0 ) + 1;

		if ( $up['failures'] >= self::MAX_FAILURES ) {
			return new WP_Error(
				'vefbr_upload_failed',
				sprintf(
					/* translators: 1: file name, 2: reason */
					__( 'The upload of %1$s keeps failing: %2$s', 'vefbackuprestore' ),
					$name,
					$error->get_error_message()
				)
			);
		}

		return false;
	}

	/**
	 * Writes a small file.
	 *
	 * @param string $remote  Path.
	 * @param string $content Content.
	 * @return true|WP_Error
	 */
	protected function write_text( $remote, $content ) {
		$sftp = $this->connection();

		if ( is_wp_error( $sftp ) ) {
			return $sftp;
		}

		try {
			return $sftp->put( VEFBR_Sftp_Client::remote_path( $remote ), $content ) ? true : new WP_Error( 'vefbr_sftp_write', $this->write_error( $sftp ) );
		} catch ( Throwable $e ) {
			VEFBR_Sftp_Client::reset();

			return new WP_Error( 'vefbr_sftp_network', sprintf( /* translators: %s: technical error message */ __( 'The connection to the SFTP server failed: %s', 'vefbackuprestore' ), $e->getMessage() ) );
		}
	}

	/**
	 * Reads a small file.
	 *
	 * @param string $remote Path.
	 * @return string|null|WP_Error
	 */
	protected function read_text( $remote ) {
		$sftp = $this->connection();

		if ( is_wp_error( $sftp ) ) {
			return $sftp;
		}

		try {
			$path = VEFBR_Sftp_Client::remote_path( $remote );

			if ( ! $sftp->file_exists( $path ) ) {
				return null;
			}

			$content = $sftp->get( $path );

			return is_string( $content ) ? $content : new WP_Error( 'vefbr_sftp_read', __( 'The server did not let the plugin read a file.', 'vefbackuprestore' ) );
		} catch ( Throwable $e ) {
			VEFBR_Sftp_Client::reset();

			return new WP_Error( 'vefbr_sftp_network', sprintf( /* translators: %s: technical error message */ __( 'The connection to the SFTP server failed: %s', 'vefbackuprestore' ), $e->getMessage() ) );
		}
	}

	/**
	 * The folders inside the folder of the backups.
	 *
	 * @return array<int,string>|WP_Error
	 */
	protected function list_folders() {
		$sftp = $this->connection();

		if ( is_wp_error( $sftp ) ) {
			return $sftp;
		}

		try {
			$base = VEFBR_Sftp_Client::remote_path( '' );

			if ( ! $sftp->is_dir( $base ) ) {
				return array();
			}

			$list  = $sftp->rawlist( $base );
			$names = array();

			foreach ( is_array( $list ) ? $list : array() as $name => $attributes ) {
				$name = (string) $name;

				if ( '.' !== $name && '..' !== $name && 2 === (int) ( $attributes['type'] ?? 0 ) ) {
					$names[] = $name;
				}
			}

			return $names;
		} catch ( Throwable $e ) {
			VEFBR_Sftp_Client::reset();

			return new WP_Error( 'vefbr_sftp_network', sprintf( /* translators: %s: technical error message */ __( 'The connection to the SFTP server failed: %s', 'vefbackuprestore' ), $e->getMessage() ) );
		}
	}

	/**
	 * Deletes the folder of a backup.
	 *
	 * @param string $name Name.
	 * @return true|WP_Error
	 */
	protected function delete_folder( $name ) {
		if ( ! self::is_backup_folder( $name ) ) {
			return true;
		}

		$sftp = $this->connection();

		if ( is_wp_error( $sftp ) ) {
			return $sftp;
		}

		try {
			return $sftp->delete( VEFBR_Sftp_Client::remote_path( $name ), true ) ? true : new WP_Error( 'vefbr_sftp_delete', __( 'The server did not let the plugin delete an old backup.', 'vefbackuprestore' ) );
		} catch ( Throwable $e ) {
			VEFBR_Sftp_Client::reset();

			return new WP_Error( 'vefbr_sftp_network', sprintf( /* translators: %s: technical error message */ __( 'The connection to the SFTP server failed: %s', 'vefbackuprestore' ), $e->getMessage() ) );
		}
	}
}
