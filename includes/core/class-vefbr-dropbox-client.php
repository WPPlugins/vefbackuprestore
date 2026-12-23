<?php
/**
 * Connection to Dropbox, and the few Dropbox calls the plugin needs.
 *
 * The connection is made with the quick connection (see VEFBR_Relay): a small window shows the Dropbox consent
 * page, nothing to create. The plugin only reaches its own "app folder" (Apps / VEFbackupRestore) in the
 * Dropbox of the webmaster; Dropbox hides everything else. The tokens stay on this site, encrypted, and the
 * backups go from this site straight to Dropbox.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Dropbox_Client {

	/**
	 * Option that holds the connection (encrypted refresh token, account).
	 */
	const OPTION = 'vefbr_dropbox';

	/**
	 * Transient that caches the access token.
	 */
	const TOKEN_TRANSIENT = 'vefbr_dbt';

	/**
	 * Name of the app folder, as registered at Dropbox (shown to the webmaster).
	 */
	const APP_FOLDER = 'VEFbackupRestore';

	/**
	 * Addresses of Dropbox. A filter lets a test server or a proxy stand in for them.
	 *
	 * @return array<string,string>
	 */
	public static function endpoints() {
		/**
		 * Filters the addresses used to talk to Dropbox.
		 *
		 * @param array<string,string> $endpoints api (calls with a JSON body), content (upload and download).
		 */
		return apply_filters(
			'vefbr_dropbox_endpoints',
			array(
				'api'     => 'https://api.dropboxapi.com/2',
				'content' => 'https://content.dropboxapi.com/2',
			)
		);
	}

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
	 * Saves the connection.
	 *
	 * @param array<string,mixed> $data Connection.
	 * @return void
	 */
	private static function store( array $data ) {
		update_site_option( self::OPTION, $data );
	}

	/**
	 * Whether an account is connected.
	 *
	 * @return bool
	 */
	public static function is_connected() {
		$data = self::data();

		return ! empty( $data['refresh'] ) && '' !== VEFBR_Crypto::decrypt( $data['refresh'] );
	}

	/**
	 * Whether Dropbox refused the saved authorization (revoked from the account): connect again.
	 *
	 * @return bool
	 */
	public static function needs_reconnect() {
		$data = self::data();

		return ! empty( $data['reconnect'] );
	}

	/**
	 * Stores the tokens the connection service handed over after the pop-up.
	 *
	 * @param array<string,mixed> $tokens Tokens: refresh_token, access_token, expires_in, account_id.
	 * @return true|string|WP_Error A message to show, or an error.
	 */
	public static function adopt_relay_tokens( array $tokens ) {
		if ( empty( $tokens['refresh_token'] ) || ! is_string( $tokens['refresh_token'] ) ) {
			return new WP_Error( 'vefbr_no_refresh', __( 'Dropbox did not return a long-lived authorization. Connect again.', 'vefbackuprestore' ) );
		}

		if ( ! VEFBR_Crypto::available() ) {
			return new WP_Error( 'vefbr_crypto', __( 'This server cannot encrypt the connection data (the PHP sodium extension is missing).', 'vefbackuprestore' ) );
		}

		self::store(
			array(
				'refresh'   => VEFBR_Crypto::encrypt( $tokens['refresh_token'] ),
				'connected' => time(),
			)
		);
		delete_transient( self::TOKEN_TRANSIENT );

		if ( ! empty( $tokens['access_token'] ) && is_string( $tokens['access_token'] ) ) {
			self::cache_token( $tokens['access_token'], (int) ( $tokens['expires_in'] ?? 14000 ) );
		}

		$account = self::rpc( '/users/get_current_account' );

		if ( ! is_wp_error( $account ) ) {
			$data          = self::data();
			$data['email'] = sanitize_email( (string) ( $account['email'] ?? '' ) );
			$data['name']  = sanitize_text_field( (string) ( $account['name']['display_name'] ?? '' ) );
			self::store( $data );
		}

		/* translators: %s: name of the app folder */
		return sprintf( __( 'Connected to Dropbox. Your backups will go to the "Apps / %s" folder.', 'vefbackuprestore' ), self::APP_FOLDER );
	}

	/**
	 * Forgets the account and tells Dropbox to cancel the authorization (with a fresh token: cancelling an
	 * expired one would leave the long-lived authorization alive).
	 *
	 * @return void
	 */
	public static function disconnect() {
		if ( self::is_connected() && ! self::needs_reconnect() ) {
			$token = self::access_token();

			if ( is_string( $token ) ) {
				VEFBR_Relay::revoke( 'dropbox', $token );
			}
		}

		delete_site_option( self::OPTION );
		delete_transient( self::TOKEN_TRANSIENT );
	}

	/**
	 * Removes everything this site keeps about Dropbox.
	 *
	 * @return void
	 */
	public static function forget_all() {
		self::disconnect();
	}

	/**
	 * A valid access token, refreshed when needed (through the connection service, which keeps nothing).
	 *
	 * @return string|WP_Error
	 */
	public static function access_token() {
		$cached = get_transient( self::TOKEN_TRANSIENT );

		if ( is_string( $cached ) && '' !== $cached ) {
			$token = VEFBR_Crypto::decrypt( $cached );

			if ( '' !== $token ) {
				return $token;
			}
		}

		$data = self::data();

		if ( ! self::is_connected() ) {
			return new WP_Error( 'vefbr_not_connected', __( 'Dropbox is not connected.', 'vefbackuprestore' ) );
		}

		$response = VEFBR_Relay::refresh( 'dropbox', VEFBR_Crypto::decrypt( $data['refresh'] ) );

		if ( is_wp_error( $response ) ) {
			if ( 'invalid_grant' === $response->get_error_code() || 'invalid_client' === $response->get_error_code() ) {
				$data['reconnect'] = 1;
				self::store( $data );

				return new WP_Error( 'vefbr_reconnect', __( 'Dropbox no longer accepts the saved connection. Connect your Dropbox account again.', 'vefbackuprestore' ) );
			}

			return $response;
		}

		self::cache_token( $response['access_token'], $response['expires_in'] );

		return $response['access_token'];
	}

	/**
	 * Keeps the access token (encrypted) until shortly before it expires.
	 *
	 * @param string $token   Token.
	 * @param int    $seconds Lifetime in seconds.
	 * @return void
	 */
	private static function cache_token( $token, $seconds ) {
		set_transient( self::TOKEN_TRANSIENT, VEFBR_Crypto::encrypt( $token ), max( 60, $seconds - 300 ) );
	}

	/**
	 * A call to the API with a JSON body (or none), with one token refresh and a few retries on temporary errors.
	 *
	 * @param string              $path Path after the API address (starts with "/").
	 * @param array<string,mixed> $body JSON body; empty for the calls that take no argument.
	 * @return array<string,mixed>|WP_Error Decoded answer (empty array for an empty answer).
	 */
	public static function rpc( $path, array $body = array() ) {
		$endpoints = self::endpoints();
		$attempt   = 0;
		$refresh   = false;

		while ( true ) {
			++$attempt;
			$token = self::access_token();

			if ( is_wp_error( $token ) ) {
				return $token;
			}

			$args = array(
				'method'  => 'POST',
				'timeout' => 30,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			);

			// Dropbox wants no body and no content type at all for the calls without argument.
			if ( ! empty( $body ) ) {
				$args['headers']['Content-Type'] = 'application/json; charset=utf-8';
				$args['body']                    = wp_json_encode( $body );
			}

			$response = wp_safe_remote_request( $endpoints['api'] . $path, $args );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

			if ( 401 === $code && ! $refresh ) {
				$refresh = true;
				delete_transient( self::TOKEN_TRANSIENT );
				continue;
			}

			if ( ( 0 === $code || 429 === $code || $code >= 500 ) && $attempt < 3 ) {
				sleep( min( 5, max( $attempt, (int) wp_remote_retrieve_header( $response, 'retry-after' ) ) ) );
				continue;
			}

			return self::decode( $response );
		}
	}

	/**
	 * A call to a content address (upload, download): the argument travels in a header, the data in the body.
	 *
	 * @param string              $path    Path after the content address.
	 * @param array<string,mixed> $arg     Argument.
	 * @param string              $body    Data to send (empty for a download).
	 * @param int                 $timeout Seconds.
	 * @return array<string,mixed>|WP_Error The answer of the HTTP API (not decoded).
	 */
	public static function content_request( $path, array $arg, $body = '', $timeout = 90 ) {
		$token = self::access_token();

		if ( is_wp_error( $token ) ) {
			return $token;
		}

		$endpoints = self::endpoints();

		return wp_safe_remote_request(
			$endpoints['content'] . $path,
			array(
				'method'      => 'POST',
				'timeout'     => $timeout,
				'redirection' => 0,
				'headers'     => array(
					'Authorization'   => 'Bearer ' . $token,
					'Dropbox-API-Arg' => wp_json_encode( $arg ),
					'Content-Type'    => 'application/octet-stream',
				),
				'body'        => $body,
			)
		);
	}

	/**
	 * Turns an HTTP answer from Dropbox into an array, or into an error with a readable message.
	 *
	 * @param array<string,mixed>|WP_Error $response Answer of the HTTP API.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function decode( $response ) {
		if ( is_wp_error( $response ) ) {
			// An error of this plugin (not connected, connect again) goes through as it is.
			if ( 0 === strpos( (string) $response->get_error_code(), 'vefbr_' ) ) {
				return $response;
			}

			return new WP_Error( 'vefbr_network', sprintf( /* translators: %s: technical error message */ __( 'The connection to Dropbox failed: %s', 'vefbackuprestore' ), $response->get_error_message() ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$json = '' === $body ? array() : json_decode( $body, true );

		if ( $code >= 200 && $code < 300 ) {
			return is_array( $json ) ? $json : array();
		}

		$summary = is_array( $json ) && isset( $json['error_summary'] ) ? (string) $json['error_summary'] : '';
		$reason  = '' !== $summary ? sanitize_key( (string) strtok( $summary, '/' ) ) : 'http_' . $code;

		if ( 'expired_access_token' === $reason || 'invalid_access_token' === $reason || 401 === $code ) {
			$message = __( 'Dropbox no longer accepts the saved connection. Connect your Dropbox account again.', 'vefbackuprestore' );
		} elseif ( 'insufficient_space' === $reason || false !== strpos( $summary, 'insufficient_space' ) ) {
			$message = __( 'Your Dropbox is full. Free some space or choose a larger plan.', 'vefbackuprestore' );
		} elseif ( '' !== $summary ) {
			$message = sprintf( /* translators: %s: error code given by Dropbox */ __( 'Dropbox refused the request (%s).', 'vefbackuprestore' ), mb_substr( wp_strip_all_tags( $summary ), 0, 120 ) );
		} else {
			$message = sprintf( /* translators: %d: HTTP status code */ __( 'Dropbox answered with the error %d.', 'vefbackuprestore' ), $code );
		}

		$info = array(
			'status'  => $code,
			'summary' => $summary,
		);

		if ( is_array( $json ) && isset( $json['error']['correct_offset'] ) ) {
			$info['correct_offset'] = (int) $json['error']['correct_offset'];
		}

		return new WP_Error( $reason, $message, $info );
	}

	/**
	 * Whether an error means that a path does not exist.
	 *
	 * @param WP_Error $error Error from this client.
	 * @return bool
	 */
	public static function is_not_found( WP_Error $error ) {
		$data = $error->get_error_data();

		return is_array( $data ) && ! empty( $data['summary'] ) && false !== strpos( (string) $data['summary'], 'not_found' );
	}

	/**
	 * Whether an error means that a path already exists.
	 *
	 * @param WP_Error $error Error from this client.
	 * @return bool
	 */
	public static function is_conflict( WP_Error $error ) {
		$data = $error->get_error_data();

		return is_array( $data ) && ! empty( $data['summary'] ) && false !== strpos( (string) $data['summary'], 'conflict' );
	}

	/**
	 * Creates a folder in the app folder. A folder that already exists is not an error.
	 *
	 * @param string $path Path, starting with "/".
	 * @return true|WP_Error
	 */
	public static function make_folder( $path ) {
		$result = self::rpc(
			'/files/create_folder_v2',
			array(
				'path'       => $path,
				'autorename' => false,
			)
		);

		if ( is_wp_error( $result ) && ! self::is_conflict( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Entries of a folder (every page).
	 *
	 * @param string $path Path ("" is the app folder).
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	public static function list_folder( $path ) {
		$result = self::rpc(
			'/files/list_folder',
			array(
				'path'      => $path,
				'recursive' => false,
				'limit'     => 1000,
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$entries = (array) ( $result['entries'] ?? array() );
		$pages   = 0;

		while ( ! empty( $result['has_more'] ) && ! empty( $result['cursor'] ) && $pages < 50 ) {
			++$pages;
			$result = self::rpc( '/files/list_folder/continue', array( 'cursor' => (string) $result['cursor'] ) );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$entries = array_merge( $entries, (array) ( $result['entries'] ?? array() ) );
		}

		return $entries;
	}

	/**
	 * Deletes a file or a folder (Dropbox keeps it in its "deleted files" for 30 days).
	 *
	 * @param string $path Path.
	 * @return true|WP_Error
	 */
	public static function delete( $path ) {
		$result = self::rpc( '/files/delete_v2', array( 'path' => $path ) );

		if ( is_wp_error( $result ) && ! self::is_not_found( $result ) ) {
			return $result;
		}

		return true;
	}

	/**
	 * Reads a small file.
	 *
	 * @param string $path Path.
	 * @return string|WP_Error The content.
	 */
	public static function read_small( $path ) {
		$response = self::content_request( '/files/download', array( 'path' => $path ), '', 30 );

		if ( is_wp_error( $response ) ) {
			return self::decode( $response );
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return self::decode( $response );
		}

		return (string) wp_remote_retrieve_body( $response );
	}

	/**
	 * Writes a small file (less than a few megabytes), replacing the one that is there.
	 *
	 * @param string $path    Path.
	 * @param string $content Content.
	 * @return true|WP_Error
	 */
	public static function write_small( $path, $content ) {
		$response = self::content_request(
			'/files/upload',
			array(
				'path'       => $path,
				'mode'       => 'overwrite',
				'autorename' => false,
				'mute'       => true,
			),
			$content,
			30
		);

		if ( is_wp_error( $response ) ) {
			return self::decode( $response );
		}

		$result = self::decode( $response );

		return is_wp_error( $result ) ? $result : true;
	}
}
