<?php
/**
 * The Dropbox card of the "Online storage" screen: connect with the small window, see the account, test, disconnect.
 *
 * There is no folder to choose: Dropbox gives the plugin one private folder (Apps / VEFbackupRestore) and hides
 * the rest of the account. Each backup gets its own sub-folder inside it.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Screen_Dropbox {

	/**
	 * Prints the card.
	 *
	 * @return void
	 */
	public static function card() {
		$data      = VEFBR_Dropbox_Client::data();
		$connected = VEFBR_Dropbox_Client::is_connected() && ! VEFBR_Dropbox_Client::needs_reconnect();
		$ready     = ( new VEFBR_Destination_Dropbox() )->is_ready();

		if ( VEFBR_Dropbox_Client::needs_reconnect() ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Dropbox no longer accepts the saved connection.', 'vefbackuprestore' ) . '</strong> ' . esc_html__( 'The access was revoked from your Dropbox account. Connect again below. Until then, backups stay on the server.', 'vefbackuprestore' ) . '</p></div>';
		}
		?>
<section class="vefbr-card">
	<h2 class="vefbr-card__title"><span class="dashicons dashicons-cloud" aria-hidden="true"></span> <?php esc_html_e( 'Dropbox', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'Backups are copied to the folder Apps / VEFbackupRestore of your Dropbox. The plugin reaches nothing else in your account.', 'vefbackuprestore' ) ); ?> <?php if ( $connected ) {
			echo '<span class="vefbr-badge vefbr-badge--sent">' . esc_html__( 'connected', 'vefbackuprestore' ) . '</span>';
		} ?></h2>
		<?php if ( $connected ) : ?>
	<p><?php esc_html_e( 'Your Dropbox account is connected.', 'vefbackuprestore' ); ?></p>
	<p>
		<strong><?php esc_html_e( 'Backups go to:', 'vefbackuprestore' ); ?></strong>
			<?php echo esc_html( 'Apps / ' . VEFBR_Dropbox_Client::APP_FOLDER ); ?>
			<?php if ( $ready ) {
			echo '<span class="vefbr-badge vefbr-badge--sent">' . esc_html__( 'ready', 'vefbackuprestore' ) . '</span>';
		} ?>
	</p>
			<?php if ( ! VEFBR_Settings::get( 'dropbox_enabled' ) ) : ?>
	<p class="notice notice-warning inline">
				<?php
				printf(
					/* translators: %s: link to the storage settings */
					esc_html__( 'Sending to Dropbox is switched off. Switch it on in %s.', 'vefbackuprestore' ),
					'<a href="' . esc_url( VEFBR_Context::page_url( 'vefbackuprestore-settings', array( 'tab' => 'storage' ) ) ) . '">' . esc_html__( 'Settings → Storage', 'vefbackuprestore' ) . '</a>'
				);
				?>
	</p>
			<?php endif; ?>
	<div class="vefbr-actions">
		<button type="button" class="button" data-vefbr-test="dropbox_test" data-vefbr-target="vefbr-db-msg" <?php VEFBR_Admin_UI::hint( __( 'Checks that Dropbox answers and accepts files: a small test folder is created in the app folder, then deleted.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Test the connection', 'vefbackuprestore' ); ?></button>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline-form">
			<input type="hidden" name="action" value="vefbr_dropbox_disconnect" />
				<?php wp_nonce_field( 'vefbr_dropbox' ); ?>
			<button type="submit" class="button" <?php VEFBR_Admin_UI::hint( __( 'Cancels the authorization given to this site and forgets the account. Backups already in your Dropbox stay there.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Disconnect Dropbox', 'vefbackuprestore' ); ?></button>
		</form>
	</div>
	<p id="vefbr-db-msg" class="vefbr-gd__msg" role="status"></p>
		<?php else : ?>
	<p><?php esc_html_e( 'Send a copy of each backup to your own Dropbox. Click, sign in to Dropbox in the small window that opens, and you are done: there is no key to create.', 'vefbackuprestore' ); ?></p>
			<?php VEFBR_Screen_Google::connect_button( 'dropbox', __( 'Connect with Dropbox', 'vefbackuprestore' ) ); ?>
	<p class="description"><?php esc_html_e( 'The plugin will only reach its own folder, Apps / VEFbackupRestore, in your Dropbox, nothing else. The sign-in goes through v-images.com, the publisher of this plugin: that service only hands the authorization over to your site and keeps nothing. Your backups go from your site straight to your Dropbox; they never pass through v-images.com.', 'vefbackuprestore' ); ?></p>
		<?php endif; ?>
</section>
		<?php
	}
}
