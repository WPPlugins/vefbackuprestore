# VEFbackupRestore

A free WordPress plugin that backs up the database and every file of your WordPress, keeps copies on your server and, if you wish, sends them to your own Google Drive, Dropbox, a WebDAV folder (Nextcloud, kDrive…) or an SFTP server.

The backup runs in short, resumable steps that never block the site, each piece is read back and checksummed, and a copy sent online is compared with the original. The engine is plain PHP: no `exec`, no shell, no external program.

## Requirements

- WordPress 6.4 or later, PHP 8.3 or later, MySQL or MariaDB.
- PHP `zlib` (required). PHP `sodium` is needed to store the connections to the online storage encrypted; `ZipArchive` is used to double-check the archives.

## Features

- Database as a compressed SQL file (`.sql.gz`, views included), files as ZIP parts of a size you set, and a manifest with the size and checksum of every piece.
- Two independent schedules (database, files): every 4, 8 or 12 hours, daily, weekly, every two weeks, monthly.
- Online storage is optional: every backup is first written on the server. Four destinations. Google Drive and Dropbox are connected in one click with a small sign-in window and no key to create (the sign-in goes through a small relay at v-images.com, which keeps nothing; the backups never pass through it); WebDAV and SFTP are your own servers, entered by hand, and nothing goes through v-images.com:
  - Google Drive: `drive.file` access (the plugin sees only what it creates), a `VEFbackupRestore` folder created for you, resumable upload checked by size and MD5, one sub-folder per backup, retention that only trashes the plugin's own folders. Advanced: your own Google client (OAuth 2.0) with a folder browser.
  - Dropbox: its own app folder (`Apps / VEFbackupRestore`), upload sessions checked by size and content hash, one sub-folder per backup with a marker file written last, retention that only deletes the plugin's own complete backups.
  - WebDAV (Nextcloud, ownCloud, kDrive, a NAS…): https only, certificate checked, user name and password stored encrypted (libsodium, with a random key of the plugin), streamed upload checked by size, adoption of a copy already complete after a crash, one sub-folder per backup with a marker file written last, retention that only deletes the plugin's own complete backups of this site.
  - SFTP: password or private key (RSA, ECDSA, ed25519, optional passphrase), all stored encrypted. The fingerprint of the host key (`SHA256:` or `MD5:` form) is confirmed once, by the webmaster, and checked before any credential is sent; a changed key stops everything. Resumable upload in slices (the part already on the server is compared before it is continued), same folder layout and retention as WebDAV. Uses the bundled phpseclib 3 and paragonie/constant_time_encoding (MIT), under the private namespace `VEFBR_Vendor\` (`vendor-prefixed`, loaded only when an SFTP server is used).
- Load profiles (Gentle, Balanced, Fast) for small shared hosting.
- Backup folder of your choice on the server, checked when saved; a privacy test of the folder.
- Email notification (never, on failure, always), settings export and import, uninstall option that deletes the data (off by default).
- Multisite: a backup always covers the whole installation; super administrators only.

- Restore from the Backups screen: choose the database and/or groups of files. The database is rebuilt in shadow tables and swapped atomically (`RENAME TABLE`); files are verified (size and CRC-32) and written through a journal. Both run in resumable steps and can be undone for 7 days. `wp-config.php` and the plugin itself are never replaced.

- Moving a site (import from the computer, rewriting of addresses and prefix, complete replacement) is not in this plugin: it is provided by the separate add-on VEFbackupRestore Pro, through the hooks below. Without it, a backup made on another site is refused with a clear message.

Limits: views, triggers, events and `__external__` entries are not restored. If WordPress cannot start, restore by hand (see the Guide screen).

## Hooks for developers

`VEFBR_API_VERSION` (currently `5`) tells an add-on which level of hooks is there. An add-on starts on the action `vefbr_loaded`. Level 4: the `admin-post.php` action `vefbr_download_all` (parameter `id`, nonce `vefbr_download_all`) sends a complete backup kept on the server as one ZIP file (stored entries, ZIP64 beyond 4 GB); an add-on screen that lists backups can link to it.

Filters: `vefbr_step_budget`, `vefbr_max_server_load`, `vefbr_google_endpoints`, `vefbr_dropbox_endpoints`, `vefbr_relay_url`, `vefbr_destinations` (add a storage place: implement `VEFBR_Destination`, or extend `VEFBR_Destination_Folder` for a server that keeps one folder per backup), `vefbr_admin_pages` (add a screen: its slug starts with `vefbackuprestore-`, it is drawn by the action `vefbr_render_page_{slug}`), `vefbr_admin_i18n`, `vefbr_own_option_prefixes`, `vefbr_keep_active_plugins`, `vefbr_reserved_paths`, `vefbr_restore_start`, `vefbr_undo_available`, `vefbr_undo_set_aside`, `vefbr_undo_other_files`.

Level 5, extending the restore engine: `VEFBR_Restore::register_phase( $name, $args )` adds a phase to the restore (`run` is a callable `( &$state, $deadline ): bool`, plus `share`, `message`, `fraction`); a registered phase calls `VEFBR_Restore::advance( $state )` itself when it ends. `VEFBR_Restore::prepare()` and `launch()` are the building blocks to start a restore. The restore state keys `keep_session`, `reset_permalinks`, `also_set_aside` and `requires` are read when the tables are swapped. The filter `vefbr_restore_start` lets an add-on take over the start of a restore (it runs after the nonce and capability checks of the plugin); `vefbr_undo_available`, `vefbr_undo_set_aside` and `vefbr_undo_other_files` let it take part in the undo; the actions `vefbr_restore_discarded` and `vefbr_other_site_backup` tell it when a restore is discarded or a backup of another site is met. In the browser, the confirmation window fires the events `vefbr:restore-open`, `vefbr:restore-refresh`, `vefbr:restore-start` and `vefbr:restore-changed`. Without an add-on the engine restores a backup on its own site only.

An add-on screen that lists backups can print the same restore button as the Backups screen with `VEFBR_Screens::restore_button( $state )`, and the confirmation window with `VEFBR_Screens::restore_dialog()` (level 3). The script of the plugin is loaded on every screen added with `vefbr_admin_pages`, so the buttons and the progress bar (`#vefbr-run`, see the Backups screen) work there too.

Actions: `vefbr_backup_finished`, `vefbr_settings_saved`, `vefbr_loaded`, `vefbr_backups_footer`, `vefbr_backups_dialogs`, `vefbr_restore_dialog_top`, `vefbr_restore_dialog_options`, `vefbr_restore_dialog_notes`, `vefbr_restore_dialog_confirm`, `vefbr_guide_blocks`, `vefbr_about_blocks`.

## License

GPLv2 or later. See `LICENSE`.

## Author

[V-IMAGES.com](https://v-images.com) (Eric Fabre).
