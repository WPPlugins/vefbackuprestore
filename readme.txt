=== VEFbackupRestore ===
Contributors: vimagesericfabre, bonaldi
Author URI: https://v-images.com
Tags: backup, google-drive, dropbox, webdav, sftp
Requires at least: 6.4
Tested up to: 7.2
Requires PHP: 8.3
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Free WordPress backup and restore: database and files, on your server, Google Drive, Dropbox, WebDAV or SFTP, in short verified steps.

== Description ==

**Back up your whole WordPress, check the copy, and bring it back when you need it.** VEFbackupRestore saves the database and all the files in short steps that never block your site, reads back what it writes, and keeps the copies on your server. If you wish, it also sends them to your own Google Drive or Dropbox, to a WebDAV folder (Nextcloud, ownCloud, kDrive, a NAS…) or to an SFTP server.

It is made for the places where backups often fail: small shared hosting with a low time limit, big media libraries and busy sites. Scheduled backups, online copies and restore are all in this free plugin.

= What you get =

* **A backup that goes to the end.** The work is cut into steps of a few seconds. It stays within the time limit of your host and picks up where it stopped if a step is interrupted.
* **A copy that has been checked.** Each file written is read back (the SQL file is decompressed, each ZIP is checked) and a checksum is recorded. A copy sent online is compared with the original: by size and checksum on Google Drive and Dropbox, by size on WebDAV and SFTP.
* **Connection to Google Drive or Dropbox in one click.** Press the button, sign in in the small window, and it is done: no key, no developer console. The plugin only sees what it creates itself.
* **Your own server if you prefer.** WebDAV or SFTP, with the password or private key stored encrypted. For SFTP you confirm the fingerprint of the server first: nothing is sent to an unconfirmed server.
* **Two levels of automatic backup.** Frequent backups (say every day, keeping a week) undo a mistake. Long-term backups (say every 30 days, keeping six) go back before a problem nobody noticed. Neither level deletes the other.
* **A restore you can undo.** The database is rebuilt next to the live one and swapped in one operation, files are checked before they replace the current ones, and "Undo the last restore" works for 7 days.
* **Gentle on small servers.** Three load profiles: Gentle, Balanced, Fast.
* **Nothing to install on the server.** Plain PHP, no external program (no exec, no shell).
* **No tracking.** The plugin makes no connection by itself, and your backups go from your site straight to your account or server, never through the author's server.

= How it works =

1. Open VEFbackupRestore > Backups and press "Back up everything".
2. Connect an online storage if you want a copy away from your server.
3. Choose a schedule. An email tells you when a backup fails or when a scheduled backup cannot start.

= Restoring =

On the Backups screen, press "Restore…" on a backup kept on your server and choose what to bring back: the database, plugins, themes, the media library, the other files of wp-content and, if you really need it, the WordPress core files.

* **The live site is not touched until everything is ready.** The database is rebuilt in new tables next to the live ones, compared with the backup, then swapped in one operation. Files are checked one by one before they replace the current ones.
* **You can undo it.** What a restore replaces is kept for 7 days, and "Undo the last restore" puts it back with one click.
* **It survives interruptions.** The restore runs in short steps and picks up where it stopped after a crash or a closed page.
* **Safe by design.** wp-config.php and this plugin are never replaced, files that are not in the backup are left in place, and your online storage connections and settings stay as they are.

= Limits of the restore =

A backup is restored on the site it was made on. The database views, triggers and events are not restored, and neither are folders outside the WordPress folder. If WordPress cannot start, restore by hand: if you downloaded the backup as one file, extract it first, then extract the ZIP files in the WordPress folder and import the .sql.gz file with phpMyAdmin or the command line (the Guide screen explains it). Download a backup now and then and look inside: that is the only real proof that a backup works.

= Your settings, under your control =

* Export the settings to a file and import them on another site (no password, no key or token and no folder path in the file).
* Deleting the plugin removes nothing but its code, unless you tick the box that also deletes its data. Backups already in your online storage are never deleted.

= Free or Pro? =

**This plugin is free and complete**: back up, schedule, send online and restore on the same site, on a single site or a multisite. Nothing is locked, and there is no trial and no limit set by a paid version.

