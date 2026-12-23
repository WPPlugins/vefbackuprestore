<?php
/**
 * The "Online storage" screen: where the backups are kept on this server, and the optional copy sent to
 * Google Drive (quick connection by pop-up, or the webmaster's own key), Dropbox, a WebDAV folder or an SFTP server.
 *
 * The client secret and the tokens are never printed. The folder is chosen by browsing the Drive of the
 * connected account, so there is no identifier to type and no way to mistype a destination.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Screen_Google {

	/**
	 * Prints the screen.
	 *
	 * @return void
	 */
	public static function render() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only: tells the screen it runs in the small connection window.
		$popup = isset( $_GET['vefbr_popup'] ) && '1' === sanitize_text_field( wp_unslash( $_GET['vefbr_popup'] ) );

		VEFBR_Admin_UI::top(
			__( 'Online storage', 'vefbackuprestore' ),
			__( 'Every backup is first written on this server. Sending a copy to an online account is optional.', 'vefbackuprestore' ),
			'dashicons-cloud'
		);

		if ( $popup ) {
			echo '<div class="vefbr-card" data-vefbr-popup-done><p><strong>' . esc_html__( 'This window closes by itself.', 'vefbackuprestore' ) . '</strong> ' . esc_html__( 'If it stays open, close it and go back to the previous window.', 'vefbackuprestore' ) . '</p></div>';
		}

		echo '<div class="vefbr-steps">';
		self::section_server();
		self::section_google();

		if ( class_exists( 'VEFBR_Screen_Dropbox' ) ) {
			VEFBR_Screen_Dropbox::card();
		}

		VEFBR_Screen_Webdav::card();
		VEFBR_Screen_Sftp::card();

		echo '</div>';
	}

	/**
	 * The backups kept on this server: always available, nothing to connect.
	 *
	 * @return void
	 */
	private static function section_server() {
		$root = VEFBR_Paths::root();
		?>
<section class="vefbr-card">
	<h2 class="vefbr-card__title"><span class="dashicons dashicons-database" aria-hidden="true"></span> <?php esc_html_e( 'On this server', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'Every backup is first written here, whatever you choose below. This copy is the one you restore from.', 'vefbackuprestore' ) ); ?> <span class="vefbr-badge vefbr-badge--sent"><?php esc_html_e( 'always on', 'vefbackuprestore' ); ?></span></h2>
		<?php if ( is_wp_error( $root ) ) : ?>
	<p class="notice notice-error inline"><?php echo esc_html( $root->get_error_message() ); ?></p>
	<?php else : ?>
	<p><?php esc_html_e( 'Backups are written in this folder of your server:', 'vefbackuprestore' ); ?></p>
	<p><code><?php echo esc_html( $root ); ?></code></p>
	<?php endif; ?>
	<p class="description">
		<?php
		printf(
			/* translators: %s: link to the storage settings */
			esc_html__( 'You can keep your backups only here, or also send a copy online below. The folder, the number of copies kept and whether the local copy is removed after the upload are set in %s.', 'vefbackuprestore' ),
			'<a href="' . esc_url( VEFBR_Context::page_url( 'vefbackuprestore-settings', array( 'tab' => 'storage' ) ) ) . '">' . esc_html__( 'Settings → Storage', 'vefbackuprestore' ) . '</a>'
		);
		?>
	</p>
