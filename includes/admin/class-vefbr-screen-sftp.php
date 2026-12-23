<?php
/**
 * The SFTP card of the "Online storage" screen: any server that accepts SFTP (a web host, a VPS, a NAS).
 *
 * The password or the private key is encrypted and never printed again. The identity of the server is confirmed
 * once, by comparing the fingerprint the server presents with the one the host gives; nothing is sent to a
 * server that has not been confirmed, and nothing is sent if its key changes later.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Screen_Sftp {

	/**
	 * Prints the card.
	 *
	 * @return void
	 */
	public static function card() {
		$data       = VEFBR_Sftp_Client::data();
		$configured = VEFBR_Sftp_Client::is_configured();
		$pinned     = VEFBR_Sftp_Client::is_pinned();
		$ready      = ( new VEFBR_Destination_Sftp() )->is_ready();
		$auth       = 'key' === ( $data['auth'] ?? '' ) ? 'key' : 'password';
		$saved      = '' !== (string) ( $data['host'] ?? '' );
		?>
<section class="vefbr-card" id="vefbr-sftp">
	<h2 class="vefbr-card__title"><span class="dashicons dashicons-lock" aria-hidden="true"></span> <?php esc_html_e( 'SFTP', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'SFTP sends files over a secure connection to a server you own or rent, with a password or a key. The server is confirmed by its fingerprint before anything is sent.', 'vefbackuprestore' ) ); ?> <?php if ( $ready ) {
			echo '<span class="vefbr-badge vefbr-badge--sent">' . esc_html__( 'ready', 'vefbackuprestore' ) . '</span>';
		} ?></h2>
	<p><?php esc_html_e( 'Send a copy of each backup to a server you control over SFTP, the encrypted file transfer that web hosts, VPS and NAS offer. No big platform in between.', 'vefbackuprestore' ); ?></p>
		<?php if ( ! VEFBR_Crypto::available() ) : ?>
	<p class="notice notice-error inline"><?php esc_html_e( 'This server cannot encrypt the password or the key (the PHP sodium extension is missing), so SFTP is unavailable.', 'vefbackuprestore' ); ?></p>
