<?php
/**
 * The Guide and About screens.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Screen_Docs {

	/**
	 * Prints a titled block of paragraphs.
	 *
	 * @param string            $title Title.
	 * @param array<int,string> $paragraphs Paragraphs (plain text).
	 * @return void
	 */
	public static function block( $title, array $paragraphs ) {
		echo '<section class="vefbr-card"><h2 class="vefbr-card__title">' . esc_html( $title ) . '</h2>';

		foreach ( $paragraphs as $paragraph ) {
			echo '<p>' . esc_html( $paragraph ) . '</p>';
		}

		echo '</section>';
	}

	/**
	 * The Guide.
	 *
	 * @return void
	 */
	public static function guide() {
		VEFBR_Admin_UI::top(
			__( 'Guide', 'vefbackuprestore' ),
			__( 'Everything you need to set up, trust and use your backups.', 'vefbackuprestore' ),
			'dashicons-welcome-learn-more',
			VEFBR_Screens::guide_tabs(),
			'guide'
		);

		self::block(
			__( 'In five minutes', 'vefbackuprestore' ),
			array(
				__( '1. On the Backups screen, press "Back up everything". The first backup tells you whether this server is fit for the job.', 'vefbackuprestore' ),
				__( '2. Optional: on the Online storage screen, connect Google Drive or Dropbox with one click, or enter a WebDAV folder (Nextcloud, kDrive…) or an SFTP server, to keep a second copy away from your server. Backups are always kept on the server first.', 'vefbackuprestore' ),
				__( '3. In Settings → Schedule, choose how often the database and the files are saved. The database changes often and is small, so back it up more often than the files.', 'vefbackuprestore' ),
				__( '4. In Guide > Diagnostic and support, run the privacy test of the backup folder, and check that WP-Cron is not disabled without a server cron job.', 'vefbackuprestore' ),
				__( '5. From time to time, download a backup and look inside. A backup you never checked is a hope, not a backup.', 'vefbackuprestore' ),
				__( '6. Optional, to be able to go back far: in Settings → Schedule, turn on the long-term level, for example one backup every 30 days, and choose in Settings → Storage how many of them to keep. The frequent backups (for example every day, keeping a week) bring the site back after a mistake; the long-term ones bring it back from before a problem nobody noticed, such as a hidden hack. The two levels are counted apart: one never deletes the other.', 'vefbackuprestore' ),
			)
		);

		self::block(
			__( 'What a backup contains', 'vefbackuprestore' ),
			array(
				__( 'The database: every table, as a compressed SQL file (.sql.gz) that rebuilds the tables and their rows. Views are included. Triggers, stored procedures and scheduled events of the database are not.', 'vefbackuprestore' ),
				__( 'The files: WordPress itself, plugins, themes, uploads and the rest of wp-content, packed into ZIP files of the size set in Settings → Performance. Folders outside the WordPress folder (a moved wp-content, for instance) are included. The wp-config.php file is never packed: it holds the database password and the keys of your logins, and a backup can leave your site.', 'vefbackuprestore' ),
				__( 'Left out on purpose: caches and other backup plugins\' folders, which are big and can be rebuilt, and the backup folder itself. The list is in Settings → What to save, in the "Left out" box, and you can change it.', 'vefbackuprestore' ),
				__( 'A summary file (manifest) with the list of pieces, their size and their checksum, so that each piece can be verified later.', 'vefbackuprestore' ),
				__( 'On the Backups screen, "Download everything" gives you all these files in one ZIP file, built while it is sent. "Separate files" lists the pieces one by one.', 'vefbackuprestore' ),
				__( 'After a backup started from the Backups screen, "Download to my computer" appears as soon as it is ready. If your settings delete the local copy after sending, tick "Keep this backup on the server so that I can download it" before you start.', 'vefbackuprestore' ),
				__( 'The backup contains your database, with the accounts of your site, so treat it like a key: keep it private. The connections to the online storage (keys, tokens, passwords) are never copied into the database file.', 'vefbackuprestore' ),
			)
		);

		self::block(
			__( 'How the backup stays reliable', 'vefbackuprestore' ),
			array(
				__( 'Short steps: the work is cut into steps of a few seconds, so it never hits the time limit of the host and never freezes the site. If a step is killed (memory, restart), the next one starts again from the last safe point.', 'vefbackuprestore' ),
				__( 'Everything is verified: each piece is read back (the SQL file is decompressed, each ZIP is checked) and a checksum is recorded before the backup is called complete. A copy sent to Google Drive or Dropbox is checked against its size and checksum on the side of that service; a copy sent to WebDAV or SFTP is checked against its size on your server.', 'vefbackuprestore' ),
				__( 'Nothing is deleted too early: the newest complete backup is always kept, and a backup that was not sent to a destination you turned on stays on the server until it has been.', 'vefbackuprestore' ),
				__( 'You are told: if a backup fails, or a scheduled one cannot start, an email says so (Settings → Notifications).', 'vefbackuprestore' ),
				__( 'The database is copied table by table while the site keeps running, so it is not one single instant: a visitor writing a comment during the backup may or may not be in it. For a shop with many orders per minute, schedule the database backup at the quietest hour.', 'vefbackuprestore' ),
			)
		);

		self::block(
			__( 'Restoring a backup', 'vefbackuprestore' ),
			array(
				__( 'On the Backups screen, press "Restore…" on a backup kept on this server and choose what to bring back: the database, and any of plugins, themes, media library, other files of wp-content and core files.', 'vefbackuprestore' ),
				__( 'The database is rebuilt in new tables next to the live ones while your site keeps working, compared with the backup, then swapped in one operation. If anything goes wrong before the swap, your site was not touched.', 'vefbackuprestore' ),
				__( 'Files are checked, then put back over the current ones. A file that is not in the backup is left where it is. wp-config.php and this plugin are never replaced.', 'vefbackuprestore' ),
				__( 'What a restore replaces is kept for 7 days. "Undo the last restore" on the Backups screen puts the previous database and files back with one click.', 'vefbackuprestore' ),
				__( 'The settings of this plugin and its connections to the online storage stay as they are. You may have to log in again afterwards.', 'vefbackuprestore' ),
				__( 'Database views, triggers and events are not restored, and neither are the entries under "__external__" (folders outside the WordPress folder). A restore does not start while a backup is running, and the other way round.', 'vefbackuprestore' ),
				__( 'If WordPress cannot start, restore by hand (a backup downloaded as one file is extracted first): upload the ZIP files to the WordPress folder and extract them there, then import the .sql.gz file with phpMyAdmin (it reads compressed files) or on the command line: gunzip < file.sql.gz | mysql -u USER -p DATABASE.', 'vefbackuprestore' ),
			)
		);

		/**
		 * Prints the blocks of the Guide that an add-on brings (VEFbackupRestore Pro).
		 */
		do_action( 'vefbr_guide_blocks' );

		self::block(
			__( 'Multisite', 'vefbackuprestore' ),
			array(
				__( 'On a network, a backup always covers the whole installation (every site, every table, every file). Only a super administrator can use the plugin. Network-activated, it lives in the network admin; activated on the main site only, it appears on that site alone.', 'vefbackuprestore' ),
			)
		);

		self::block(
			__( 'Good to know', 'vefbackuprestore' ),
			array(
				__( 'Scheduled backups depend on WP-Cron: they start when someone visits the site, unless your host calls wp-cron.php regularly. See Settings → Schedule.', 'vefbackuprestore' ),
				__( 'Files bigger than 4 GB are skipped and listed in the journal. Symbolic links are skipped unless you turn them on.', 'vefbackuprestore' ),
				__( 'The "Gentle" load profile is meant for small shared hosting: the backup is slower but the visitors do not notice it.', 'vefbackuprestore' ),
			)
		);

		self::block(
			__( 'What leaves your server', 'vefbackuprestore' ),
			array(
				__( 'Nothing, unless you connect an online storage yourself: Google Drive or Dropbox with a "Connect" button, or a WebDAV folder or an SFTP server that you enter. The plugin has no account and no tracking.', 'vefbackuprestore' ),
				__( 'To connect in one click, without creating a developer key, the plugin uses a small service run by its author at v-images.com. It shows a confirmation page that names your site, sends you to Google or Dropbox to sign in, hands the authorization over to your site and keeps nothing. It also passes along the request for a new short-lived access token (about once an hour while a backup runs) and the cancelling of the authorization when you disconnect. Your backups and the content of your site are never sent to it.', 'vefbackuprestore' ),
				__( 'Your backups go from your server straight to your Google Drive or your Dropbox (www.googleapis.com, api.dropboxapi.com, content.dropboxapi.com), or to the WebDAV folder or the SFTP server whose address you entered: those two are your own servers or the ones of your host, and nothing is sent to v-images.com. Their terms and privacy policies apply: Google (https://policies.google.com/terms and https://policies.google.com/privacy), Dropbox (https://www.dropbox.com/terms and https://www.dropbox.com/privacy).', 'vefbackuprestore' ),
				__( 'The optional free license, only if you register yourself from the License tab of the Settings: the email address you type, your consent, the address of this site, the plugin version and the language of the site are sent to v-images.com. Nothing is sent before you tick the box and confirm, and you can unregister at any time. The License tab also reads the public list of the versions published on WordPress.org, and downloads one only when you click on it and confirm.', 'vefbackuprestore' ),
				__( 'If you use your own Google key (Advanced, on the Online storage screen), the plugin talks to Google directly, even to sign in, and does not use the service of v-images.com.', 'vefbackuprestore' ),
				__( 'The access tokens (and the Google client secret, if you use your own key) are stored encrypted in the database and are never displayed or copied into a backup.', 'vefbackuprestore' ),
			)
		);

		self::block(
			__( 'Personal data', 'vefbackuprestore' ),
			array(
				__( 'The plugin stores your settings, the name and email address of the Google or Dropbox account you connect, the address and user name of the WebDAV or SFTP server you enter (the passwords and keys are stored encrypted), and the journals of the backups (no personal data of your visitors). A backup itself contains your whole database, including your users: keep it private and delete the ones you no longer need.', 'vefbackuprestore' ),
			)
		);

		/**
		 * Prints the blocks that an add-on brings about what it sends where.
		 */
		do_action( 'vefbr_about_blocks' );
	}

	/**
	 * Other plugins of the publisher: name, short description, WordPress.org slug.
	 *
	 * @return array<int,array{name:string,desc:string,slug:string}>
	 */
	private static function others() {
		return array(
			array(
				'name' => 'VEFmusic',
				'desc' => __( 'A free plugin for band websites: audio player, albums, shows and press kit.', 'vefbackuprestore' ),
				'slug' => 'vefmusic',
			),
			array(
				'name' => 'VEFmultiBooking',
				'desc' => __( 'A general-purpose booking engine: accommodation, activities, time slots and groups.', 'vefbackuprestore' ),
				'slug' => 'vefmultibooking',
			),
			array(
				'name' => 'VEFpressKit',
				'desc' => __( 'A downloadable press or media kit (PDF and zip) for any activity.', 'vefbackuprestore' ),
				'slug' => 'vefpresskit',
			),
			array(
				'name' => 'VEFflipBox',
				'desc' => __( 'A flip box for Divi 5, the block editor and Elementor.', 'vefbackuprestore' ),
				'slug' => 'vefflipbox',
			),
			array(
				'name' => 'VEFdocsKit',
				'desc' => __( 'Turn images into PDF, merge, split and number pages, with a journal of what your users handle.', 'vefbackuprestore' ),
				'slug' => 'vefdocskit',
			),
			array(
				'name' => 'VEFtranslate',
				'desc' => __( 'Makes a site multilingual without rebuilding it: every page, post, category and menu is duplicated into the other languages with an identical layout.', 'vefbackuprestore' ),
				'slug' => 'veftranslate',
			),
		);
	}

	/**
	 * About: the plugin, its publisher, VEFbackupRestore Pro (one discreet card, only while it is not loaded) and the
	 * other plugins of the publisher. The license and the versions are in the License tab of the Settings.
	 *
	 * @return void
	 */
	public static function about() {
		VEFBR_Admin_UI::top(
			__( 'About', 'vefbackuprestore' ),
			__( 'Who makes this plugin, and the other plugins of the same author.', 'vefbackuprestore' ),
			'dashicons-info-outline'
		);
		?>
<div class="vefbr-about">

	<div class="vefbr-lic-card">
		<div class="vefbr-lic-card__head">
			<h2><?php esc_html_e( 'VEFbackupRestore', 'vefbackuprestore' ); ?></h2>
		</div>
		<p><?php esc_html_e( 'Backs up the database and all the files of WordPress, keeps the copies on your server or sends them online, and restores them.', 'vefbackuprestore' ); ?></p>
		<p>
			<?php
			printf(
				/* translators: %s: link to v-images.com */
				esc_html__( 'Developed by %s.', 'vefbackuprestore' ),
				'<a href="' . esc_url( 'https://v-images.com' ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( 'V-IMAGES.com' ) . '</a>'
			);
			?>
		</p>
		<p><?php esc_html_e( 'Installed version:', 'vefbackuprestore' ); ?> <strong><?php echo esc_html( VEFBR_VERSION ); ?></strong></p>
		<p>
			<a href="<?php echo esc_url( VEFBR_Context::page_url( 'vefbackuprestore-guide' ) ); ?>"><?php esc_html_e( 'Guide', 'vefbackuprestore' ); ?></a>
			&middot;
			<a href="https://v-images.com/vefbackuprestore-privacy/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Privacy policy', 'vefbackuprestore' ); ?></a>
		</p>
	</div>

	<div class="vefbr-lic-card">
		<div class="vefbr-lic-card__head">
			<h2><?php esc_html_e( 'V-IMAGES', 'vefbackuprestore' ); ?></h2>
		</div>
		<p><?php esc_html_e( 'VEF is the name of the WordPress plugins made by V-IMAGES (Eric Fabre), webmaster and web developer in Gières, near Grenoble (France). Each plugin is free on WordPress.org, and several have a Pro version.', 'vefbackuprestore' ); ?></p>
		<p>
			<?php esc_html_e( 'Questions or an idea?', 'vefbackuprestore' ); ?>
			<a href="<?php echo esc_url( VEFBR_Context::page_url( 'vefbackuprestore-guide', array( 'tab' => 'diagnostic' ) ) ); ?>"><?php esc_html_e( 'Diagnostic and support', 'vefbackuprestore' ); ?></a>
			&middot;
			<?php echo esc_html( VEFBR_SUPPORT_EMAIL ); ?>
		</p>
		<p>
			<strong><?php esc_html_e( 'Need something custom?', 'vefbackuprestore' ); ?></strong>
			<?php esc_html_e( 'V-IMAGES also develops custom WordPress plugins and can adapt its own plugins to your needs. Every request is considered, and every project is quoted individually.', 'vefbackuprestore' ); ?>
			<a href="https://v-images.com/developpement-extensions-wordpress-sur-mesure/" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Custom WordPress plugin development', 'vefbackuprestore' ); ?></a>
		</p>
	</div>

		<?php if ( VEFBR_Free_License_Admin::offers_pro() ) : ?>
	<div class="vefbr-lic-card">
		<div class="vefbr-lic-card__head">
			<h2><?php echo esc_html( 'VEFbackupRestore Pro' ); ?></h2>
		</div>
		<p><?php esc_html_e( 'VEFbackupRestore Pro adds the move of a whole site to another address, another prefix or another WordPress, with the addresses rewritten for you, and the import of a backup from your computer.', 'vefbackuprestore' ); ?></p>
		<p><?php esc_html_e( 'VEFbackupRestore stays free and complete: nothing in it is locked or limited in time.', 'vefbackuprestore' ); ?></p>
		<p><a href="<?php echo esc_url( VEFBR_Free_License_Admin::PRO_URL ); ?>" class="button button-primary" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Discover VEFbackupRestore Pro', 'vefbackuprestore' ); ?></a></p>
	</div>
		<?php endif; ?>

	<h2 class="vefbr-about__title"><?php esc_html_e( 'More from V-IMAGES', 'vefbackuprestore' ); ?></h2>
	<div class="vefbr-about__map">
		<?php foreach ( self::others() as $other ) : ?>
		<div class="vefbr-about__map-item">
			<h4><?php echo esc_html( $other['name'] ); ?></h4>
			<p><?php echo esc_html( $other['desc'] ); ?></p>
			<p>
				<a href="<?php echo esc_url( 'https://wordpress.org/plugins/' . $other['slug'] . '/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'WordPress.org', 'vefbackuprestore' ); ?></a>
				&middot;
				<a href="<?php echo esc_url( 'https://v-images.com/plugin-' . $other['slug'] . '/' ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'More', 'vefbackuprestore' ); ?></a>
			</p>
		</div>
		<?php endforeach; ?>
	</div>
</div>
		<?php
	}
}