</section>
		<?php
	}

	/**
	 * The Google Drive copy: quick connection by default, the webmaster's own key on request.
	 *
	 * @return void
	 */
	private static function section_google() {
		$data  = VEFBR_Google_Client::data();
		$ready = ( new VEFBR_Destination_GDrive() )->is_ready();

		// A connection Google no longer accepts counts as not connected: the button to connect again must show.
		$connected = VEFBR_Google_Client::is_connected() && ! VEFBR_Google_Client::needs_reconnect();

		if ( VEFBR_Google_Client::needs_reconnect() ) {
			echo '<div class="notice notice-warning inline"><p><strong>' . esc_html__( 'Google no longer accepts the saved connection.', 'vefbackuprestore' ) . '</strong> ';

			if ( VEFBR_Google_Client::uses_relay() ) {
				echo esc_html__( 'The access was revoked from your Google account, or has expired. Connect again below. Until then, backups stay on the server.', 'vefbackuprestore' );
			} else {
				echo esc_html__( 'The access was revoked, or the Google project is still in "Testing" mode (access then expires after 7 days). Connect again below. Until then, backups stay on the server.', 'vefbackuprestore' );
			}

			echo '</p></div>';
		}

		if ( VEFBR_Google_Client::uses_relay() ) {
			self::google_quick( $data, $connected, $ready );

			return;
		}

		self::section_client( $data );
		self::section_connect( $data, $connected );

		if ( $connected ) {
			self::section_folder( $data, $ready );
		}

		self::mode_switch( 'relay' );
	}

	/**
	 * A small form that switches between the quick connection and the webmaster's own key.
	 *
	 * @param string $mode    Mode to switch to: "relay" or "own".
	 * @param bool   $in_card Whether it is printed inside a card that is already open.
	 * @return void
	 */
	private static function mode_switch( $mode, $in_card = false ) {
		$own = 'own' === $mode;
		if ( ! $in_card ) {
			echo '<section class="vefbr-card">';
		}
		?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="vefbr_storage_mode" />
		<input type="hidden" name="mode" value="<?php echo esc_attr( $mode ); ?>" />
		<?php wp_nonce_field( 'vefbr_relay' ); ?>
		<details class="vefbr-howto">
			<summary><?php echo $own ? esc_html__( 'Advanced: use my own Google key instead', 'vefbackuprestore' ) : esc_html__( 'Go back to the quick connection', 'vefbackuprestore' ); ?></summary>
			<p>
				<?php
				echo $own
					? esc_html__( 'You create a free key in your own Google account (about ten minutes, once). Nobody else, not even the author of this plugin, takes part in the connection. You can then browse your whole Drive to pick any folder. Your current Google connection will be removed.', 'vefbackuprestore' )
					: esc_html__( 'The quick connection signs you in to Google in a small window, with nothing to create. Your current Google connection will be removed.', 'vefbackuprestore' );
				?>
			</p>
			<button type="submit" class="button" <?php VEFBR_Admin_UI::hint( $own ? __( 'Switches to a key created in your own Google account. The current Google connection is removed.', 'vefbackuprestore' ) : __( 'Switches to the quick sign-in, with no key to create. The current Google connection is removed.', 'vefbackuprestore' ) ); ?>><?php echo $own ? esc_html__( 'Use my own key', 'vefbackuprestore' ) : esc_html__( 'Use the quick connection', 'vefbackuprestore' ); ?></button>
		</details>
	</form>
		<?php
		if ( ! $in_card ) {
			echo '</section>';
		}
	}

	/**
	 * Google Drive with the quick connection.
	 *
	 * @param array<string,mixed> $data      Saved connection data.
	 * @param bool                $connected Whether an account is connected.
	 * @param bool                $ready     Whether sending is ready.
	 * @return void
	 */
	private static function google_quick( array $data, $connected, $ready ) {
		?>
<section class="vefbr-card">
	<h2 class="vefbr-card__title"><span class="dashicons dashicons-cloud" aria-hidden="true"></span> <?php esc_html_e( 'Google Drive', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'Backups are copied to a folder of your own Google Drive. With the quick connection the plugin sees only the folders and files it creates itself.', 'vefbackuprestore' ) ); ?> <?php if ( $connected ) {
			echo '<span class="vefbr-badge vefbr-badge--sent">' . esc_html__( 'connected', 'vefbackuprestore' ) . '</span>';
		} ?></h2>
		<?php if ( $connected ) : ?>
	<p><?php esc_html_e( 'Your Google account is connected.', 'vefbackuprestore' ); ?></p>
			<?php
			self::folder_body( $data, $ready, true );
			?>
	<div class="vefbr-actions">
		<button type="button" class="button" data-vefbr-test="gd_test" data-vefbr-target="vefbr-gd-msg" <?php VEFBR_Admin_UI::hint( __( 'Checks that Google Drive answers and that the backup folder accepts files: a small test folder is created, then moved to the trash.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Test the connection', 'vefbackuprestore' ); ?></button>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline-form">
			<input type="hidden" name="action" value="vefbr_google_disconnect" />
				<?php wp_nonce_field( 'vefbr_google' ); ?>
			<button type="submit" class="button" <?php VEFBR_Admin_UI::hint( __( 'Cancels the authorization given to this site and forgets the account. Backups already in your Drive stay there.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Disconnect Google Drive', 'vefbackuprestore' ); ?></button>
		</form>
	</div>
	<p id="vefbr-gd-msg" class="vefbr-gd__msg" role="status"></p>
		<?php else : ?>
	<p><?php esc_html_e( 'Send a copy of each backup to your own Google Drive. Click, sign in to Google in the small window that opens, and you are done: there is no key to create.', 'vefbackuprestore' ); ?></p>
			<?php
			self::connect_button( 'google', __( 'Connect with Google', 'vefbackuprestore' ) );
			?>
	<p class="description"><?php esc_html_e( 'The plugin will only see the folders and files it creates itself in your Drive, nothing else. The sign-in goes through v-images.com, the publisher of this plugin: that service only hands the authorization over to your site and keeps nothing. Your backups go from your site straight to your Drive; they never pass through v-images.com.', 'vefbackuprestore' ); ?></p>
		<?php endif; ?>
		<?php self::mode_switch( 'own', true ); ?>
</section>
		<?php
	}

	/**
	 * The button that starts a quick connection: it opens the small window when scripts run, and otherwise
	 * works as a plain form that leaves the page and comes back.
	 *
	 * @param string $provider Service identifier.
	 * @param string $label    Text of the button.
	 * @return void
	 */
	public static function connect_button( $provider, $label ) {
		?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline-form">
		<input type="hidden" name="action" value="vefbr_relay_connect" />
		<input type="hidden" name="provider" value="<?php echo esc_attr( $provider ); ?>" />
		<?php wp_nonce_field( 'vefbr_relay' ); ?>
		<button type="submit" class="button button-primary" data-vefbr-relay="<?php echo esc_attr( $provider ); ?>" <?php VEFBR_Admin_UI::hint( __( 'Opens a small window of the service to sign in and allow this site to store backups. Your password is never given to this plugin.', 'vefbackuprestore' ) ); ?>><?php echo esc_html( $label ); ?></button>
		<span class="vefbr-relay-wait" hidden="hidden" role="status"><?php esc_html_e( 'Connection window open. Finish there; this page updates by itself.', 'vefbackuprestore' ); ?></span>
	</form>
		<?php
	}

	/**
	 * Step 1: the OAuth client.
	 *
	 * @param array<string,mixed> $data Saved connection data.
	 * @return void
	 */
	private static function section_client( array $data ) {
		$has_secret = ! empty( $data['client_secret'] );
		$done       = VEFBR_Google_Client::has_client();
		?>
<section class="vefbr-card">
	<h2 class="vefbr-card__title"><span class="vefbr-step-no">1</span> <?php esc_html_e( 'Your Google access key (once)', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'Created once in your own Google account, it lets this site talk to your Drive without anyone else taking part.', 'vefbackuprestore' ) ); ?> <?php if ( $done ) {
			echo '<span class="vefbr-badge vefbr-badge--sent">' . esc_html__( 'done', 'vefbackuprestore' ) . '</span>';
		} ?></h2>
	<p><?php esc_html_e( 'The plugin talks to Google Drive with a key that belongs to you, created for free in your own Google account. Nobody else — not even the author of this plugin — can see your files.', 'vefbackuprestore' ); ?></p>
	<details class="vefbr-howto" <?php echo $done ? '' : 'open="open"'; ?>>
		<summary <?php VEFBR_Admin_UI::hint( __( 'Step-by-step instructions to create the key in the Google Cloud console. It takes about ten minutes, once.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'How to create the key', 'vefbackuprestore' ); ?></summary>
		<ol>
			<li>
			<?php
				printf(
					/* translators: %s: link to the Google Cloud console */
					esc_html__( 'Open %s and create a project (any name, for instance "Backups").', 'vefbackuprestore' ),
					'<a href="https://console.cloud.google.com/projectcreate" target="_blank" rel="noopener noreferrer">console.cloud.google.com</a>'
				);
			?>
				</li>
			<li><?php esc_html_e( 'APIs & Services → Library → search "Google Drive API" → Enable.', 'vefbackuprestore' ); ?></li>
			<li><?php esc_html_e( 'APIs & Services → OAuth consent screen (or "Google Auth Platform"): choose "External", give the application a name, add your email address. Add yourself as a test user.', 'vefbackuprestore' ); ?></li>
			<li><strong><?php esc_html_e( 'Then publish the application ("Publish app" → "In production").', 'vefbackuprestore' ); ?></strong> <?php esc_html_e( 'This is important: in "Testing" mode Google cancels the connection every 7 days and your scheduled backups would silently stop. No review by Google is needed for your own use; the consent page will simply say the application is not verified — that is normal, it is yours.', 'vefbackuprestore' ); ?></li>
			<li><?php esc_html_e( 'APIs & Services → Credentials → Create credentials → OAuth client ID → type "Web application".', 'vefbackuprestore' ); ?></li>
			<li><?php esc_html_e( 'In "Authorized redirect URIs" paste exactly this address, then create:', 'vefbackuprestore' ); ?>
				<p><code class="vefbr-copy" data-vefbr-copy><?php echo esc_html( VEFBR_Google_Client::redirect_uri() ); ?></code></p></li>
			<li><?php esc_html_e( 'Copy the client ID and the client secret into the form below.', 'vefbackuprestore' ); ?></li>
		</ol>
	</details>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-form-grid" autocomplete="off">
		<input type="hidden" name="action" value="vefbr_google_save" />
		<?php wp_nonce_field( 'vefbr_google' ); ?>
		<p>
			<label for="vefbr-client-id"><?php esc_html_e( 'Client ID', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'The public identifier of your key, shown in the Google Cloud console. It ends with the text suggested in the field.', 'vefbackuprestore' ) ); ?></label>
			<input type="text" id="vefbr-client-id" name="client_id" class="large-text code" value="<?php echo esc_attr( (string) ( $data['client_id'] ?? '' ) ); ?>" placeholder="<?php echo esc_attr( '123456789-abc…' . VEFBR_Google_Client::client_id_suffix() ); ?>" spellcheck="false" />
		</p>
		<p>
			<label for="vefbr-client-secret"><?php esc_html_e( 'Client secret', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'The secret is stored encrypted and is never shown again. Leave the field empty to keep the saved one.', 'vefbackuprestore' ) ); ?></label>
			<input type="password" id="vefbr-client-secret" name="client_secret" class="regular-text code" value="" autocomplete="new-password" placeholder="<?php echo $has_secret ? esc_attr__( '•••••••• saved — type to replace', 'vefbackuprestore' ) : ''; ?>" spellcheck="false" />
		</p>
		<?php submit_button( __( 'Save the key', 'vefbackuprestore' ), 'secondary', 'submit', false, array( 'data-vefbr-hint' => __( 'Saves the client ID and the secret of your key. The secret is stored encrypted.', 'vefbackuprestore' ) ) ); ?>
	</form>
</section>
		<?php
	}

	/**
	 * Step 2: connect the account.
	 *
	 * @param array<string,mixed> $data      Saved connection data.
	 * @param bool                $connected Whether an account is connected.
	 * @return void
	 */
	private static function section_connect( array $data, $connected ) {
		?>
<section class="vefbr-card">
	<h2 class="vefbr-card__title"><span class="vefbr-step-no">2</span> <?php esc_html_e( 'Connect your Google account', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'Signs in to Google with the key above and allows this site to store backups in your Drive.', 'vefbackuprestore' ) ); ?> <?php if ( $connected ) {
			echo '<span class="vefbr-badge vefbr-badge--sent">' . esc_html__( 'connected', 'vefbackuprestore' ) . '</span>';
		} ?></h2>
		<?php if ( ! VEFBR_Google_Client::has_client() ) : ?>
	<p class="description"><?php esc_html_e( 'Save the key above first.', 'vefbackuprestore' ); ?></p>
		<?php elseif ( $connected ) : ?>
	<p><?php esc_html_e( 'Your Google account is connected.', 'vefbackuprestore' ); ?></p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline-form">
		<input type="hidden" name="action" value="vefbr_google_disconnect" />
			<?php wp_nonce_field( 'vefbr_google' ); ?>
		<button type="submit" class="button" <?php VEFBR_Admin_UI::hint( __( 'Cancels the authorization given to this site and forgets the account. Your key is kept. Backups already in your Drive stay there.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Disconnect', 'vefbackuprestore' ); ?></button>
	</form>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline-form" data-vefbr-confirm="forget">
		<input type="hidden" name="action" value="vefbr_google_forget" />
			<?php wp_nonce_field( 'vefbr_google' ); ?>
		<button type="submit" class="button-link vefbr-danger" <?php VEFBR_Admin_UI::hint( __( 'Cancels the authorization and also erases your key from this site. Backups already in your Drive stay there.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Remove the account and the key', 'vefbackuprestore' ); ?></button>
	</form>
		<?php else : ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="vefbr_google_connect" />
			<?php wp_nonce_field( 'vefbr_google' ); ?>
		<fieldset class="vefbr-radio">
			<legend><?php esc_html_e( 'What may the plugin see in your Drive?', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'Whole Drive: you can pick any existing folder, and shared folders too. Only its own files: the plugin sees nothing but what it creates itself, so you pick a folder it creates for you.', 'vefbackuprestore' ) ); ?></legend>
			<label <?php VEFBR_Admin_UI::hint( __( 'The plugin can list your folders, so you can pick any existing one, shared folders included.', 'vefbackuprestore' ) ); ?>><input type="radio" name="access" value="full" checked="checked" /> <?php esc_html_e( 'Browse my Drive to choose a folder (recommended)', 'vefbackuprestore' ); ?></label>
			<label <?php VEFBR_Admin_UI::hint( __( 'The plugin sees nothing of your Drive but what it creates itself. Safer, but you cannot pick an existing folder.', 'vefbackuprestore' ) ); ?>><input type="radio" name="access" value="files" /> <?php esc_html_e( 'Only the files and folders the plugin creates itself', 'vefbackuprestore' ); ?></label>
		</fieldset>
			<?php submit_button( __( 'Connect with Google', 'vefbackuprestore' ), 'primary', 'submit', false, array( 'data-vefbr-hint' => __( 'Opens Google to sign in and allow this site to store backups in your Drive. Your password is never given to this plugin.', 'vefbackuprestore' ) ) ); ?>
	</form>
		<?php endif; ?>
</section>
		<?php
	}

	/**
	 * Step 3 with the webmaster's own key: the folder, in its own card.
	 *
	 * @param array<string,mixed> $data  Saved connection data.
	 * @param bool                $ready Whether sending is ready.
	 * @return void
	 */
	private static function section_folder( array $data, $ready ) {
		?>
<section class="vefbr-card">
	<h2 class="vefbr-card__title"><span class="vefbr-step-no">3</span> <?php esc_html_e( 'Choose the folder for the backups', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'Each backup gets its own sub-folder inside the folder you choose here.', 'vefbackuprestore' ) ); ?> <?php if ( $ready ) {
			echo '<span class="vefbr-badge vefbr-badge--sent">' . esc_html__( 'ready', 'vefbackuprestore' ) . '</span>';
		} ?></h2>
		<?php self::folder_body( $data, $ready, false ); ?>