</section>
			<?php
			return;
		endif;
		?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="vefbr-sftp-form">
		<input type="hidden" name="action" value="vefbr_sftp_save" />
		<?php wp_nonce_field( 'vefbr_sftp' ); ?>
		<table class="form-table vefbr-form" role="presentation">
		<?php
		VEFBR_Admin_UI::field(
			array(
				'key'         => 'sftp_host',
				'name'        => 'sftp_host',
				'type'        => 'text',
				'label'       => __( 'Server', 'vefbackuprestore' ),
				'tip'         => __( 'The name of the server, as your host gives it, for instance backup.example.com. Without sftp:// and without a folder.', 'vefbackuprestore' ),
				'value'       => (string) ( $data['host'] ?? '' ),
				'placeholder' => 'backup.example.com',
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'   => 'sftp_port',
				'name'  => 'sftp_port',
				'type'  => 'number',
				'label' => __( 'Port', 'vefbackuprestore' ),
				'tip'   => __( 'Almost always 22.', 'vefbackuprestore' ),
				'value' => (int) ( $data['port'] ?? 22 ),
				'min'   => 1,
				'max'   => 65535,
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'   => 'sftp_user',
				'name'  => 'sftp_user',
				'type'  => 'text',
				'label' => __( 'User name', 'vefbackuprestore' ),
				'tip'   => __( 'The account used to log in to the server, as your host gives it.', 'vefbackuprestore' ),
				'value' => (string) ( $data['user'] ?? '' ),
			)
		);
		?>
			<tr class="vefbr-field">
				<th scope="row"><?php esc_html_e( 'Sign in with', 'vefbackuprestore' ); ?></th>
				<td>
					<fieldset class="vefbr-radio">
						<label><input type="radio" name="sftp_auth" value="password"<?php checked( 'password', $auth ); ?> /> <?php esc_html_e( 'A password', 'vefbackuprestore' ); ?></label>
						<label><input type="radio" name="sftp_auth" value="key"<?php checked( 'key', $auth ); ?> /> <?php esc_html_e( 'A private key', 'vefbackuprestore' ); ?></label>
					</fieldset>
				</td>
			</tr>
			<tr class="vefbr-field" data-vefbr-auth-row="password">
				<th scope="row"><label for="vefbr-sftp-pass"><?php esc_html_e( 'Password', 'vefbackuprestore' ); ?></label> <?php VEFBR_Admin_UI::print_tip( __( 'Stored encrypted, never shown again. Leave the field empty to keep the saved one.', 'vefbackuprestore' ) ); ?></th>
				<td><input type="password" id="vefbr-sftp-pass" name="sftp_pass" value="" class="regular-text" autocomplete="new-password" placeholder="<?php echo $configured && 'password' === $auth ? esc_attr__( 'saved: leave empty to keep it', 'vefbackuprestore' ) : ''; ?>" /></td>
			</tr>
			<tr class="vefbr-field" data-vefbr-auth-row="key">
				<th scope="row"><label for="vefbr-sftp-key"><?php esc_html_e( 'Private key', 'vefbackuprestore' ); ?></label> <?php VEFBR_Admin_UI::print_tip( __( 'Paste the whole private key, from the line BEGIN to the line END (RSA, ECDSA or ed25519). It is stored encrypted and never shown again. Leave the field empty to keep the saved one. Create a key used only for these backups.', 'vefbackuprestore' ) ); ?></th>
				<td><textarea id="vefbr-sftp-key" name="sftp_key" rows="6" class="large-text code" spellcheck="false" autocomplete="off" placeholder="<?php echo $configured && 'key' === $auth ? esc_attr__( 'saved: leave empty to keep it', 'vefbackuprestore' ) : ''; ?>"></textarea></td>
			</tr>
			<tr class="vefbr-field" data-vefbr-auth-row="key">
				<th scope="row"><label for="vefbr-sftp-passphrase"><?php esc_html_e( 'Passphrase of the key', 'vefbackuprestore' ); ?></label> <?php VEFBR_Admin_UI::print_tip( __( 'Only if the key is protected by a passphrase. Stored encrypted.', 'vefbackuprestore' ) ); ?></th>
				<td><input type="password" id="vefbr-sftp-passphrase" name="sftp_passphrase" value="" class="regular-text" autocomplete="new-password" /></td>
			</tr>
		<?php
		VEFBR_Admin_UI::field(
			array(
				'key'         => 'sftp_path',
				'name'        => 'sftp_path',
				'type'        => 'text',
				'label'       => __( 'Folder', 'vefbackuprestore' ),
				'tip'         => __( 'The folder of the server where the backups go. It is created if it does not exist. Each backup gets its own sub-folder inside it. Empty means the home folder of the account.', 'vefbackuprestore' ),
				'value'       => (string) ( $data['path'] ?? '' ),
				'placeholder' => 'backups/my-site',
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'         => 'sftp_fingerprint',
				'name'        => 'sftp_fingerprint',
				'type'        => 'text',
				'label'       => __( 'Fingerprint of the server (optional)', 'vefbackuprestore' ),
				'tip'         => __( 'If your host gave you the fingerprint of the server, paste it here and the server is confirmed right away. Otherwise leave this empty: after saving, the plugin shows what the server presents and you confirm it.', 'vefbackuprestore' ),
				'value'       => '',
				'placeholder' => $pinned ? (string) $data['fingerprint'] : 'SHA256:…',
			)
		);
		?>
		</table>
		<p class="vefbr-gd__bar">
			<button type="submit" class="button button-primary" <?php VEFBR_Admin_UI::hint( __( 'Saves the connection details. The password, the key and its passphrase are stored encrypted.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Save', 'vefbackuprestore' ); ?></button>
		</p>
	</form>
		<?php
		if ( $saved && $configured ) {
			self::identity( $pinned, (string) ( $data['fingerprint'] ?? '' ) );
		}

		if ( $configured && ! VEFBR_Settings::get( 'sftp_enabled' ) ) :
			?>
	<p class="notice notice-warning inline">
			<?php
			printf(
				/* translators: %s: link to the storage settings */
				esc_html__( 'Sending to SFTP is switched off. Switch it on in %s.', 'vefbackuprestore' ),
				'<a href="' . esc_url( VEFBR_Context::page_url( 'vefbackuprestore-settings', array( 'tab' => 'storage' ) ) ) . '">' . esc_html__( 'Settings → Storage', 'vefbackuprestore' ) . '</a>'
			);
			?>
	</p>
		<?php endif; ?>
		<?php if ( $saved ) : ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline-form" data-vefbr-confirm="forgetSftp">
		<input type="hidden" name="action" value="vefbr_sftp_forget" />
			<?php wp_nonce_field( 'vefbr_sftp' ); ?>
		<button type="submit" class="button" <?php VEFBR_Admin_UI::hint( __( 'Erases the server, the user name, the password and the key from this site. Backups already on the SFTP server stay there.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Remove the connection', 'vefbackuprestore' ); ?></button>
	</form>
	<?php endif; ?>
	<p class="description"><?php esc_html_e( 'Your backups go from your site straight to this server: nothing passes through v-images.com. The password or the key is only used with the server you confirmed. Old backups are removed from the folder according to the number of copies set in Settings → Storage; the plugin only deletes the sub-folders it created itself.', 'vefbackuprestore' ); ?></p>
</section>
		<?php
	}

	/**
	 * The identity of the server: confirmed, or to be confirmed.
	 *
	 * @param bool   $pinned      Whether a fingerprint is confirmed.
	 * @param string $fingerprint The confirmed fingerprint.
	 * @return void
	 */
	private static function identity( $pinned, $fingerprint ) {
		$seen = $pinned ? array() : VEFBR_Sftp_Client::seen();
		?>
	<div class="vefbr-sftp-identity">
		<?php if ( $pinned ) : ?>
		<p>
			<strong><?php esc_html_e( 'Server confirmed.', 'vefbackuprestore' ); ?></strong>
			<span class="vefbr-badge vefbr-badge--sent"><?php esc_html_e( 'confirmed', 'vefbackuprestore' ); ?></span>
			<br /><code><?php echo esc_html( $fingerprint ); ?></code>
		</p>
		<p class="vefbr-gd__bar">
			<button type="button" class="button" data-vefbr-test="sftp_test" data-vefbr-target="vefbr-sftp-msg" <?php VEFBR_Admin_UI::hint( __( 'Logs in to the SFTP server, then creates a folder and a file, reads them back and deletes them.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Test the connection', 'vefbackuprestore' ); ?></button>
		</p>
		<p id="vefbr-sftp-msg" class="vefbr-gd__msg" role="status"></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline-form" data-vefbr-confirm="unpinSftp">
			<input type="hidden" name="action" value="vefbr_sftp_unpin" />
			<?php wp_nonce_field( 'vefbr_sftp' ); ?>
			<button type="submit" class="button" <?php VEFBR_Admin_UI::hint( __( 'The server will have to be confirmed again before anything is sent to it.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Forget the fingerprint', 'vefbackuprestore' ); ?></button>
		</form>
		<?php elseif ( ! empty( $seen['sha256'] ) ) : ?>
		<p><strong><?php esc_html_e( 'The server presents this key:', 'vefbackuprestore' ); ?></strong></p>
		<p>
			<code><?php echo esc_html( $seen['sha256'] ); ?></code><br />
			<code><?php echo esc_html( $seen['md5'] ); ?></code>
			<?php if ( '' !== $seen['type'] ) : ?>
			<br /><span class="description"><?php echo esc_html( $seen['type'] ); ?></span>
			<?php endif; ?>
		</p>
		<p class="description"><?php esc_html_e( 'Compare it with the fingerprint given by your host (in its control panel or in its documentation). If it matches, confirm. If it does not match, do not confirm: the connection may not lead to your server.', 'vefbackuprestore' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline-form">
			<input type="hidden" name="action" value="vefbr_sftp_trust" />
			<input type="hidden" name="sftp_shown" value="<?php echo esc_attr( $seen['sha256'] ); ?>" />
			<?php wp_nonce_field( 'vefbr_sftp' ); ?>
			<button type="submit" class="button button-primary" <?php VEFBR_Admin_UI::hint( __( 'Confirms that this is your server. Backups are sent to it only when its fingerprint stays the same.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'It matches: trust this server', 'vefbackuprestore' ); ?></button>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline-form">
			<input type="hidden" name="action" value="vefbr_sftp_check" />
			<?php wp_nonce_field( 'vefbr_sftp' ); ?>
			<button type="submit" class="button" <?php VEFBR_Admin_UI::hint( __( 'Asks the server for its fingerprint again.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Check again', 'vefbackuprestore' ); ?></button>
		</form>
		<?php else : ?>
		<p class="notice notice-warning inline"><?php esc_html_e( 'The identity of the server is not confirmed yet. Until then, nothing is sent to it.', 'vefbackuprestore' ); ?></p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline-form">
			<input type="hidden" name="action" value="vefbr_sftp_check" />
			<?php wp_nonce_field( 'vefbr_sftp' ); ?>
			<button type="submit" class="button button-primary" <?php VEFBR_Admin_UI::hint( __( 'Asks the server for its fingerprint, so that you can compare it with the one your host gives. Nothing is sent to it yet.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Check the server', 'vefbackuprestore' ); ?></button>
		</form>
		<?php endif; ?>
	</div>
		<?php
	}
}
