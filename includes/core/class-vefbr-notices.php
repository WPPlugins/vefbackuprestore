<?php
/**
 * One message shown on the next screen load, after a redirect (the return from Google, an action button).
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Notices {

	/**
	 * Remembers a message for the current user.
	 *
	 * @param true|string|WP_Error $result True or a text for a success, a WP_Error for a failure.
	 * @return void
	 */
	public static function push( $result ) {
		$user = get_current_user_id();

		if ( $user <= 0 ) {
			return;
		}

		if ( is_wp_error( $result ) ) {
			$notice = array(
				'type' => 'error',
				'text' => $result->get_error_message(),
			);
		} else {
			$notice = array(
				'type' => 'success',
				'text' => is_string( $result ) ? $result : __( 'Done.', 'vefbackuprestore' ),
			);
		}

		set_transient( 'vefbr_notice_' . $user, $notice, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Returns the remembered message and forgets it.
	 *
	 * @return array{type:string,text:string}|null
	 */
	public static function pop() {
		$user = get_current_user_id();

		if ( $user <= 0 ) {
			return null;
		}

		$notice = get_transient( 'vefbr_notice_' . $user );

		if ( false === $notice ) {
			return null;
		}

		delete_transient( 'vefbr_notice_' . $user );

		return is_array( $notice ) && isset( $notice['type'], $notice['text'] ) ? $notice : null;
	}

	/**
	 * Prints the remembered message, if any, in the usual WordPress style.
	 *
	 * @return void
	 */
	public static function render() {
		// The small connection window closes right after loading: it leaves the message for the window that opened it.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only.
		if ( isset( $_GET['vefbr_popup'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['vefbr_popup'] ) ) ) {
			return;
		}

		$notice = self::pop();

		if ( null === $notice ) {
			return;
		}

		printf(
			'<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>',
			'error' === $notice['type'] ? 'error' : 'success',
			esc_html( $notice['text'] )
		);
	}
}
