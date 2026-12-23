<?php
/**
 * The Diagnostic screen: what this server offers, what could go wrong, and a test that the backup folder
 * cannot be downloaded from the web.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Screen_Diagnostic {

	/**
	 * Prints the screen.
	 *
	 * @return void
	 */
	public static function render() {
		VEFBR_Admin_UI::top(
			__( 'Guide', 'vefbackuprestore' ),
			__( 'Checks that this server can make reliable backups, and tells what to fix when it cannot.', 'vefbackuprestore' ),
			'dashicons-welcome-learn-more',
			VEFBR_Screens::guide_tabs(),
			'diagnostic'
		);

		$rows = self::checks();
		?>
<section class="vefbr-card">
	<h2 class="vefbr-card__title"><?php esc_html_e( 'Checks', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'What this server offers to a backup. Green is fine; orange is a point to look at; red must be fixed first.', 'vefbackuprestore' ) ); ?></h2>
	<div class="vefbr-table-wrap">
	<table class="widefat striped vefbr-table">
		<tbody>
		<?php foreach ( $rows as $row ) : ?>
			<tr>
				<th scope="row"><?php echo esc_html( $row['label'] ); ?></th>
				<td><span class="vefbr-badge vefbr-badge--<?php echo esc_attr( $row['level'] ); ?>"><?php echo esc_html( $row['value'] ); ?></span>
				<?php if ( '' !== $row['note'] ) : ?>
					<p class="description"><?php echo esc_html( $row['note'] ); ?></p>
				<?php endif; ?>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	</div>
</section>

<section class="vefbr-card">
	<h2 class="vefbr-card__title"><?php esc_html_e( 'Is the backup folder private?', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'A backup that anyone can download from its address would expose your database. This test makes sure it cannot be.', 'vefbackuprestore' ) ); ?></h2>
	<p><?php esc_html_e( 'A backup contains your database: nobody must be able to download it from the web. The plugin protects its folder for Apache and IIS; on Nginx that protection does not exist and the folder must be blocked by a rule of the server. This test places a small file in the folder and tries to read it from outside.', 'vefbackuprestore' ); ?></p>
	<p><button type="button" class="button" id="vefbr-web-test" <?php VEFBR_Admin_UI::hint( __( 'Places a small file in the backup folder and tries to read it from the web, then deletes it.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Run the test', 'vefbackuprestore' ); ?></button></p>
	<p id="vefbr-web-result" role="status"></p>
</section>

<section class="vefbr-card">
	<h2 class="vefbr-card__title"><?php esc_html_e( 'For support', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'A summary of the checks above, ready to paste into a message to the support. Nothing secret is in it.', 'vefbackuprestore' ) ); ?></h2>
	<p><?php esc_html_e( 'Copy this text into your message. It contains no password and no key.', 'vefbackuprestore' ); ?></p>
	<textarea readonly="readonly" rows="10" class="large-text code" id="vefbr-support-text" data-vefbr-select><?php echo esc_textarea( self::as_text( $rows ) ); ?></textarea>
