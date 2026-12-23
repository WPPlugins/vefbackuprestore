<?php
/**
 * The manifest: a small JSON file that describes a backup (what it holds and how to put it back).
 *
 * It lists every piece with its size and checksums, the tables, the file roots, and the versions of
 * WordPress, PHP and the database server. It contains no secret: no database password, no key, no token.
 * It is the last file written and the last one sent, so a backup folder that has its manifest is complete.
 *
 * @package VEFbackupRestore
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- writes one small file inside the backup folder.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Manifest {

	/**
	 * Builds the manifest data of a backup.
	 *
	 * @param array<string,mixed> $state State of the backup.
	 * @return array<string,mixed>
	 */
	public static function build( array $state ) {
		global $wpdb, $wp_version;

		$pieces = array();

		foreach ( $state['files'] as $file ) {
			if ( 'manifest' === $file['kind'] ) {
				continue;
			}

			$pieces[] = array(
				'name'    => $file['name'],
				'kind'    => $file['kind'],
				'group'   => $file['group'] ?? '',
				'size'    => (int) $file['size'],
				'entries' => (int) ( $file['entries'] ?? 0 ),
				'sha256'  => $file['sha256'] ?? '',
				'md5'     => $file['md5'] ?? '',
			);
		}

		$tables = array();

		foreach ( $state['db']['tables'] ?? array() as $table ) {
			$tables[] = array(
				'name' => $table['n'],
				'view' => (int) $table['v'],
				'rows' => (int) ( $table['w'] ?? 0 ),
			);
		}

		return array(
			'format'       => 1,
			'plugin'       => 'vefbackuprestore',
			'plugin_ver'   => VEFBR_VERSION,
			'id'           => $state['id'],
			'scope'        => $state['scope'],
			'tier'         => VEFBR_Retention::tier_of( $state ),
			'trigger'      => $state['trigger'],
			'created'      => gmdate( 'c', (int) $state['created'] ),
			'site_url'     => site_url(),
			'home_url'     => home_url(),
			'network'      => is_multisite() ? network_home_url() : '',
			'wp_version'   => $wp_version,
			'php_version'  => PHP_VERSION,
			'db_server'    => $wpdb->db_version(),
			'db_prefix'    => $wpdb->base_prefix,
			'db_charset'   => (string) $wpdb->charset,
			'db_collate'   => (string) $wpdb->collate,
			'multisite'    => is_multisite() ? 1 : 0,
			'abspath_base' => basename( VEFBR_Paths::site_root() ),
			'abspath'      => VEFBR_Paths::site_root(),
			'roots'        => array_map(
				static function ( $root ) {
					return array(
						'key'  => $root['k'],
						'flat' => ! empty( $root['flat'] ) ? 1 : 0,
					);
				},
				$state['scan']['roots'] ?? array()
			),
			'exclusions'   => $state['config']['exclusions'],
			'tables'       => $tables,
			'pieces'       => $pieces,
			'warnings'     => (int) $state['warnings'],
		);
	}

	/**
	 * Writes the manifest next to the other pieces.
	 *
	 * @param array<string,mixed> $state State of the backup.
	 * @return array<string,mixed>|WP_Error The piece to add to the list of files.
	 */
	public static function write( array $state ) {
		$dir  = VEFBR_Paths::set_dir( $state['id'] );
		$name = VEFBR_Paths::file_stem( $state['id'] ) . '-manifest.json';
		$json = wp_json_encode( self::build( $state ), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

		if ( false === $json || '' === $dir || false === file_put_contents( $dir . '/' . $name, $json . "\n" ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			return new WP_Error( 'vefbr_manifest', __( 'The manifest of the backup cannot be written.', 'vefbackuprestore' ) );
		}

		return array(
			'name'   => $name,
			'kind'   => 'manifest',
			'group'  => '',
			'size'   => (int) filesize( $dir . '/' . $name ),
			'sha256' => hash_file( 'sha256', $dir . '/' . $name ),
			'md5'    => md5_file( $dir . '/' . $name ),
		);
	}
}
