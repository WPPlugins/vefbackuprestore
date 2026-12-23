<?php
/**
 * The admin side: menu, assets, and every action a button can trigger.
 *
 * Every action checks the capability first, then the nonce, then validates what it receives. Nothing here
 * prints a secret: the Google client secret and the tokens are never sent back to the browser.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Admin {

	/**
	 * Screens: slug => title. The first one is the top-level entry. The Guide and About come last.
	 *
	 * @return array<string,string>
	 */
	public static function pages() {
		$pages = array(
			'vefbackuprestore'            => __( 'Backups', 'vefbackuprestore' ),
			'vefbackuprestore-settings'   => __( 'Settings', 'vefbackuprestore' ),
			'vefbackuprestore-google'     => __( 'Online storage', 'vefbackuprestore' ),
			'vefbackuprestore-guide'      => __( 'Guide', 'vefbackuprestore' ),
			'vefbackuprestore-about'      => __( 'About', 'vefbackuprestore' ),
		);

		/**
		 * Filters the screens of the plugin: an add-on adds its own (slug => title), printed by the action "vefbr_render_page_{slug}".
		 *
		 * @param array<string,string> $pages Screens.
		 */
		$more = (array) apply_filters( 'vefbr_admin_pages', array() );

		foreach ( $more as $slug => $title ) {
			if ( is_string( $slug ) && is_string( $title ) && 0 === strpos( $slug, 'vefbackuprestore-' ) && ! isset( $pages[ $slug ] ) ) {
				$pages[ $slug ] = $title;
			}
		}

		return $pages;
	}

	/**
	 * Fields of each settings form (the form tells which ones it owns, so an unchecked box is read as "off").
	 */
	const FORMS = array(
		'contents'      => array( 'include_core', 'include_plugins', 'include_themes', 'include_uploads', 'include_others', 'all_tables', 'follow_symlinks', 'exclusions' ),
		'schedule'      => array( 'schedule_db', 'schedule_files', 'schedule_long', 'long_scope' ),
		'storage'       => array( 'backup_dir', 'keep_local', 'keep_long_local', 'delete_after_upload', 'gdrive_enabled', 'dropbox_enabled', 'webdav_enabled', 'sftp_enabled', 'keep_remote', 'keep_long_remote' ),
		'notifications' => array( 'notify', 'notify_email' ),
		'performance'   => array( 'load', 'part_size_mb', 'time_budget' ),
		'tools'         => array( 'delete_data' ),
	);

	/**
	 * Hook suffixes of the screens, to load the assets only there.
	 *
	 * @var array<int,string>
	 */
	private static $hooks = array();

	/**
	 * Hooks everything.
	 *
	 * @return void
	 */
	public static function init() {
		add_action( VEFBR_Context::menu_hook(), array( __CLASS__, 'register_menu' ) );
		add_action( VEFBR_Context::menu_hook(), array( __CLASS__, 'redirect_moved_screens' ), 9999 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue' ) );
		VEFBR_Free_License_Admin::hooks();
		VEFBR_Rollback::hooks();

		$posts = array(
			'save'               => 'action_save',
			'delete'             => 'action_delete',
			'download'           => 'action_download',
			'download_all'       => 'action_download_all',
			'relay_connect'      => 'action_relay_connect',
			'storage_mode'       => 'action_storage_mode',
			'google_save'        => 'action_google_save',
			'google_connect'     => 'action_google_connect',
			'google_disconnect'  => 'action_google_disconnect',
			'google_forget'      => 'action_google_forget',
			'dropbox_disconnect' => 'action_dropbox_disconnect',
			'webdav_save'        => 'action_webdav_save',
			'webdav_forget'      => 'action_webdav_forget',
			'sftp_save'          => 'action_sftp_save',
			'sftp_check'         => 'action_sftp_check',
			'sftp_trust'         => 'action_sftp_trust',
			'sftp_unpin'         => 'action_sftp_unpin',
			'sftp_forget'        => 'action_sftp_forget',
			'settings_export'    => 'action_settings_export',
			'settings_import'    => 'action_settings_import',
			'settings_reset'     => 'action_settings_reset',
			'restore_undo'       => 'action_restore_undo',
			'restore_discard'    => 'action_restore_discard',
			'restore_dismiss'    => 'action_restore_dismiss',
		);

		foreach ( $posts as $name => $method ) {
			add_action( 'admin_post_vefbr_' . $name, array( __CLASS__, $method ) );
		}

		$ajax = array( 'start', 'step', 'cancel', 'status', 'log', 'resend', 'relay_begin', 'dropbox_test', 'webdav_test', 'sftp_test', 'gd_list', 'gd_create', 'gd_select', 'gd_test', 'web_test', 'restore_start', 'restore_step', 'restore_cancel' );

		foreach ( $ajax as $name ) {
			add_action( 'wp_ajax_vefbr_' . $name, array( __CLASS__, 'ajax_' . $name ) );
		}
	}

	/**
	 * Keeps the former address of the Diagnostic screen working: it is now a tab of the Guide screen.
	 * Read-only (GET) and limited to people who can manage the plugin.
	 *
	 * @return void
	 */
	public static function redirect_moved_screens() {
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		$page   = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- reads the address of the screen, changes nothing.

		if ( 'GET' !== $method || 'vefbackuprestore-diagnostic' !== $page || ! VEFBR_Context::can_manage() ) {
			return;
		}

		wp_safe_redirect( VEFBR_Context::page_url( 'vefbackuprestore-guide', array( 'tab' => 'diagnostic' ) ) );
		exit;
	}

	/**
	 * Adds the menu entries.
	 *
	 * @return void
	 */
	public static function register_menu() {
		if ( ! VEFBR_Context::ui_available() ) {
			return;
		}

		$capability = VEFBR_Context::capability();
		$pages      = self::pages();
		$first      = true;

		foreach ( $pages as $slug => $title ) {
			$callback = static function () use ( $slug ) {
				VEFBR_Screens::render( $slug );
			};

			if ( $first ) {
				self::$hooks[ $slug ] = (string) add_menu_page( __( 'VEFbackupRestore', 'vefbackuprestore' ), 'VEFbackRes', $capability, $slug, $callback, 'dashicons-backup', 80 );
				$first                = false;
			}

			self::$hooks[ $slug ] = (string) add_submenu_page( 'vefbackuprestore', $title . ' - ' . __( 'VEFbackupRestore', 'vefbackuprestore' ), $title, $capability, $slug, $callback );
			add_action( 'load-' . self::$hooks[ $slug ], array( 'VEFBR_Help', 'register' ) );
		}
	}

	/**
	 * Loads the style and the script on the screens of the plugin, and nowhere else.
	 *
	 * @param string $hook Hook suffix of the screen.
	 * @return void
	 */
	public static function enqueue( $hook ) {
		if ( ! in_array( $hook, self::$hooks, true ) ) {
			return;
		}

		wp_enqueue_style( 'vefbr-admin', VEFBR_Assets::css_url( 'admin.css' ), array( 'dashicons' ), VEFBR_VERSION );
		wp_enqueue_script( 'vefbr-admin', VEFBR_PLUGIN_URL . 'assets/js/admin.js', array(), VEFBR_VERSION, true );

		$running = VEFBR_Job::current_id();
		$state   = '' !== $running ? VEFBR_State::load( $running ) : null;
		$restore = VEFBR_Restore::load();
		$restore = null !== $restore && 'running' === $restore['status'] ? VEFBR_Restore::summary( $restore ) : null;

		wp_localize_script(
			'vefbr-admin',
			'vefbrAdmin',
			array(
				'ajax'    => admin_url( 'admin-ajax.php' ),
				'nonce'   => wp_create_nonce( 'vefbr_ajax' ),
				'running' => null === $state ? null : VEFBR_Job::summary( $state ),
				'restore' => $restore,
				'i18n'    => (array) apply_filters(
					'vefbr_admin_i18n',
					array(
						'starting'            => __( 'Starting…', 'vefbackuprestore' ),
						'done'                => __( 'Backup finished.', 'vefbackuprestore' ),
						'failed'              => __( 'The backup failed.', 'vefbackuprestore' ),
						'cancelled'           => __( 'The backup was cancelled.', 'vefbackuprestore' ),
						'lost'                => __( 'The connection to the server was lost. The backup goes on by itself on the server; this page will pick it up again.', 'vefbackuprestore' ),
						'waiting'             => __( 'The server is busy, the backup waits a moment…', 'vefbackuprestore' ),
						'confirmDel'          => __( 'Delete this backup from the server? A copy already sent online stays there.', 'vefbackuprestore' ),
						'confirmCancel'       => __( 'Cancel the running backup? What was written so far is deleted.', 'vefbackuprestore' ),
						'confirmReset'        => __( 'Reset every setting to its default value?', 'vefbackuprestore' ),
						'confirmForget'       => __( 'Remove the Google account and the key from this site?', 'vefbackuprestore' ),
						'confirmForgetWebdav' => __( 'Remove the WebDAV connection from this site? The backups already sent stay on your server.', 'vefbackuprestore' ),
						'confirmForgetSftp'   => __( 'Remove the SFTP connection from this site? The backups already sent stay on your server.', 'vefbackuprestore' ),
						'confirmUnpinSftp'    => __( 'Forget the confirmed fingerprint? Backups to this server stop until you confirm one again.', 'vefbackuprestore' ),
						'loading'             => __( 'Loading…', 'vefbackuprestore' ),
						'empty'               => __( 'No folder here.', 'vefbackuprestore' ),
						'myDrive'             => __( 'My Drive', 'vefbackuprestore' ),
						'shared'              => __( 'Shared with me', 'vefbackuprestore' ),
						'drives'              => __( 'Shared drives', 'vefbackuprestore' ),
						'open'                => __( 'Open', 'vefbackuprestore' ),
						'choose'              => __( 'Choose this folder', 'vefbackuprestore' ),
						'more'                => __( 'Load more', 'vefbackuprestore' ),
						'newFolder'           => __( 'New folder', 'vefbackuprestore' ),
						'folderName'          => __( 'Name of the new folder', 'vefbackuprestore' ),
						'create'              => __( 'Create', 'vefbackuprestore' ),
						'chosen'              => __( 'Folder chosen. Backups will go to:', 'vefbackuprestore' ),
						'readOnly'            => __( 'read-only', 'vefbackuprestore' ),
						'copied'              => __( 'Copied', 'vefbackuprestore' ),
						'error'               => __( 'Something went wrong.', 'vefbackuprestore' ),
						'webdavSteps'         => array(
							__( 'Reaching the server…', 'vefbackuprestore' ),
							__( 'Creating a test folder…', 'vefbackuprestore' ),
							__( 'Sending a test file…', 'vefbackuprestore' ),
							__( 'Reading the test file back…', 'vefbackuprestore' ),
							__( 'Removing the test folder…', 'vefbackuprestore' ),
						),
						'webdavOk'            => __( 'The WebDAV folder answers and accepts files.', 'vefbackuprestore' ),
						'webdavBad'           => __( 'The server did not answer in a way this site can read. Run the test again: if it fails at the same step, the server is probably too slow or refuses this request.', 'vefbackuprestore' ),
						'restoreDone'         => __( 'Restore finished. If WordPress asks you to log in again, do so: the users are those of the backup.', 'vefbackuprestore' ),
						'restoreFailed'       => __( 'The restore failed.', 'vefbackuprestore' ),
						'restoreCancel'       => __( 'The restore was cancelled.', 'vefbackuprestore' ),
						'restoreLost'         => __( 'The connection to the server was lost. The restore goes on by itself on the server; this page will pick it up again.', 'vefbackuprestore' ),
						'confirmUndo'         => __( 'Go back to the state before the restore? What was changed since the restore is lost.', 'vefbackuprestore' ),
						'confirmDiscard'      => __( 'Remove what the restore replaced? The restore can no longer be undone.', 'vefbackuprestore' ),
						'confirmStop'         => __( 'Cancel the restore? The new tables built so far are deleted; what was already restored stays and can be undone.', 'vefbackuprestore' ),
					)
				),
			)
		);
	}

	// phpcs:disable WordPress.Security.NonceVerification -- every public action below calls guard() or ajax_guard() first.

	/**
	 * Checks the capability and the nonce of a form or a link.
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	private static function guard( $action ) {
		if ( ! VEFBR_Context::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'vefbackuprestore' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( $action );
	}

	/**
	 * Checks the capability and the nonce of an AJAX call.
	 *
	 * @return void
	 */
	private static function ajax_guard() {
		if ( ! VEFBR_Context::can_manage() ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'vefbackuprestore' ) ), 403 );
		}

		if ( false === check_ajax_referer( 'vefbr_ajax', 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'The page has expired. Reload it and try again.', 'vefbackuprestore' ) ), 403 );
		}
	}

	/**
	 * Sends the browser to the sign-in page of the storage service chosen by the administrator: the host of the address
	 * built by the plugin is allowed for this one redirect.
	 *
	 * @param string $url Address of the service.
	 * @return void
	 */
	private static function leave_site( $url ) {
		$host = (string) wp_parse_url( (string) $url, PHP_URL_HOST );

		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) use ( $host ) {
				$hosts[] = $host;

				return $hosts;
			}
		);

		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Goes back to a screen with a message.
	 *
	 * @param string               $page   Screen slug.
	 * @param true|string|WP_Error $result Message.
	 * @param array<string,mixed>  $args   Query arguments ("anchor": id of the block to scroll to).
	 * @return void
	 */
	private static function back( $page, $result, array $args = array() ) {
		$anchor = isset( $args['anchor'] ) ? '#' . sanitize_html_class( (string) $args['anchor'] ) : '';
		unset( $args['anchor'] );

		VEFBR_Notices::push( $result );
		wp_safe_redirect( VEFBR_Context::page_url( $page, $args ) . $anchor );
		exit;
	}

	/**
	 * Text field of a request, cleaned.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private static function post_text( $key ) {
		return isset( $_POST[ $key ] ) ? sanitize_text_field( wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitize_text_field() is applied.
	}

	/**
	 * A value of a request that must reach the code exactly as typed (a password, a key): only trimmed.
	 *
	 * @param string $key Key.
	 * @return string
	 */
	private static function post_secret( $key ) {
		return isset( $_POST[ $key ] ) ? trim( (string) wp_unslash( $_POST[ $key ] ) ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a secret is stored as typed, encrypted.
	}

	/**
	 * Saves one settings form.
	 *
	 * @return void
	 */
	public static function action_save() {
		self::guard( 'vefbr_save' );

		$form = sanitize_key( self::post_text( 'vefbr_form' ) );

		if ( ! isset( self::FORMS[ $form ] ) ) {
			self::back( 'vefbackuprestore-settings', new WP_Error( 'vefbr_form', __( 'Unknown form.', 'vefbackuprestore' ) ) );
		}

		$raw    = isset( $_POST['vefbr'] ) && is_array( $_POST['vefbr'] ) ? map_deep( wp_unslash( $_POST['vefbr'] ), 'sanitize_textarea_field' ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned as text here, then every value goes through VEFBR_Settings::sanitize().
		$values = array();

		foreach ( self::FORMS[ $form ] as $key ) {
			if ( array_key_exists( $key, $raw ) ) {
				$values[ $key ] = $raw[ $key ];
			}
		}

		$notice = __( 'Settings saved.', 'vefbackuprestore' );

		if ( isset( $values['backup_dir'] ) ) {
			$dir   = is_string( $values['backup_dir'] ) ? trim( $values['backup_dir'] ) : '';
			$check = VEFBR_Paths::validate_custom_dir( $dir );

			if ( is_wp_error( $check ) ) {
				self::back( 'vefbackuprestore-settings', $check, array( 'tab' => $form ) );
			}

			if ( wp_normalize_path( untrailingslashit( $dir ) ) !== (string) VEFBR_Settings::get( 'backup_dir' ) ) {
				$notice = __( 'Settings saved. Backups already made stay in the previous folder; new ones go to the folder you chose.', 'vefbackuprestore' );
			}
		}

		if ( isset( $values['notify_email'] ) && '' !== trim( (string) $values['notify_email'] ) && ! is_email( trim( (string) $values['notify_email'] ) ) ) {
			self::back( 'vefbackuprestore-settings', new WP_Error( 'vefbr_email', __( 'This email address is not valid.', 'vefbackuprestore' ) ), array( 'tab' => $form ) );
		}

		VEFBR_Settings::update( $values );
		self::back( 'vefbackuprestore-settings', $notice, array( 'tab' => $form ) );
	}

	/**
	 * Deletes a backup from the server.
	 *
	 * @return void
	 */
	public static function action_delete() {
		self::guard( 'vefbr_delete' );

		$id = self::post_text( 'id' );

		if ( ! VEFBR_Paths::valid_id( $id ) || VEFBR_Job::current_id() === $id ) {
			self::back( 'vefbackuprestore', new WP_Error( 'vefbr_delete', __( 'This backup cannot be deleted now.', 'vefbackuprestore' ) ) );
		}

		VEFBR_Paths::delete_set( $id );
		self::back( 'vefbackuprestore', __( 'Backup deleted from the server.', 'vefbackuprestore' ) );
	}

	/**
	 * Sends one file of a backup to the browser.
	 *
	 * @return void
	 */
	public static function action_download() {
		if ( ! VEFBR_Context::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'vefbackuprestore' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'vefbr_download' );

		$id    = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
		$name  = isset( $_GET['file'] ) ? sanitize_file_name( wp_unslash( $_GET['file'] ) ) : '';
		$state = VEFBR_Paths::valid_id( $id ) ? VEFBR_State::load( $id ) : null;
		$known = false;

		// Only a file the backup itself lists can be downloaded: no path ever comes from the request.
		if ( null !== $state && VEFBR_State::is_downloadable( $state ) ) {
			foreach ( $state['files'] as $file ) {
				if ( $file['name'] === $name ) {
					$known = true;
				}
			}
		}

		$path = $known ? VEFBR_Paths::set_dir( $id ) . '/' . $name : '';

		if ( ! $known || ! is_file( $path ) ) {
			wp_die( esc_html__( 'This file does not exist.', 'vefbackuprestore' ), '', array( 'response' => 404 ) );
		}

		nocache_headers();
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );

		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}

		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- a big file takes time to send.
		}

		$in = fopen( $path, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streams a big file without loading it in memory.

		if ( false !== $in ) {
			while ( ! feof( $in ) && 0 === connection_aborted() ) {
				echo fread( $in, 1048576 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_system_operations_fread -- binary file content.
				flush();
			}

			fclose( $in ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- see above.
		}

		exit;
	}

	/**
	 * Sends the whole backup to the browser as one file.
	 *
	 * @return void
	 */
	public static function action_download_all() {
		if ( ! VEFBR_Context::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'vefbackuprestore' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'vefbr_download_all' );

		$id    = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : '';
		$state = VEFBR_Paths::valid_id( $id ) ? VEFBR_State::load( $id ) : null;

		// Same rule as for one file: only a finished and verified backup, and only the files it lists.
		if ( null === $state || ! VEFBR_State::is_downloadable( $state ) ) {
			wp_die( esc_html__( 'This file does not exist.', 'vefbackuprestore' ), '', array( 'response' => 404 ) );
		}

		$plan = VEFBR_Package::plan( VEFBR_Paths::set_dir( $id ), $state['files'] );

		if ( is_wp_error( $plan ) ) {
			wp_die( esc_html( $plan->get_error_message() ), '', array( 'response' => 404 ) );
		}

		VEFBR_Package::send( $plan, VEFBR_Package::file_name( $state ) );
	}

	/**
	 * Sends the webmaster to the quick connection (no pop-up: the browser window itself goes and comes back).
	 *
	 * @return void
	 */
	public static function action_relay_connect() {
		self::guard( 'vefbr_relay' );

		$url = VEFBR_Relay::begin( self::post_text( 'provider' ), false );

		if ( is_wp_error( $url ) ) {
			self::back( 'vefbackuprestore-google', $url );
		}

		self::leave_site( $url );
		exit;
	}

	/**
	 * Switches the Google connection between the quick way and the webmaster's own key.
	 *
	 * @return void
	 */
	public static function action_storage_mode() {
		self::guard( 'vefbr_relay' );

		$mode = 'own' === self::post_text( 'mode' ) ? 'own' : 'relay';

		VEFBR_Google_Client::use_mode( $mode );

		self::back(
			'vefbackuprestore-google',
			'own' === $mode
				? __( 'You now use your own Google key. Enter it below, then connect.', 'vefbackuprestore' )
				: __( 'Back to the quick connection.', 'vefbackuprestore' )
		);
	}

	/**
	 * Saves the Google OAuth client (identifier and secret).
	 *
	 * @return void
	 */
	public static function action_google_save() {
		self::guard( 'vefbr_google' );

		$result = VEFBR_Google_Client::save_client( self::post_text( 'client_id' ), isset( $_POST['client_secret'] ) ? trim( wp_unslash( $_POST['client_secret'] ) ) : '' ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a secret is stored as typed, encrypted.

		self::back( 'vefbackuprestore-google', is_wp_error( $result ) ? $result : __( 'Google client saved. You can now connect your account.', 'vefbackuprestore' ) );
	}

	/**
	 * Sends the webmaster to the Google consent page.
	 *
	 * @return void
	 */
	public static function action_google_connect() {
		self::guard( 'vefbr_google' );

		$url = VEFBR_Google_Client::auth_url( 'files' === self::post_text( 'access' ) ? 'files' : 'full' );

		if ( is_wp_error( $url ) ) {
			self::back( 'vefbackuprestore-google', $url );
		}

		self::leave_site( $url );
		exit;
	}

	/**
	 * Disconnects the Google account (the token is revoked on Google's side).
	 *
	 * @return void
	 */
	public static function action_google_disconnect() {
		self::guard( 'vefbr_google' );
		VEFBR_Google_Client::disconnect();
		self::back( 'vefbackuprestore-google', __( 'Google account disconnected.', 'vefbackuprestore' ) );
	}

	/**
	 * Forgets the account and the OAuth client.
	 *
	 * @return void
	 */
	public static function action_google_forget() {
		self::guard( 'vefbr_google' );
		VEFBR_Google_Client::forget_all();
		self::back( 'vefbackuprestore-google', __( 'Google account and client removed.', 'vefbackuprestore' ) );
	}

	/**
	 * Disconnects the Dropbox account (the authorization is cancelled on Dropbox's side).
	 *
	 * @return void
	 */
	public static function action_dropbox_disconnect() {
		self::guard( 'vefbr_dropbox' );
		VEFBR_Dropbox_Client::disconnect();
		self::back( 'vefbackuprestore-google', __( 'Dropbox account disconnected.', 'vefbackuprestore' ) );
	}

	/**
	 * Saves the WebDAV connection.
	 *
	 * @return void
	 */
	public static function action_webdav_save() {
		self::guard( 'vefbr_webdav' );

		$result = VEFBR_Webdav_Client::save(
			array(
				'url'  => self::post_text( 'webdav_url' ),
				'user' => self::post_text( 'webdav_user' ),
				'pass' => self::post_secret( 'webdav_pass' ),
			)
		);

		self::back( 'vefbackuprestore-google', is_wp_error( $result ) ? $result : __( 'WebDAV connection saved. Use "Test the connection" to check it.', 'vefbackuprestore' ), array( 'anchor' => 'vefbr-webdav' ) );
	}

	/**
	 * Removes the WebDAV connection.
	 *
	 * @return void
	 */
	public static function action_webdav_forget() {
		self::guard( 'vefbr_webdav' );
		VEFBR_Webdav_Client::forget_all();
		self::back( 'vefbackuprestore-google', __( 'WebDAV connection removed.', 'vefbackuprestore' ) );
	}

	/**
	 * Saves the SFTP connection.
	 *
	 * @return void
	 */
	public static function action_sftp_save() {
		self::guard( 'vefbr_sftp' );

		$result = VEFBR_Sftp_Client::save(
			array(
				'host'        => self::post_text( 'sftp_host' ),
				'port'        => self::post_text( 'sftp_port' ),
				'user'        => self::post_text( 'sftp_user' ),
				'auth'        => self::post_text( 'sftp_auth' ),
				'pass'        => self::post_secret( 'sftp_pass' ),
				'key'         => isset( $_POST['sftp_key'] ) ? (string) wp_unslash( $_POST['sftp_key'] ) : '', // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- a key is stored as pasted, encrypted, after being checked.
				'passphrase'  => self::post_secret( 'sftp_passphrase' ),
				'path'        => self::post_text( 'sftp_path' ),
				'fingerprint' => self::post_text( 'sftp_fingerprint' ),
			)
		);

		if ( is_wp_error( $result ) ) {
			self::back( 'vefbackuprestore-google', $result, array( 'anchor' => 'vefbr-sftp' ) );
		}

		self::back(
			'vefbackuprestore-google',
			VEFBR_Sftp_Client::is_pinned()
				? __( 'SFTP connection saved. Use "Test the connection" to check it.', 'vefbackuprestore' )
				: __( 'SFTP connection saved. One step left: check the server and confirm its fingerprint.', 'vefbackuprestore' ),
			array( 'anchor' => 'vefbr-sftp' )
		);
	}

	/**
	 * Looks at the key the SFTP server presents, to show its fingerprint.
	 *
	 * @return void
	 */
	public static function action_sftp_check() {
		self::guard( 'vefbr_sftp' );

		$seen = VEFBR_Sftp_Client::check_server();

		self::back(
			'vefbackuprestore-google',
			is_wp_error( $seen ) ? $seen : __( 'The server answered. Compare its fingerprint with the one your host gives, then confirm.', 'vefbackuprestore' ),
			array( 'anchor' => 'vefbr-sftp' )
		);
	}

	/**
	 * Confirms the fingerprint that was shown.
	 *
	 * @return void
	 */
	public static function action_sftp_trust() {
		self::guard( 'vefbr_sftp' );

		$result = VEFBR_Sftp_Client::trust( self::post_text( 'sftp_shown' ) );

		self::back( 'vefbackuprestore-google', is_wp_error( $result ) ? $result : __( 'Server confirmed. Use "Test the connection" to check the login.', 'vefbackuprestore' ), array( 'anchor' => 'vefbr-sftp' ) );
	}

	/**
	 * Forgets the confirmed fingerprint.
	 *
	 * @return void
	 */
	public static function action_sftp_unpin() {
		self::guard( 'vefbr_sftp' );
		VEFBR_Sftp_Client::unpin();
		self::back( 'vefbackuprestore-google', __( 'Fingerprint forgotten. Check the server again to confirm one.', 'vefbackuprestore' ), array( 'anchor' => 'vefbr-sftp' ) );
	}

	/**
	 * Removes the SFTP connection.
	 *
	 * @return void
	 */
	public static function action_sftp_forget() {
		self::guard( 'vefbr_sftp' );
		VEFBR_Sftp_Client::forget_all();
		self::back( 'vefbackuprestore-google', __( 'SFTP connection removed.', 'vefbackuprestore' ) );
	}

	/**
	 * Downloads the settings as a JSON file (no secret is ever in it).
	 *
	 * @return void
	 */
	public static function action_settings_export() {
		if ( ! VEFBR_Context::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'vefbackuprestore' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( 'vefbr_export' );

		$data = array(
			'plugin'   => 'vefbackuprestore',
			'version'  => VEFBR_VERSION,
			'exported' => gmdate( 'c' ),
			'settings' => VEFBR_Settings::all(),
		);

		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="vefbackuprestore-settings.json"' );
		echo wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON file.
		exit;
	}

	/**
	 * Reads settings back from a JSON file.
	 *
	 * @return void
	 */
	public static function action_settings_import() {
		self::guard( 'vefbr_import' );

		$file = isset( $_FILES['vefbr_file'] ) && is_array( $_FILES['vefbr_file'] ) ? $_FILES['vefbr_file'] : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked below.

		if ( empty( $file['tmp_name'] ) || ! empty( $file['error'] ) || ! is_uploaded_file( $file['tmp_name'] ) || (int) $file['size'] > 262144 ) {
			self::back( 'vefbackuprestore-settings', new WP_Error( 'vefbr_import', __( 'Choose a settings file (JSON, 256 KB at most).', 'vefbackuprestore' ) ), array( 'tab' => 'tools' ) );
		}

		$data = json_decode( (string) file_get_contents( $file['tmp_name'] ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the uploaded file.

		if ( ! is_array( $data ) || 'vefbackuprestore' !== ( $data['plugin'] ?? '' ) || ! isset( $data['settings'] ) || ! is_array( $data['settings'] ) ) {
			self::back( 'vefbackuprestore-settings', new WP_Error( 'vefbr_import', __( 'This file is not a VEFbackupRestore settings file.', 'vefbackuprestore' ) ), array( 'tab' => 'tools' ) );
		}

		$settings = $data['settings'];

		// The folder of the other server means nothing here: it is kept as it is on this site.
		unset( $settings['backup_dir'] );

		VEFBR_Settings::update( $settings );
		self::back( 'vefbackuprestore-settings', __( 'Settings imported.', 'vefbackuprestore' ), array( 'tab' => 'tools' ) );
	}

	/**
	 * Puts every setting back to its default value (the Google connection and the backups are not touched).
	 *
	 * @return void
	 */
	public static function action_settings_reset() {
		self::guard( 'vefbr_reset' );
		VEFBR_Settings::update( VEFBR_Settings::defaults() );
		self::back( 'vefbackuprestore-settings', __( 'Settings reset to their default values.', 'vefbackuprestore' ), array( 'tab' => 'tools' ) );
	}

	/**
	 * AJAX: starts a backup.
	 *
	 * @return void
	 */
	public static function ajax_start() {
		self::ajax_guard();

		$scope     = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'full';
		$overrides = array();

		if ( isset( $_POST['send'] ) && '0' === sanitize_text_field( wp_unslash( $_POST['send'] ) ) ) {
			$overrides['destinations'] = array();
		}

		if ( isset( $_POST['keep'] ) && '1' === sanitize_text_field( wp_unslash( $_POST['keep'] ) ) ) {
			$overrides['keep_on_server'] = 1;
		}

		if ( isset( $_POST['tier'] ) && 'long' === sanitize_key( wp_unslash( $_POST['tier'] ) ) ) {
			$overrides['tier'] = 'long';
		}

		$state = VEFBR_Job::start( $scope, 'manual', $overrides );

		if ( is_wp_error( $state ) ) {
			wp_send_json_error( array( 'message' => $state->get_error_message() ) );
		}

		wp_send_json_success( VEFBR_Job::summary( $state ) );
	}

	/**
	 * AJAX: starts the restore of the database of a backup.
	 *
	 * @return void
	 */
	public static function ajax_restore_start() {
		self::ajax_guard();

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';

		if ( empty( $_POST['understood'] ) ) {
			wp_send_json_error( array( 'message' => __( 'Tick the box to confirm that you understand what the restore does.', 'vefbackuprestore' ) ) );
		}

		$scope  = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : 'db';
		$groups = isset( $_POST['groups'] ) && is_array( $_POST['groups'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['groups'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized by array_map().

		/**
		 * Lets another plugin start the restore itself (its options are posted by the restore window). Return null to let this plugin do it.
		 *
		 * @param array<string,mixed>|WP_Error|null $state  Summary of the restore the other plugin started, or an error.
		 * @param string                            $id     Backup identifier.
		 * @param string                            $scope  "db", "files" or "full".
		 * @param array<int,string>                 $groups Groups of files.
		 */
		$state = apply_filters( 'vefbr_restore_start', null, $id, $scope, $groups );

		if ( null === $state ) {
			$state = VEFBR_Restore::start( $id, $scope, $groups );
		}

		if ( is_wp_error( $state ) ) {
			wp_send_json_error( array( 'message' => $state->get_error_message() ) );
		}

		wp_send_json_success( $state );
	}

	/**
	 * AJAX: one step of the running restore.
	 *
	 * @return void
	 */
	public static function ajax_restore_step() {
		self::ajax_guard();
		wp_send_json_success( VEFBR_Restore::step() );
	}

	/**
	 * AJAX: cancels the running restore (the site was not changed).
	 *
	 * @return void
	 */
	public static function ajax_restore_cancel() {
		self::ajax_guard();
		wp_send_json_success( VEFBR_Restore::cancel() );
	}

	/**
	 * Undoes the last restore.
	 *
	 * @return void
	 */
	public static function action_restore_undo() {
		self::guard( 'vefbr_restore_undo' );

		$result = VEFBR_Restore::undo();

		self::back( 'vefbackuprestore', is_wp_error( $result ) ? $result : __( 'The restore was undone: your site is back as it was before.', 'vefbackuprestore' ) );
	}

	/**
	 * Removes the copy kept for the undo.
	 *
	 * @return void
	 */
	public static function action_restore_discard() {
		self::guard( 'vefbr_restore_discard' );
		VEFBR_Restore::discard_previous();
		self::back( 'vefbackuprestore', __( 'What the restore replaced was removed. The restore can no longer be undone.', 'vefbackuprestore' ) );
	}

	/**
	 * Hides the result of a finished or failed restore.
	 *
	 * @return void
	 */
	public static function action_restore_dismiss() {
		self::guard( 'vefbr_restore_dismiss' );
		VEFBR_Restore::dismiss();
		wp_safe_redirect( VEFBR_Context::page_url( 'vefbackuprestore' ) );
		exit;
	}

	/**
	 * AJAX: one step of the running backup.
	 *
	 * @return void
	 */
	public static function ajax_step() {
		self::ajax_guard();
		wp_send_json_success( VEFBR_Job::step() );
	}

	/**
	 * AJAX: asks the running backup to stop.
	 *
	 * @return void
	 */
	public static function ajax_cancel() {
		self::ajax_guard();
		wp_send_json_success( VEFBR_Job::cancel() );
	}

	/**
	 * AJAX: where the running backup stands, without doing any work.
	 *
	 * @return void
	 */
	public static function ajax_status() {
		self::ajax_guard();

		$id    = VEFBR_Job::current_id();
		$state = '' === $id ? null : VEFBR_State::load( $id );

		wp_send_json_success( null === $state ? VEFBR_Job::idle_summary() : VEFBR_Job::summary( $state ) );
	}

	/**
	 * AJAX: the journal of a backup.
	 *
	 * @return void
	 */
	public static function ajax_log() {
		self::ajax_guard();

		$id = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';

		if ( ! VEFBR_Paths::valid_id( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown backup.', 'vefbackuprestore' ) ) );
		}

		wp_send_json_success( array( 'lines' => VEFBR_Log::tail( $id, 120 ) ) );
	}

	/**
	 * AJAX: sends a finished backup to the destinations again.
	 *
	 * @return void
	 */
	public static function ajax_resend() {
		self::ajax_guard();

		$id    = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$state = VEFBR_Paths::valid_id( $id ) ? VEFBR_Job::resume_upload( $id ) : new WP_Error( 'vefbr_id', __( 'Unknown backup.', 'vefbackuprestore' ) );

		if ( is_wp_error( $state ) ) {
			wp_send_json_error( array( 'message' => $state->get_error_message() ) );
		}

		wp_send_json_success( VEFBR_Job::summary( $state ) );
	}

	/**
	 * AJAX: gives the address that starts the quick connection, for the small connection window.
	 *
	 * @return void
	 */
	public static function ajax_relay_begin() {
		self::ajax_guard();

		$url = VEFBR_Relay::begin( isset( $_POST['provider'] ) ? sanitize_key( wp_unslash( $_POST['provider'] ) ) : '', true );

		if ( is_wp_error( $url ) ) {
			wp_send_json_error( array( 'message' => $url->get_error_message() ) );
		}

		wp_send_json_success( array( 'url' => $url ) );
	}

	/**
	 * AJAX: tests the Dropbox connection by creating, then deleting, a small folder in the app folder.
	 *
	 * @return void
	 */
	public static function ajax_dropbox_test() {
		self::ajax_guard();

		$path   = '/vefbr-test-' . wp_generate_password( 6, false );
		$result = VEFBR_Dropbox_Client::make_folder( $path );

		if ( ! is_wp_error( $result ) ) {
			$result = VEFBR_Dropbox_Client::delete( $path );
		}

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'message' => __( 'Dropbox answers and the app folder accepts files.', 'vefbackuprestore' ) ) );
	}

	/**
	 * AJAX: one step of the WebDAV connection test (a folder and a file are created, read back and deleted, one step per request).
	 *
	 * @return void
	 */
	public static function ajax_webdav_test() {
		self::ajax_guard();

		$step   = self::post_text( 'step' );
		$folder = self::post_text( 'folder' );

		if ( ! in_array( $step, array( 'connect', 'folder', 'write', 'read', 'clean' ), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown step.', 'vefbackuprestore' ) ), 400 );
		}

		$result = VEFBR_Webdav_Client::test_step( $step, $folder );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'folder' => is_string( $result ) ? $result : $folder ) );
	}

	/**
	 * AJAX: tests the SFTP connection (login, then a folder and a file are created, read back and deleted).
	 *
	 * @return void
	 */
	public static function ajax_sftp_test() {
		self::ajax_guard();

		$result = VEFBR_Sftp_Client::test();

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array( 'message' => __( 'The SFTP server answers and accepts files.', 'vefbackuprestore' ) ) );
	}

	/**
	 * AJAX: lists the folders of Google Drive inside a folder.
	 *
	 * @return void
	 */
	public static function ajax_gd_list() {
		self::ajax_guard();

		$parent = isset( $_POST['parent'] ) ? sanitize_text_field( wp_unslash( $_POST['parent'] ) ) : 'root';
		$page   = isset( $_POST['page'] ) ? sanitize_text_field( wp_unslash( $_POST['page'] ) ) : '';
		$list   = VEFBR_Google_Client::list_folders( $parent, $page );

		if ( is_wp_error( $list ) ) {
			wp_send_json_error( array( 'message' => $list->get_error_message() ) );
		}

		wp_send_json_success( $list );
	}

	/**
	 * AJAX: creates a folder on Google Drive.
	 *
	 * @return void
	 */
	public static function ajax_gd_create() {
		self::ajax_guard();

		$name   = isset( $_POST['name'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['name'] ) ) ) : '';
		$parent = isset( $_POST['parent'] ) ? sanitize_text_field( wp_unslash( $_POST['parent'] ) ) : 'root';

		if ( '' === $name || strlen( $name ) > 200 ) {
			wp_send_json_error( array( 'message' => __( 'Enter a name for the folder.', 'vefbackuprestore' ) ) );
		}

		$check = VEFBR_Google_Client::check_folder( $parent );

		if ( is_wp_error( $check ) ) {
			wp_send_json_error( array( 'message' => $check->get_error_message() ) );
		}

		$folder = VEFBR_Google_Client::create_folder( $name, $parent );

		if ( is_wp_error( $folder ) ) {
			wp_send_json_error( array( 'message' => $folder->get_error_message() ) );
		}

		wp_send_json_success( $folder );
	}

	/**
	 * AJAX: remembers the folder chosen for the backups, after checking it can receive files.
	 *
	 * @return void
	 */
	public static function ajax_gd_select() {
		self::ajax_guard();

		$id   = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$path = isset( $_POST['path'] ) ? sanitize_text_field( wp_unslash( $_POST['path'] ) ) : '';

		$folder = VEFBR_Google_Client::check_folder( $id );

		if ( is_wp_error( $folder ) ) {
			wp_send_json_error( array( 'message' => $folder->get_error_message() ) );
		}

		$path = '' !== $path ? mb_substr( $path, 0, 400 ) : $folder['name'];

		VEFBR_Google_Client::set_folder( $folder['id'], $folder['name'], $path );
		wp_send_json_success(
			array(
				'id'   => $folder['id'],
				'name' => $folder['name'],
				'path' => $path,
			)
		);
	}

	/**
	 * AJAX: tests the connection by creating, then trashing, a small folder in the chosen folder.
	 *
	 * @return void
	 */
	public static function ajax_gd_test() {
		self::ajax_guard();

		$data   = VEFBR_Google_Client::data();
		$parent = (string) ( $data['folder_id'] ?? '' );

		if ( '' === $parent ) {
			wp_send_json_error( array( 'message' => __( 'Choose a Google Drive folder first.', 'vefbackuprestore' ) ) );
		}

		$check = VEFBR_Google_Client::check_folder( $parent );

		if ( ! is_wp_error( $check ) ) {
			$test = VEFBR_Google_Client::create_folder( 'vefbr-test-' . wp_generate_password( 6, false ), $parent );

			if ( ! is_wp_error( $test ) ) {
				$trashed = VEFBR_Google_Client::trash( (string) $test['id'] );
				$check   = is_wp_error( $trashed ) ? $trashed : $check;
			} else {
				$check = $test;
			}
		}

		if ( is_wp_error( $check ) ) {
			wp_send_json_error( array( 'message' => $check->get_error_message() ) );
		}

		wp_send_json_success( array( 'message' => __( 'Google Drive answers and the folder accepts files.', 'vefbackuprestore' ) ) );
	}

	/**
	 * Address on the web of a folder of the server, or an empty string when the folder is not inside the website.
	 *
	 * @param string $dir Absolute path.
	 * @return string
	 */
	private static function url_of( $dir ) {
		$dir     = wp_normalize_path( $dir );
		$uploads = wp_get_upload_dir();
		$bases   = array(
			array( wp_normalize_path( (string) $uploads['basedir'] ), (string) $uploads['baseurl'] ),
			array( VEFBR_Paths::content_dir(), untrailingslashit( content_url() ) ),
			array( VEFBR_Paths::site_root(), untrailingslashit( site_url() ) ),
		);

		foreach ( $bases as $base ) {
			if ( '' !== $base[0] && 0 === strpos( $dir . '/', $base[0] . '/' ) ) {
				return untrailingslashit( $base[1] ) . substr( $dir, strlen( $base[0] ) );
			}
		}

		return '';
	}

	/**
	 * AJAX: tries to download a probe file from the backup folder through the web.
	 *
	 * @return void
	 */
	public static function ajax_web_test() {
		self::ajax_guard();

		$root = VEFBR_Paths::root();

		if ( is_wp_error( $root ) ) {
			wp_send_json_error( array( 'message' => $root->get_error_message() ) );
		}

		$url = self::url_of( $root );

		if ( '' === $url ) {
			wp_send_json_success(
				array(
					'level'   => 'ok',
					'message' => __( 'The backup folder is outside the website: it cannot be reached from the web.', 'vefbackuprestore' ),
				)
			);
		}

		$name  = 'probe-' . strtolower( wp_generate_password( 12, false, false ) ) . '.txt';
		$token = wp_generate_password( 24, false, false );
		$path  = $root . '/' . $name;

		if ( false === file_put_contents( $path, $token ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- probe file in the backup folder.
			wp_send_json_error( array( 'message' => __( 'The backup folder is not writable.', 'vefbackuprestore' ) ) );
		}

		$response = wp_remote_get(
			$url . '/' . $name,
			array(
				'timeout'     => 8,
				'redirection' => 0,
				'sslverify'   => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- core filter, same as the loopback requests of WordPress.
			)
		);

		unlink( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.unlink_unlink -- removes the probe.

		if ( is_wp_error( $response ) ) {
			wp_send_json_success(
				array(
					'level'   => 'warn',
					'message' => __( 'The test could not reach the site from the server itself (loopback requests may be blocked). Check by hand that a file placed in the backup folder cannot be opened in a browser.', 'vefbackuprestore' ),
				)
			);
		}

		if ( 200 === (int) wp_remote_retrieve_response_code( $response ) && false !== strpos( (string) wp_remote_retrieve_body( $response ), $token ) ) {
			wp_send_json_success(
				array(
					'level'   => 'bad',
					'message' => __( 'DANGER: files in the backup folder can be downloaded from the web. On Nginx, add a rule that denies access to this folder. Until then, anyone who guesses the address of a backup could download your database.', 'vefbackuprestore' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'level'   => 'ok',
				'message' => __( 'Protected: a file placed in the backup folder cannot be downloaded from the web.', 'vefbackuprestore' ),
			)
		);
	}

	// phpcs:enable WordPress.Security.NonceVerification
}
