<?php
/**
 * Connection to Google Drive, and the few Drive calls the plugin needs (folders, upload sessions, trash).
 *
 * Two ways to connect, chosen by the webmaster:
 * - "relay" (default): a pop-up on the publisher's connection service (see VEFBR_Relay) shows the Google
 *   consent page. The webmaster creates no key. The access is limited to the folders and files the plugin
 *   creates itself ("drive.file"), and the backups go from this site straight to Google Drive.
 * - "own": the webmaster creates an OAuth client in their own Google Cloud project and enters its identifier
 *   and secret. Nothing is shared with the publisher. The whole Drive can then be browsed ("drive") or only
 *   what the plugin creates ("drive.file").
 *
 * In both ways the tokens stay on this site, encrypted. The plugin sends nothing to Google until the
 * webmaster connects an account.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Google_Client {

	/**
	 * Option that holds the connection (client, encrypted tokens, account, chosen folder).
	 */
	const OPTION = 'vefbr_google';

	/**
	 * Transient that caches the access token.
	 */
	const TOKEN_TRANSIENT = 'vefbr_gat';

	/**
	 * Prefix of the transient that remembers an authorization in progress.
	 */
	const STATE_PREFIX = 'vefbr_oauth_';

	/**
	 * Mime type of a Drive folder.
	 */
	const FOLDER_TYPE = 'application/vnd.google-apps.folder';

	/**
	 * Scope of the quick connection: only what the plugin creates.
	 */
	const SCOPE_FILES = 'https://www.googleapis.com/auth/drive.file';

	/**
	 * Name of the folder created for the backups by the quick connection.
	 */
	const DEFAULT_FOLDER = 'VEFbackupRestore';

	/**
	 * Hooks the callback of the authorization.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'admin_post_vefbr_google_callback', array( __CLASS__, 'handle_callback' ) );
		add_action( 'network_admin_edit_vefbr_google_callback', array( __CLASS__, 'handle_callback' ) );
	}

	/**
	 * End of every Google OAuth client ID (written in two parts: it is a text to match, not a resource to load).
	 *
	 * @return string
	 */
	public static function client_id_suffix() {
		return sprintf( '.apps.%s.com', 'googleusercontent' );
	}

	/**
	 * Addresses of Google. A filter lets a test server or a proxy stand in for them.
	 *
	 * @return array<string,string>
	 */
	public static function endpoints() {
		/**
		 * Filters the addresses used to talk to Google.
		 *
		 * @param array<string,string> $endpoints auth, token, revoke, api, upload.
		 */
		return apply_filters(
			'vefbr_google_endpoints',
			array(
				'auth'   => 'https://accounts.google.com/o/oauth2/v2/auth',
				'token'  => 'https://oauth2.googleapis.com/token',
				'revoke' => 'https://oauth2.googleapis.com/revoke',
				'api'    => 'https://www.googleapis.com/drive/v3',
				'upload' => 'https://www.googleapis.com/upload/drive/v3/files',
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
	 * The address Google sends the webmaster back to; it must be listed in the OAuth client.
	 *
	 * @return string
	 */
	public static function redirect_uri() {
		if ( VEFBR_Context::is_network_mode() ) {
			return network_admin_url( 'edit.php?action=vefbr_google_callback' );
		}

		return admin_url( 'admin-post.php?action=vefbr_google_callback' );
	}

	/**
	 * How the account is connected: "relay" (pop-up, no key to create) or "own" (the webmaster's own OAuth client).
	 * Without a choice, a saved client means "own" (sites connected before the quick connection existed).
	 *
	 * @return string
	 */
	public static function mode() {
		$data = self::data();

		if ( isset( $data['mode'] ) && in_array( $data['mode'], array( 'relay', 'own' ), true ) ) {
			return $data['mode'];
		}

		return ! empty( $data['client_id'] ) ? 'own' : 'relay';
	}

	/**
	 * Whether the quick connection is in use.
	 *
	 * @return bool
	 */
	public static function uses_relay() {
		return 'relay' === self::mode();
	}

	/**
	 * Whether the plugin can connect an account: nothing to enter with the quick connection, the OAuth client
	 * (identifier and secret) with the webmaster's own key.
	 *
	 * @return bool
	 */
	public static function has_client() {
		if ( self::uses_relay() ) {
			return true;
		}

		$data = self::data();

		return ! empty( $data['client_id'] ) && ! empty( $data['client_secret'] );
	}

	/**
	 * Switches between the quick connection and the webmaster's own key. The connected account is forgotten:
	 * its tokens belong to the other way of connecting.
	 *
	 * @param string $mode "relay" or "own".
	 * @return void
	 */
	public static function use_mode( $mode ) {
		$mode = 'own' === $mode ? 'own' : 'relay';

		if ( self::mode() === $mode ) {
			return;
		}

		self::disconnect();

		$data         = self::data();
		$data['mode'] = $mode;
		self::store( $data );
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
	 * Whether Google refused the saved authorization (revoked, expired, client changed): reconnect.
	 *
	 * @return bool
	 */
	public static function needs_reconnect() {
		$data = self::data();

		return ! empty( $data['reconnect'] );
	}

	/**
	 * Saves the OAuth client. Changing the client disconnects the account (its tokens belong to the old one).
	 *
	 * @param string $client_id Identifier ("....apps.googleusercontent.com").
	 * @param string $secret    Secret; empty keeps the secret already saved.
	 * @return true|WP_Error
	 */
	public static function save_client( $client_id, $secret ) {
		$client_id = trim( (string) $client_id );
		$secret    = trim( (string) $secret );
		$data      = self::data();

		if ( 1 !== preg_match( '/^[0-9A-Za-z._-]{10,200}\.apps\.googleusercontent\.com$/', $client_id ) ) {
			return new WP_Error( 'vefbr_client_id', sprintf( /* translators: %s: end of a Google client ID */ __( 'This does not look like a Google client ID. It ends with "%s".', 'vefbackuprestore' ), self::client_id_suffix() ) );
		}

		if ( '' === $secret && empty( $data['client_secret'] ) ) {
			return new WP_Error( 'vefbr_client_secret', __( 'Enter the client secret.', 'vefbackuprestore' ) );
		}

		if ( ! VEFBR_Crypto::available() ) {
			return new WP_Error( 'vefbr_crypto', __( 'This server cannot encrypt the connection data (the PHP sodium extension is missing).', 'vefbackuprestore' ) );
		}

		if ( ( $data['client_id'] ?? '' ) !== $client_id || self::uses_relay() ) {
			if ( self::is_connected() ) {
				self::disconnect();
			}

			$data = array();
		}

		$data['mode']      = 'own';
		$data['client_id'] = $client_id;

		if ( '' !== $secret ) {
			$data['client_secret'] = VEFBR_Crypto::encrypt( $secret );
		}

		self::store( $data );
		delete_transient( self::TOKEN_TRANSIENT );

		return true;
	}

	/**
	 * Builds the address of the Google consent page and remembers the request.
	 *
	 * @param string $access "full" (whole Drive) or "files" (only what the plugin creates).
	 * @return string|WP_Error
	 */
	public static function auth_url( $access ) {
		$data = self::data();

		if ( self::uses_relay() || ! self::has_client() ) {
			return new WP_Error( 'vefbr_no_client', __( 'Enter the Google client ID and secret first.', 'vefbackuprestore' ) );
		}

		$state    = bin2hex( random_bytes( 16 ) );
		$verifier = rtrim( strtr( base64_encode( random_bytes( 48 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE code verifier (RFC 7636), not obfuscation.
		$scope    = 'files' === $access ? 'https://www.googleapis.com/auth/drive.file' : 'https://www.googleapis.com/auth/drive';

		set_transient(
			self::STATE_PREFIX . $state,
			array(
				'user'     => get_current_user_id(),
				'verifier' => $verifier,
				'scope'    => $scope,
			),
			15 * MINUTE_IN_SECONDS
		);

		$endpoints = self::endpoints();

		return add_query_arg(
			array(
				'client_id'             => $data['client_id'],
				'redirect_uri'          => self::redirect_uri(),
				'response_type'         => 'code',
				'scope'                 => $scope,
				'access_type'           => 'offline',
				'prompt'                => 'consent',
				'state'                 => $state,
				'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', $verifier, true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE code challenge (RFC 7636).
				'code_challenge_method' => 'S256',
			),
			$endpoints['auth']
		);
	}

	/**
	 * Receives the webmaster coming back from Google, trades the code for tokens and goes back to the screen.
	 *
	 * @return void
	 */
	public static function handle_callback() {
		if ( ! VEFBR_Context::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'vefbackuprestore' ), '', array( 'response' => 403 ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Google redirects the browser here; the one-time "state" below plays the role of the nonce.
		$state = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_text_field( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable

		$request = '' !== $state ? get_transient( self::STATE_PREFIX . $state ) : false;

		if ( '' !== $state ) {
			delete_transient( self::STATE_PREFIX . $state );
		}

		$result = true;

		if ( ! is_array( $request ) || get_current_user_id() !== (int) $request['user'] ) {
			$result = new WP_Error( 'vefbr_state', __( 'The connection request has expired or does not come from this session. Start again.', 'vefbackuprestore' ) );
		} elseif ( '' !== $error ) {
			$result = new WP_Error( 'vefbr_denied', 'access_denied' === $error ? __( 'Google access was not granted.', 'vefbackuprestore' ) : __( 'Google refused the connection.', 'vefbackuprestore' ) );
		} elseif ( '' === $code ) {
			$result = new WP_Error( 'vefbr_no_code', __( 'Google did not send back an authorization code.', 'vefbackuprestore' ) );
		} else {
			$result = self::exchange_code( $code, $request );
		}

		if ( true === $result ) {
			$result = __( 'Connected to Google. Now choose the Drive folder.', 'vefbackuprestore' );
		}

		VEFBR_Notices::push( $result );

		wp_safe_redirect( VEFBR_Context::page_url( 'vefbackuprestore-google' ) );
		exit;
	}

	/**
	 * Trades the authorization code for a refresh token.
	 *
	 * @param string              $code    Code from Google.
	 * @param array<string,mixed> $request Request remembered when the webmaster left for Google.
	 * @return true|WP_Error
	 */
	private static function exchange_code( $code, array $request ) {
		$data      = self::data();
		$endpoints = self::endpoints();

		$response = self::post_form(
			$endpoints['token'],
			array(
				'client_id'     => $data['client_id'],
				'client_secret' => VEFBR_Crypto::decrypt( $data['client_secret'] ),
				'code'          => $code,
				'code_verifier' => $request['verifier'],
				'grant_type'    => 'authorization_code',
				'redirect_uri'  => self::redirect_uri(),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$granted = isset( $response['scope'] ) ? (string) $response['scope'] : '';

		if ( empty( $response['refresh_token'] ) ) {
			return new WP_Error( 'vefbr_no_refresh', __( 'Google did not return a long-lived authorization. Remove "VEFbackupRestore" from the apps of your Google account (myaccount.google.com/permissions), then connect again.', 'vefbackuprestore' ) );
		}

		if ( '' !== $granted && ! in_array( $request['scope'], explode( ' ', $granted ), true ) ) {
			return new WP_Error( 'vefbr_scope', __( 'The access to Google Drive was not checked on the Google consent page. Connect again and keep it checked.', 'vefbackuprestore' ) );
		}

		$data['refresh']   = VEFBR_Crypto::encrypt( (string) $response['refresh_token'] );
		$data['scope']     = $request['scope'];
		$data['connected'] = time();
		unset( $data['reconnect'], $data['email'], $data['name'] );
		self::store( $data );

		if ( ! empty( $response['access_token'] ) ) {
			self::cache_token( (string) $response['access_token'], (int) ( $response['expires_in'] ?? 3000 ) );
		}

		$about = self::api( 'GET', '/about', array( 'fields' => 'user(emailAddress,displayName)' ) );

		if ( ! is_wp_error( $about ) && isset( $about['user'] ) ) {
			$data          = self::data();
			$data['email'] = sanitize_email( (string) ( $about['user']['emailAddress'] ?? '' ) );
			$data['name']  = sanitize_text_field( (string) ( $about['user']['displayName'] ?? '' ) );
			self::store( $data );
		}

		return true;
	}

	/**
	 * Stores the tokens the connection service handed over after the pop-up, then makes sure a folder is ready.
	 *
	 * @param array<string,mixed> $tokens Tokens: refresh_token, access_token, expires_in, scope.
	 * @return true|string|WP_Error A message to show, or an error.
	 */
	public static function adopt_relay_tokens( array $tokens ) {
		if ( empty( $tokens['refresh_token'] ) || ! is_string( $tokens['refresh_token'] ) ) {
			return new WP_Error( 'vefbr_no_refresh', __( 'Google did not return a long-lived authorization. Remove "VEFbackupRestore" from the apps of your Google account (myaccount.google.com/permissions), then connect again.', 'vefbackuprestore' ) );
		}

		if ( ! VEFBR_Crypto::available() ) {
			return new WP_Error( 'vefbr_crypto', __( 'This server cannot encrypt the connection data (the PHP sodium extension is missing).', 'vefbackuprestore' ) );
		}

		$old  = self::data();
		$data = array(
			'mode'      => 'relay',
			'refresh'   => VEFBR_Crypto::encrypt( $tokens['refresh_token'] ),
			'scope'     => self::SCOPE_FILES,
			'connected' => time(),
		);

		// An own key saved earlier is kept, so the webmaster can go back to it.
		foreach ( array( 'client_id', 'client_secret' ) as $key ) {
			if ( isset( $old[ $key ] ) ) {
				$data[ $key ] = $old[ $key ];
			}
		}

		self::store( $data );
		delete_transient( self::TOKEN_TRANSIENT );

		if ( ! empty( $tokens['access_token'] ) && is_string( $tokens['access_token'] ) ) {
			self::cache_token( $tokens['access_token'], (int) ( $tokens['expires_in'] ?? 3000 ) );
		}

		$about = self::api( 'GET', '/about', array( 'fields' => 'user(emailAddress,displayName)' ) );
		$email = '';

		if ( ! is_wp_error( $about ) && isset( $about['user'] ) ) {
			$data          = self::data();
			$email         = sanitize_email( (string) ( $about['user']['emailAddress'] ?? '' ) );
			$data['email'] = $email;
			$data['name']  = sanitize_text_field( (string) ( $about['user']['displayName'] ?? '' ) );

			// Same account as before: the folder already chosen is kept (checked just below).
			if ( '' !== $email && ( $old['email'] ?? '' ) === $email && ! empty( $old['folder_id'] ) ) {
				$data['folder_id']   = $old['folder_id'];
				$data['folder_name'] = (string) ( $old['folder_name'] ?? '' );
				$data['folder_path'] = (string) ( $old['folder_path'] ?? '' );
			}

			self::store( $data );
		}

		$folder = self::ensure_default_folder();

		if ( is_wp_error( $folder ) ) {
			return $folder;
		}

		/* translators: %s: name of the Drive folder */
		return sprintf( __( 'Connected to Google. Your backups will go to the "%s" folder.', 'vefbackuprestore' ), $folder['name'] );
	}

	/**
	 * Makes sure a folder is chosen for the backups: the one already chosen if it still works, otherwise the
	 * "VEFbackupRestore" folder the plugin created earlier (shared by the sites connected to the same account),
	 * otherwise a new one at the root of the Drive. Every backup then gets its own sub-folder inside it, named
	 * after the site and the date. Only used with the quick connection, where the plugin sees nothing but what
	 * it creates itself.
	 *
	 * @return array<string,mixed>|WP_Error The folder (id, name).
	 */
	public static function ensure_default_folder() {
		$data = self::data();

		if ( ! empty( $data['folder_id'] ) ) {
			$check = self::check_folder( (string) $data['folder_id'] );

			if ( ! is_wp_error( $check ) ) {
				return $check;
			}
		}

		$found = self::api(
			'GET',
			'/files',
			array(
				'q'                         => "mimeType = '" . self::FOLDER_TYPE . "' and trashed = false and appProperties has { key='vefbr_root' and value='1' }",
				'orderBy'                   => 'createdTime',
				'pageSize'                  => 10,
				'supportsAllDrives'         => 'true',
				'includeItemsFromAllDrives' => 'true',
				'fields'                    => 'files(id,name,capabilities(canAddChildren))',
			)
		);

		if ( is_wp_error( $found ) ) {
			return $found;
		}

		$folder = null;

		foreach ( $found['files'] ?? array() as $file ) {
			if ( ! empty( $file['capabilities']['canAddChildren'] ) ) {
				$folder = array(
					'id'   => (string) $file['id'],
					'name' => (string) $file['name'],
				);
				break;
			}
		}

		if ( null === $folder ) {
			$folder = self::create_folder( self::DEFAULT_FOLDER, 'root', array( 'vefbr_root' => '1' ) );

			if ( is_wp_error( $folder ) ) {
				return $folder;
			}
		}

		self::set_folder( (string) $folder['id'], (string) $folder['name'], __( 'My Drive', 'vefbackuprestore' ) . ' / ' . (string) $folder['name'] );

		return array(
			'id'   => (string) $folder['id'],
			'name' => (string) $folder['name'],
		);
	}

	/**
	 * Forgets the account (and tells Google to cancel the authorization). The OAuth client is kept.
	 *
	 * @return void
	 */
	public static function disconnect() {
		$data      = self::data();
		$endpoints = self::endpoints();
		$refresh   = ! empty( $data['refresh'] ) ? VEFBR_Crypto::decrypt( $data['refresh'] ) : '';

		if ( '' !== $refresh ) {
			if ( self::uses_relay() ) {
				VEFBR_Relay::revoke( 'google', $refresh );
			} else {
				self::post_form( $endpoints['revoke'], array( 'token' => $refresh ) );
			}
		}

		foreach ( array( 'refresh', 'scope', 'connected', 'email', 'name', 'reconnect', 'folder_id', 'folder_name', 'folder_path' ) as $key ) {
			unset( $data[ $key ] );
		}

		self::store( $data );
		delete_transient( self::TOKEN_TRANSIENT );
	}

	/**
	 * Removes everything: the account and the OAuth client.
	 *
	 * @return void
	 */
	public static function forget_all() {
		self::disconnect();
		delete_site_option( self::OPTION );
	}

	/**
	 * Remembers the folder where the backups go.
	 *
	 * @param string $id   Drive folder ID.
	 * @param string $name Folder name.
	 * @param string $path Path shown to the webmaster.
	 * @return void
	 */
	public static function set_folder( $id, $name, $path ) {
		$data                = self::data();
		$data['folder_id']   = $id;
		$data['folder_name'] = $name;
		$data['folder_path'] = $path;
		self::store( $data );
	}

	/**
	 * A valid access token, refreshed when needed.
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

		if ( ! self::is_connected() || ! self::has_client() ) {
			return new WP_Error( 'vefbr_not_connected', __( 'Google Drive is not connected.', 'vefbackuprestore' ) );
		}

		if ( self::uses_relay() ) {
			$response = VEFBR_Relay::refresh( 'google', VEFBR_Crypto::decrypt( $data['refresh'] ) );
		} else {
			$endpoints = self::endpoints();
			$response  = self::post_form(
				$endpoints['token'],
				array(
					'client_id'     => $data['client_id'],
					'client_secret' => VEFBR_Crypto::decrypt( $data['client_secret'] ),
					'refresh_token' => VEFBR_Crypto::decrypt( $data['refresh'] ),
					'grant_type'    => 'refresh_token',
				)
			);
		}

		if ( is_wp_error( $response ) ) {
			if ( 'invalid_grant' === $response->get_error_code() || 'invalid_client' === $response->get_error_code() ) {
				$data['reconnect'] = 1;
				self::store( $data );

				return new WP_Error( 'vefbr_reconnect', __( 'Google no longer accepts the saved connection. Connect your Google account again.', 'vefbackuprestore' ) );
			}

			return $response;
		}

		if ( empty( $response['access_token'] ) ) {
			return new WP_Error( 'vefbr_no_token', __( 'Google did not return an access token.', 'vefbackuprestore' ) );
		}

		self::cache_token( (string) $response['access_token'], (int) ( $response['expires_in'] ?? 3000 ) );

		return (string) $response['access_token'];
	}

	/**
	 * Keeps the access token (encrypted) until shortly before it expires.
	 *
	 * @param string $token   Token.
	 * @param int    $seconds Lifetime in seconds.
	 * @return void
	 */
	private static function cache_token( $token, $seconds ) {
		set_transient( self::TOKEN_TRANSIENT, VEFBR_Crypto::encrypt( $token ), max( 60, $seconds - 120 ) );
	}

	/**
	 * Posts a form to Google.
	 *
	 * @param string              $url    Address.
	 * @param array<string,mixed> $fields Fields.
	 * @return array<string,mixed>|WP_Error Decoded answer.
	 */
	private static function post_form( $url, array $fields ) {
		$response = wp_safe_remote_post(
			$url,
			array(
				'timeout' => 20,
				'body'    => $fields,
			)
		);

		return self::decode( $response );
	}

	/**
	 * A call to the Drive API, with one token refresh and a few retries on temporary errors.
	 *
	 * @param string              $method HTTP method.
	 * @param string              $path   Path after the API address (starts with "/").
	 * @param array<string,mixed> $query  Query string.
	 * @param array<string,mixed> $body   JSON body (for POST and PATCH).
	 * @return array<string,mixed>|WP_Error Decoded answer (empty array for an empty answer).
	 */
	public static function api( $method, $path, array $query = array(), array $body = array() ) {
		$endpoints = self::endpoints();
		$url       = $endpoints['api'] . $path;

		if ( ! empty( $query ) ) {
			$url = add_query_arg( rawurlencode_deep( $query ), $url );
		}

		$attempt = 0;
		$refresh = false;

		while ( true ) {
			++$attempt;
			$token = self::access_token();

			if ( is_wp_error( $token ) ) {
				return $token;
			}

			$args = array(
				'method'  => $method,
				'timeout' => 30,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			);

			if ( ! empty( $body ) ) {
				$args['headers']['Content-Type'] = 'application/json; charset=utf-8';
				$args['body']                    = wp_json_encode( $body );
			}

			$response = wp_safe_remote_request( $url, $args );
			$code     = is_wp_error( $response ) ? 0 : (int) wp_remote_retrieve_response_code( $response );

			if ( 401 === $code && ! $refresh ) {
				// The token was cancelled before it expired: get a new one once.
				$refresh = true;
				delete_transient( self::TOKEN_TRANSIENT );
				continue;
			}

			if ( ( 0 === $code || 429 === $code || $code >= 500 ) && $attempt < 3 ) {
				sleep( $attempt );
				continue;
			}

			return self::decode( $response );
		}
	}

	/**
	 * Turns an HTTP answer from Google into an array, or into an error with a readable message.
	 *
	 * @param array<string,mixed>|WP_Error $response Answer of the HTTP API.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function decode( $response ) {
		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'vefbr_network', sprintf( /* translators: %s: technical error message */ __( 'The connection to Google failed: %s', 'vefbackuprestore' ), $response->get_error_message() ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$json = '' === $body ? array() : json_decode( $body, true );

		if ( $code >= 200 && $code < 300 ) {
			return is_array( $json ) ? $json : array();
		}

		$reason  = 'http_' . $code;
		$message = '';

		if ( is_array( $json ) ) {
			if ( isset( $json['error'] ) && is_string( $json['error'] ) ) {
				$reason  = sanitize_key( $json['error'] );
				$message = isset( $json['error_description'] ) ? (string) $json['error_description'] : '';
			} elseif ( isset( $json['error']['message'] ) ) {
				$message = (string) $json['error']['message'];
				$reason  = isset( $json['error']['errors'][0]['reason'] ) ? sanitize_key( (string) $json['error']['errors'][0]['reason'] ) : $reason;
			}
		}

		$message = '' !== $message ? mb_substr( wp_strip_all_tags( $message ), 0, 300 ) : sprintf( /* translators: %d: HTTP status code */ __( 'Google answered with the error %d.', 'vefbackuprestore' ), $code );

		return new WP_Error( $reason, $message, array( 'status' => $code ) );
	}

	/**
	 * Folders inside a folder (or the special entries "root", "shared" and "drives").
	 *
	 * @param string $parent_id Folder ID, "root" for My Drive, "shared" for the folders shared with the
	 *                       webmaster, "drives" for the shared drives.
	 * @param string $page   Page token from a previous call.
	 * @return array{folders:array<int,array<string,mixed>>,next:string}|WP_Error
	 */
	public static function list_folders( $parent_id, $page = '' ) {
		$parent_id = (string) $parent_id;

		if ( 'drives' === $parent_id ) {
			$query = array(
				'pageSize' => 100,
				'fields'   => 'nextPageToken,drives(id,name,capabilities(canAddChildren))',
			);

			if ( '' !== $page ) {
				$query['pageToken'] = $page;
			}

			$result = self::api( 'GET', '/drives', $query );

			if ( is_wp_error( $result ) ) {
				return $result;
			}

			$folders = array();

			foreach ( $result['drives'] ?? array() as $drive ) {
				$folders[] = array(
					'id'   => (string) $drive['id'],
					'name' => (string) $drive['name'],
					'add'  => ! empty( $drive['capabilities']['canAddChildren'] ),
				);
			}

			return array(
				'folders' => $folders,
				'next'    => (string) ( $result['nextPageToken'] ?? '' ),
			);
		}

		if ( 'shared' === $parent_id ) {
			$q = "sharedWithMe = true and mimeType = '" . self::FOLDER_TYPE . "' and trashed = false";
		} elseif ( 'root' === $parent_id || 1 === preg_match( '/^[A-Za-z0-9_-]{5,128}$/', $parent_id ) ) {
			$q = "'" . $parent_id . "' in parents and mimeType = '" . self::FOLDER_TYPE . "' and trashed = false";
		} else {
			return new WP_Error( 'vefbr_bad_folder', __( 'This folder identifier is not valid.', 'vefbackuprestore' ) );
		}

		$query = array(
			'q'                         => $q,
			'orderBy'                   => 'name',
			'pageSize'                  => 100,
			'supportsAllDrives'         => 'true',
			'includeItemsFromAllDrives' => 'true',
			'fields'                    => 'nextPageToken,files(id,name,capabilities(canAddChildren))',
		);

		if ( '' !== $page ) {
			$query['pageToken'] = $page;
		}

		$result = self::api( 'GET', '/files', $query );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$folders = array();

		foreach ( $result['files'] ?? array() as $file ) {
			$folders[] = array(
				'id'   => (string) $file['id'],
				'name' => (string) $file['name'],
				'add'  => ! empty( $file['capabilities']['canAddChildren'] ),
			);
		}

		return array(
			'folders' => $folders,
			'next'    => (string) ( $result['nextPageToken'] ?? '' ),
		);
	}

	/**
	 * Checks that a folder exists, can receive files, and is not in the trash.
	 *
	 * @param string $id Folder ID ("root" is accepted).
	 * @return array<string,mixed>|WP_Error The folder (id, name).
	 */
	public static function check_folder( $id ) {
		if ( 'root' !== $id && 1 !== preg_match( '/^[A-Za-z0-9_-]{5,128}$/', (string) $id ) ) {
			return new WP_Error( 'vefbr_bad_folder', __( 'This folder identifier is not valid.', 'vefbackuprestore' ) );
		}

		$file = self::api(
			'GET',
			'/files/' . rawurlencode( $id ),
			array(
				'supportsAllDrives' => 'true',
				'fields'            => 'id,name,mimeType,trashed,capabilities(canAddChildren)',
			)
		);

		if ( is_wp_error( $file ) ) {
			return $file;
		}

		if ( self::FOLDER_TYPE !== ( $file['mimeType'] ?? '' ) ) {
			return new WP_Error( 'vefbr_not_folder', __( 'This is not a folder.', 'vefbackuprestore' ) );
		}

		if ( ! empty( $file['trashed'] ) ) {
			return new WP_Error( 'vefbr_trashed', __( 'This folder is in the Google Drive trash.', 'vefbackuprestore' ) );
		}

		if ( empty( $file['capabilities']['canAddChildren'] ) ) {
			return new WP_Error( 'vefbr_read_only', __( 'You cannot add files to this folder. Choose a folder you can edit.', 'vefbackuprestore' ) );
		}

		return array(
			'id'   => (string) $file['id'],
			'name' => (string) ( $file['name'] ?? '' ),
		);
	}

	/**
	 * Creates a folder.
	 *
	 * @param string               $name       Name.
	 * @param string               $parent_id     Parent folder ID.
	 * @param array<string,string> $properties Private properties set on the folder (used to recognise it later).
	 * @return array<string,mixed>|WP_Error The folder (id, name).
	 */
	public static function create_folder( $name, $parent_id, array $properties = array() ) {
		$body = array(
			'name'     => $name,
			'mimeType' => self::FOLDER_TYPE,
			'parents'  => array( $parent_id ),
		);

		if ( ! empty( $properties ) ) {
			$body['appProperties'] = $properties;
		}

		return self::api(
			'POST',
			'/files',
			array(
				'supportsAllDrives' => 'true',
				'fields'            => 'id,name',
			),
			$body
		);
	}

	/**
	 * Moves a file or folder to the Drive trash (it can be restored from there for 30 days).
	 *
	 * @param string $id File ID.
	 * @return true|WP_Error
	 */
	public static function trash( $id ) {
		$result = self::api(
			'PATCH',
			'/files/' . rawurlencode( $id ),
			array(
				'supportsAllDrives' => 'true',
				'fields'            => 'id',
			),
			array( 'trashed' => true )
		);

		return is_wp_error( $result ) ? $result : true;
	}

	/**
	 * Deletes a file for good (used only for the small test folder the plugin created itself).
	 *
	 * @param string $id File ID.
	 * @return true|WP_Error
	 */
	public static function delete_permanently( $id ) {
		$result = self::api( 'DELETE', '/files/' . rawurlencode( $id ), array( 'supportsAllDrives' => 'true' ) );

		return is_wp_error( $result ) ? $result : true;
	}
}
