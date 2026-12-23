<?php
/**
 * Back to an earlier version of the plugin, from WordPress.org only.
 *
 * The list of the versions is read from api.wordpress.org and the file of the chosen version from
 * downloads.wordpress.org (nothing else is ever contacted). It happens only when the site owner clicks the button
 * of a version and confirms: never automatically.
 *
 * @package    VEFbackupRestore
 * @subpackage Admin
 * @since      2.16.49
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Versions list and rollback.
 *
 * @since 2.16.49
 */
class VEFBR_Rollback {

	/**
	 * Slug of the plugin on WordPress.org.
	 *
	 * @var string
	 */
	const SLUG = 'vefbackuprestore';

	/**
	 * Cache of the list of versions.
	 *
	 * @var string
	 */
	const TRANSIENT = 'vefbr_rollback_versions';

	/**
	 * Marker kept for an hour after WordPress.org could not give the list, so the screen does not ask again at every view.
	 *
	 * @var string
	 */
	const TRANSIENT_FAILED = 'vefbr_rollback_versions_failed';

	/**
	 * Action and nonce of the form.
	 *
	 * @var string
	 */
	const ACTION = 'vefbr_rollback';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function hooks() {
		add_action( 'admin_post_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * Keeps a one-time message for the current user (shown on the License screen after the redirect).
	 *
	 * @param string $type    'error' or 'success'.
	 * @param string $message Message.
	 *
	 * @return void
	 */
	private static function flash( $type, $message ) {
		$data = array(
			'type'    => $type,
			'message' => $message,
		);
		set_transient( 'vefbr_rollback_flash_' . get_current_user_id(), $data, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Prints and forgets the one-time message.
	 *
	 * @return void
	 */
	private static function render_flash() {
		$flash = get_transient( 'vefbr_rollback_flash_' . get_current_user_id() );

		if ( ! is_array( $flash ) ) {
			return;
		}

		delete_transient( 'vefbr_rollback_flash_' . get_current_user_id() );
		?>
		<div class="notice notice-<?php echo 'success' === $flash['type'] ? 'success' : 'error'; ?> inline"><p><?php echo esc_html( (string) $flash['message'] ); ?></p></div>
		<?php
	}

	/**
	 * Whether the current user may roll the plugin back: the site owner, who may also install plugins.
	 *
	 * @return bool
	 */
	public static function allowed() {
		return VEFBR_Free_License_Admin::can_manage_account() && current_user_can( 'update_plugins' );
	}

	/**
	 * The versions published on WordPress.org, newest first, with the address of their file. Kept 12 hours.
	 *
	 * @param bool $refresh Ask WordPress.org again.
	 *
	 * @return array<string,string>|WP_Error Version => address of the zip.
	 */
	public static function versions( $refresh = false ) {
		$cached = $refresh ? false : get_transient( self::TRANSIENT );

		if ( is_array( $cached ) && $cached ) {
			return $cached;
		}

		if ( ! $refresh && get_transient( self::TRANSIENT_FAILED ) ) {
			return new WP_Error( 'vefbr_rollback_list', __( 'The list of versions could not be read from WordPress.org. Please try again later.', 'vefbackuprestore' ) );
		}

		$response = wp_remote_get( 'https://api.wordpress.org/plugins/info/1.0/' . self::SLUG . '.json', array( 'timeout' => 10 ) );

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			// Remember the failure for a while: a plugin not yet on WordPress.org answers 404 every time.
			set_transient( self::TRANSIENT_FAILED, 1, HOUR_IN_SECONDS );

			return new WP_Error( 'vefbr_rollback_list', __( 'The list of versions could not be read from WordPress.org. Please try again later.', 'vefbackuprestore' ) );
		}

		$data     = json_decode( wp_remote_retrieve_body( $response ), true );
		$versions = array();

		if ( is_array( $data ) && ! empty( $data['versions'] ) && is_array( $data['versions'] ) ) {
			foreach ( $data['versions'] as $version => $zip ) {
				if ( preg_match( '/^\d+\.\d+(\.\d+)?$/', (string) $version ) ) {
					$versions[ (string) $version ] = self::zip_url( (string) $version );
				}
			}
		}

		if ( ! $versions ) {
			return new WP_Error( 'vefbr_rollback_list', __( 'The list of versions could not be read from WordPress.org. Please try again later.', 'vefbackuprestore' ) );
		}

		uksort(
			$versions,
			static function ( $a, $b ) {
				return version_compare( $b, $a );
			}
		);

		delete_transient( self::TRANSIENT_FAILED );
		set_transient( self::TRANSIENT, $versions, 12 * HOUR_IN_SECONDS );

		return $versions;
	}

	/**
	 * Address of the file of a version, built here (never taken from an answer).
	 *
	 * @param string $version Version.
	 *
	 * @return string
	 */
	private static function zip_url( $version ) {
		return 'https://downloads.wordpress.org/plugin/' . self::SLUG . '.' . $version . '.zip';
	}

	/**
	 * Oldest version offered. An extension that needs a minimum version of VEFbackupRestore says it here.
	 *
	 * @return string Empty = no minimum.
	 */
	private static function minimum() {
		// VEFbackupRestore Pro, when it is loaded, states the oldest version of this plugin it works with.
		$minimum = defined( 'VEFBRPRO_MIN_FREE_VERSION' ) ? (string) VEFBRPRO_MIN_FREE_VERSION : '';

		return (string) apply_filters( 'vefbr_rollback_minimum_version', $minimum );
	}

	/**
	 * The card of the License screen.
	 *
	 * @return void
	 */
	public static function render_card() {
		if ( ! self::allowed() ) {
			return;
		}

		$versions = self::versions();
		$minimum  = self::minimum();
		?>
		<section id="vefbr-versions" class="vefbr-lic-card">
			<div class="vefbr-lic-card__head">
				<h2><span class="dashicons dashicons-backup" aria-hidden="true"></span> <?php esc_html_e( 'Versions of VEFbackupRestore', 'vefbackuprestore' ); ?></h2>
				<span class="vefbr-lic-pill"><?php echo esc_html( sprintf( /* translators: %s: version number */ __( 'Installed: %s', 'vefbackuprestore' ), VEFBR_VERSION ) ); ?></span>
			</div>
			<?php self::render_flash(); ?>
			<p><?php esc_html_e( 'If an update does not suit you, you can go back to an earlier version published on WordPress.org. Make a backup of your site first. Your documents and settings are kept.', 'vefbackuprestore' ); ?></p>
			<?php if ( is_wp_error( $versions ) ) : ?>
				<p class="description"><?php echo esc_html( $versions->get_error_message() ); ?></p>
			<?php else : ?>
				<table class="widefat striped vefbr-lic__details">
					<tbody>
					<?php
					$shown = 0;
					foreach ( $versions as $version => $zip ) :
						if ( '' !== $minimum && version_compare( (string) $version, $minimum, '<' ) ) {
							continue;
						}
						if ( ++$shown > 12 ) {
							break;
						}
						?>
						<tr>
							<th scope="row"><?php echo esc_html( (string) $version ); ?></th>
							<td>
								<?php if ( VEFBR_VERSION === (string) $version ) : ?>
									<span class="vefbr-lic-pill vefbr-lic-pill--ok"><?php esc_html_e( 'Installed', 'vefbackuprestore' ); ?></span>
								<?php else : ?>
									<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-confirm" data-confirm="<?php echo esc_attr( sprintf( /* translators: %s: version number */ __( 'Install version %s? Make sure you have a backup of your site.', 'vefbackuprestore' ), $version ) ); ?>">
										<input type="hidden" name="action" value="<?php echo esc_attr( self::ACTION ); ?>" />
										<input type="hidden" name="version" value="<?php echo esc_attr( (string) $version ); ?>" />
										<?php wp_nonce_field( self::ACTION ); ?>
										<button type="submit" class="button">
											<?php echo esc_html( version_compare( (string) $version, VEFBR_VERSION, '<' ) ? __( 'Go back to this version', 'vefbackuprestore' ) : __( 'Install this version', 'vefbackuprestore' ) ); ?>
										</button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
					<?php if ( 0 === $shown ) : ?>
						<p class="description"><?php esc_html_e( 'No other version can be installed from WordPress.org for now.', 'vefbackuprestore' ); ?></p>
					<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Installs the chosen version.
	 *
	 * @return void
	 */
	public static function handle() {
		if ( ! self::allowed() ) {
			wp_die( esc_html__( 'You do not have permission to do this.', 'vefbackuprestore' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::ACTION );

		$version = isset( $_POST['version'] ) ? sanitize_text_field( wp_unslash( $_POST['version'] ) ) : '';
		$back    = VEFBR_Free_License_Admin::license_url() . '#vefbr-versions';
		$list    = self::versions();

		if ( is_wp_error( $list ) || ! isset( $list[ $version ] ) ) {
			self::flash( 'error', __( 'This version is not available on WordPress.org.', 'vefbackuprestore' ) );
			wp_safe_redirect( $back );
			exit;
		}

		$minimum = self::minimum();

		if ( '' !== $minimum && version_compare( $version, $minimum, '<' ) ) {
			self::flash( 'error', __( 'An extension installed on this site needs a more recent version.', 'vefbackuprestore' ) );
			wp_safe_redirect( $back );
			exit;
		}

		$result = self::install( $version, $list[ $version ] );

		if ( is_wp_error( $result ) ) {
			self::flash( 'error', $result->get_error_message() );
		} else {
			delete_transient( self::TRANSIENT );
			/* translators: %s: version number */
			self::flash( 'success', sprintf( __( 'VEFbackupRestore %s is installed.', 'vefbackuprestore' ), $version ) );
		}

		wp_safe_redirect( $back );
		exit;
	}

	/**
	 * Replaces the plugin with the file of a version, through the WordPress upgrader.
	 *
	 * @param string $version Version.
	 * @param string $zip     Address of the file.
	 *
	 * @return true|WP_Error
	 */
	private static function install( $version, $zip ) {
		// Only the downloads server of WordPress.org, over HTTPS.
		$parts = wp_parse_url( $zip );

		if ( empty( $parts['scheme'] ) || 'https' !== $parts['scheme'] || empty( $parts['host'] ) || 'downloads.wordpress.org' !== $parts['host'] ) {
			return new WP_Error( 'vefbr_rollback_host', __( 'This version is not available on WordPress.org.', 'vefbackuprestore' ) );
		}

		if ( ! function_exists( 'request_filesystem_credentials' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}

		if ( ! class_exists( 'Plugin_Upgrader', false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		}

		// A plain installation of the chosen file over the current one: the shared list of updates is never touched.
		$skin     = new Automatic_Upgrader_Skin();
		$upgrader = new Plugin_Upgrader( $skin );
		$result   = $upgrader->install(
			$zip,
			array(
				'overwrite_package'  => true,
				'clear_update_cache' => true,
			)
		);

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( ! $result ) {
			$errors = $skin->get_errors();

			return is_wp_error( $errors ) && $errors->has_errors()
				? new WP_Error( 'vefbr_rollback_failed', $errors->get_error_message() )
				: new WP_Error( 'vefbr_rollback_failed', __( 'The installation failed. Your site was left as it was.', 'vefbackuprestore' ) );
		}

		return true;
	}
}
