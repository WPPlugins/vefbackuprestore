<?php
/**
 * The quick connection to an online storage account.
 *
 * Instead of asking the webmaster to create a key in a Google or Dropbox console, the plugin sends them to a
 * small relay run by the publisher (v-images.com). The relay holds the identity of the VEFbackupRestore
 * application at each service, shows the consent page, trades the authorization code for tokens and hands
 * them to this site once. It keeps nothing afterwards. Backups never pass through the relay: they go from this
 * site straight to the storage account.
 *
 * Nothing is sent to the relay until the webmaster clicks a connection button. Only these calls then leave the
 * site for it: the start of a connection, the pick-up of the tokens, the request for a new short-lived token (about once an hour while a backup runs)
 * and the cancellation of the authorization. They carry no content of the site.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Relay {

	/**
	 * Prefix of the transient that remembers a connection in progress.
	 */
	const PENDING_PREFIX = 'vefbr_relay_';

	/**
	 * The services the quick connection can reach.
	 *
	 * @var array<int,string>
	 */
	const PROVIDERS = array( 'google', 'dropbox' );

	/**
	 * Hooks the address the webmaster comes back to.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'admin_post_vefbr_relay_return', array( __CLASS__, 'handle_return' ) );
		add_action( 'network_admin_edit_vefbr_relay_return', array( __CLASS__, 'handle_return' ) );
	}

	/**
	 * Address of the relay. A filter lets a test server stand in for it.
	 *
	 * @return string
	 */
	public static function base_url() {
		/**
		 * Filters the address of the connection relay.
		 *
		 * @param string $url Address, without a slash at the end.
		 */
		return untrailingslashit( (string) apply_filters( 'vefbr_relay_url', 'https://v-images.com/wp-json/vefbr-relay/v1' ) );
	}

	/**
	 * The address the relay sends the webmaster back to.
	 *
	 * @return string
	 */
	public static function return_url() {
		if ( VEFBR_Context::is_network_mode() ) {
			return network_admin_url( 'edit.php?action=vefbr_relay_return' );
		}

		return admin_url( 'admin-post.php?action=vefbr_relay_return' );
	}

	/**
	 * Remembers a connection and returns the address of the relay that starts it.
	 *
	 * @param string $provider Service identifier.
	 * @param bool   $popup    Whether the connection runs in a small window.
	 * @return string|WP_Error
	 */
	public static function begin( $provider, $popup = false ) {
		if ( ! in_array( $provider, self::PROVIDERS, true ) ) {
			return new WP_Error( 'vefbr_relay_provider', __( 'Unknown storage service.', 'vefbackuprestore' ) );
		}

		$state  = bin2hex( random_bytes( 16 ) );
		$secret = bin2hex( random_bytes( 32 ) );

		set_transient(
			self::PENDING_PREFIX . $state,
			array(
				'user'     => get_current_user_id(),
				'provider' => $provider,
				'secret'   => $secret,
				'popup'    => (bool) $popup,
			),
			15 * MINUTE_IN_SECONDS
		);

		return add_query_arg(
			rawurlencode_deep(
				array(
					'return'    => self::return_url(),
					'state'     => $state,
					'challenge' => hash( 'sha256', $secret ),
					'lang'      => get_user_locale(),
				)
			),
			self::base_url() . '/start/' . $provider
		);
	}

	/**
	 * The webmaster comes back from the relay with a ticket: pick up the tokens and store them.
	 *
	 * @return void
	 */
	public static function handle_return() {
		if ( ! VEFBR_Context::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'vefbackuprestore' ), '', array( 'response' => 403 ) );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the relay redirects the browser here; the one-time "state" below plays the role of the nonce.
		$state  = isset( $_GET['state'] ) ? sanitize_key( wp_unslash( $_GET['state'] ) ) : '';
		$ticket = isset( $_GET['ticket'] ) ? sanitize_key( wp_unslash( $_GET['ticket'] ) ) : '';
		$error  = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable

		$pending = '' !== $state ? get_transient( self::PENDING_PREFIX . $state ) : false;

		if ( '' !== $state ) {
			delete_transient( self::PENDING_PREFIX . $state );
		}

		$provider = is_array( $pending ) ? (string) $pending['provider'] : '';
		$popup    = is_array( $pending ) && ! empty( $pending['popup'] );
		$label    = self::label( $provider );
		$result   = true;

		if ( ! is_array( $pending ) || get_current_user_id() !== (int) $pending['user'] ) {
			$result = new WP_Error( 'vefbr_state', __( 'The connection request has expired or does not come from this session. Start again.', 'vefbackuprestore' ) );
		} elseif ( 'denied' === $error ) {
			/* translators: %s: name of a storage service (Google Drive, Dropbox) */
			$result = new WP_Error( 'vefbr_denied', sprintf( __( '%s access was not granted.', 'vefbackuprestore' ), $label ) );
		} elseif ( 'scope' === $error ) {
			/* translators: %s: name of a storage service (Google Drive, Dropbox) */
			$result = new WP_Error( 'vefbr_scope', sprintf( __( 'The access to %s was not checked on the consent page. Connect again and keep it checked.', 'vefbackuprestore' ), $label ) );
		} elseif ( '' !== $error || 1 !== preg_match( '/^[a-f0-9]{64}$/', $ticket ) ) {
			/* translators: %s: name of a storage service (Google Drive, Dropbox) */
			$result = new WP_Error( 'vefbr_failed', sprintf( __( 'The connection to %s could not be made. Start again.', 'vefbackuprestore' ), $label ) );
		} else {
			$tokens = self::redeem( $ticket, (string) $pending['secret'] );
			$result = is_wp_error( $tokens ) ? $tokens : self::store_tokens( $provider, $tokens );
		}

		VEFBR_Notices::push( $result );

		$args = $popup ? array( 'vefbr_popup' => '1' ) : array();

		wp_safe_redirect( VEFBR_Context::page_url( 'vefbackuprestore-google', $args ) );
		exit;
	}

	/**
	 * Hands the tokens to the client of the service.
	 *
	 * @param string              $provider Service identifier.
	 * @param array<string,mixed> $tokens   Tokens given by the relay.
	 * @return true|string|WP_Error
	 */
	private static function store_tokens( $provider, array $tokens ) {
		if ( 'google' === $provider ) {
			return VEFBR_Google_Client::adopt_relay_tokens( $tokens );
		}

		if ( 'dropbox' === $provider && class_exists( 'VEFBR_Dropbox_Client' ) ) {
			return VEFBR_Dropbox_Client::adopt_relay_tokens( $tokens );
		}

		return new WP_Error( 'vefbr_relay_provider', __( 'Unknown storage service.', 'vefbackuprestore' ) );
	}

	/**
	 * Name of a service as shown to the webmaster.
	 *
	 * @param string $provider Service identifier.
	 * @return string
	 */
	public static function label( $provider ) {
		if ( 'google' === $provider ) {
			return __( 'Google Drive', 'vefbackuprestore' );
		}

		if ( 'dropbox' === $provider ) {
			return __( 'Dropbox', 'vefbackuprestore' );
		}

		return __( 'The storage service', 'vefbackuprestore' );
	}

	/**
	 * Picks up the tokens the relay kept for this site, once.
	 *
	 * @param string $ticket Ticket from the address.
	 * @param string $secret Secret that only this site knows.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function redeem( $ticket, $secret ) {
		return self::call(
			'/redeem',
			array(
				'ticket' => $ticket,
				'secret' => $secret,
			)
		);
	}

	/**
	 * A new short-lived token, from the long-lived one. The relay keeps nothing.
	 *
	 * @param string $provider      Service identifier.
	 * @param string $refresh_token Long-lived token.
	 * @return array{access_token:string,expires_in:int}|WP_Error
	 */
	public static function refresh( $provider, $refresh_token ) {
		$result = self::call(
			'/refresh',
			array(
				'provider'      => $provider,
				'refresh_token' => $refresh_token,
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( empty( $result['access_token'] ) ) {
			return new WP_Error( 'vefbr_no_token', __( 'The storage service did not return an access token.', 'vefbackuprestore' ) );
		}

		return array(
			'access_token' => (string) $result['access_token'],
			'expires_in'   => (int) ( $result['expires_in'] ?? 3000 ),
		);
	}

	/**
	 * Cancels the authorization at the service (best effort).
	 *
	 * @param string $provider Service identifier.
	 * @param string $token    Long-lived token (Google) or an access token (Dropbox).
	 * @return void
	 */
	public static function revoke( $provider, $token ) {
		if ( '' === $token ) {
			return;
		}

		self::call(
			'/revoke',
			array(
				'provider' => $provider,
				'token'    => $token,
			)
		);
	}

	/**
	 * Posts to the relay and decodes the answer.
	 *
	 * @param string              $path   Path after the address of the relay.
	 * @param array<string,mixed> $fields Fields.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function call( $path, array $fields ) {
		$response = wp_safe_remote_post(
			self::base_url() . $path,
			array(
				'timeout' => 20,
				'body'    => $fields,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'vefbr_relay_down', __( 'The quick connection service is not reachable right now.', 'vefbackuprestore' ) );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$json = json_decode( wp_remote_retrieve_body( $response ), true );
		$json = is_array( $json ) ? $json : array();

		if ( $code >= 200 && $code < 300 ) {
			return $json;
		}

		$reason = isset( $json['code'] ) && is_string( $json['code'] ) ? sanitize_key( $json['code'] ) : 'http_' . $code;

		if ( 'invalid_grant' === $reason || 'invalid_client' === $reason ) {
			return new WP_Error( $reason, __( 'The storage service no longer accepts the saved connection. Connect your account again.', 'vefbackuprestore' ), array( 'status' => $code ) );
		}

		if ( 'unknown_ticket' === $reason ) {
			return new WP_Error( $reason, __( 'The connection request has expired. Start again.', 'vefbackuprestore' ), array( 'status' => $code ) );
		}

		return new WP_Error( $reason, __( 'The quick connection service refused the request. Try again in a few minutes.', 'vefbackuprestore' ), array( 'status' => $code ) );
	}
}
