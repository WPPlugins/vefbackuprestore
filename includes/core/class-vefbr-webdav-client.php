<?php
/**
 * Connection to a WebDAV server (Nextcloud, ownCloud, a NAS, a hosting storage...) and the few WebDAV calls the
 * plugin needs.
 *
 * The webmaster gives the address of the folder that will hold the backups, a user name and a password (an
 * application password where the service has them). The address must start with https:// and the certificate of
 * the server is always checked. The password is stored encrypted and never shown again. The backups go from this
 * site straight to that server: nothing passes through the publisher of the plugin.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- streams a large file from the disk into the HTTP request: WP_Filesystem cannot stream.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Webdav_Client {

	/**
	 * Option that holds the connection (address, user, encrypted password).
	 */
	const OPTION = 'vefbr_webdav';

	/**
	 * Without cURL a file is sent from memory: nothing larger than this.
	 */
	const MEMORY_LIMIT = 33554432;

	/**
	 * The stored connection.
	 *
	 * @return array<string,mixed>
	 */
	public static function data() {
		$data = get_site_option( self::OPTION, array() );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Whether the address, the user and the password are all set.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		$data = self::data();

		return '' !== (string) ( $data['url'] ?? '' ) && '' !== (string) ( $data['user'] ?? '' ) && '' !== self::password();
	}

	/**
	 * The password, decrypted.
	 *
	 * @return string
	 */
	private static function password() {
		$data = self::data();

		return empty( $data['pass'] ) ? '' : VEFBR_Crypto::decrypt( (string) $data['pass'] );
	}

	/**
	 * Cleans an address: https only, no login inside it, no query, no trailing slash.
	 *
	 * @param string $url Raw address.
	 * @return string|WP_Error
	 */
	public static function clean_url( $url ) {
		$url   = trim( (string) $url );
		$parts = wp_parse_url( $url );

		if ( false === $parts || empty( $parts['host'] ) || empty( $parts['scheme'] ) ) {
			return new WP_Error( 'vefbr_webdav_url', __( 'Enter the full address of the folder, for instance https://cloud.example.com/remote.php/dav/files/you/Backups', 'vefbackuprestore' ) );
		}

		if ( 'https' !== strtolower( $parts['scheme'] ) ) {
			return new WP_Error( 'vefbr_webdav_url', __( 'The address must start with https://. The backups and the password are never sent over an unprotected connection.', 'vefbackuprestore' ) );
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return new WP_Error( 'vefbr_webdav_url', __( 'Do not put the user name or the password in the address: they have their own fields.', 'vefbackuprestore' ) );
		}

		if ( 1 !== preg_match( '/^[a-z0-9.-]+$/i', (string) $parts['host'] ) ) {
			return new WP_Error( 'vefbr_webdav_url', __( 'The address is not valid.', 'vefbackuprestore' ) );
		}

		$clean = 'https://' . strtolower( (string) $parts['host'] );

		if ( ! empty( $parts['port'] ) ) {
			$clean .= ':' . (int) $parts['port'];
		}

		$path = isset( $parts['path'] ) ? rawurldecode( (string) $parts['path'] ) : '';
		$path = trim( (string) preg_replace( '#/{2,}#', '/', str_replace( '\\', '/', $path ) ), '/' );

		if ( '' !== $path ) {
			$segments = explode( '/', $path );

			if ( in_array( '..', $segments, true ) || in_array( '.', $segments, true ) || 1 === preg_match( '/[\x00-\x1F\x7F]/', $path ) ) {
				return new WP_Error( 'vefbr_webdav_url', __( 'The address is not valid.', 'vefbackuprestore' ) );
			}

			$clean .= '/' . implode( '/', array_map( 'rawurlencode', $segments ) );
		}

		return strlen( $clean ) > 500 ? new WP_Error( 'vefbr_webdav_url', __( 'The address is too long.', 'vefbackuprestore' ) ) : $clean;
	}

	/**
	 * Saves the connection. A blank password keeps the saved one, unless the server changed: a password is
	 * never sent to a server it was not typed for.
	 *
	 * @param array<string,mixed> $in Address, user, password.
	 * @return true|WP_Error
	 */
	public static function save( array $in ) {
		if ( ! VEFBR_Crypto::available() ) {
			return new WP_Error( 'vefbr_crypto', __( 'This server cannot encrypt the connection data (the PHP sodium extension is missing).', 'vefbackuprestore' ) );
		}

		$url = self::clean_url( isset( $in['url'] ) ? (string) $in['url'] : '' );

		if ( is_wp_error( $url ) ) {
			return $url;
		}

		$user = trim( sanitize_text_field( isset( $in['user'] ) ? (string) $in['user'] : '' ) );

		if ( '' === $user || strlen( $user ) > 200 ) {
			return new WP_Error( 'vefbr_webdav_user', __( 'Enter the user name.', 'vefbackuprestore' ) );
		}

		$old      = self::data();
		$same     = ( $old['url'] ?? '' ) === $url && ( $old['user'] ?? '' ) === $user;
		$new_pass = isset( $in['pass'] ) ? (string) $in['pass'] : '';
		$pass     = '' !== $new_pass ? VEFBR_Crypto::encrypt( $new_pass ) : ( $same ? (string) ( $old['pass'] ?? '' ) : '' );

		if ( '' === $pass ) {
			return new WP_Error( 'vefbr_webdav_pass', __( 'Enter the password.', 'vefbackuprestore' ) );
		}

		update_site_option(
			self::OPTION,
			array(
				'url'   => $url,
				'user'  => $user,
				'pass'  => $pass,
				'saved' => time(),
			)
		);

		return true;
	}

	/**
	 * Forgets the connection.
	 *
	 * @return void
	 */
	public static function forget_all() {
		delete_site_option( self::OPTION );
	}

	/**
	 * The address of a path inside the folder of the backups.
	 *
	 * @param string $relative   Path inside the folder, without a leading slash.
	 * @param bool   $collection Whether it is a folder (trailing slash).
	 * @return string
	 */
	public static function url( $relative = '', $collection = false ) {
		$data = self::data();
		$url  = (string) ( $data['url'] ?? '' );
		$rel  = trim( (string) $relative, '/' );

		if ( '' !== $rel ) {
			$url .= '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $rel ) ) );
		}

		return $collection ? $url . '/' : $url;
	}

	/**
	 * One HTTP call.
	 *
	 * @param string              $method     Method.
	 * @param string              $url        Address.
	 * @param array<string,mixed> $headers    Extra headers.
	 * @param string              $body       Body.
	 * @param int                 $timeout    Seconds.
	 * @return array<string,mixed>|WP_Error The answer of the HTTP API.
	 */
	private static function call( $method, $url, array $headers = array(), $body = '', $timeout = 30 ) {
		$data = self::data();

		return wp_remote_request( // phpcs:ignore WordPress.WP.AlternativeFunctions -- not "safe": the webmaster chooses the server, which may sit on a private network or use another port. Only administrators can set it, and https with a checked certificate is required.
			$url,
			array(
				'method'      => $method,
				'timeout'     => $timeout,
				'redirection' => 0,
				'sslverify'   => true,
				'headers'     => array_merge(
					array(
						'Authorization' => 'Basic ' . base64_encode( (string) ( $data['user'] ?? '' ) . ':' . self::password() ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the HTTP Basic scheme.
					),
					$headers
				),
				'body'        => $body,
			)
		);
	}

	/**
	 * A call with a path inside the folder of the backups.
	 *
	 * @param string              $method     Method.
	 * @param string              $relative   Path inside the folder.
	 * @param bool                $collection Whether the path is a folder.
	 * @param array<string,mixed> $headers    Extra headers.
	 * @param string              $body       Body.
	 * @param int                 $timeout    Seconds.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function request( $method, $relative = '', $collection = false, array $headers = array(), $body = '', $timeout = 30 ) {
		return self::call( $method, self::url( $relative, $collection ), $headers, $body, $timeout );
	}

	/**
	 * The HTTP status of an answer (0 when the connection failed).
	 *
	 * @param array<string,mixed>|WP_Error $response Answer.
	 * @return int
	 */
	public static function status( $response ) {
		return is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );
	}

	/**
	 * Turns a failed answer into an error with a message the webmaster can act on.
	 *
	 * @param array<string,mixed>|WP_Error $response Answer.
	 * @return WP_Error
	 */
	public static function error( $response ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'vefbr_webdav_network', sprintf( /* translators: %s: technical error message */ __( 'The connection to the WebDAV server failed: %s', 'vefbackuprestore' ), $response->get_error_message() ) );
		}

		return self::http_error( self::status( $response ) );
	}

	/**
	 * The error for an HTTP status.
	 *
	 * @param int $code HTTP status.
	 * @return WP_Error
	 */
	private static function http_error( $code ) {
		switch ( true ) {
			case 401 === $code:
				$message = __( 'The server refused the user name or the password.', 'vefbackuprestore' );
				break;
			case 403 === $code:
				$message = __( 'The server does not allow this account to write in this folder.', 'vefbackuprestore' );
				break;
			case 404 === $code:
				$message = __( 'The folder was not found on the server. Check the address, and create the folder in your storage first if it does not exist.', 'vefbackuprestore' );
				break;
			case 405 === $code:
				$message = __( 'The server does not accept this operation at this address. Check that it is the WebDAV address of your storage.', 'vefbackuprestore' );
				break;
			case 409 === $code:
				$message = __( 'A folder of the address is missing on the server. Create it in your storage first.', 'vefbackuprestore' );
				break;
			case 413 === $code:
				$message = __( 'The server refuses files this large. Choose smaller parts in Settings → Performance.', 'vefbackuprestore' );
				break;
			case 423 === $code:
				$message = __( 'The file is locked on the server.', 'vefbackuprestore' );
				break;
			case 507 === $code:
				$message = __( 'The storage is full.', 'vefbackuprestore' );
				break;
			case $code >= 300 && $code < 400:
				$message = __( 'The server redirected the request to another address. Use the final WebDAV address of your storage (it must start with https://).', 'vefbackuprestore' );
				break;
			default:
				/* translators: %d: HTTP status code */
				$message = sprintf( __( 'The server answered with an unexpected error (HTTP %d).', 'vefbackuprestore' ), $code );
		}

		return new WP_Error( 'vefbr_webdav_http', $message, array( 'status' => $code ) );
	}

	/**
	 * Whether a failure is worth trying again later (the server is busy, the link dropped) and not a refusal.
	 *
	 * @param array<string,mixed>|WP_Error $response Answer.
	 * @return bool
	 */
	public static function is_temporary( $response ) {
		$code = self::status( $response );

		return 0 === $code || 408 === $code || 429 === $code || ( $code >= 500 && 507 !== $code );
	}

	/**
	 * What a folder or a file looks like to the server: PROPFIND with a depth of 0 (itself) or 1 (and its content).
	 *
	 * @param string $relative Path inside the folder of the backups.
	 * @param bool   $folder   Whether the path is a folder.
	 * @param int    $depth    0 or 1.
	 * @return array<int,array<string,mixed>>|null|WP_Error Entries (name, folder, size); null when it does not exist.
	 */
	public static function propfind( $relative, $folder, $depth ) {
		$response = self::request(
			'PROPFIND',
			$relative,
			$folder,
			array(
				'Depth'        => (string) (int) $depth,
				'Content-Type' => 'application/xml; charset=utf-8',
			),
			'<?xml version="1.0" encoding="utf-8"?><d:propfind xmlns:d="DAV:"><d:prop><d:resourcetype/><d:getcontentlength/></d:prop></d:propfind>'
		);

		$code = self::status( $response );

		if ( 404 === $code ) {
			return null;
		}

		if ( 207 !== $code ) {
			return self::error( $response );
		}

		return self::parse_multistatus( (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Reads the answer of a PROPFIND.
	 *
	 * @param string $xml Body.
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	private static function parse_multistatus( $xml ) {
		$previous = libxml_use_internal_errors( true );
		$doc      = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		if ( false === $doc ) {
			return new WP_Error( 'vefbr_webdav_xml', __( 'The server answered, but not in the WebDAV format. Check that the address is the WebDAV address of your storage.', 'vefbackuprestore' ) );
		}

		$doc->registerXPathNamespace( 'd', 'DAV:' );
		$entries = array();

		foreach ( (array) $doc->xpath( '//d:response' ) as $response ) {
			$response->registerXPathNamespace( 'd', 'DAV:' );
			$href = $response->xpath( 'd:href' );

			if ( empty( $href ) ) {
				continue;
			}

			$path   = (string) wp_parse_url( (string) $href[0], PHP_URL_PATH );
			$length = $response->xpath( './/d:getcontentlength' );

			$entries[] = array(
				'path'   => rawurldecode( $path ),
				'name'   => rawurldecode( basename( rtrim( $path, '/' ) ) ),
				'folder' => ! empty( $response->xpath( './/d:resourcetype/d:collection' ) ),
				'size'   => empty( $length ) ? null : (int) $length[0],
			);
		}

		return $entries;
	}

	/**
	 * Size of a file on the server.
	 *
	 * @param string $relative Path inside the folder.
	 * @return int|null|WP_Error Null when the file does not exist, -1 when the server does not tell the size.
	 */
	public static function file_size( $relative ) {
		$entries = self::propfind( $relative, false, 0 );

		if ( is_wp_error( $entries ) || null === $entries ) {
			return $entries;
		}

		if ( isset( $entries[0]['size'] ) ) {
			return (int) $entries[0]['size'];
		}

		// Some servers only tell the size of a file in the answer to HEAD.
		$head   = self::request( 'HEAD', $relative );
		$length = is_wp_error( $head ) ? '' : wp_remote_retrieve_header( $head, 'content-length' );

		return is_numeric( $length ) ? (int) $length : -1;
	}

	/**
	 * Creates a folder inside the folder of the backups. Does nothing when it exists.
	 *
	 * @param string $relative Path of the new folder.
	 * @return true|WP_Error
	 */
	public static function make_folder( $relative ) {
		$response = self::request( 'MKCOL', $relative, true );
		$code     = self::status( $response );

		// 405: the folder already exists.
		return ( $code >= 200 && $code < 300 ) || 405 === $code ? true : self::error( $response );
	}

	/**
	 * Deletes a file or a folder. A path that is already gone counts as deleted.
	 *
	 * @param string $relative   Path.
	 * @param bool   $collection Whether it is a folder.
	 * @return true|WP_Error
	 */
	public static function delete( $relative, $collection ) {
		$response = self::request( 'DELETE', $relative, $collection );
		$code     = self::status( $response );

		return ( $code >= 200 && $code < 300 ) || 404 === $code ? true : self::error( $response );
	}

	/**
	 * Writes a small text file.
	 *
	 * @param string $relative Path.
	 * @param string $content  Content.
	 * @return true|WP_Error
	 */
	public static function write_small( $relative, $content ) {
		$response = self::request( 'PUT', $relative, false, array( 'Content-Type' => 'application/octet-stream' ), $content, 60 );
		$code     = self::status( $response );

		return $code >= 200 && $code < 300 ? true : self::error( $response );
	}

	/**
	 * Reads a small text file.
	 *
	 * @param string $relative Path.
	 * @return string|null|WP_Error Null when it does not exist.
	 */
	public static function read_small( $relative ) {
		$response = self::request( 'GET', $relative, false, array(), '', 60 );
		$code     = self::status( $response );

		if ( 404 === $code ) {
			return null;
		}

		return 200 === $code ? (string) wp_remote_retrieve_body( $response ) : self::error( $response );
	}

	/**
	 * Sends a whole file with one PUT. The file is streamed from the disk, so a large part does not fill the memory.
	 *
	 * @param string $relative Path of the file on the server.
	 * @param string $path     Local file.
	 * @param int    $size     Size of the local file.
	 * @return array<string,mixed>|WP_Error The answer of the HTTP API.
	 */
	public static function put_file( $relative, $path, $size ) {
		return function_exists( 'curl_init' ) ? self::put_streamed( $relative, $path, $size ) : self::put_from_memory( $relative, $path, $size );
	}

	/**
	 * Seconds a PUT may take: about 50 KB per second at least, from one minute to fifteen.
	 *
	 * @param int $size Size of the file.
	 * @return int
	 */
	private static function put_timeout( $size ) {
		return (int) min( 900, max( 60, ceil( $size / 51200 ) ) );
	}

	/**
	 * The PUT, with cURL reading the file from the disk.
	 *
	 * @param string $relative Path of the file on the server.
	 * @param string $path     Local file.
	 * @param int    $size     Size of the local file.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function put_streamed( $relative, $path, $size ) {
		$handle = fopen( $path, 'rb' );

		if ( false === $handle ) {
			return new WP_Error( 'vefbr_local_read', __( 'The local file cannot be read.', 'vefbackuprestore' ) );
		}

		$stream = static function ( $curl ) use ( $handle, $size ) {
			curl_setopt( $curl, CURLOPT_UPLOAD, true );
			curl_setopt( $curl, CURLOPT_INFILE, $handle );
			curl_setopt( $curl, CURLOPT_INFILESIZE, $size );
		};

		add_action( 'http_api_curl', $stream );
		$response = self::request( 'PUT', $relative, false, array( 'Content-Type' => 'application/octet-stream' ), '', self::put_timeout( $size ) );
		remove_action( 'http_api_curl', $stream );
		fclose( $handle );

		return $response;
	}

	/**
	 * The PUT without cURL: the file is read into memory first, so only a modest file can go this way.
	 *
	 * @param string $relative Path of the file on the server.
	 * @param string $path     Local file.
	 * @param int    $size     Size of the local file.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function put_from_memory( $relative, $path, $size ) {
		if ( $size > self::MEMORY_LIMIT ) {
			return new WP_Error( 'vefbr_webdav_curl', __( 'This server cannot send large files to a WebDAV server: the PHP cURL extension is missing. Ask your host to enable it, or choose smaller parts in Settings → Performance.', 'vefbackuprestore' ) );
		}

		$content = file_get_contents( $path );

		if ( false === $content ) {
			return new WP_Error( 'vefbr_local_read', __( 'The local file cannot be read.', 'vefbackuprestore' ) );
		}

		return self::request( 'PUT', $relative, false, array( 'Content-Type' => 'application/octet-stream' ), $content, self::put_timeout( $size ) );
	}

	/**
	 * One step of the connection test. The test is cut in steps, one request of the screen each, so that a slow server
	 * never runs into the time limit of a single request and the screen can say which step failed.
	 *
	 * @param string $step   connect | folder | write | read | clean.
	 * @param string $folder Name of the test folder (from the "folder" step on).
	 * @return string|true|WP_Error The name of the test folder for the "folder" step, true for the others.
	 */
	public static function test_step( $step, $folder = '' ) {
		if ( ! self::is_configured() ) {
			return new WP_Error( 'vefbr_webdav_config', __( 'Save the address, the user name and the password first.', 'vefbackuprestore' ) );
		}

		if ( 'connect' === $step ) {
			$root = self::propfind( '', true, 0 );

			if ( is_wp_error( $root ) ) {
				return $root;
			}

			return null === $root ? self::http_error( 404 ) : true;
		}

		if ( 'folder' === $step ) {
			$folder = 'vefbr-test-' . strtolower( wp_generate_password( 6, false ) );
			$made   = self::make_folder( $folder );

			return is_wp_error( $made ) ? $made : $folder;
		}

		if ( 1 !== preg_match( '/^vefbr-test-[a-z0-9]{6}$/', $folder ) ) {
			return new WP_Error( 'vefbr_webdav_step', __( 'The test folder is not known. Start the test again.', 'vefbackuprestore' ) );
		}

		$sample = 'VEFbackupRestore ' . $folder;

		if ( 'write' === $step ) {
			return self::write_small( $folder . '/test.txt', $sample );
		}

		if ( 'read' === $step ) {
			$read = self::read_small( $folder . '/test.txt' );

			if ( is_wp_error( $read ) ) {
				return $read;
			}

			return $read === $sample ? true : new WP_Error( 'vefbr_webdav_read', __( 'The server accepted the test file but did not give back the same content.', 'vefbackuprestore' ) );
		}

		return self::delete( $folder, true );
	}
}
