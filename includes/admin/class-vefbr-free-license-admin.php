<?php
/**
 * Free license (optional registration): the forms and the screens.
 *
 * A discreet invitation that can be closed, on the General screen of the plugin (never on the WordPress
 * dashboard), and a card on the License screen: the form, or the details of the license once registered. The logic itself
 * lives in VEFBR_Free_License.
 *
 * @package    VEFbackupRestore
 * @subpackage Admin
 * @since      0.1.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Forms and screens of the free license.
 *
 * @since 0.1.1
 */
class VEFBR_Free_License_Admin {

	/**
	 * Per-user one-time message (prefix of the transient).
	 *
	 * @var string
	 */
	const FLASH_PREFIX = 'vefbr_free_license_flash_';

	/**
	 * Page of VEFbackupRestore Pro on the site of the publisher.
	 */
	const PRO_URL = 'https://v-images.com/plugin-vefbackuprestore/';

	/**
	 * Whether the current user may manage the license: the site owner, never the temporary support account.
	 *
	 * @return bool
	 */
	public static function can_manage_account() {
		return VEFBR_Context::can_manage();
	}

	/**
	 * Address of the License screen.
	 *
	 * @return string
	 */
	public static function license_url() {
		return VEFBR_Context::page_url( 'vefbackuprestore-settings', array( 'tab' => 'license' ) );
	}

	/**
	 * Whether VEFbackupRestore Pro is offered here: to the site owner only, and not once the extension is loaded
	 * (it then has its own license card).
	 *
	 * @return bool
	 */
	public static function offers_pro() {
		return self::can_manage_account() && ! self::pro_loaded();
	}

	/**
	 * Whether the Pro extension is installed and running.
	 *
	 * @return bool
	 */
	public static function pro_loaded() {
		return defined( 'VEFBRPRO_VERSION' );
	}

	/**
	 * Register the form handler.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'admin_init', array( __CLASS__, 'maybe_handle' ) );
		add_action( 'admin_init', array( __CLASS__, 'redirect_former_pro_screen' ) );
	}

	/**
	 * The former "Pro" screen of the menu is now the License tab of the Settings: a saved link still arrives there.
	 *
	 * @return void
	 */
	public static function redirect_former_pro_screen() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- only picks the screen to show.

		if ( 'vefbackuprestore-pro' !== $page || isset( VEFBR_Admin::pages()['vefbackuprestore-pro'] ) || ! VEFBR_Context::can_manage() ) {
			return;
		}