</section>
		<?php
	}

	/**
	 * The current folder and, with the webmaster's own key, the folder picker.
	 *
	 * @param array<string,mixed> $data    Saved connection data.
	 * @param bool                $ready   Whether sending is ready.
	 * @param bool                $limited Whether the plugin only sees what it created itself (quick connection): the
	 *                                     folder is fixed and no picker is shown.
	 * @return void
	 */
	private static function folder_body( array $data, $ready, $limited ) {
		$path = (string) ( $data['folder_path'] ?? '' );
		?>
	<p>
		<strong><?php esc_html_e( 'Backups go to:', 'vefbackuprestore' ); ?></strong>
		<span id="vefbr-gd-current"><?php
		if ( '' !== $path ) {
			echo esc_html( $path );
		} else {
			echo '<em>' . esc_html__( 'no folder chosen yet', 'vefbackuprestore' ) . '</em>';
		}
		?></span>
		<?php if ( $ready ) {
			echo '<span class="vefbr-badge vefbr-badge--sent">' . esc_html__( 'ready', 'vefbackuprestore' ) . '</span>';
		} ?>
	</p>
		<?php if ( ! $limited ) : ?>
	<p class="description"><?php esc_html_e( 'Each backup gets its own sub-folder inside this folder. Nothing else in it is ever modified or deleted.', 'vefbackuprestore' ); ?></p>
	<div id="vefbr-gd" class="vefbr-gd" data-vefbr-gd>
		<nav class="vefbr-gd__crumbs" id="vefbr-gd-crumbs" aria-label="<?php esc_attr_e( 'Folder path', 'vefbackuprestore' ); ?>"></nav>
		<ul class="vefbr-gd__list" id="vefbr-gd-list" aria-live="polite"></ul>
		<p class="vefbr-gd__bar">
			<button type="button" class="button button-primary" id="vefbr-gd-choose" <?php VEFBR_Admin_UI::hint( __( 'Backups will go to the folder shown above.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Choose this folder', 'vefbackuprestore' ); ?></button>
			<button type="button" class="button" id="vefbr-gd-new" <?php VEFBR_Admin_UI::hint( __( 'Creates a new folder inside the folder you are looking at.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'New folder here', 'vefbackuprestore' ); ?></button>
		</p>
	</div>
		<?php endif; ?>
		<?php if ( ! $limited ) : ?>
	<p class="vefbr-gd__bar"><button type="button" class="button" id="vefbr-gd-test" <?php VEFBR_Admin_UI::hint( __( 'Checks that Google Drive answers and that the backup folder accepts files: a small test folder is created, then moved to the trash.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Test the connection', 'vefbackuprestore' ); ?></button></p>
	<p id="vefbr-gd-msg" class="vefbr-gd__msg" role="status"></p>
		<?php endif; ?>
		<?php if ( ! VEFBR_Settings::get( 'gdrive_enabled' ) ) : ?>
	<p class="notice notice-warning inline">
			<?php
			printf(
				/* translators: %s: link to the storage settings */
				esc_html__( 'Sending to Google Drive is switched off. Switch it on in %s.', 'vefbackuprestore' ),
				'<a href="' . esc_url( VEFBR_Context::page_url( 'vefbackuprestore-settings', array( 'tab' => 'storage' ) ) ) . '">' . esc_html__( 'Settings → Storage', 'vefbackuprestore' ) . '</a>'
			);
			?>
	</p>
		<?php endif; ?>
		<?php
	}
}
