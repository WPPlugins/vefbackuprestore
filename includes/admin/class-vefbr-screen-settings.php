<?php
/**
 * The Settings screen: what is saved, when, where, how gently, and who is told.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Screen_Settings {

	/**
	 * Tabs of the screen.
	 *
	 * @return array<string,array<string,string>>
	 */
	private static function tabs() {
		$tabs = array(
			'contents'      => array( __( 'What to save', 'vefbackuprestore' ), 'dashicons-portfolio', __( 'Choose which parts of the site go into a backup: the database, WordPress itself, plugins, themes, uploads and the rest.', 'vefbackuprestore' ) ),
			'schedule'      => array( __( 'Schedule', 'vefbackuprestore' ), 'dashicons-calendar-alt', __( 'Choose when backups start by themselves, separately for the database and for the files.', 'vefbackuprestore' ) ),
			'storage'       => array( __( 'Storage', 'vefbackuprestore' ), 'dashicons-database', __( 'Where the copies are kept on this server, how many are kept, and what happens to the local copy once it is sent online.', 'vefbackuprestore' ) ),
			'notifications' => array( __( 'Notifications', 'vefbackuprestore' ), 'dashicons-email-alt', __( 'Get an email when a backup succeeds or fails.', 'vefbackuprestore' ) ),
			'performance'   => array( __( 'Performance', 'vefbackuprestore' ), 'dashicons-performance', __( 'How hard a backup works your server: load profile, length of a step and size of the archive files.', 'vefbackuprestore' ) ),
			'tools'         => array( __( 'Export and import', 'vefbackuprestore' ), 'dashicons-admin-tools', __( 'Copy the settings to another site, reset them, and choose what happens to the data when the plugin is deleted.', 'vefbackuprestore' ) ),
			'license'       => array( __( 'License', 'vefbackuprestore' ), 'dashicons-tickets-alt', __( 'Optional free registration for a discount code on the Pro version. It unlocks nothing: the plugin stays free and complete.', 'vefbackuprestore' ) ),
		);

		$out = array();

		foreach ( $tabs as $slug => $tab ) {
			$out[ $slug ] = array(
				'label' => $tab[0],
				'icon'  => $tab[1],
				'tip'   => $tab[2],
				'url'   => VEFBR_Context::page_url( 'vefbackuprestore-settings', array( 'tab' => $slug ) ),
			);
		}

		return $out;
	}

	/**
	 * Prints the screen.
	 *
	 * @return void
	 */
	public static function render() {
		$tabs   = self::tabs();
		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'contents'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- selects a tab, changes nothing.

		if ( ! isset( $tabs[ $active ] ) ) {
			$active = 'contents';
		}

		VEFBR_Admin_UI::top( __( 'Settings', 'vefbackuprestore' ), __( 'Choose what is saved, when, where it goes and how gently the server is treated.', 'vefbackuprestore' ), 'dashicons-admin-generic', $tabs, $active );

		if ( 'license' === $active ) {
			VEFBR_Free_License_Admin::render_tab();
			return;
		}

		echo '<div class="vefbr-card">';

		switch ( $active ) {
			case 'schedule':
				self::tab_schedule();
				break;
			case 'storage':
				self::tab_storage();
				break;
			case 'notifications':
				self::tab_notifications();
				break;
			case 'performance':
				self::tab_performance();
				break;
			case 'tools':
				self::tab_tools();
				break;
			default:
				self::tab_contents();
		}

		echo '</div>';
	}

	/**
	 * Opens a settings form.
	 *
	 * @param string $form Form key (see VEFBR_Admin::FORMS).
	 * @return void
	 */
	private static function open_form( $form ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		echo '<input type="hidden" name="action" value="vefbr_save" /><input type="hidden" name="vefbr_form" value="' . esc_attr( $form ) . '" />';
		wp_nonce_field( 'vefbr_save' );
		echo '<table class="form-table vefbr-form" role="presentation"><tbody>';
	}

	/**
	 * Closes a settings form with its button.
	 *
	 * @return void
	 */
	private static function close_form() {
		echo '</tbody></table>';
		submit_button( __( 'Save changes', 'vefbackuprestore' ), 'primary', 'submit', true, array( 'data-vefbr-hint' => __( 'Saves the settings of this tab only.', 'vefbackuprestore' ) ) );
		echo '</form>';
	}

	/**
	 * What to save.
	 *
	 * @return void
	 */
	private static function tab_contents() {
		self::open_form( 'contents' );

		$groups = array(
			'include_core'    => array( __( 'WordPress core', 'vefbackuprestore' ), __( 'The WordPress files (wp-admin, wp-includes…), without wp-config.php. Not strictly needed to restore a site — WordPress can be downloaded again — but it makes the backup complete.', 'vefbackuprestore' ) ),
			'include_plugins' => array( __( 'Plugins', 'vefbackuprestore' ), __( 'All plugins, active or not, with their settings files.', 'vefbackuprestore' ) ),
			'include_themes'  => array( __( 'Themes', 'vefbackuprestore' ), __( 'All themes, child themes included.', 'vefbackuprestore' ) ),
			'include_uploads' => array( __( 'Media library (uploads)', 'vefbackuprestore' ), __( 'Photos, documents and everything else uploaded to the site. Usually the biggest part.', 'vefbackuprestore' ) ),
			'include_others'  => array( __( 'Other files of wp-content', 'vefbackuprestore' ), __( 'Anything else that lives in wp-content: mu-plugins, languages, drop-ins.', 'vefbackuprestore' ) ),
		);

		foreach ( $groups as $key => $group ) {
			VEFBR_Admin_UI::field(
				array(
					'key'            => $key,
					'type'           => 'check',
					'label'          => $group[0],
					'checkbox_label' => __( 'Include', 'vefbackuprestore' ),
					'tip'            => $group[1],
				)
			);
		}

		VEFBR_Admin_UI::field(
			array(
				'key'            => 'all_tables',
				'type'           => 'check',
				'label'          => __( 'Database tables', 'vefbackuprestore' ),
				'checkbox_label' => __( 'Save every table of the database, even those that do not belong to WordPress', 'vefbackuprestore' ),
				'tip'            => __( 'Off: only the tables with this site\'s prefix (the normal case). On: also the tables of another application that shares the same database.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'            => 'follow_symlinks',
				'type'           => 'check',
				'label'          => __( 'Symbolic links', 'vefbackuprestore' ),
				'checkbox_label' => __( 'Follow symbolic links', 'vefbackuprestore' ),
				'tip'            => __( 'Off (recommended): links are skipped, so a link can never pull a file from outside the website into the backup. On: the content of the linked folders and files is saved.', 'vefbackuprestore' ) . ' ' . __( 'A restore never writes through a link: what is behind it stays in the backup but is not put back.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'   => 'exclusions',
				'type'  => 'textarea',
				'rows'  => 10,
				'label' => __( 'Left out', 'vefbackuprestore' ),
				'tip'   => __( 'One pattern per line. A name without slash (node_modules, .DS_Store) is left out wherever it is. A path with a slash (wp-content/cache) is relative to the WordPress folder. The * and ? signs work. The backup folder itself is always left out.', 'vefbackuprestore' ),
				'help'  => __( 'Caches and other backups are left out by default: they are big and can be rebuilt.', 'vefbackuprestore' ),
			)
		);

		self::close_form();
	}

	/**
	 * Schedule.
	 *
	 * @return void
	 */
	private static function tab_schedule() {
		$frequencies = array(
			'off'         => __( 'Off', 'vefbackuprestore' ),
			'every4'      => __( 'Every 4 hours', 'vefbackuprestore' ),
			'every8'      => __( 'Every 8 hours', 'vefbackuprestore' ),
			'every12'     => __( 'Every 12 hours', 'vefbackuprestore' ),
			'daily'       => __( 'Every day', 'vefbackuprestore' ),
			'days'        => __( 'Every N days', 'vefbackuprestore' ),
			'weekly'      => __( 'Every week', 'vefbackuprestore' ),
			'fortnightly' => __( 'Every two weeks', 'vefbackuprestore' ),
			'monthly'     => __( 'Every month', 'vefbackuprestore' ),
		);

		$weekdays = array();

		for ( $day = 1; $day <= 7; $day++ ) {
			$weekdays[ $day ] = $GLOBALS['wp_locale']->get_weekday( $day % 7 );
		}

		$monthdays = array();

		for ( $day = 1; $day <= 28; $day++ ) {
			$monthdays[ $day ] = (string) $day;
		}

		echo '<p>' . esc_html__( 'Two levels of automatic backup work side by side, each with its own schedule and its own number of copies kept. Frequent backups (for instance every day, keeping a week) bring the site back after a mistake or a failed update. Long-term backups (for instance every 30 days, keeping six) bring it back from before a problem nobody noticed, such as a hidden hack. A backup of one level never deletes a backup of the other.', 'vefbackuprestore' ) . '</p>';

		self::open_form( 'schedule' );

		$sections = array(
			'schedule_db'    => array( __( 'Frequent — database', 'vefbackuprestore' ), __( 'The database changes often and is small: back it up often.', 'vefbackuprestore' ) ),
			'schedule_files' => array( __( 'Frequent — files', 'vefbackuprestore' ), __( 'Files change less and weigh more: back them up less often.', 'vefbackuprestore' ) ),
			'schedule_long'  => array( __( 'Long-term', 'vefbackuprestore' ), __( 'Backups kept for months. Off by default. The number of copies kept is set in Storage.', 'vefbackuprestore' ) ),
		);

		foreach ( $sections as $key => $titles ) {
			$schedule = VEFBR_Settings::get( $key );

			echo '<tr class="vefbr-subhead"><th colspan="2"><h3>' . esc_html( $titles[0] ) . '</h3><p class="description">' . esc_html( $titles[1] ) . '</p></th></tr>';

			if ( 'schedule_long' === $key ) {
				VEFBR_Admin_UI::field(
					array(
						'key'     => 'long_scope',
						'type'    => 'select',
						'options' => array(
							'full'  => __( 'Database and files', 'vefbackuprestore' ),
							'db'    => __( 'Database', 'vefbackuprestore' ),
							'files' => __( 'Files', 'vefbackuprestore' ),
						),
						'label'   => __( 'What to save', 'vefbackuprestore' ),
						'tip'     => __( 'The content of each long-term backup. "Database and files" is the safest choice to go back before a hidden hack. The files are split into separate archives (WordPress, plugins, themes, uploads, others), so the uploads stay apart from the rest.', 'vefbackuprestore' ),
					)
				);
			}

			VEFBR_Admin_UI::field(
				array(
					'key'      => $key . '_frequency',
					'name'     => 'vefbr[' . $key . '][frequency]',
					'value'    => $schedule['frequency'],
					'type'     => 'select',
					'options'  => $frequencies,
					'label'    => __( 'How often', 'vefbackuprestore' ),
					'tip'      => __( 'Off: no automatic backup of this part. Backups are still possible by hand.', 'vefbackuprestore' ),
					'row_attr' => 'data-vefbr-freq-of="' . esc_attr( $key ) . '"',
				)
			);
			VEFBR_Admin_UI::field(
				array(
					'key'      => $key . '_interval',
					'name'     => 'vefbr[' . $key . '][interval]',
					'value'    => $schedule['interval'],
					'type'     => 'number',
					'min'      => 1,
					'max'      => 365,
					'unit'     => __( 'days', 'vefbackuprestore' ),
					'label'    => __( 'Number of days', 'vefbackuprestore' ),
					'tip'      => __( 'Days between two backups, counted from the last complete backup of this schedule. For one backup a month, enter 30.', 'vefbackuprestore' ),
					'row_attr' => 'data-vefbr-when="' . esc_attr( $key ) . '" data-vefbr-for="days"',
				)
			);
			VEFBR_Admin_UI::field(
				array(
					'key'      => $key . '_time',
					'name'     => 'vefbr[' . $key . '][time]',
					'value'    => $schedule['time'],
					'type'     => 'time',
					'label'    => __( 'At what time', 'vefbackuprestore' ),
					'tip'      => __( 'Time of the site (see Settings → General). Pick a quiet hour, at night. For "every N hours", this is the time the cycle is counted from.', 'vefbackuprestore' ),
					'row_attr' => 'data-vefbr-when="' . esc_attr( $key ) . '" data-vefbr-for="every4 every8 every12 daily days weekly fortnightly monthly"',
				)
			);
			VEFBR_Admin_UI::field(
				array(
					'key'      => $key . '_weekday',
					'name'     => 'vefbr[' . $key . '][weekday]',
					'value'    => $schedule['weekday'],
					'type'     => 'select',
					'options'  => $weekdays,
					'label'    => __( 'Day of the week', 'vefbackuprestore' ),
					'tip'      => __( 'The day on which the backup starts, at the time chosen above.', 'vefbackuprestore' ),
					'row_attr' => 'data-vefbr-when="' . esc_attr( $key ) . '" data-vefbr-for="weekly fortnightly"',
				)
			);
			VEFBR_Admin_UI::field(
				array(
					'key'      => $key . '_monthday',
					'name'     => 'vefbr[' . $key . '][monthday]',
					'value'    => $schedule['monthday'],
					'type'     => 'select',
					'options'  => $monthdays,
					'label'    => __( 'Day of the month', 'vefbackuprestore' ),
					'tip'      => __( 'From 1 to 28, so the day exists in every month.', 'vefbackuprestore' ),
					'row_attr' => 'data-vefbr-when="' . esc_attr( $key ) . '" data-vefbr-for="monthly"',
				)
			);
		}

		self::close_form();

		$cron_url = trailingslashit( site_url() ) . 'wp-cron.php';
		?>
<h3><?php esc_html_e( 'Make sure the schedule really runs', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'WordPress cannot start a task by itself: a visit does it. A cron job of your host calls it on time, even when nobody visits.', 'vefbackuprestore' ) ); ?></h3>
<p><?php esc_html_e( 'WordPress starts planned tasks only when someone visits the site. On a site with few visits, a 3 a.m. backup would wait for the first visitor of the morning. For a precise hour, ask your host to call the WordPress task runner at regular intervals (a "cron job"), every 5 minutes for instance:', 'vefbackuprestore' ); ?></p>
<p><code class="vefbr-copy" data-vefbr-copy>*/5 * * * * curl -s "<?php echo esc_url( $cron_url ); ?>?doing_wp_cron" &gt; /dev/null 2&gt;&amp;1</code></p>
<p class="description"><?php esc_html_e( 'You can then add define( \'DISABLE_WP_CRON\', true ); to wp-config.php so visitors no longer trigger it.', 'vefbackuprestore' ); ?></p>
		<?php
	}

	/**
	 * Storage.
	 *
	 * @return void
	 */
	private static function tab_storage() {
		$root = VEFBR_Paths::root();
		$free = VEFBR_Paths::free_space();

		echo '<p>';

		if ( is_wp_error( $root ) ) {
			echo '<strong class="vefbr-error">' . esc_html( $root->get_error_message() ) . '</strong>';
		} else {
			/* translators: %s: folder path */
			printf( esc_html__( 'Backups are written to: %s', 'vefbackuprestore' ), '<code>' . esc_html( $root ) . '</code>' );

			if ( null !== $free ) {
				/* translators: %s: free disk space */
				echo ' ' . esc_html( sprintf( __( '(%s free on this disk)', 'vefbackuprestore' ), size_format( $free, 1 ) ) );
			}
		}

		echo '</p>';

		self::open_form( 'storage' );

		VEFBR_Admin_UI::field(
			array(
				'key'         => 'backup_dir',
				'type'        => 'text',
				'label'       => __( 'Folder on this server', 'vefbackuprestore' ),
				'tip'         => __( 'Where backups are kept on this server. Leave empty for the private folder the plugin creates in your uploads folder. You can choose a sub-folder of wp-content that the web server can write to. The path is checked when you save.', 'vefbackuprestore' ),
				'placeholder' => is_wp_error( $root ) ? '/absolute/path/to/backups' : (string) $root,
				'help'        => __( 'An absolute path inside wp-content, ending with a folder name of your choice (for example wp-content/my-backups). Not the plugins, themes, mu-plugins, languages or upgrade folders. The plugin only ever writes and deletes its own backup folders there.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'   => 'keep_local',
				'type'  => 'number',
				'min'   => 1,
				'max'   => 50,
				'unit'  => __( 'backups of each kind', 'vefbackuprestore' ),
				'label' => __( 'Keep on this server', 'vefbackuprestore' ),
				'tip'   => __( 'The oldest ones are deleted after a new backup is complete. The newest complete backup of each kind is never deleted, and a backup that was not sent yet to a destination you turned on stays.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'   => 'keep_long_local',
				'type'  => 'number',
				'min'   => 1,
				'max'   => 50,
				'unit'  => __( 'backups of each kind', 'vefbackuprestore' ),
				'label' => __( 'Long-term backups kept on this server', 'vefbackuprestore' ),
				'tip'   => __( 'Long-term backups are counted apart from the frequent ones: a frequent backup never deletes a long-term one. Same safeguards as for the frequent ones.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'            => 'delete_after_upload',
				'type'           => 'check',
				'label'          => __( 'Free the server', 'vefbackuprestore' ),
				'checkbox_label' => __( 'Delete the files from the server once every destination holds a verified copy', 'vefbackuprestore' ),
				'tip'            => __( 'Useful when the disk is small. The record of the backup stays in the list. Never applied when a destination failed.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'            => 'gdrive_enabled',
				'type'           => 'check',
				'label'          => __( 'Google Drive', 'vefbackuprestore' ),
				'checkbox_label' => __( 'Send each backup to Google Drive', 'vefbackuprestore' ),
				'tip'            => __( 'Needs the connection and the folder set up on the Online storage screen.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'            => 'dropbox_enabled',
				'type'           => 'check',
				'label'          => __( 'Dropbox', 'vefbackuprestore' ),
				'checkbox_label' => __( 'Send each backup to Dropbox', 'vefbackuprestore' ),
				'tip'            => __( 'Needs the connection made on the Online storage screen.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'            => 'webdav_enabled',
				'type'           => 'check',
				'label'          => __( 'WebDAV', 'vefbackuprestore' ),
				'checkbox_label' => __( 'Send each backup to the WebDAV folder', 'vefbackuprestore' ),
				'tip'            => __( 'Needs the connection set up on the Online storage screen.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'            => 'sftp_enabled',
				'type'           => 'check',
				'label'          => __( 'SFTP', 'vefbackuprestore' ),
				'checkbox_label' => __( 'Send each backup to the SFTP server', 'vefbackuprestore' ),
				'tip'            => __( 'Needs the connection set up, and the server confirmed, on the Online storage screen.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'   => 'keep_long_remote',
				'type'  => 'number',
				'min'   => 1,
				'max'   => 100,
				'unit'  => __( 'backups of each kind', 'vefbackuprestore' ),
				'label' => __( 'Long-term backups kept online', 'vefbackuprestore' ),
				'tip'   => __( 'Long-term backups are counted apart from the frequent ones. For one backup every 30 days, 6 copies reach back six months.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'   => 'keep_remote',
				'type'  => 'number',
				'min'   => 1,
				'max'   => 100,
				'unit'  => __( 'backups of each kind', 'vefbackuprestore' ),
				'label' => __( 'Keep online', 'vefbackuprestore' ),
				'tip'   => __( 'Older backups made by this plugin are removed from the online storage. Google Drive and Dropbox keep them in their trash for a while; a WebDAV or SFTP server deletes them for good, unless it has a trash of its own. Files you put in those folders yourself are never touched.', 'vefbackuprestore' ),
			)
		);

		self::close_form();
	}

	/**
	 * Notifications.
	 *
	 * @return void
	 */
	private static function tab_notifications() {
		self::open_form( 'notifications' );

		VEFBR_Admin_UI::field(
			array(
				'key'     => 'notify',
				'type'    => 'select',
				'options' => array(
					'failure' => __( 'Only when a backup fails', 'vefbackuprestore' ),
					'always'  => __( 'After every backup', 'vefbackuprestore' ),
					'never'   => __( 'Never', 'vefbackuprestore' ),
				),
				'label'   => __( 'Send an email', 'vefbackuprestore' ),
				'tip'     => __( 'A scheduled backup runs when nobody is watching: an email on failure is how you learn that it did not work.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'         => 'notify_email',
				'type'        => 'text',
				'label'       => __( 'To', 'vefbackuprestore' ),
				'tip'         => __( 'Leave empty to use the administrator address of the site. The message contains no password and no download link.', 'vefbackuprestore' ),
				'placeholder' => (string) get_site_option( 'admin_email' ),
			)
		);

		self::close_form();
	}

	/**
	 * Performance.
	 *
	 * @return void
	 */
	private static function tab_performance() {
		echo '<p>' . esc_html__( 'A backup is cut into short steps, so it never blocks the site and never runs into the time limit of the host. Choose how much of the server it may use.', 'vefbackuprestore' ) . '</p>';

		self::open_form( 'performance' );

		VEFBR_Admin_UI::field(
			array(
				'key'     => 'load',
				'type'    => 'select',
				'options' => array(
					'gentle'   => __( 'Gentle — for small or shared servers', 'vefbackuprestore' ),
					'balanced' => __( 'Balanced — recommended', 'vefbackuprestore' ),
					'fast'     => __( 'Fast — dedicated or powerful servers', 'vefbackuprestore' ),
				),
				'label'   => __( 'Load on the server', 'vefbackuprestore' ),
				'tip'     => __( 'Gentle: very short steps, a pause as long as the work between two steps, small database queries, and the backup waits when the server is busy. Balanced: moderate steps with short pauses. Fast: the longest steps you allow below, no pause.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'   => 'time_budget',
				'type'  => 'number',
				'min'   => 5,
				'max'   => 60,
				'unit'  => __( 'seconds', 'vefbackuprestore' ),
				'label' => __( 'Longest step', 'vefbackuprestore' ),
				'tip'   => __( 'Upper limit of one step. The profile above may make steps shorter, never longer; it is also kept under half of the time limit your host gives PHP.', 'vefbackuprestore' ),
			)
		);
		VEFBR_Admin_UI::field(
			array(
				'key'   => 'part_size_mb',
				'type'  => 'number',
				'min'   => 20,
				'max'   => 1000,
				'unit'  => 'MB',
				'label' => __( 'Size of an archive file', 'vefbackuprestore' ),
				'tip'   => __( 'Files are packed into several ZIP files of about this size, which are easier to download, upload and resume. A single file bigger than this gets an archive of its own.', 'vefbackuprestore' ),
			)
		);

		self::close_form();
	}

	/**
	 * Tools: data deletion, export, import, reset.
	 *
	 * @return void
	 */
	private static function tab_tools() {
		self::open_form( 'tools' );

		VEFBR_Admin_UI::field(
			array(
				'key'            => 'delete_data',
				'type'           => 'check',
				'label'          => __( 'When the plugin is deleted', 'vefbackuprestore' ),
				'checkbox_label' => __( 'Delete all its data: settings, online storage connections and the backups kept on this server', 'vefbackuprestore' ),
				'tip'            => __( 'Off by default: deleting the plugin removes nothing but its code, so your backups are still there if you reinstall it. Backups already sent online are never deleted.', 'vefbackuprestore' ),
			)
		);

		self::close_form();
		?>
<h3><?php esc_html_e( 'Settings file', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'Export saves your settings in a small file; import applies such a file to this site. Useful to give several sites the same settings.', 'vefbackuprestore' ) ); ?></h3>
<p><?php esc_html_e( 'Copy the settings of this plugin to another site. The file contains no password, no key or token of the online storage, and no folder path.', 'vefbackuprestore' ); ?></p>
<p><a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( 'action', 'vefbr_settings_export', admin_url( 'admin-post.php' ) ), 'vefbr_export' ) ); ?>" <?php VEFBR_Admin_UI::hint( __( 'Downloads the settings of this plugin as a small file.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Export the settings', 'vefbackuprestore' ); ?></a></p>
<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="vefbr-inline-form">
	<input type="hidden" name="action" value="vefbr_settings_import" />
		<?php wp_nonce_field( 'vefbr_import' ); ?>
	<label for="vefbr-import-file" class="screen-reader-text"><?php esc_html_e( 'Settings file', 'vefbackuprestore' ); ?></label>
	<input type="file" id="vefbr-import-file" name="vefbr_file" accept=".json,application/json" required="required" />
	<button type="submit" class="button" <?php VEFBR_Admin_UI::hint( __( 'Applies the settings of the chosen file to this site.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Import the settings', 'vefbackuprestore' ); ?></button>
</form>
<h3><?php esc_html_e( 'Start over', 'vefbackuprestore' ); ?> <?php VEFBR_Admin_UI::print_tip( __( 'Puts every setting of this plugin back to its default value.', 'vefbackuprestore' ) ); ?></h3>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-vefbr-confirm="reset">
	<input type="hidden" name="action" value="vefbr_settings_reset" />
		<?php wp_nonce_field( 'vefbr_reset' ); ?>
	<button type="submit" class="button" <?php VEFBR_Admin_UI::hint( __( 'Puts every setting of this plugin back to its default value. Your backups and your connections are kept.', 'vefbackuprestore' ) ); ?>><?php esc_html_e( 'Reset the settings to their defaults', 'vefbackuprestore' ); ?></button>
	<p class="description"><?php esc_html_e( 'Your backups and the online storage connections are not touched.', 'vefbackuprestore' ); ?></p>
</form>
		<?php
	}
}
