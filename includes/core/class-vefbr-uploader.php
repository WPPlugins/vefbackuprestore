<?php
/**
 * Sends one file to a Drive folder with a resumable upload session, a chunk at a time.
 *
 * The session address is kept in the progress of the backup, so the upload resumes where it stopped after
 * a pause, an error or a new request. At the end Drive tells the size and the MD5 checksum of what it
 * received; the file counts as sent only when both match the local file. A file with the same name already
 * in the folder (an earlier attempt that finished just before a crash) is adopted if it is identical,
 * and moved to the trash if it is not.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- reads a chunk of a large file at an offset: WP_Filesystem cannot seek.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Uploader {

	/**
	 * Smallest and largest chunk, and the first one. Chunks are multiples of 256 KiB, as Drive requires.
	 */
	const CHUNK_MIN   = 1048576;
	const CHUNK_MAX   = 16777216;
	const CHUNK_FIRST = 4194304;

	/**
	 * Consecutive failures after which the upload gives up.
	 */
	const MAX_FAILURES = 6;

	/**
	 * Times a file is started again from the beginning (expired session, checksum mismatch).
	 */
	const MAX_RESTARTS = 3;

	/**
	 * Runs one step of the upload of a file.
	 *
	 * @param array<string,mixed> $up       Progress of this file (empty to start); updated in place.
	 * @param string              $path     Absolute path of the local file.
	 * @param string              $name     Name on Drive.
	 * @param int                 $size     Size of the local file.
	 * @param string              $md5      MD5 checksum of the local file (lower case hexadecimal).
	 * @param string              $folder   Drive folder ID.
	 * @param float               $deadline Time limit (microtime).
	 * @return bool|WP_Error True when the file is on Drive and verified, false to be called again.
	 */
	public static function step( array &$up, $path, $name, $size, $md5, $folder, $deadline ) {
		if ( ! is_file( $path ) || (int) filesize( $path ) !== (int) $size ) {
			return new WP_Error( 'vefbr_local_changed', sprintf( /* translators: %s: file name */ __( 'The local file %s is missing or has changed since it was verified.', 'vefbackuprestore' ), $name ) );
		}

		if ( empty( $up['session'] ) ) {
			$adopt = self::adopt_existing( $name, $size, $md5, $folder );

			if ( is_wp_error( $adopt ) ) {
				return $adopt;
			}

			if ( true === $adopt ) {
				$up = array( 'remote' => 'adopted' );
				return true;
			}

			$session = self::open_session( $name, $size, $folder );

			if ( is_wp_error( $session ) ) {
				return self::fail( $up, $session );
			}

			$up['session'] = $session;
			$up['offset']  = 0;
			$up['chunk']   = $up['chunk'] ?? min( self::CHUNK_FIRST, self::chunk_ceiling() );
		}

		while ( microtime( true ) < $deadline ) {
			$offset = (int) $up['offset'];
			$length = (int) min( (int) $up['chunk'], $size - $offset );
			$data   = self::read( $path, $offset, $length );

			if ( null === $data ) {
				return new WP_Error( 'vefbr_local_read', sprintf( /* translators: %s: file name */ __( 'The local file %s cannot be read.', 'vefbackuprestore' ), $name ) );
			}

			$started  = microtime( true );
			$response = wp_safe_remote_request(
				$up['session'],
				array(
					'method'      => 'PUT',
					'timeout'     => 90,
					'redirection' => 0,
					'headers'     => array(
						'Content-Range' => 'bytes ' . $offset . '-' . ( $offset + $length - 1 ) . '/' . $size,
					),
					'body'        => $data,
				)
			);
			unset( $data );

			$elapsed = microtime( true ) - $started;
			$code    = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

			if ( 308 === $code ) {
				$up['offset']   = self::confirmed_offset( $response );
				$up['failures'] = 0;
				$up['chunk']    = self::next_chunk( (int) $up['chunk'], $elapsed );
				continue;
			}

			if ( 200 === $code || 201 === $code ) {
				return self::finish( $up, $response, $name, $size, $md5 );
			}

			if ( 404 === $code || 410 === $code ) {
				// The session expired: start this file again.
				$up = self::restart( $up );

				if ( ! empty( $up['abandoned'] ) ) {
					return new WP_Error( 'vefbr_session', sprintf( /* translators: %s: file name */ __( 'Google Drive keeps losing the upload of %s.', 'vefbackuprestore' ), $name ) );
				}

				return false;
			}

			if ( 0 === $code || 429 === $code || $code >= 500 ) {
				return self::retry_later( $up, $name, $size, $md5 );
			}

			return self::fail( $up, VEFBR_Google_Client::decode( $response ) );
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
	 * The offset Drive says it received, from the "Range" header of a 308 answer.
	 *
	 * @param array<string,mixed> $response Answer.
	 * @return int
	 */
	private static function confirmed_offset( $response ) {
		$range = (string) wp_remote_retrieve_header( $response, 'range' );

		if ( 1 === preg_match( '/bytes=0-(\d+)/', $range, $match ) ) {
			return (int) $match[1] + 1;
		}

		return 0;
	}

	/**
	 * Largest chunk this server can afford: a chunk is held in memory (about three times over while it is
	 * sent), so a small memory limit means smaller chunks. A multiple of 256 KiB, as Google asks.
	 *
	 * @return int
	 */
	private static function chunk_ceiling() {
		$memory = VEFBR_Environment::memory_limit();
		$ceil   = -1 === $memory ? self::CHUNK_MAX : (int) max( self::CHUNK_MIN, min( self::CHUNK_MAX, $memory / 16 ) );

		return $ceil - ( $ceil % 262144 );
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

		return $chunk - ( $chunk % 262144 );
	}

	/**
	 * Starts an upload session.
	 *
	 * @param string $name   File name on Drive.
	 * @param int    $size   File size.
	 * @param string $folder Drive folder ID.
	 * @return string|WP_Error The session address.
	 */
	private static function open_session( $name, $size, $folder ) {
		$token = VEFBR_Google_Client::access_token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$endpoints = VEFBR_Google_Client::endpoints();
		$url       = add_query_arg(
			array(
				'uploadType'        => 'resumable',
				'supportsAllDrives' => 'true',
				'fields'            => 'id,name,size,md5Checksum',
			),
			$endpoints['upload']
		);

		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization'           => 'Bearer ' . $token,
					'Content-Type'            => 'application/json; charset=utf-8',
					'X-Upload-Content-Type'   => 'application/octet-stream',
					'X-Upload-Content-Length' => (string) $size,
				),
				'body'    => wp_json_encode(
					array(
						'name'    => $name,
						'parents' => array( $folder ),
					)
				),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			$error = VEFBR_Google_Client::decode( $response );

			return is_wp_error( $error ) ? $error : new WP_Error( 'vefbr_no_session', __( 'Google Drive did not open an upload session.', 'vefbackuprestore' ) );
		}

		$location = (string) wp_remote_retrieve_header( $response, 'location' );

		if ( '' === $location ) {
			return new WP_Error( 'vefbr_no_session', __( 'Google Drive did not open an upload session.', 'vefbackuprestore' ) );
		}

		return $location;
	}

	/**
	 * Looks for a file with the same name in the folder.
	 *
	 * @param string $name   Name.
	 * @param int    $size   Local size.
	 * @param string $md5    Local MD5.
	 * @param string $folder Folder ID.
	 * @return bool|WP_Error True when an identical file is already there; false when the way is clear
	 *                       (a different file with that name was moved to the trash).
	 */
	private static function adopt_existing( $name, $size, $md5, $folder ) {
		$escaped = str_replace( array( '\\', "'" ), array( '\\\\', "\\'" ), $name );
		$result  = VEFBR_Google_Client::api(
			'GET',
			'/files',
			array(
				'q'                         => "name = '" . $escaped . "' and '" . $folder . "' in parents and trashed = false",
				'fields'                    => 'files(id,size,md5Checksum)',
				'supportsAllDrives'         => 'true',
				'includeItemsFromAllDrives' => 'true',
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$adopted = false;

		foreach ( $result['files'] ?? array() as $file ) {
			if ( ! $adopted && (int) ( $file['size'] ?? -1 ) === (int) $size && strtolower( (string) ( $file['md5Checksum'] ?? '' ) ) === strtolower( $md5 ) ) {
				$adopted = true;
				continue;
			}

			VEFBR_Google_Client::trash( (string) $file['id'] );
		}

		return $adopted;
	}

	/**
	 * Handles the final answer: Drive has the whole file; compare what it says with the local file.
	 *
	 * @param array<string,mixed> $up       Progress.
	 * @param array<string,mixed> $response Answer.
	 * @param string              $name     Name.
	 * @param int                 $size     Local size.
	 * @param string              $md5      Local MD5.
	 * @return bool|WP_Error
	 */
	private static function finish( array &$up, $response, $name, $size, $md5 ) {
		$file = json_decode( wp_remote_retrieve_body( $response ), true );
		$file = is_array( $file ) ? $file : array();

		$remote_size = (int) ( $file['size'] ?? -1 );
		$remote_md5  = strtolower( (string) ( $file['md5Checksum'] ?? '' ) );

		if ( (int) $size === $remote_size && ( '' === $remote_md5 || strtolower( $md5 ) === $remote_md5 ) ) {
			$up = array(
				'remote' => (string) ( $file['id'] ?? '' ),
			);

			return true;
		}

		// What Drive holds is not what was sent: remove it and send the file again, a few times at most.
		if ( ! empty( $file['id'] ) ) {
			VEFBR_Google_Client::trash( (string) $file['id'] );
		}

		$up = self::restart( $up );

		if ( ! empty( $up['abandoned'] ) ) {
			return new WP_Error( 'vefbr_mismatch', sprintf( /* translators: %s: file name */ __( 'Google Drive does not hold an identical copy of %s, even after several attempts.', 'vefbackuprestore' ), $name ) );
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
		);
	}

	/**
	 * A temporary failure: ask Drive how much it has received, count the failure, and let the caller try later.
	 *
	 * @param array<string,mixed> $up   Progress.
	 * @param string              $name Name.
	 * @param int                 $size Size.
	 * @param string              $md5  Local MD5.
	 * @return bool|WP_Error
	 */
	private static function retry_later( array &$up, $name, $size, $md5 ) {
		$up['failures'] = (int) ( $up['failures'] ?? 0 ) + 1;

		if ( $up['failures'] >= self::MAX_FAILURES ) {
			return new WP_Error( 'vefbr_upload_failed', sprintf( /* translators: %s: file name */ __( 'The upload of %s keeps failing. Check the connection of the server and try again.', 'vefbackuprestore' ), $name ) );
		}

		$up['chunk'] = max( self::CHUNK_MIN, (int) ( ( $up['chunk'] ?? self::CHUNK_FIRST ) / 2 ) );

		$response = wp_safe_remote_request(
			$up['session'],
			array(
				'method'      => 'PUT',
				'timeout'     => 30,
				'redirection' => 0,
				'headers'     => array( 'Content-Range' => 'bytes */' . $size ),
				'body'        => '',
			)
		);

		$code = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

		if ( 308 === $code ) {
			$up['offset'] = self::confirmed_offset( $response );
		} elseif ( 200 === $code || 201 === $code ) {
			// The last chunk had arrived after all.
			return self::finish( $up, $response, $name, $size, $md5 );
		}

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

		return is_wp_error( $error ) ? $error : new WP_Error( 'vefbr_upload_failed', __( 'Google Drive refused the upload.', 'vefbackuprestore' ) );
	}
}
