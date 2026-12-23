<?php
/**
 * Dispatches the admin screens and prints the Backups screen.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Screens {

	/**
	 * Prints a screen.
	 *
	 * @param string $slug Slug of the screen.
	 * @return void
	 */
	public static function render( $slug ) {
		if ( ! VEFBR_Context::can_manage() ) {
			wp_die( esc_html__( 'You are not allowed to access this page.', 'vefbackuprestore' ), '', array( 'response' => 403 ) );
		}

		switch ( $slug ) {
			case 'vefbackuprestore-settings':
				VEFBR_Screen_Settings::render();
				break;
			case 'vefbackuprestore-google':
				VEFBR_Screen_Google::render();
				break;
			case 'vefbackuprestore-guide':
				if ( 'diagnostic' === self::guide_tab() ) {
					VEFBR_Screen_Diagnostic::render();
				} else {
					VEFBR_Screen_Docs::guide();
				}
				break;
			case 'vefbackuprestore-about':
				VEFBR_Screen_Docs::about();
				break;
			default:
				if ( 'vefbackuprestore' !== $slug && has_action( 'vefbr_render_page_' . $slug ) ) {
					/**
					 * Prints a screen added by an add-on (see the filter "vefbr_admin_pages").
					 */
					do_action( 'vefbr_render_page_' . $slug );
					break;
				}

				self::backups();
		}

		echo '</div>';
	}

	/**
	 * The tab of the Guide screen that is asked for: "guide" (default) or "diagnostic".
	 *
	 * @return string
	 */
	public static function guide_tab() {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'guide'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- selects a tab, changes nothing.

		return 'diagnostic' === $tab ? 'diagnostic' : 'guide';
	}

	/**
	 * The tabs of the Guide screen.
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function guide_tabs() {
		return array(
			'guide'      => array(
				'label' => __( 'Guide', 'vefbackuprestore' ),
				'icon'  => 'dashicons-welcome-learn-more',
				'url'   => VEFBR_Context::page_url( 'vefbackuprestore-guide' ),
			),
			'diagnostic' => array(
				'label' => __( 'Diagnostic and support', 'vefbackuprestore' ),
				'icon'  => 'dashicons-heart',
				'url'   => VEFBR_Context::page_url( 'vefbackuprestore-guide', array( 'tab' => 'diagnostic' ) ),
			),
		);
	}

	/**
	 * A date in the time zone of the site.
	 *
	 * @param int $timestamp Unix time.
	 * @return string
	 */
	public static function date( $timestamp ) {
		if ( $timestamp <= 0 ) {
			return '—';
		}

		return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $timestamp );
	}

	/**
	 * The Backups screen.
	 *
	 * @return void
	 */
	private static function backups() {
		VEFBR_Admin_UI::top(
			__( 'Backups', 'vefbackuprestore' ),
			__( 'Back up the whole of WordPress — database and files — keep copies on the server and, if you wish, send them to Google Drive, Dropbox, a WebDAV folder or an SFTP server.', 'vefbackuprestore' ),
			'dashicons-backup'
		);

		$problems = VEFBR_Environment::blocking_problems();

		if ( ! empty( $problems ) ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html__( 'Backups cannot run on this server yet:', 'vefbackuprestore' ) . '</strong></p><ul class="ul-disc">';

			foreach ( $problems as $problem ) {
				echo '<li>' . esc_html( $problem ) . '</li>';
			}

			echo '</ul></div>';
		}

		VEFBR_Free_License_Admin::render_reminder();

		self::restore_cards();

		$destinations = VEFBR_Destinations::ready();
		$root         = VEFBR_Paths::root();
		?>
<section class="vefbr-card">
	<h2 class="vefbr-card__title"><?php esc_html_e( 'Back up now', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'Start a backup by hand. Automatic backups are set in Settings → Schedule.', 'vefbackuprestore' ) ); ?></h2>
	<div class="vefbr-actions" data-vefbr-actions>
		<button type="button" class="button button-primary button-hero" data-vefbr-start="full" <?php VEFBR_Admin_UI::hint( __( 'Saves the whole site: the database and all the files chosen in Settings → What to save.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Back up everything', 'vefbackuprestore' ); ?></button>
		<button type="button" class="button button-secondary" data-vefbr-start="db" <?php VEFBR_Admin_UI::hint( __( 'Saves only the database: quick and small, a good choice before an update.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Database only', 'vefbackuprestore' ); ?></button>
		<button type="button" class="button button-secondary" data-vefbr-start="files" <?php VEFBR_Admin_UI::hint( __( 'Saves only the files (WordPress, plugins, themes, uploads…), not the database.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Files only', 'vefbackuprestore' ); ?></button>
	</div>
		<p><label><input type="checkbox" id="vefbr-long" /> <?php esc_html_e( 'Make it a long-term backup', 'vefbackuprestore' ); ?></label> <?php VEFBR_Admin_UI::print_tip( __( 'A long-term backup is kept by the long-term rules (Settings → Storage): it is not removed by the frequent backups. Tick it before an important change, to be able to go back to this exact moment later.', 'vefbackuprestore' ) ); ?></p>
		<?php if ( ! empty( $destinations ) ) : ?>
		<p><label><input type="checkbox" id="vefbr-send" checked="checked" /> <?php esc_html_e( 'Send the backup to the destinations below when it is made', 'vefbackuprestore' ); ?></label> <?php VEFBR_Admin_UI::print_tip( __( 'Untick it to keep this backup on the server only, this time. The destinations themselves are chosen in Settings → Storage.', 'vefbackuprestore' ) ); ?></p>
	<?php endif; ?>
		<?php if ( ! empty( $destinations ) && ! empty( VEFBR_Settings::get( 'delete_after_upload' ) ) ) : ?>
		<p><label><input type="checkbox" id="vefbr-keep" /> <?php esc_html_e( 'Keep this backup on the server so that I can download it', 'vefbackuprestore' ); ?></label> <?php VEFBR_Admin_UI::print_tip( __( 'Your settings delete the files from this server once every destination holds a copy. Tick this box to keep this backup here: a button then lets you download it to your computer when it is ready.', 'vefbackuprestore' ) ); ?></p>
	<?php else : ?>
		<p class="description"><?php esc_html_e( 'When the backup is complete, a button lets you download it to your computer.', 'vefbackuprestore' ); ?></p>
	<?php endif; ?>
	<ul class="vefbr-destinations">
		<li><span class="dashicons dashicons-admin-site-alt3" aria-hidden="true"></span>
			<?php
			if ( is_wp_error( $root ) ) {
				echo esc_html( $root->get_error_message() );
			} else {
				/* translators: %s: folder path on the server */
				printf( esc_html__( 'On this server: %s', 'vefbackuprestore' ), '<code>' . esc_html( $root ) . '</code>' );
			}
			?>
		</li>
		<?php foreach ( $destinations as $destination ) : ?>
			<li><span class="dashicons dashicons-cloud" aria-hidden="true"></span> <?php echo esc_html( $destination->describe() ); ?></li>
		<?php endforeach; ?>
		<?php if ( empty( $destinations ) ) : ?>
			<li><span class="dashicons dashicons-warning" aria-hidden="true"></span>
				<?php
				printf(
					/* translators: %s: link to the Online storage screen */
					esc_html__( 'No copy leaves this server yet. %s', 'vefbackuprestore' ),
					'<a href="' . esc_url( VEFBR_Context::page_url( 'vefbackuprestore-google' ) ) . '">' . esc_html__( 'Set up an online storage', 'vefbackuprestore' ) . '</a>'
				);
				?>
			</li>
		<?php endif; ?>
	</ul>
		<?php self::next_runs(); ?>
</section>

		<?php self::run_card(); ?>

<section class="vefbr-card">
	<h2 class="vefbr-card__title"><?php esc_html_e( 'Backups on this server', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'The 50 most recent backups kept in the backup folder of this server. How many are kept is set in Settings → Storage.', 'vefbackuprestore' ) ); ?></h2>
		<?php self::backup_table(); ?>
		<p class="description"><?php esc_html_e( 'A backup can be restored on the site it was made on.', 'vefbackuprestore' ); ?></p>
		<?php
		/**
		 * Prints what an add-on puts under the list of backups (buttons).
		 */
		do_action( 'vefbr_backups_footer' );
		?>
</section>
		<?php
		/**
		 * Prints the windows of an add-on (they are opened by its own script).
		 */
		do_action( 'vefbr_backups_dialogs' );
		self::restore_dialog();
	}

	/**
	 * The card that shows the progress of a backup or of a restore (hidden until one runs). The script of the plugin
	 * fills it; an add-on screen that starts a backup or lists backups to restore prints it too.
	 *
	 * @return void
	 */
	public static function run_card() {
		?>
<section class="vefbr-card vefbr-run" id="vefbr-run" hidden>
	<h2 class="vefbr-card__title"><span id="vefbr-run-title" data-backup="<?php esc_attr_e( 'Backup in progress', 'vefbackuprestore' ); ?>" data-restore="<?php esc_attr_e( 'Restore in progress', 'vefbackuprestore' ); ?>" data-done="<?php esc_attr_e( 'Backup complete', 'vefbackuprestore' ); ?>"><?php esc_html_e( 'Backup in progress', 'vefbackuprestore' ); ?></span></h2>
	<div class="vefbr-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" aria-label="<?php esc_attr_e( 'Progress', 'vefbackuprestore' ); ?>"><span class="vefbr-bar__fill" id="vefbr-bar-fill"></span></div>
	<p class="vefbr-run__line"><strong id="vefbr-percent">0 %</strong> <span id="vefbr-message"></span></p>
	<p class="description" id="vefbr-run-note"><?php esc_html_e( 'You can leave this page: the operation goes on by itself, step by step, as long as the site receives visits.', 'vefbackuprestore' ); ?></p>
	<p><button type="button" class="button" id="vefbr-cancel" <?php VEFBR_Admin_UI::hint( __( 'Stops the operation in progress. A cancelled backup is deleted from the server.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Cancel', 'vefbackuprestore' ); ?></button></p>
	<p class="vefbr-run__done" id="vefbr-run-done" hidden>
		<a class="button button-primary button-hero" id="vefbr-run-download" href="#" <?php VEFBR_Admin_UI::hint( __( 'Downloads the backup to your computer as one ZIP file.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Download to my computer', 'vefbackuprestore' ); ?></a>
		<small class="vefbr-muted" id="vefbr-run-download-size"></small>
		<button type="button" class="button" id="vefbr-run-reload" <?php VEFBR_Admin_UI::hint( __( 'Reloads this screen to show the new backup in the list.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Show the list of backups', 'vefbackuprestore' ); ?></button>
	</p>
</section>
		<?php
	}

	/**
	 * Cards about the restore: its result, and the possibility to undo it.
	 *
	 * @return void
	 */
	private static function restore_cards() {
		$state = VEFBR_Restore::load();
		$last  = VEFBR_Restore::last();

		if ( null !== $state && 'running' !== $state['status'] ) {
			?>
<section class="vefbr-card vefbr-restore-result">
	<h2 class="vefbr-card__title"><?php esc_html_e( 'Restore', 'vefbackuprestore' ); ?></h2>
	<p>
			<?php
			if ( 'done' === $state['status'] ) {
				$scope = isset( $state['scope'] ) ? (string) $state['scope'] : 'db';

				if ( ! empty( $state['done_text'] ) ) {
					$what = (string) $state['done_text']; // Written by the plugin that started the restore, with one %s for the date.
				} elseif ( 'files' === $scope ) {
					/* translators: %s: date and time */
					$what = __( 'The files were restored on %s.', 'vefbackuprestore' );
				} elseif ( 'full' === $scope ) {
					/* translators: %s: date and time */
					$what = __( 'The database and the files were restored on %s.', 'vefbackuprestore' );
				} else {
					/* translators: %s: date and time */
					$what = __( 'The database was restored on %s.', 'vefbackuprestore' );
				}

				printf( esc_html( $what ), esc_html( self::date( (int) $state['finished'] ) ) );
			} elseif ( 'cancelled' === $state['status'] ) {
				echo esc_html( (string) $state['error'] );
			} else {
				echo esc_html__( 'The restore failed.', 'vefbackuprestore' ) . ' ' . esc_html( (string) $state['error'] );
			}
			?>
	</p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="vefbr_restore_dismiss" />
			<?php wp_nonce_field( 'vefbr_restore_dismiss' ); ?>
		<button type="submit" class="button-link" <?php VEFBR_Admin_UI::hint( __( 'Removes this message from the screen. The restore itself is not changed.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Hide this message', 'vefbackuprestore' ); ?></button>
	</form>
</section>
			<?php
		}

		if ( null === $last ) {
			return;
		}
		?>
<section class="vefbr-card vefbr-undo">
	<h2 class="vefbr-card__title"><?php esc_html_e( 'Undo the last restore', 'vefbackuprestore' ); ?></h2>
	<p>
		<?php
		$db    = ! empty( $last['tables'] );
		$files = ! empty( $last['files'] );
		if ( $db && $files ) {
			/* translators: %s: date and time */
			$text = __( 'The database and the files as they were just before the restore of %s are kept. You can go back to them with one click.', 'vefbackuprestore' );
		} elseif ( $files ) {
			/* translators: %s: date and time */
			$text = __( 'The files replaced by the restore of %s are kept. You can put them back with one click.', 'vefbackuprestore' );
		} else {
			/* translators: %s: date and time */
			$text = __( 'The database as it was just before the restore of %s is kept next to the restored one. You can go back to it with one click.', 'vefbackuprestore' );
		}

		printf( esc_html( $text ), esc_html( self::date( (int) $last['time'] ) ) );
		echo ' ';
		printf(
			/* translators: %s: date and time */
			esc_html__( 'It is removed automatically on %s.', 'vefbackuprestore' ),
			esc_html( self::date( (int) $last['time'] + VEFBR_Restore::KEEP_DAYS * DAY_IN_SECONDS ) )
		);

		if ( ! empty( $last['reset_session'] ) && $db ) {
			echo ' ' . esc_html__( 'Undoing it logs you out: log in again with an account of the site as it was.', 'vefbackuprestore' );
		}
		?>
	</p>
	<div class="vefbr-actions">
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline" data-vefbr-confirm="undo">
			<input type="hidden" name="action" value="vefbr_restore_undo" />
			<?php wp_nonce_field( 'vefbr_restore_undo' ); ?>
			<button type="submit" class="button button-secondary" <?php VEFBR_Admin_UI::hint( __( 'Puts back what the restore replaced. What was added since the restore is lost.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Undo the restore', 'vefbackuprestore' ); ?></button>
		</form>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline" data-vefbr-confirm="discard">
			<input type="hidden" name="action" value="vefbr_restore_discard" />
			<?php wp_nonce_field( 'vefbr_restore_discard' ); ?>
			<button type="submit" class="button-link vefbr-danger" <?php VEFBR_Admin_UI::hint( __( 'Deletes the saved copy of what the restore replaced, to free the space. You can no longer undo the restore.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Remove what was replaced now', 'vefbackuprestore' ); ?></button>
		</form>
	</div>
</section>
		<?php
	}

	/**
	 * The confirmation window of the restore. An add-on screen that prints restore buttons prints this window too.
	 *
	 * @return void
	 */
	public static function restore_dialog() {
		$parts = array(
			'db'      => array( __( 'Database', 'vefbackuprestore' ), __( 'Posts, pages, comments, users and settings.', 'vefbackuprestore' ) ),
			'plugins' => array( __( 'Plugins', 'vefbackuprestore' ), __( 'The plugin files.', 'vefbackuprestore' ) ),
			'themes'  => array( __( 'Themes', 'vefbackuprestore' ), __( 'The theme files.', 'vefbackuprestore' ) ),
			'uploads' => array( __( 'Media library', 'vefbackuprestore' ), __( 'The files of the uploads folder.', 'vefbackuprestore' ) ),
			'others'  => array( __( 'Other files of wp-content', 'vefbackuprestore' ), __( 'Everything else in wp-content, such as must-use plugins and languages.', 'vefbackuprestore' ) ),
			'core'    => array( __( 'WordPress core files', 'vefbackuprestore' ), __( 'wp-admin, wp-includes and the files at the root: they are overwritten by those of the backup. Not needed in most cases.', 'vefbackuprestore' ) ),
		);
		?>
<dialog class="vefbr-dialog" id="vefbr-restore-dialog" aria-labelledby="vefbr-restore-title">
	<form method="dialog" id="vefbr-restore-form">
		<h2 id="vefbr-restore-title"><?php esc_html_e( 'Restore this backup', 'vefbackuprestore' ); ?></h2>
		<p><strong id="vefbr-restore-when"></strong></p>
		<?php do_action( 'vefbr_restore_dialog_top' ); ?>
		<p><?php esc_html_e( 'Choose what to bring back:', 'vefbackuprestore' ); ?></p>
		<ul class="vefbr-parts">
		<?php foreach ( $parts as $part => $text ) : ?>
			<li data-vefbr-line="<?php echo esc_attr( $part ); ?>" hidden>
				<label><input type="checkbox" data-vefbr-part="<?php echo esc_attr( $part ); ?>" /> <strong><?php echo esc_html( $text[0] ); ?></strong></label>
				<span class="description"><?php echo esc_html( $text[1] ); ?></span>
			</li>
		<?php endforeach; ?>
		</ul>
		<?php do_action( 'vefbr_restore_dialog_options' ); ?>
		<ul class="ul-disc">
			<?php do_action( 'vefbr_restore_dialog_notes' ); ?>
			<li data-vefbr-note="db"><?php esc_html_e( 'The database is checked first. The new tables are built next to the live ones: your site keeps working and is not touched until everything is ready. Then the tables are swapped in one operation; what was added since the backup is lost.', 'vefbackuprestore' ); ?></li>
			<li data-vefbr-note="db"><?php esc_html_e( 'The settings of this plugin and its connections to the online storage are kept. You may have to log in again afterwards.', 'vefbackuprestore' ); ?></li>
			<li data-vefbr-note="files"><?php esc_html_e( 'Files of the backup are put back over the current ones; files that are not in the backup are left in place. Each file is checked before it replaces the current one.', 'vefbackuprestore' ); ?></li>
			<li data-vefbr-note="files"><?php esc_html_e( 'wp-config.php and this plugin are never touched.', 'vefbackuprestore' ); ?></li>
			<li data-vefbr-note="core"><?php esc_html_e( 'Restoring the core files replaces the WordPress version running on this site by the one of the backup. Do it only if the core files are damaged.', 'vefbackuprestore' ); ?></li>
			<li data-vefbr-note="nodb"><?php esc_html_e( 'The database is not restored: plugins and themes of the backup may expect a database from the same date.', 'vefbackuprestore' ); ?></li>
			<li>
			<?php
			printf(
				/* translators: %d: number of days */
				esc_html__( 'What is replaced is kept for %d days: you can undo the restore from this screen.', 'vefbackuprestore' ),
				(int) VEFBR_Restore::KEEP_DAYS
			);
			?>
			</li>
		</ul>
		<p><label><input type="checkbox" id="vefbr-restore-ok" /> <?php esc_html_e( 'I understand, restore this backup', 'vefbackuprestore' ); ?></label></p>
		<?php do_action( 'vefbr_restore_dialog_confirm' ); ?>
		<p class="vefbr-dialog__buttons">
			<button type="button" class="button" id="vefbr-restore-no" <?php VEFBR_Admin_UI::hint( __( 'Closes this window without changing anything.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Cancel', 'vefbackuprestore' ); ?></button>
			<span class="vefbr-hint-wrap" <?php VEFBR_Admin_UI::hint( __( 'Available once you have ticked at least one thing to bring back and the box "I understand".', 'vefbackuprestore' ) ); ?>><button type="button" class="button button-primary" id="vefbr-restore-go" disabled><?php esc_html_e( 'Restore', 'vefbackuprestore' ); ?></button></span>
		</p>
	</form>
</dialog>
		<?php
	}

	/**
	 * Prints when the next automatic backups will start.
	 *
	 * @return void
	 */
	private static function next_runs() {
		$parts = array();

		foreach ( array(
			'db'    => __( 'Database', 'vefbackuprestore' ),
			'files' => __( 'Files', 'vefbackuprestore' ),
			'long'  => __( 'Long-term', 'vefbackuprestore' ),
		) as $scope => $label ) {
			$next = VEFBR_Scheduler::next_planned( $scope );

			if ( $next > 0 ) {
				/* translators: 1: kind of backup (Database, Files, Long-term), 2: date and time of the next backup */
				$parts[] = sprintf( __( '%1$s: %2$s', 'vefbackuprestore' ), $label, self::date( $next ) );
			}
		}

		echo '<p class="vefbr-next"><span class="dashicons dashicons-clock" aria-hidden="true"></span> ';

		if ( empty( $parts ) ) {
			printf(
				/* translators: %s: link to the schedule settings */
				esc_html__( 'No automatic backup is planned. %s', 'vefbackuprestore' ),
				'<a href="' . esc_url( VEFBR_Context::page_url( 'vefbackuprestore-settings', array( 'tab' => 'schedule' ) ) ) . '">' . esc_html__( 'Set a schedule', 'vefbackuprestore' ) . '</a>'
			);
		} else {
			/* translators: %s: next automatic backups */
			printf( esc_html__( 'Next automatic backups — %s', 'vefbackuprestore' ), esc_html( implode( ' · ', $parts ) ) );
		}

		echo '</p>';
	}

	/**
	 * Address that sends the whole backup to the browser as one ZIP file (the nonce is in it). Plain text: the caller
	 * escapes it for the page, or hands it to the script as it is.
	 *
	 * @param string $id Identifier of the backup.
	 * @return string
	 */
	public static function download_url( $id ) {
		return add_query_arg(
			array(
				'action'   => 'vefbr_download_all',
				'id'       => $id,
				'_wpnonce' => wp_create_nonce( 'vefbr_download_all' ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/**
	 * Prints the list of backups found on the server.
	 *
	 * @return void
	 */
	private static function backup_table() {
		$ids = array_slice( VEFBR_Paths::list_ids(), 0, 50 );

		if ( empty( $ids ) ) {
			echo '<p>' . esc_html__( 'No backup yet. Press "Back up everything" to make the first one.', 'vefbackuprestore' ) . '</p>';
			return;
		}

		$running = VEFBR_Job::current_id();
		?>
<div class="vefbr-table-wrap">
<table class="widefat striped vefbr-table">
	<thead>
		<tr>
			<th scope="col" <?php VEFBR_Admin_UI::hint( __( 'When the backup started, and whether you started it or the schedule did.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Date', 'vefbackuprestore' ); ?></th>
			<th scope="col" <?php VEFBR_Admin_UI::hint( __( 'What the backup holds: everything, the database only, or the files only.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Kind', 'vefbackuprestore' ); ?></th>
			<th scope="col" <?php VEFBR_Admin_UI::hint( __( 'Total size of the backup files (compressed).', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Size', 'vefbackuprestore' ); ?></th>
			<th scope="col" <?php VEFBR_Admin_UI::hint( __( 'Whether the backup is complete, and for each online destination whether the copy arrived (✓) or not (✗).', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Result', 'vefbackuprestore' ); ?></th>
			<th scope="col" <?php VEFBR_Admin_UI::hint( __( 'Download, restore, read the journal, send again or delete this backup.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Actions', 'vefbackuprestore' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $ids as $id ) : ?>
			<?php
			$state = VEFBR_State::load( $id );

			if ( null === $state ) {
				self::unreadable_row( $id );
				continue;
			}

			self::backup_row( $state, $id === $running );
			?>
		<?php endforeach; ?>
	</tbody>
</table>
</div>
		<?php
	}

	/**
	 * A folder whose state file cannot be read: it can only be deleted.
	 *
	 * @param string $id Identifier.
	 * @return void
	 */
	private static function unreadable_row( $id ) {
		?>
		<tr>
			<td><code><?php echo esc_html( $id ); ?></code></td>
			<td colspan="3"><?php esc_html_e( 'The record of this backup is missing or damaged.', 'vefbackuprestore' ); ?></td>
			<td><?php self::delete_form( $id ); ?></td>
		</tr>
		<?php
	}

	/**
	 * Readable name of the status of a backup.
	 *
	 * @param string $status "done", "failed", "cancelled" or "running".
	 * @return string
	 */
	public static function status_label( $status ) {
		$labels = array(
			'done'      => __( 'Complete', 'vefbackuprestore' ),
			'failed'    => __( 'Failed', 'vefbackuprestore' ),
			'cancelled' => __( 'Cancelled', 'vefbackuprestore' ),
			'running'   => __( 'Running', 'vefbackuprestore' ),
			'importing' => __( 'Import not finished', 'vefbackuprestore' ),
		);

		return $labels[ $status ] ?? $status;
	}

	/**
	 * A row of the table.
	 *
	 * @param array<string,mixed> $state   State of the backup.
	 * @param bool                $running Whether it is the running one.
	 * @return void
	 */
	private static function backup_row( array $state, $running ) {
		$id      = (string) $state['id'];
		$status  = (string) $state['status'];
		$deleted = ! empty( $state['local_deleted'] );
		$all_ok  = true;
		?>
		<tr id="vefbr-row-<?php echo esc_attr( $id ); ?>">
			<td><?php echo esc_html( self::date( (int) $state['started'] ) ); ?><br /><small class="vefbr-muted">
				<?php
				if ( 'import' === $state['trigger'] ) {
					esc_html_e( 'imported', 'vefbackuprestore' );
				} elseif ( 'schedule' === $state['trigger'] ) {
					esc_html_e( 'automatic', 'vefbackuprestore' );
				} else {
					esc_html_e( 'manual', 'vefbackuprestore' );
				}
				?>
				</small></td>
			<td><?php echo esc_html( VEFBR_Notifier::scope_label( (string) $state['scope'] ) ); ?>
				<?php if ( 'long' === VEFBR_Retention::tier_of( $state ) ) : ?>
					<br /><small class="vefbr-muted"><?php esc_html_e( 'Long-term', 'vefbackuprestore' ); ?></small>
				<?php endif; ?></td>
			<td><?php echo esc_html( size_format( VEFBR_Notifier::total_size( $state ), 1 ) ); ?></td>
			<td>
				<span class="vefbr-badge vefbr-badge--<?php echo esc_attr( $status ); ?>"><?php echo esc_html( self::status_label( $status ) ); ?></span>
				<?php if ( (int) $state['warnings'] > 0 ) : ?>
					<span class="vefbr-badge vefbr-badge--warn"><?php echo esc_html( sprintf( /* translators: %s: number */ _n( '%s warning', '%s warnings', (int) $state['warnings'], 'vefbackuprestore' ), number_format_i18n( (int) $state['warnings'] ) ) ); ?></span>
				<?php endif; ?>
				<?php
				foreach ( $state['config']['destinations'] as $dest_id ) {
					$destination = VEFBR_Destinations::get( $dest_id );
					$sent        = isset( $state['upload'][ $dest_id ]['status'] ) && 'done' === $state['upload'][ $dest_id ]['status'];

					if ( ! $sent ) {
						$all_ok = false;
					}

					if ( null !== $destination ) {
						$link = $sent ? $destination->link( $state['upload'][ $dest_id ] ) : '';
						$text = $destination->label() . ( $sent ? ' ✓' : ' ✗' );

						echo '<span class="vefbr-badge vefbr-badge--' . ( $sent ? 'sent' : 'unsent' ) . '">';

						if ( '' !== $link ) {
							echo '<a href="' . esc_url( $link ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $text ) . '</a>';
						} else {
							echo esc_html( $text );
						}

						echo '</span>';
					}
				}

				if ( $deleted ) {
					echo '<span class="vefbr-badge vefbr-badge--muted">' . esc_html__( 'server copy deleted', 'vefbackuprestore' ) . '</span>';
				}

				if ( '' !== (string) $state['error'] ) {
					echo '<p class="vefbr-error">' . esc_html( $state['error'] ) . '</p>';
				}
				?>
			</td>
			<td class="vefbr-row-actions">
				<?php if ( VEFBR_State::is_downloadable( $state ) ) : ?>
					<a class="button button-small vefbr-download-all" href="<?php echo esc_url( self::download_url( $id ) ); ?>" <?php VEFBR_Admin_UI::hint( __( 'One ZIP file that holds every file of this backup.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Download everything', 'vefbackuprestore' ); ?></a>
					<small class="vefbr-muted">(<?php echo esc_html( size_format( VEFBR_Notifier::total_size( $state ), 1 ) ); ?>)</small>
					<details class="vefbr-files">
						<summary <?php VEFBR_Admin_UI::hint( __( 'The files of this backup one by one: the database and each archive. Useful for a very large backup.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Separate files', 'vefbackuprestore' ); ?></summary>
						<ul>
							<?php foreach ( $state['files'] as $file ) : ?>
								<li>
									<a href="
									<?php
									echo esc_url(
										wp_nonce_url(
											add_query_arg(
												array(
													'action' => 'vefbr_download',
													'id'   => $id,
													'file' => $file['name'],
												),
												admin_url( 'admin-post.php' )
											),
											'vefbr_download'
										)
									);
									?>
												"><?php echo esc_html( $file['name'] ); ?></a>
									<small class="vefbr-muted">(<?php echo esc_html( size_format( (int) $file['size'], 1 ) ); ?>)</small>
								</li>
							<?php endforeach; ?>
						</ul>
					</details>
				<?php endif; ?>
				<?php self::restore_button( $state, $running ); ?>
				<button type="button" class="button-link" data-vefbr-log="<?php echo esc_attr( $id ); ?>" <?php VEFBR_Admin_UI::hint( __( 'Shows what happened during this backup, step by step.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Journal', 'vefbackuprestore' ); ?></button>
				<?php if ( ! $deleted && empty( $state['imported'] ) && 'running' !== $status && ! empty( VEFBR_Destinations::ready() ) && ( ! $all_ok || empty( $state['config']['destinations'] ) ) && 'cancelled' !== $status ) : ?>
					<button type="button" class="button-link" data-vefbr-resend="<?php echo esc_attr( $id ); ?>" <?php VEFBR_Admin_UI::hint( __( 'Sends this backup again to the destinations that do not hold it yet.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Send again', 'vefbackuprestore' ); ?></button>
				<?php endif; ?>
				<?php if ( ! $running ) : ?>
					<?php self::delete_form( $id ); ?>
				<?php endif; ?>
				<pre class="vefbr-log" id="vefbr-log-<?php echo esc_attr( $id ); ?>" hidden></pre>
			</td>
		</tr>
		<?php
	}

	/**
	 * The button that opens the restore window for a backup ("Restore…"), or the short reason why there is none.
	 * Printed in the table of backups, and by add-on screens.
	 *
	 * @param array<string,mixed> $state   State of the backup.
	 * @param bool                $running Whether it is the backup that is running.
	 * @return void
	 */
	public static function restore_button( array $state, $running = false ) {
		$id  = (string) $state['id'];
		$has = self::can_restore( $state ) && ! $running ? self::restorable( $state ) : array();
		$cmp = ! empty( $has ) ? self::compare( $state ) : array();

		$other = ! empty( $has ) && ! empty( $cmp['network'] ) && ! $cmp['same'] && has_action( 'vefbr_other_site_backup' );

		if ( $other ) :
			/**
			 * Fires when a backup made on another site is listed: a plugin that can restore it prints its own button.
			 *
			 * @param array<string,mixed> $state State of the backup.
			 * @param array<string,mixed> $cmp   How the site of the backup compares with this one.
			 * @param array<int,string>   $has   What the backup holds.
			 */
			do_action( 'vefbr_other_site_backup', $state, $cmp, $has );
		elseif ( ! empty( $has ) && ! empty( $cmp['network'] ) && $cmp['same'] ) :
			?>
			<button type="button" class="button-link" data-vefbr-restore="<?php echo esc_attr( $id ); ?>" data-vefbr-has="<?php echo esc_attr( implode( ',', $has ) ); ?>" data-vefbr-when="<?php echo esc_attr( self::date( (int) $state['started'] ) ); ?>" data-vefbr-same="1" data-vefbr-from="<?php echo esc_attr( $cmp['from'] ); ?>" <?php VEFBR_Admin_UI::hint( __( 'Brings back the database and/or the files of this backup. You choose what, and you can undo it.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Restore…', 'vefbackuprestore' ); ?></button>
		<?php elseif ( ! empty( $has ) && ! empty( $cmp['network'] ) ) : ?>
			<?php $files_only = array_values( array_diff( $has, array( 'db' ) ) ); ?>
			<?php if ( ! empty( $files_only ) ) : ?>
				<button type="button" class="button-link" data-vefbr-restore="<?php echo esc_attr( $id ); ?>" data-vefbr-has="<?php echo esc_attr( implode( ',', $files_only ) ); ?>" data-vefbr-when="<?php echo esc_attr( self::date( (int) $state['started'] ) ); ?>" data-vefbr-same="0" data-vefbr-filesonly="1" data-vefbr-from="<?php echo esc_attr( $cmp['from'] ); ?>" <?php VEFBR_Admin_UI::hint( __( 'This backup was made on another site (another address or table prefix). Its files can be restored here; its database cannot.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Restore files…', 'vefbackuprestore' ); ?></button>
			<?php else : ?>
				<span class="vefbr-muted" <?php VEFBR_Admin_UI::hint( __( 'This backup was made on another site (another address or table prefix). Its database can only be restored on the site it comes from.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Made on another site', 'vefbackuprestore' ); ?></span>
			<?php endif; ?>
		<?php elseif ( ! empty( $has ) ) : ?>
			<span class="vefbr-muted" <?php VEFBR_Admin_UI::hint( __( 'This backup comes from a different kind of site (single site or network) than this one.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Cannot be restored here', 'vefbackuprestore' ); ?></span>
			<?php
		endif;
	}

	/**
	 * Whether something of this backup can be restored here: a complete, verified backup that holds the database or files.
	 *
	 * @param array<string,mixed> $state State of the backup.
	 * @return bool
	 */
	private static function can_restore( array $state ) {
		return VEFBR_State::is_downloadable( $state ) && ! VEFBR_Restore::is_running() && array() !== self::restorable( $state );
	}

	/**
	 * What a backup can bring back: "db" and the groups of files it holds.
	 *
	 * @param array<string,mixed> $state State of the backup.
	 * @return array<int,string>
	 */
	private static function restorable( array $state ) {
		$manifest = VEFBR_Restore::read_manifest( (string) $state['id'] );

		if ( is_wp_error( $manifest ) ) {
			return array();
		}

		$has = VEFBR_Restore_Files::available_groups( $manifest );

		foreach ( $manifest['pieces'] as $piece ) {
			if ( 'db' === $piece['kind'] ) {
				array_unshift( $has, 'db' );
				break;
			}
		}

		return $has;
	}

	/**
	 * How the site of a backup compares with this one, for the restore dialog.
	 *
	 * @param array<string,mixed> $state State of the backup.
	 * @return array{same:bool,network:bool,from:string}
	 */
	private static function compare( array $state ) {
		$manifest = VEFBR_Restore::read_manifest( (string) $state['id'] );

		if ( is_wp_error( $manifest ) ) {
			return array(
				'same'    => true,
				'network' => true,
				'from'    => '',
			);
		}

		$compat = VEFBR_Restore::compatibility( $manifest );

		return array(
			'same'    => $compat['same'],
			'network' => $compat['network'],
			'from'    => $compat['from'],
		);
	}

	/**
	 * The button that deletes a backup (a form, never a link).
	 *
	 * @param string $id Identifier.
	 * @return void
	 */
	private static function delete_form( $id ) {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline" data-vefbr-confirm="delete">
			<input type="hidden" name="action" value="vefbr_delete" />
			<input type="hidden" name="id" value="<?php echo esc_attr( $id ); ?>" />
			<?php wp_nonce_field( 'vefbr_delete' ); ?>
			<button type="submit" class="button-link vefbr-danger" <?php VEFBR_Admin_UI::hint( __( 'Deletes this backup from the server. Copies already sent online are not touched.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Delete', 'vefbackuprestore' ); ?></button>
		</form>
		<?php
	}
}