**VEFbackupRestore Pro**, a separate paid add-on, is ready: see [v-images.com](https://v-images.com/plugin-vefbackuprestore/). It is made for moving a site to another address: importing a backup from your computer, rewriting the addresses (also inside serialized data) and the table prefix, and replacing a site completely, with an undo.

= Try it and get help =

* [Online demo](https://vefbackuprestore.v-images.com/) with simulated screens (in French): nothing is saved, sent or restored.
* [Help pages](https://vefbackuprestore.v-images.com/help/).
* Inside the plugin, the Guide screen explains each step and checks your server.

= Other plugins by V-IMAGES =

VEFbackupRestore is made by [V-IMAGES](https://v-images.com) (Eric Fabre), webmaster and web developer near Grenoble, France. You may also like:

* [VEFmultiBooking](https://wordpress.org/plugins/vefmultibooking/): a booking engine for accommodation, activities, time slots and groups. [More](https://v-images.com/plugin-vefmultibooking/).
* [VEFmusic](https://wordpress.org/plugins/vefmusic/): a plugin for band websites, with audio player, albums, shows and press kit. [More](https://v-images.com/plugin-vefmusic/).
* [VEFdocsKit](https://wordpress.org/plugins/vefdocskit/): turn images into PDF, merge, split and number pages, from a page only your users can open. [More](https://v-images.com/plugin-vefdocskit/).
* [VEFpressKit](https://wordpress.org/plugins/vefpresskit/): a downloadable press or media kit (PDF and zip) for any activity. [More](https://v-images.com/plugin-vefpresskit/).
* [VEFflipBox](https://wordpress.org/plugins/vefflipbox/): a flip box for Divi 5, the block editor and Elementor. [More](https://v-images.com/plugin-vefflipbox/).

Need something custom? V-IMAGES also [develops custom WordPress plugins](https://v-images.com/developpement-extensions-wordpress-sur-mesure/).

= Included library =

SFTP uses [phpseclib](https://phpseclib.com/) 3.0 (MIT license) and its companion paragonie/constant_time_encoding (MIT license), included in the plugin folder `vendor-prefixed/` with their license files. Their namespace is renamed to a private one so that they cannot clash with another plugin; their code is otherwise the one of the releases. They are loaded only when an SFTP server is used.

== Installation ==

1. Upload the plugin and activate it.
2. Open VEFbackupRestore > Backups and press "Back up everything". The first backup tells you whether your server is fit for the job.
3. Optional: open VEFbackupRestore > Online storage and press "Connect with Google" or "Connect with Dropbox" and sign in in the small window that opens, or enter the address and the login of your WebDAV folder or SFTP server. A copy of each backup will also go there. Without it, backups stay on your server.
4. In Settings > Schedule, choose how often the database and the files are saved, and, if you want it, a long-term backup (for example every 30 days).
5. In Guide > Diagnostic and support, run the privacy test of the backup folder. On Nginx, add a rule that denies access to that folder.

== Frequently Asked Questions ==

= Is it really free? Do I need a license? =

Yes, it is free, and no license is needed. An optional free license, asked for from the Settings, only helps the author follow up and support your site: it unlocks nothing.

= Can I back up WordPress to Google Drive or Dropbox for free? =

Yes. Both are included, with a one-click connection, as well as WebDAV and SFTP.

= Does it work on cheap shared hosting? =

It is designed for it: the work is cut into short steps and the Gentle profile spares the server. It needs PHP 8.3 or later and MySQL or MariaDB. The first backup tells you whether your server is fit for the job.

= Can I use it to move my site to a new domain? =

Not with this plugin alone: it restores a backup on the site it was made on. Moving to another address is the job of the Pro add-on, VEFbackupRestore Pro.

= Can a developer extend it? =

Yes. The plugin offers documented hooks: `vefbr_destinations` (add a storage place), `vefbr_admin_pages` (add a screen), `VEFBR_Restore::register_phase()` and the filter `vefbr_restore_start` (add a phase to the restore), `vefbr_own_option_prefixes`, `vefbr_keep_active_plugins`, `vefbr_reserved_paths`, and the actions `vefbr_backups_footer`, `vefbr_guide_blocks`, `vefbr_about_blocks` and `vefbr_loaded`. `VEFBR_API_VERSION` tells an add-on which level of hooks is there. See README.md.

= Does it need a command-line tool or a special server? =

No. The plugin is plain PHP and runs no external program. It needs the zlib extension (very common). The PHP sodium extension is needed only to store the connections to your online storage encrypted, and the ZipArchive extension is used only to double-check the archives.

= Do I have to create a key or an application at Google or Dropbox? =

No. Press "Connect with Google" or "Connect with Dropbox" on the Online storage screen and sign in in the small window that opens. The sign-in goes through a small service run by the author (see "External services"), which hands the authorization over to your site and keeps nothing. If you prefer to keep the whole link in your own hands, "Advanced" lets you use your own Google key, created for free in your own Google account (publish the application in "In production" mode: in "Testing" mode, Google cancels the connection every 7 days).

= Can I keep my backups away from the big platforms? =

Yes. Use WebDAV (Nextcloud, ownCloud, kDrive, a NAS or any host that offers it) or SFTP (any server you can log in to with a file-transfer client: your web host, a VPS, a NAS). Both are on the Online storage screen. You type the address and the login, and the backups go straight from your site to your server. Nothing passes through the author's server.

= What is the fingerprint asked for with SFTP? =

It is the identity card of the server. The first time, the plugin reads the one the server presents and shows it to you; you compare it with the one your host gives (in its control panel or its documentation) and confirm. From then on your password or key is sent only to a server that presents the same fingerprint. If the fingerprint ever changes, nothing is sent and the Diagnostic screen tells you. If your host gave you the fingerprint beforehand, you can paste it in the form and skip the confirmation step.

= Does the WebDAV or SFTP folder have to exist? =

The WebDAV folder must exist (the plugin creates one sub-folder per backup inside it). The SFTP folder is created if it does not exist. Use a folder reserved for the backups of this site. The plugin only deletes the sub-folders it made itself.

= Can the plugin see all my Drive or all my Dropbox? =

No. With the quick connection, the plugin sees only the files and folders it creates itself in your Drive (a "VEFbackupRestore" folder, one sub-folder per backup), and only its own app folder in Dropbox (Apps / VEFbackupRestore). With your own Google key you can instead let it browse your whole Drive to pick a folder. It only ever writes inside that folder.

= Is a backup an exact photo of the site at one instant? =

No. The database is copied table by table while the site keeps running, so a comment written during the backup may or may not be in it. For a shop with many orders per minute, schedule the database backup at the quietest hour.

= The scheduled backup did not run at the hour I chose. =

WordPress starts planned tasks only when someone visits the site. On a site with few visits, ask your host to call wp-cron.php every 5 minutes (a cron job), then add `define( 'DISABLE_WP_CRON', true );` to wp-config.php. The Diagnostic and support tab of the Guide screen tells you what applies to your site.

= How do I download a backup? =

On the Backups screen, press "Download everything" on the backup: you get one ZIP file that holds the manifest, the database file and the ZIP parts of the files, as they are on the server. The file is built while it is sent, so the download starts at once and needs no room on the server. Open "Separate files" if you prefer to download the pieces one by one.

= What does a backup contain? =

* The database: every table, as a compressed SQL file (.sql.gz). Views are included.
* The files: WordPress core, plugins, themes, uploads and the rest of wp-content, packed into ZIP files of the size you set. Folders outside the WordPress folder (a moved wp-content, for instance) are included. The wp-config.php file is never packed: it holds the database password and the keys of your logins.
* A summary file (manifest) with the list of pieces, their size and their checksum.

On the Backups screen, "Download everything" gives you the whole backup as one ZIP file, built while it is sent: nothing more is written on your server, and it works for backups of several gigabytes. "Separate files" lists the pieces one by one.

= What happens to old backups? =

You choose how many backups of each kind stay on the server and in your online storage, separately for the frequent and the long-term level. The newest complete backup is never deleted, and a backup that was not sent to a destination you turned on stays on the server until it has been. On Google Drive, older backups made by the plugin go to the Drive trash; on Dropbox they go to its deleted files (you can recover them for 30 days). On a WebDAV or SFTP server they are deleted for good, unless the server has a trash of its own. Files you put in those folders yourself are never touched: the plugin only deletes the sub-folders it created itself, recognized by a marker file written last.

= Where are the backups kept on my server? =

By default in a private folder, with a random name, inside your uploads folder. You can choose another folder in Settings > Storage: a sub-folder of wp-content, outside the plugins, themes, mu-plugins, languages and upgrade folders. A backup contains your database: nobody must be able to download it. The plugin protects its folder for Apache and IIS; on Nginx, add a rule that denies access to it. The Diagnostic screen tests it.

= What are the limits? =

Files bigger than 4 GB are skipped and listed in the journal. Symbolic links are skipped unless you turn them on, and a restore never writes through a link. Triggers, stored procedures and scheduled events of the database are not part of the SQL file.

= What happens to my data if I delete the plugin? =

By default nothing is deleted except the plugin's code, so your backups are still there if you reinstall it. If you tick "Delete all its data" in Settings > Export and import before deleting the plugin, its settings, the connections to your online storage and the backups kept on the server are removed. Backups already in your online storage are never deleted.

== External services ==

The plugin makes no connection to an external service by itself. This happens only after you connect an online storage yourself, register your copy for free, or open the list of versions, and stops when you disconnect.

= The connection service of the author (v-images.com) =

To let you connect Google Drive or Dropbox in one click, without creating a developer key, the plugin uses a small service run by the author at v-images.com. It holds the identity of the "VEFbackupRestore" application at Google and at Dropbox.

* **When:** when you press "Connect with Google" or "Connect with Dropbox" (a confirmation page on v-images.com names your site and then sends you to Google or Dropbox to sign in); then, about once an hour while a backup runs, to obtain a new short-lived access token; and when you disconnect, to cancel the authorization.
* **What is sent to v-images.com:** the address of your site (to send you back to it), a random value that only your site knows, and the authorization or refresh token of the connection. Your backups and the content of your site are never sent.
* **What it keeps:** nothing once the connection is made. A connection in progress is kept at most 15 minutes and the tokens waiting to be picked up at most 5 minutes, encrypted, and are deleted when your site picks them up. Refresh and cancel requests are not stored. Only a short-lived counter per visitor (a hash of the IP address) is kept to stop abuse.
* **Your backups** go from your site straight to Google Drive or Dropbox; they never pass through v-images.com.
* You can avoid this service completely for Google Drive: in "Advanced", use your own Google key.
* [Terms of Use](https://v-images.com/cgv-cgu/) and [Privacy Policy](https://v-images.com/vefbackuprestore-privacy/) of the service.

= Optional free license (v-images.com) =

* **V-IMAGES licensing service (v-images.com, the publisher of the plugin)** — only if you ask for it from the License tab of the Settings (VEFbackupRestore > Settings > License): nothing is sent until you fill in the form and tick the consent box. The plugin stays free and complete for good: the free license unlocks nothing, locks nothing and will never be required; it only helps the publisher follow up and support your site (the key identifies your copy when you ask for help). The plugin works the same without it. When you register, the following is sent (REST route /wp-json/vefls/v1/free-license): the email address you typed, the exact consent text you agreed to, the address of your site, the plugin version and the language of your site. While you are registered, each time you open the Backups screen or the License tab the plugin checks the registration status (on each of those screens until you confirm by email, then once a week), sending your license key, the address of your site and the plugin version. When you unregister, the plugin asks the service to delete your data.
* [Terms of Use](https://v-images.com/cgv-cgu/) and [Privacy Policy](https://v-images.com/vefbackuprestore-privacy/) of the publisher.

= Versions published on WordPress.org =

* **api.wordpress.org and downloads.wordpress.org** — only when a site administrator opens the License tab (the public list of versions is read, and kept for 12 hours) or clicks the button of a version and confirms (the file of that version is downloaded). Nothing is sent about you: it is a plain request for the public list or file. See the [WordPress.org Privacy Policy](https://wordpress.org/about/privacy/).

= Google Drive =

* **Google (Google OAuth 2.0 and Google Drive API)** — when you connect, your browser goes to Google's sign-in page (accounts.google.com). The plugin then talks to the Google Drive API (www.googleapis.com) to read the name and email address of the account, to create the "VEFbackupRestore" folder and the folders you browse, to upload each backup file into the folder, to check the uploaded copy (size and checksum), and to move to the Drive trash the older backups it made itself. With the quick connection the plugin has the "drive.file" access: it only sees what it created itself. With your own key you choose between that and browsing your whole Drive. It sends your backup files, the names of the folders and files it handles, and the access token; nothing else. The token is stored encrypted in your database. Disconnecting asks Google to revoke the authorization. Google's [Terms of Service](https://policies.google.com/terms) and [Privacy Policy](https://policies.google.com/privacy) apply, as does the [Google API Services User Data Policy](https://developers.google.com/terms/api-services-user-data-policy).

= Dropbox =

* **Dropbox (OAuth 2.0 and Dropbox API)** — when you connect, your browser goes to Dropbox's sign-in page (www.dropbox.com). The plugin then talks to the Dropbox API (api.dropboxapi.com and content.dropboxapi.com) to read the name and email address of the account, to create a sub-folder for each backup in its own app folder (Apps / VEFbackupRestore), to upload each backup file, to check the uploaded copy (size and content hash), and to delete the older backups it made itself. It sees nothing else in your Dropbox. The token is stored encrypted in your database. Disconnecting asks Dropbox to cancel the authorization. Dropbox's [Terms of Service](https://www.dropbox.com/terms) and [Privacy Policy](https://www.dropbox.com/privacy) apply.

= WebDAV =

* **The WebDAV folder you enter** — the plugin talks only to the https address you type on the Online storage screen (a Nextcloud, ownCloud or kDrive folder, a NAS, any WebDAV host: it is your own server or your host's, not a service of the author). It sends your user name and password to that address (stored encrypted in your database), creates folders, uploads each backup file, checks its size, and deletes the older backups it made itself. Only https is accepted. Nothing goes to v-images.com. The terms of your host apply.

= SFTP =

* **The SFTP server you enter** — the plugin connects only to the server and the port you type on the Online storage screen (your host, a VPS, a NAS: your own server or your host's, not a service of the author). It first reads the fingerprint of the server's key, shows it to you, and sends your credentials only after you confirmed it, and only to a server that presents that same key. It sends your user name and your password or private key (stored encrypted in your database), creates folders, uploads each backup file, reads back the size of the copy, and deletes the older backups it made itself. Nothing goes to v-images.com. The terms of your host apply.

No analytics, no advertising, no remote code.

== Privacy ==

The plugin stores your settings, the email address and key of the optional free license (if you register), the email address and name of the Google or Dropbox account you connect, the address and user name of the WebDAV or SFTP server you enter (their passwords and keys are stored encrypted), and the journals of the backups (no personal data of your visitors). A backup itself contains your whole database, including the personal data of your users: keep it private, and delete the copies you no longer need. The plugin sends data only to the services described in "External services".

== Screenshots ==

1. The Backups screen: back up everything, the database or the files, then download or restore a copy.
2. The Online storage screen: the server folder, one-click connections to Google Drive and Dropbox, and your own WebDAV folder or SFTP server.
3. The schedule: frequent backups of the database and of the files, and the long-term level.
4. Performance settings: the load on the server (Gentle, Balanced or Fast), the longest step and the size of an archive file.

== Changelog ==

= 1.0.1 =
* First version published on WordPress.org.
* Backup of the database and of all the files in short, verified, resumable steps.
* Copies on the server and, if you wish, on Google Drive, Dropbox, WebDAV or SFTP.
* Two levels of automatic backup, frequent and long-term, each with its own schedule and number of copies.
* Restore on the same site, with an undo for 7 days.
* Load profiles, email alerts, diagnostic, settings export and import, multisite.

== Upgrade Notice ==

= 1.0.1 =
First version published on WordPress.org.
