<?php
/**
 * The WebDAV card of the "Online storage" screen: any WebDAV folder (Nextcloud, ownCloud, kDrive, a NAS…).
 *
 * The webmaster types the address of the folder, the user name and a password. The password is encrypted, never
 * printed again and never sent anywhere else than to this address, over https.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Screen_Webdav {

	/**
	 * Prints the card.
	 *
	 * @return void
	 */
	public static function card() {
		$data       = VEFBR_Webdav_Client::data();
		$configured = VEFBR_Webdav_Client::is_configured();
		$ready      = ( new VEFBR_Destination_Webdav() )->is_ready();
		$crypto     = VEFBR_Crypto::available();
		?>
<section class="vefbr-card" id="vefbr-webdav">
	<h2 class="vefbr-card__title"><span class="dashicons dashicons-networking" aria-hidden="true"></span> <?php esc_html_e( 'WebDAV', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'WebDAV is the standard way to reach a folder of a cloud or server with an address, a user name and a password. Nextcloud, ownCloud and kDrive offer it.', 'vefbackuprestore' ) ); ?> <?php if ( $ready ) {
			echo '<span class="vefbr-badge vefbr-badge--sent">' . esc_html__( 'ready', 'vefbackuprestore' ) . '</span>';
		} ?></h2>
	<p><?php esc_html_e( 'Send a copy of each backup to a folder of your own cloud or server, with no big platform in between: Nextcloud, ownCloud, kDrive, a NAS, or any host that offers WebDAV.', 'vefbackuprestore' ); ?></p>
		<?php if ( ! $crypto ) : ?>
	<p class="notice notice-error inline"><?php esc_html_e( 'This server cannot encrypt the password (the PHP sodium extension is missing), so WebDAV is unavailable.', 'vefbackuprestore' ); ?></p>
	</section>
			<?php
			return;
		endif;
		?>
	<p class="description"><?php esc_html_e( 'Three fields, in this order: the WebDAV address of the folder, the user name, then the password. If your host gives an access token, its identifier is the user name and its secret is the password.', 'vefbackuprestore' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="vefbr_webdav_save" />
		<?php wp_nonce_field( 'vefbr_webdav' ); ?>
		<table class="form-table vefbr-form" role="presentation">
		<?php
		VEFBR_Admin_UI::field(
			array(
				'key'         => 'webdav_url',
				'name'        => 'webdav_url',
				'type'        => 'text',
				'label'       => __( 'WebDAV address (URL of the folder)', 'vefbackuprestore' ),
				'tip'         => __( 'The WebDAV address of an existing folder, in one piece: the address of the server followed by the name of the folder where the backups go. Each backup gets its own sub-folder inside it. Only https is accepted.', 'vefbackuprestore' ),
				'value'       => (string) ( $data['url'] ?? '' ),
				'placeholder' => 'https://cloud.example.com/remote.php/dav/files/you/Backups',
				'help'        => __( 'This is the only address to give: there is no separate field for the server. Nextcloud and ownCloud: the settings of the Files app show the WebDAV address; add the name of the folder at the end. kDrive: https://ID.connect.kdrive.infomaniak.com/Backups, with your kDrive number as ID. Other hosts: use the WebDAV address they give you, then the name of a folder that already exists.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'   => 'webdav_user',
				'name'  => 'webdav_user',
				'type'  => 'text',
				'label' => __( 'User name', 'vefbackuprestore' ),
				'tip'   => __( 'The account that has access to the folder, as your host gives it: often your email address. If your host gives an access token made of an identifier and a secret, the identifier goes here and the secret in the next field.', 'vefbackuprestore' ),
				'value' => (string) ( $data['user'] ?? '' ),
			)
		);
		?>
			<tr class="vefbr-field">
				<th scope="row"><label for="vefbr-webdav-pass"><?php esc_html_e( 'Password', 'vefbackuprestore' ); ?></label> <?php VEFBR_Admin_UI::print_tip( __( 'The password of the account, or the secret of the access token if your host gives one. If your host offers application passwords or tokens, create one for this plugin instead of using your main password. It is stored encrypted and never shown again. Leave the field empty to keep the saved one.', 'vefbackuprestore' ) ); ?></th>
				<td>
					<input type="password" id="vefbr-webdav-pass" name="webdav_pass" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo $configured ? esc_attr__( 'saved: leave empty to keep it', 'vefbackuprestore' ) : ''; ?>" />
				</td>
			</tr>
		</table>
		<p class="vefbr-gd__bar">
			<button type="submit" class="button button-primary" <?php VEFBR_Admin_UI::hint( __( 'Saves the address, the user name and the password. The password is stored encrypted.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Save', 'vefbackuprestore' ); ?></button>
		<?php if ( $configured ) : ?>
			<button type="button" class="button" data-vefbr-steps="webdav_test" data-vefbr-target="vefbr-webdav-msg" <?php VEFBR_Admin_UI::hint( __( 'Checks that the WebDAV folder answers and accepts files, with the address, user name and password saved here.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Test the connection', 'vefbackuprestore' ); ?></button>
		<?php endif; ?>
		</p>
	</form>
	<p id="vefbr-webdav-msg" class="vefbr-gd__msg" role="status"></p>
		<?php if ( $configured && ! VEFBR_Settings::get( 'webdav_enabled' ) ) : ?>
	<p class="notice notice-warning inline">
			<?php
			printf(
				/* translators: %s: link to the storage settings */
				esc_html__( 'Sending to WebDAV is switched off. Switch it on in %s.', 'vefbackuprestore' ),
				'<a href="' . esc_url( VEFBR_Context::page_url( 'vefbackuprestore-settings', array( 'tab' => 'storage' ) ) ) . '">' . esc_html__( 'Settings → Storage', 'vefbackuprestore' ) . '</a>'
			);
			?>
	</p>
		<?php endif; ?>
		<?php if ( $configured ) : ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline-form" data-vefbr-confirm="forgetWebdav">
		<input type="hidden" name="action" value="vefbr_webdav_forget" />
			<?php wp_nonce_field( 'vefbr_webdav' ); ?>
		<button type="submit" class="button" <?php VEFBR_Admin_UI::hint( __( 'Erases the address, the user name and the password from this site. Backups already on the WebDAV server stay there.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Remove the connection', 'vefbackuprestore' ); ?></button>
	</form>
	<?php endif; ?>
	<p class="description"><?php esc_html_e( 'Your backups go from your site straight to this server, over https: nothing passes through v-images.com. The password is only sent to the address above. Old backups are removed from the folder according to the number of copies set in Settings → Storage; the plugin only deletes the sub-folders it created itself.', 'vefbackuprestore' ); ?></p>
</section>
		<?php
	}
}