</section>
		<?php
	}

	/**
	 * The checks.
	 *
	 * @return array<int,array<string,string>> label, value, level (ok|warn|bad), note.
	 */
	public static function checks() {
		global $wpdb;

		$rows = array();
		$add  = static function ( $label, $value, $level = 'ok', $note = '' ) use ( &$rows ) {
			$rows[] = array(
				'label' => $label,
				'value' => (string) $value,
				'level' => $level,
				'note'  => $note,
			);
		};

		$add( __( 'Plugin', 'vefbackuprestore' ), VEFBR_VERSION );
		$add( 'WordPress', get_bloginfo( 'version' ) . ( is_multisite() ? ' (multisite' . ( VEFBR_Context::is_network_mode() ? ', network-activated' : '' ) . ')' : '' ) );
		$add( 'PHP', PHP_VERSION, version_compare( PHP_VERSION, VEFBR_MIN_PHP_VERSION, '>=' ) ? 'ok' : 'bad' );
		$add( __( 'Database server', 'vefbackuprestore' ), (string) $wpdb->db_server_info(), ! empty( $wpdb->is_mysql ) ? 'ok' : 'bad' );

		$memory = VEFBR_Environment::memory_limit();
		$add(
			__( 'PHP memory limit', 'vefbackuprestore' ),
			-1 === $memory ? __( 'no limit', 'vefbackuprestore' ) : size_format( $memory ),
			( -1 === $memory || $memory >= 128 * 1048576 ) ? 'ok' : 'warn',
			( -1 !== $memory && $memory < 128 * 1048576 ) ? __( 'Under 128 MB the backup works but runs in smaller steps.', 'vefbackuprestore' ) : ''
		);

		$time = VEFBR_Environment::max_execution_time();
		$add( __( 'PHP time limit per request', 'vefbackuprestore' ), 0 === $time ? __( 'no limit', 'vefbackuprestore' ) : $time . ' s', 'ok', __( 'Steps stay under half of this limit.', 'vefbackuprestore' ) );

		$add( 'zlib (gzip, deflate)', function_exists( 'gzopen' ) && function_exists( 'deflate_init' ) ? __( 'available', 'vefbackuprestore' ) : __( 'missing', 'vefbackuprestore' ), function_exists( 'gzopen' ) && function_exists( 'deflate_init' ) ? 'ok' : 'bad' );
		$add( 'sodium', VEFBR_Crypto::available() ? __( 'available', 'vefbackuprestore' ) : __( 'missing', 'vefbackuprestore' ), VEFBR_Crypto::available() ? 'ok' : 'warn', VEFBR_Crypto::available() ? '' : __( 'Needed to store the connections to the online storage encrypted. Without it they cannot be used.', 'vefbackuprestore' ) );
		$add( 'ZipArchive', class_exists( 'ZipArchive' ) ? __( 'available', 'vefbackuprestore' ) : __( 'missing', 'vefbackuprestore' ), class_exists( 'ZipArchive' ) ? 'ok' : 'warn', class_exists( 'ZipArchive' ) ? '' : __( 'Optional: used to double-check each archive after it is written.', 'vefbackuprestore' ) );

		$root = VEFBR_Paths::root();

		if ( is_wp_error( $root ) ) {
			$add( __( 'Backup folder', 'vefbackuprestore' ), $root->get_error_message(), 'bad' );
		} else {
			$add( __( 'Backup folder', 'vefbackuprestore' ), $root, 'ok' );
			$free = VEFBR_Paths::free_space();
			$add( __( 'Free disk space', 'vefbackuprestore' ), null === $free ? __( 'unknown', 'vefbackuprestore' ) : size_format( $free, 1 ), null === $free || $free > 200 * 1048576 ? 'ok' : 'warn', __( 'A backup needs about as much room as the compressed site. Old backups are deleted automatically according to the settings.', 'vefbackuprestore' ) );
		}

		$cron_off = defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON;
		$add(
			'WP-Cron',
			$cron_off ? __( 'disabled (a server cron job must call wp-cron.php)', 'vefbackuprestore' ) : __( 'triggered by visits', 'vefbackuprestore' ),
			$cron_off ? 'warn' : 'ok',
			__( 'Scheduled backups start when WordPress runs its planned tasks.', 'vefbackuprestore' )
		);

		foreach ( array(
			'db'    => __( 'Next database backup', 'vefbackuprestore' ),
			'files' => __( 'Next files backup', 'vefbackuprestore' ),
			'long'  => __( 'Next long-term backup', 'vefbackuprestore' ),
		) as $scope => $label ) {
			$next = VEFBR_Scheduler::next_planned( $scope );
			$add( $label, $next > 0 ? VEFBR_Screens::date( $next ) : __( 'not planned', 'vefbackuprestore' ), 'ok' );
		}

		$running = VEFBR_Job::current_id();
		$add( __( 'Backup running', 'vefbackuprestore' ), '' === $running ? __( 'no', 'vefbackuprestore' ) : $running, 'ok' );

		$last = null;

		foreach ( VEFBR_Paths::list_ids() as $id ) {
			$state = VEFBR_State::load( $id );

			if ( null !== $state && ! in_array( $state['status'], array( 'running', 'importing' ), true ) ) {
				$last = $state;
				break;
			}
		}

		if ( null === $last ) {
			$add( __( 'Last backup', 'vefbackuprestore' ), __( 'none yet', 'vefbackuprestore' ), 'warn' );
		} else {
			$add( __( 'Last backup', 'vefbackuprestore' ), VEFBR_Screens::date( (int) $last['started'] ) . ' — ' . VEFBR_Screens::status_label( (string) $last['status'] ), 'done' === $last['status'] ? 'ok' : 'bad', (string) $last['error'] );
		}

		$online = 0;

		foreach ( VEFBR_Destinations::all() as $destination ) {
			if ( $destination->is_ready() ) {
				++$online;
				$add( $destination->label(), $destination->describe(), 'ok' );
			}
		}

		if ( VEFBR_Google_Client::needs_reconnect() ) {
			$add( 'Google Drive', __( 'connection refused by Google: connect again', 'vefbackuprestore' ), 'warn' );
		}

		if ( VEFBR_Dropbox_Client::needs_reconnect() ) {
			$add( 'Dropbox', __( 'connection refused by Dropbox: connect again', 'vefbackuprestore' ), 'warn' );
		}

		if ( VEFBR_Settings::get( 'sftp_enabled' ) && VEFBR_Sftp_Client::is_configured() && ! VEFBR_Sftp_Client::is_pinned() ) {
			$add( 'SFTP', __( 'the server is not confirmed yet: nothing is sent to it. Open the Online storage screen and confirm its fingerprint', 'vefbackuprestore' ), 'warn' );
		}

		if ( 0 === $online ) {
			$add( __( 'Online storage', 'vefbackuprestore' ), __( 'none (optional): backups stay on this server', 'vefbackuprestore' ), 'ok' );
		}

		return $rows;
	}

	/**
	 * The checks as plain text.
	 *
	 * @param array<int,array<string,string>> $rows Checks.
	 * @return string
	 */
	private static function as_text( array $rows ) {
		$lines = array( 'VEFbackupRestore diagnostic - ' . gmdate( 'Y-m-d H:i' ) . ' UTC' );

		foreach ( $rows as $row ) {
			$lines[] = $row['label'] . ': ' . $row['value'] . ( '' !== $row['note'] && 'ok' !== $row['level'] ? ' (' . $row['note'] . ')' : '' );
		}

		return implode( "\n", $lines );
	}
}
