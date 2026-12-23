<?php
/**
 * Sends one file to Dropbox with an upload session, a chunk at a time.
 *
 * The session is kept in the progress of the backup, so the upload resumes where it stopped after a pause, an
 * error or a new request. At the end Dropbox tells the size and the "content hash" of what it received; the
 * file counts as sent only when both match the local file. A file already there with the same size and hash (an
 * earlier attempt that finished just before a crash) is adopted instead of being sent again.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads a chunk of a large file at an offset: WP_Filesystem cannot seek.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Dropbox_Uploader {

	/**
	 * Dropbox computes its content hash on blocks of 4 MiB, and asks for chunks that are multiples of that size.
	 */
	const BLOCK = 4194304;

	/**
	 * Smallest and largest chunk, and the first one.
	 */
	const CHUNK_MIN   = 4194304;
	const CHUNK_MAX   = 33554432;
	const CHUNK_FIRST = 8388608;

	/**
	 * Consecutive failures after which the upload gives up.
	 */
	const MAX_FAILURES = 6;

	/**
	 * Times a file is started again from the beginning (expired session, hash mismatch).
	 */
	const MAX_RESTARTS = 3;

	/**
	 * Runs one step of the upload of a file.
	 *
	 * @param array<string,mixed> $up       Progress of this file (empty to start); updated in place.
	 * @param string              $path     Absolute path of the local file.
	 * @param string              $name     Name of the file (for the messages).
	 * @param int                 $size     Size of the local file.
	 * @param string              $remote   Path in the app folder, starting with "/".
	 * @param float               $deadline Time limit (microtime).
	 * @return bool|WP_Error True when the file is on Dropbox and verified, false to be called again.
	 */
	public static function step( array &$up, $path, $name, $size, $remote, $deadline ) {
		if ( ! is_file( $path ) || (int) filesize( $path ) !== (int) $size ) {
			return new WP_Error( 'vefbr_local_changed', sprintf( /* translators: %s: file name */ __( 'The local file %s is missing or has changed since it was verified.', 'vefbackuprestore' ), $name ) );
		}

		if ( empty( $up['chunk'] ) ) {
			$up['chunk'] = min( self::CHUNK_FIRST, self::chunk_ceiling() );
		}

		if ( empty( $up['session'] ) && empty( $up['checked'] ) ) {
			$adopt = self::adopt_existing( $path, $size, $remote );

			if ( is_wp_error( $adopt ) ) {
				return $adopt;
			}

			if ( true === $adopt ) {
				$up = array( 'remote' => 'adopted' );

				return true;
			}

			$up['checked'] = 1;
		}

		while ( microtime( true ) < $deadline ) {
			$offset = (int) ( $up['offset'] ?? 0 );
			$left   = $size - $offset;
			$chunk  = (int) $up['chunk'];

			if ( empty( $up['session'] ) ) {
				$kind   = 'start';
				$length = (int) min( $chunk, $size );
				$arg    = array( 'close' => false );
				$where  = '/files/upload_session/start';
			} elseif ( $left <= $chunk ) {
				$kind   = 'finish';
				$length = $left;
				$arg    = array(
					'cursor' => array(
						'session_id' => (string) $up['session'],
						'offset'     => $offset,
					),
					'commit' => array(
						'path'       => $remote,
						'mode'       => 'overwrite',
						'autorename' => false,
						'mute'       => true,
					),
				);
				$where  = '/files/upload_session/finish';
			} else {
				$kind   = 'append';
				$length = $chunk;
				$arg    = array(
					'cursor' => array(
						'session_id' => (string) $up['session'],
						'offset'     => $offset,
					),
					'close'  => false,
				);
				$where  = '/files/upload_session/append_v2';
			}

			$data = $length > 0 ? self::read( $path, $offset, $length ) : '';

			if ( null === $data ) {
				return new WP_Error( 'vefbr_local_read', sprintf( /* translators: %s: file name */ __( 'The local file %s cannot be read.', 'vefbackuprestore' ), $name ) );
			}

			$started  = microtime( true );
			$response = VEFBR_Dropbox_Client::content_request( $where, $arg, $data, 90 );
			unset( $data );

			if ( is_wp_error( $response ) && 0 === strpos( (string) $response->get_error_code(), 'vefbr_' ) ) {
				return self::fail( $up, $response );
			}

			$elapsed = microtime( true ) - $started;
			$code    = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

			if ( 200 === $code ) {
				$up['failures'] = 0;
				$up['chunk']    = self::next_chunk( $chunk, $elapsed );

				if ( 'start' === $kind ) {
					$answer = json_decode( (string) wp_remote_retrieve_body( $response ), true );

					if ( ! is_array( $answer ) || empty( $answer['session_id'] ) ) {
						return self::fail( $up, new WP_Error( 'vefbr_no_session', __( 'Dropbox did not open an upload session.', 'vefbackuprestore' ) ) );
					}

					$up['session'] = (string) $answer['session_id'];
					$up['offset']  = $length;

					continue;
				}

				if ( 'append' === $kind ) {
					$up['offset'] = $offset + $length;

					continue;
				}

				return self::finish( $up, $response, $path, $name, $size, $remote );
			}

			if ( 401 === $code ) {
				// The token was cancelled before it expired: the next call gets a new one.
				delete_transient( VEFBR_Dropbox_Client::TOKEN_TRANSIENT );

				return self::retry_later( $up, $name );
			}

			$error = VEFBR_Dropbox_Client::decode( $response );
			$info  = is_wp_error( $error ) ? (array) $error->get_error_data() : array();

			if ( 409 === $code && isset( $info['correct_offset'] ) ) {
				// Dropbox holds more, or less, than we believed: go on from what it says.
				$up['offset'] = (int) $info['correct_offset'];

				return self::retry_later( $up, $name );
			}

			if ( 409 === $code && false !== strpos( (string) ( $info['summary'] ?? '' ), 'not_found' ) && 'start' !== $kind ) {
				// The session is gone: start this file again.
				$up = self::restart( $up );

				if ( ! empty( $up['abandoned'] ) ) {
					return new WP_Error( 'vefbr_session', sprintf( /* translators: %s: file name */ __( 'Dropbox keeps losing the upload of %s.', 'vefbackuprestore' ), $name ) );
				}

				return false;
			}

			if ( 0 === $code || 429 === $code || $code >= 500 ) {
				return self::retry_later( $up, $name );
			}

			return self::fail( $up, $error );
		}

		return false;
	}

	/**
	 * Reads a chunk of a file.
	 *
	 * @param string $path   Path.
	 * @param int    $offset Offset.
	 * @param int    $length Length.
	 * @return string|null Null when it cannot be read.
	 */
	private static function read( $path, $offset, $length ) {
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $handle ) {
			return null;
		}

		fseek( $handle, $offset );
		$data = '';
		$have = 0;

		while ( $have < $length && ! feof( $handle ) ) {
			$piece = fread( $handle, $length - $have );

			if ( false === $piece ) {
				fclose( $handle );

				return null;
			}

			$data .= $piece;
			$have += strlen( $piece );
		}

		fclose( $handle );

		return $have === $length ? $data : null;
	}

	/**
	 * The "content hash" Dropbox gives to a file: the SHA-256 of the SHA-256 of each block of 4 MiB, put end to end.
	 *
	 * @param string $path Path of the local file.
	 * @return string Lower case hexadecimal, or an empty string when the file cannot be read.
	 */
	public static function content_hash( $path ) {
		$handle = fopen( $path, 'rb' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

		if ( false === $handle ) {
			return '';
		}

		$total = hash_init( 'sha256' );

		while ( ! feof( $handle ) ) {
			$block = '';
			$have  = 0;

			while ( $have < self::BLOCK && ! feof( $handle ) ) {
				$piece = fread( $handle, self::BLOCK - $have );

				if ( false === $piece ) {
					fclose( $handle );

					return '';
				}

				$block .= $piece;
				$have  += strlen( $piece );
			}

			if ( '' === $block ) {
				break;
			}

			hash_update( $total, hash( 'sha256', $block, true ) );
		}

		fclose( $handle );

		return hash_final( $total );
	}

	/**
	 * Largest chunk this server can afford: a chunk is held in memory (about three times over while it is sent),
	 * so a small memory limit means smaller chunks. A multiple of 4 MiB.
	 *
	 * @return int
	 */
	private static function chunk_ceiling() {
		$memory = VEFBR_Environment::memory_limit();
		$ceil   = -1 === $memory ? self::CHUNK_MAX : (int) max( self::CHUNK_MIN, min( self::CHUNK_MAX, $memory / 16 ) );

		return max( self::CHUNK_MIN, $ceil - ( $ceil % self::BLOCK ) );
	}

	/**
	 * Next chunk size: bigger when the link is fast, smaller when it is slow.
	 *
	 * @param int   $chunk   Current size.
	 * @param float $elapsed Seconds the last chunk took.
	 * @return int
	 */
	private static function next_chunk( $chunk, $elapsed ) {
		if ( $elapsed > 25 ) {
			$chunk = (int) ( $chunk / 2 );
		} elseif ( $elapsed < 5 ) {
			$chunk *= 2;
		}

		$chunk = max( self::CHUNK_MIN, min( self::chunk_ceiling(), $chunk ) );

		return $chunk - ( $chunk % self::BLOCK );
	}

	/**
	 * Looks for a file already at the path.
	 *
	 * @param string $path   Local path.
	 * @param int    $size   Local size.
	 * @param string $remote Path in the app folder.
	 * @return bool|WP_Error True when an identical file is already there.
	 */
	private static function adopt_existing( $path, $size, $remote ) {
		$meta = VEFBR_Dropbox_Client::rpc( '/files/get_metadata', array( 'path' => $remote ) );

		if ( is_wp_error( $meta ) ) {
			return VEFBR_Dropbox_Client::is_not_found( $meta ) ? false : $meta;
		}

		if ( 'file' !== ( $meta['.tag'] ?? '' ) || (int) ( $meta['size'] ?? -1 ) !== (int) $size ) {
			return false;
		}

		$local = self::content_hash( $path );

		return '' !== $local && strtolower( (string) ( $meta['content_hash'] ?? '' ) ) === $local;
	}

	/**
	 * Handles the final answer: Dropbox has the whole file; compare what it says with the local file.
	 *
	 * @param array<string,mixed> $up       Progress.
	 * @param array<string,mixed> $response Answer.
	 * @param string              $path     Local path.
	 * @param string              $name     Name.
	 * @param int                 $size     Local size.
	 * @param string              $remote   Path in the app folder.
	 * @return bool|WP_Error
	 */
	private static function finish( array &$up, $response, $path, $name, $size, $remote ) {
		$file = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$file = is_array( $file ) ? $file : array();

		$remote_size = (int) ( $file['size'] ?? -1 );
		$remote_hash = strtolower( (string) ( $file['content_hash'] ?? '' ) );

		if ( (int) $size === $remote_size && ( '' === $remote_hash || self::content_hash( $path ) === $remote_hash ) ) {
			$up = array( 'remote' => (string) ( $file['id'] ?? '' ) );

			return true;
		}

		// What Dropbox holds is not what was sent: remove it and send the file again, a few times at most.
		VEFBR_Dropbox_Client::delete( $remote );

		$up = self::restart( $up );

		if ( ! empty( $up['abandoned'] ) ) {
			return new WP_Error( 'vefbr_mismatch', sprintf( /* translators: %s: file name */ __( 'Dropbox does not hold an identical copy of %s, even after several attempts.', 'vefbackuprestore' ), $name ) );
		}

		return false;
	}

	/**
	 * Drops the session and counts the restart.
	 *
	 * @param array<string,mixed> $up Progress.
	 * @return array<string,mixed>
	 */
	private static function restart( array $up ) {
		$restarts = (int) ( $up['restarts'] ?? 0 ) + 1;

		if ( $restarts > self::MAX_RESTARTS ) {
			return array( 'abandoned' => 1 );
		}

		return array(
			'restarts' => $restarts,
			'chunk'    => self::CHUNK_MIN,
			'checked'  => 1,
		);
	}

	/**
	 * A temporary failure: count it, send smaller chunks, and let the caller try later.
	 *
	 * @param array<string,mixed> $up   Progress.
	 * @param string              $name Name.
	 * @return bool|WP_Error
	 */
	private static function retry_later( array &$up, $name ) {
		$up['failures'] = (int) ( $up['failures'] ?? 0 ) + 1;

		if ( $up['failures'] >= self::MAX_FAILURES ) {
			return new WP_Error( 'vefbr_upload_failed', sprintf( /* translators: %s: file name */ __( 'The upload of %s keeps failing. Check the connection of the server and try again.', 'vefbackuprestore' ), $name ) );
		}

		$up['chunk']  = max( self::CHUNK_MIN, (int) ( ( $up['chunk'] ?? self::CHUNK_FIRST ) / 2 ) );
		$up['chunk'] -= $up['chunk'] % self::BLOCK;

		return false;
	}

	/**
	 * A failure that retrying will not fix.
	 *
	 * @param array<string,mixed> $up    Progress.
	 * @param WP_Error|mixed      $error Error.
	 * @return WP_Error
	 */
	private static function fail( array &$up, $error ) {
		$up = array();

		return is_wp_error( $error ) ? $error : new WP_Error( 'vefbr_upload_failed', __( 'Dropbox refused the upload.', 'vefbackuprestore' ) );
	}
}
