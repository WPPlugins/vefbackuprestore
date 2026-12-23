<?php
/**
 * Free license (optional registration): talks to the V-IMAGES licensing server and keeps the result locally.
 *
 * VEFbackupRestore stays free and complete, and will always remain free: this registration is only there to help the
 * publisher follow up and support the sites that choose to register. The free license unlocks NOTHING: the plugin behaves exactly the same
 * with or without it. It only creates a link between the site owner and the publisher: news, offers on the other
 * plugins, faster support (the key identifies the site when a support request is sent). It is offered, never
 * imposed: nothing is sent until the user fills in the form and ticks the consent box.
 *
 * Server side: VEFLicencingServer, REST routes vefls/v1/free-license (register), /status and /delete. Documented in
 * the "External services" section of the readme.
 *
 * @package    VEFbackupRestore
 * @subpackage Core
 * @since      0.1.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Optional free license registration.
 *
 * @since 0.1.1
 */
class VEFBR_Free_License {

	/**
	 * Address of the registration service of the publisher.
	 *
	 * @var string
	 */
	const API_BASE = 'https://v-images.com/wp-json/vefls/v1/free-license';

	/**
	 * Catalogue slug of the plugin on the licensing server (family rule: "{plugin}-free").
	 *
	 * @var string
	 */
	const PRODUCT = 'vefbackuprestore-free';

	/**
	 * Local record: key, email, status, registered_at.
	 *
	 * @var string
	 */
	const OPTION = 'vefbr_free_license';

	/**
	 * Throttles the status checks (set after a check).
	 *
	 * @var string
	 */
	const CHECK_TRANSIENT = 'vefbr_free_license_checked';

	/**
	 * User meta: this user closed the invitation of the Guide.
	 *
	 * @var string
	 */
	const DISMISS_META = 'vefbr_free_license_notice_dismissed';

	/**
	 * Status already checked during this page load (the invitation and the About card can both ask).
	 *
	 * @var bool
	 */
	private static $refreshed = false;

	/**
	 * The local record.
	 *
	 * @return array<string,mixed>|null Null when this site is not registered.
	 */
	public static function get() {
		$record = get_option( self::OPTION, null );

		return ( is_array( $record ) && ! empty( $record['key'] ) ) ? $record : null;
	}

	/**
	 * Whether the registration is confirmed by email.
	 *
	 * @return bool
	 */
	public static function is_confirmed() {
		$record = self::get();

		return $record && self::is_verified( $record );
	}

	/**
	 * Whether the address of a record is verified. A server that does not say (an older one) is read from the
	 * status, as before.
	 *
	 * @param array<string,mixed> $record Local record.
	 *
	 * @return bool
	 */
	public static function is_verified( array $record ) {
		return isset( $record['verified'] ) ? (bool) $record['verified'] : 'confirmed' === ( $record['status'] ?? '' );
	}

	/**
	 * The discount code given with the registration, once the address is verified.
	 *
	 * @return array{code:string,text:string,expires_at:string,state:string}|null
	 */
	public static function discount_code() {
		$record = self::get();

		if ( ! $record || ! self::is_verified( $record ) || empty( $record['code']['code'] ) ) {
			return null;
		}

		return $record['code'];
	}

	/**
	 * Keeps the part of an answer of the service that the screen shows: the verification and the code.
	 *
	 * @param array<string,mixed> $record Local record.
	 * @param array<string,mixed> $body   Answer of the service.
	 *
	 * @return array<string,mixed> The record.
	 */
	private static function apply_answer( array $record, array $body ) {
		$status             = (string) ( $body['status'] ?? $record['status'] );
		$record['status']   = 'confirmed' === $status ? 'confirmed' : 'pending';
		$record['verified'] = isset( $body['verified'] ) ? (bool) $body['verified'] : 'confirmed' === $status;

		if ( isset( $body['code'] ) && is_array( $body['code'] ) && ! empty( $body['code']['code'] ) ) {
			$record['code'] = array(
				'code'       => sanitize_text_field( (string) $body['code']['code'] ),
				'text'       => sanitize_text_field( (string) ( $body['code']['text'] ?? '' ) ),
				'expires_at' => sanitize_text_field( (string) ( $body['code']['expires_at'] ?? '' ) ),
				'state'      => in_array( $body['code']['state'] ?? '', array( 'valid', 'used', 'expired' ), true ) ? (string) $body['code']['state'] : 'valid',
			);
		} elseif ( isset( $body['verified'] ) ) {
			unset( $record['code'] );
		}

		return $record;
	}

	/**
	 * Consent text shown next to the checkbox. It is sent as it is with the registration, so the server keeps the
	 * exact wording the user agreed to, in the language of the user.
	 *
	 * @return string
	 */
	public static function consent_text() {
		return __( 'I agree to receive news and offers from V-IMAGES by email. I can unregister at any time.', 'vefbackuprestore' );
	}