		wp_safe_redirect( self::license_url() );
		exit;
	}

	/**
	 * Handle the forms of the invitation and of the card: register, send the email again, unregister, close the
	 * invitation. One nonce; the result is shown once after a redirect (never carried in the address, where every
	 * reload would show it again).
	 *
	 * @return void
	 */
	public static function maybe_handle() {
		if ( ! isset( $_POST['vefbr_free_license_nonce'] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['vefbr_free_license_nonce'] ) ), 'vefbr_free_license' ) ) {
			return;
		}

		if ( ! self::can_manage_account() ) {
			return;
		}

		$action = isset( $_POST['vefbr_free_license_action'] ) ? sanitize_key( wp_unslash( $_POST['vefbr_free_license_action'] ) ) : '';
		$result = 'error';
		$error  = '';

		switch ( $action ) {
			case 'register':
				if ( empty( $_POST['vefbr_free_license_consent'] ) ) {
					$error = __( 'Please tick the box to confirm you agree to be contacted.', 'vefbackuprestore' );
					break;
				}

				$done = VEFBR_Free_License::register( sanitize_email( wp_unslash( $_POST['vefbr_free_license_email'] ?? '' ) ) );

				if ( is_wp_error( $done ) ) {
					$error = $done->get_error_message();
				} else {
					$result = 'registered';
				}
				break;

			case 'resend':
				$record = VEFBR_Free_License::get();
				$done   = $record ? VEFBR_Free_License::register( $record['email'] ) : new WP_Error( 'vefbr_free_license_none', '' );

				if ( is_wp_error( $done ) ) {
					$error = $done->get_error_message();
				} else {
					$result = 'resent';
				}
				break;

			case 'unregister':
				$result = VEFBR_Free_License::unregister() ? 'unregistered' : 'unregistered_local';
				break;

			case 'dismiss':
				update_user_meta( get_current_user_id(), VEFBR_Free_License::DISMISS_META, 1 );
				$result = 'dismissed';
				break;
		}

		set_transient(
			self::FLASH_PREFIX . get_current_user_id(),
			array(
				'result' => $error ? 'error' : $result,
				'error'  => $error,
			),
			5 * MINUTE_IN_SECONDS
		);

		$referer = wp_get_referer();

		wp_safe_redirect( $referer ? $referer : self::about_url() );
		exit;
	}

	/**
	 * Whether the free license is offered here: to the site owner only (never to an outside helper),
	 * and not once VEFbackupRestore Pro is working, which has a license of its own.
	 *
	 * @return bool
	 */
	private static function is_offered() {
		return self::can_manage_account() && ! self::pro_loaded();
	}

	/**
	 * Address of the card, on the License screen.
	 *
	 * @return string
	 */
	private static function about_url() {
		return self::license_url() . '#vefbr-free-license';
	}

	/**
	 * Guide: a discreet invitation that can be closed while the site is not registered, or a short
	 * mention once it is.
	 *
	 * @return void
	 */
	public static function render_reminder() {
		if ( ! self::is_offered() ) {
			return;
		}

		VEFBR_Free_License::maybe_refresh_status();

		$record = VEFBR_Free_License::get();

		if ( $record ) {
			?>
			<p class="vefbr-lic-status">
				<span class="dashicons <?php echo VEFBR_Free_License::is_verified( $record ) ? 'dashicons-yes-alt' : 'dashicons-email-alt'; ?>" aria-hidden="true"></span>
				<?php
				echo VEFBR_Free_License::is_verified( $record )
					? esc_html__( 'Registered — thank you!', 'vefbackuprestore' )
					: esc_html__( 'Free license requested — please confirm it from the email you received.', 'vefbackuprestore' );
				?>
				<a href="<?php echo esc_url( self::about_url() ); ?>"><?php esc_html_e( 'Details', 'vefbackuprestore' ); ?></a>
			</p>
			<?php
			return;
		}

		if ( get_user_meta( get_current_user_id(), VEFBR_Free_License::DISMISS_META, true ) ) {
			return;
		}
		?>
		<div class="vefbr-lic-reminder">
			<span class="vefbr-lic-reminder__text">
				<span class="dashicons dashicons-tickets-alt" aria-hidden="true"></span>
				<?php esc_html_e( 'Get your free VEFbackupRestore license: a discount code on VEFbackupRestore Pro, news and faster support. Nothing changes in the plugin, it stays free and complete.', 'vefbackuprestore' ); ?>
			</span>
			<span class="vefbr-lic-reminder__actions">
				<a href="<?php echo esc_url( self::about_url() ); ?>" class="button button-small" <?php VEFBR_Admin_UI::hint( __( 'Opens the License tab, which explains the free license and what is sent if you register.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Learn more', 'vefbackuprestore' ); ?></a>
				<form method="post">
					<?php wp_nonce_field( 'vefbr_free_license', 'vefbr_free_license_nonce' ); ?>
					<input type="hidden" name="vefbr_free_license_action" value="dismiss" />
					<button type="submit" class="button-link" <?php VEFBR_Admin_UI::hint( __( 'Hides this reminder.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'No thanks', 'vefbackuprestore' ); ?></button>
				</form>
			</span>
		</div>
		<?php
	}

	/**
	 * License screen: the free license card, the invitation form or the details of the license once registered.
	 *
	 * @return void
	 */
	public static function render_card() {
		if ( ! self::is_offered() ) {
			return;
		}

		VEFBR_Free_License::maybe_refresh_status();

		$record = VEFBR_Free_License::get();
		$flash  = get_transient( self::FLASH_PREFIX . get_current_user_id() );

		if ( $flash ) {
			delete_transient( self::FLASH_PREFIX . get_current_user_id() );
		}

		$result = is_array( $flash ) ? (string) $flash['result'] : '';
		$error  = is_array( $flash ) ? (string) $flash['error'] : '';
		?>
		<section id="vefbr-free-license" class="vefbr-lic-card">
			<div class="vefbr-lic-card__head">
				<h2><span class="dashicons dashicons-tickets-alt" aria-hidden="true"></span> <?php esc_html_e( 'Free license', 'vefbackuprestore' ); ?></h2>
				<?php if ( $record && VEFBR_Free_License::is_verified( $record ) ) : ?>
					<span class="vefbr-lic-pill vefbr-lic-pill--ok"><?php esc_html_e( 'Registered', 'vefbackuprestore' ); ?></span>
				<?php elseif ( $record ) : ?>
					<span class="vefbr-lic-pill vefbr-lic-pill--wait"><?php esc_html_e( 'Waiting for confirmation', 'vefbackuprestore' ); ?></span>
				<?php else : ?>
					<span class="vefbr-lic-pill"><?php esc_html_e( 'Not registered', 'vefbackuprestore' ); ?></span>
				<?php endif; ?>
			</div>

			<?php if ( $error ) : ?>
				<div class="notice notice-error inline"><p><?php echo esc_html( $error ); ?></p></div>
			<?php elseif ( ( 'registered' === $result || 'resent' === $result ) && $record && ! VEFBR_Free_License::is_verified( $record ) ) : ?>
				<div class="notice notice-success inline"><p><?php esc_html_e( 'Done! An email is on its way with your key — click the link inside to confirm your address and receive your discount code.', 'vefbackuprestore' ); ?></p></div>
			<?php elseif ( 'unregistered' === $result ) : ?>
				<div class="notice notice-success inline"><p><?php esc_html_e( 'You are unregistered — your data has been deleted.', 'vefbackuprestore' ); ?></p></div>
			<?php elseif ( 'unregistered_local' === $result ) : ?>
				<div class="notice notice-warning inline"><p><?php esc_html_e( 'This site is unregistered, but the registration service could not be reached to delete your data. Write to us and we will delete it.', 'vefbackuprestore' ); ?></p></div>
			<?php endif; ?>

			<?php if ( $record ) : ?>
				<?php if ( ! VEFBR_Free_License::is_verified( $record ) ) : ?>
					<p>
						<?php
						printf(
							/* translators: %s: email address */
							esc_html__( 'Check your inbox (%s) and click the link to confirm your address. Your discount code is sent right after.', 'vefbackuprestore' ),
							esc_html( $record['email'] )
						);
						?>
					</p>
				<?php endif; ?>
				<table class="widefat striped vefbr-lic__details">
					<tbody>
						<tr><th scope="row"><?php esc_html_e( 'Email', 'vefbackuprestore' ); ?></th><td><?php echo esc_html( $record['email'] ); ?></td></tr>
						<tr><th scope="row"><?php esc_html_e( 'License key', 'vefbackuprestore' ); ?></th><td><code><?php echo esc_html( VEFBR_Free_License::masked_key( $record['key'] ) ); ?></code></td></tr>
						<?php if ( ! empty( $record['registered_at'] ) ) : ?>
							<tr><th scope="row"><?php esc_html_e( 'Registered on', 'vefbackuprestore' ); ?></th><td><?php echo esc_html( wp_date( get_option( 'date_format' ), (int) $record['registered_at'] ) ); ?></td></tr>
						<?php endif; ?>
					</tbody>
				</table>
				<?php self::render_code(); ?>
				<p class="description"><?php esc_html_e( 'It unlocks nothing: VEFbackupRestore works exactly the same with or without it. The key is attached to your support requests.', 'vefbackuprestore' ); ?></p>
				<div class="vefbr-lic-card__actions">
					<?php if ( ! VEFBR_Free_License::is_verified( $record ) ) : ?>
						<form method="post">
							<?php wp_nonce_field( 'vefbr_free_license', 'vefbr_free_license_nonce' ); ?>
							<input type="hidden" name="vefbr_free_license_action" value="resend" />
							<button type="submit" class="button" <?php VEFBR_Admin_UI::hint( __( 'Sends the confirmation email again to the address you gave.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Resend the email', 'vefbackuprestore' ); ?></button>
						</form>
					<?php endif; ?>
					<form method="post" class="vefbr-confirm" data-confirm="<?php echo esc_attr__( 'Unregister and delete your data?', 'vefbackuprestore' ); ?>">
						<?php wp_nonce_field( 'vefbr_free_license', 'vefbr_free_license_nonce' ); ?>
						<input type="hidden" name="vefbr_free_license_action" value="unregister" />
						<button type="submit" class="button-link-delete" <?php VEFBR_Admin_UI::hint( __( 'Deletes your registration and your data at V-IMAGES. The plugin keeps working the same.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Unregister', 'vefbackuprestore' ); ?></button>
					</form>
				</div>
			<?php else : ?>
				<p><?php esc_html_e( 'Register your copy for free: you receive a discount code on VEFbackupRestore Pro, news about VEFbackupRestore and the other plugins of V-IMAGES, and faster support (your key identifies your site when you write to us).', 'vefbackuprestore' ); ?></p>
				<p><strong><?php esc_html_e( 'VEFbackupRestore stays free and complete — the free license unlocks nothing and changes nothing in the plugin.', 'vefbackuprestore' ); ?></strong></p>
				<form method="post" class="vefbr-lic__form">
					<?php wp_nonce_field( 'vefbr_free_license', 'vefbr_free_license_nonce' ); ?>
					<input type="hidden" name="vefbr_free_license_action" value="register" />
					<p>
						<label for="vefbr_free_license_email"><?php esc_html_e( 'Email', 'vefbackuprestore' ); ?></label><br />
						<input type="email" id="vefbr_free_license_email" name="vefbr_free_license_email" class="regular-text" required value="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
					</p>
					<p>
						<label><input type="checkbox" name="vefbr_free_license_consent" value="1" required /> <?php echo esc_html( VEFBR_Free_License::consent_text() ); ?></label>
					</p>
					<p class="description">
						<?php
						printf(
							/* translators: %s: link to the privacy policy */
							esc_html__( 'Sent to V-IMAGES (v-images.com): this email, your site address, the VEFbackupRestore version and your site language. You will receive a confirmation email; nothing else is sent until you confirm. %s', 'vefbackuprestore' ),
							'<a href="' . esc_url( 'https://v-images.com/vefbackuprestore-privacy/' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Privacy policy', 'vefbackuprestore' ) . '</a>'
						);
						?>
					</p>
					<?php submit_button( __( 'Get my free license', 'vefbackuprestore' ), 'primary', 'submit', false, array( 'data-vefbr-hint' => __( 'Sends your email address and the details listed below to V-IMAGES, which then emails you a link to confirm.', 'vefbackuprestore' ) ) ); ?>
				</form>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * The discount code of the registration, with its conditions.
	 *
	 * @return void
	 */
	private static function render_code() {
		$code = VEFBR_Free_License::discount_code();

		if ( ! $code ) {
			return;
		}

		?>
		<div class="vefbr-lic__code">
			<p class="vefbr-lic__code-title"><strong><?php esc_html_e( 'Your discount code', 'vefbackuprestore' ); ?></strong></p>
			<p>
				<input type="text" readonly class="vefbr-lic__code-input code" value="<?php echo esc_attr( $code['code'] ); ?>" onfocus="this.select();" aria-label="<?php esc_attr_e( 'Your discount code', 'vefbackuprestore' ); ?>" />
				<?php if ( 'valid' !== $code['state'] ) : ?>
					<span class="vefbr-lic-pill vefbr-lic-pill--wait"><?php echo 'used' === $code['state'] ? esc_html__( 'Already used', 'vefbackuprestore' ) : esc_html__( 'Expired', 'vefbackuprestore' ); ?></span>
				<?php endif; ?>
			</p>
			<p class="description">
				<?php echo esc_html( $code['text'] ); ?>
			</p>
		</div>
		<?php
	}

	/**
	 * The License screen: the free license, the license of an extension, the versions.
	 *
	 * @return void
	 */
	public static function render_tab() {
		if ( ! self::can_manage_account() ) {
			return;
		}

		self::render_card();

		if ( self::offers_pro() ) {
			?>
			<section class="vefbr-lic-card">
				<div class="vefbr-lic-card__head">
					<h2><span class="dashicons dashicons-awards" aria-hidden="true"></span> <?php echo esc_html( 'VEFbackupRestore Pro' ); ?></h2>
					<span class="vefbr-lic-pill"><?php esc_html_e( 'Not installed', 'vefbackuprestore' ); ?></span>
				</div>
				<p><?php esc_html_e( 'Once VEFbackupRestore Pro is installed, its license key is entered here.', 'vefbackuprestore' ); ?></p>
			</section>
			<?php
		}

		/**
		 * Lets an extension print its own license card on the License screen.
		 */
		do_action( 'vefbr_license_cards' );

		VEFBR_Rollback::render_card();
	}
}