	/**
	 * Register this site, or send the welcome email again for an existing registration (the server never creates a
	 * duplicate).
	 *
	 * @param string $email Email address typed by the user.
	 *
	 * @return true|WP_Error
	 */
	public static function register( $email ) {
		$email = sanitize_email( $email );

		if ( ! is_email( $email ) ) {
			return new WP_Error( 'vefbr_free_license_email', __( 'Please enter a valid email address.', 'vefbackuprestore' ) );
		}

		$body = self::request(
			'',
			array(
				'email'          => $email,
				'consent'        => 1,
				'consent_text'   => self::consent_text(),
				'product_slug'   => self::PRODUCT,
				'site_url'       => home_url( '/' ),
				'plugin_version' => VEFBR_VERSION,
				'locale'         => get_locale(),
			)
		);

		if ( is_wp_error( $body ) ) {
			return $body;
		}

		if ( empty( $body['success'] ) || empty( $body['key'] ) ) {
			$message = ! empty( $body['message'] ) ? sanitize_text_field( $body['message'] ) : __( 'The registration service returned an unexpected answer. Please try again later.', 'vefbackuprestore' );

			return new WP_Error( 'vefbr_free_license_refused', $message );
		}

		$previous = self::get();
		$record   = self::apply_answer(
			array(
				'key'           => sanitize_text_field( $body['key'] ),
				'email'         => sanitize_email( $body['email'] ?? $email ),
				'status'        => 'pending',
				'registered_at' => $previous ? $previous['registered_at'] : time(),
			),
			$body
		);

		update_option( self::OPTION, $record, false );

		// No throttle while the confirmation is pending: the next screen asks the server again, so a click on the link of the email shows at once.
		delete_transient( self::CHECK_TRANSIENT );

		return true;
	}

	/**
	 * Refresh the registration status. While the confirmation is pending: on each screen of the plugin that shows
	 * it (once per page load), so a click on the link of the email shows at once. Once confirmed: once a week. Only
	 * called when an administrator opens a screen of the plugin, never in the background.
	 *
	 * @return void
	 */
	public static function maybe_refresh_status() {
		$record = self::get();

		if ( self::$refreshed || ! $record ) {
			return;
		}

		self::$refreshed = true;

		if ( get_transient( self::CHECK_TRANSIENT ) ) {
			// Confirmed and checked this week, or the server was unreachable a moment ago: wait.
			return;
		}

		$body = self::request(
			'/status',
			array(
				'key'            => $record['key'],
				'site_url'       => home_url( '/' ),
				'plugin_version' => VEFBR_VERSION,
			)
		);

		if ( is_wp_error( $body ) ) {
			// Server unreachable: keep the local record and try again a little later.
			set_transient( self::CHECK_TRANSIENT, 1, self::is_verified( $record ) ? HOUR_IN_SECONDS : 5 * MINUTE_IN_SECONDS );

			return;
		}

		$status = $body['status'] ?? '';

		if ( 'unknown' === $status ) {
			// Deleted on the server (for example at the request of the user, by email).
			delete_option( self::OPTION );
			delete_transient( self::CHECK_TRANSIENT );

			return;
		}

		if ( in_array( $status, array( 'pending', 'confirmed', 'no_consent' ), true ) ) {
			$record = self::apply_answer( $record, $body );
			update_option( self::OPTION, $record, false );
		}

		if ( self::is_verified( $record ) ) {
			set_transient( self::CHECK_TRANSIENT, 1, WEEK_IN_SECONDS );
		}
	}

	/**
	 * Unregister this site: ask the server to delete the data, and always forget the local record, even when the
	 * server cannot be reached (the user can also ask by email; the next status check reconciles).
	 *
	 * @return bool True when the server confirmed the deletion.
	 */
	public static function unregister() {
		$record = self::get();
		$ok     = false;

		if ( $record ) {
			$body = self::request(
				'/delete',
				array(
					'key'      => $record['key'],
					'site_url' => home_url( '/' ),
				)
			);
			$ok   = ! is_wp_error( $body ) && ! empty( $body['success'] );
		}

		delete_option( self::OPTION );
		delete_transient( self::CHECK_TRANSIENT );

		return $ok;
	}

	/**
	 * The key as shown in the admin, partly hidden (for example VEFM-1A2B-••••-9Z8Y).
	 *
	 * @param string $key Full key.
	 *
	 * @return string
	 */
	public static function masked_key( $key ) {
		$parts = explode( '-', (string) $key );

		if ( count( $parts ) < 4 ) {
			return (string) $key;
		}

		return $parts[0] . '-' . $parts[1] . '-••••-' . end( $parts );
	}

	/**
	 * POST to the registration service and decode the JSON answer.
	 *
	 * @param string              $route '' (register), '/status' or '/delete'.
	 * @param array<string,mixed> $body  Request body.
	 *
	 * @return array<string,mixed>|WP_Error Decoded answer.
	 */
	private static function request( $route, array $body ) {
		$response = wp_remote_post(
			self::API_BASE . $route,
			array(
				'timeout' => 10,
				'body'    => $body,
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error( 'vefbr_free_license_network', __( 'The registration service could not be reached. Please try again later.', 'vefbackuprestore' ) );
		}

		$code    = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $decoded ) ) {
			return new WP_Error( 'vefbr_free_license_network', __( 'The registration service could not be reached. Please try again later.', 'vefbackuprestore' ) );
		}

		if ( 429 === $code ) {
			return new WP_Error( 'vefbr_free_license_busy', __( 'Too many attempts — please try again in a little while.', 'vefbackuprestore' ) );
		}

		return $decoded;
	}
}
