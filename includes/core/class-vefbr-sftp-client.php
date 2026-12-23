<?php
/**
 * Connection to an SFTP server, with the bundled phpseclib library.
 *
 * The webmaster gives the server, a user name and either a password or a private key. The identity of the
 * server (the fingerprint of its host key) is pinned: the first time, the plugin shows the fingerprint and waits
 * for the webmaster to confirm it, or the webmaster pastes the one the host gave beforehand. Afterwards the
 * credentials are sent only to a server that presents exactly that key, and the connection is refused if it
 * changes. Passwords, private keys and passphrases are stored encrypted and never shown again. The backups go
 * from this site straight to that server: nothing passes through the publisher of the plugin.
 *
 * @package VEFbackupRestore
 */

use VEFBR_Vendor\phpseclib3\Crypt\PublicKeyLoader;
use VEFBR_Vendor\phpseclib3\Net\SFTP;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Sftp_Client {

	/**
	 * Option that holds the connection.
	 */
	const OPTION = 'vefbr_sftp';

	/**
	 * Seconds the fingerprint shown to the webmaster stays valid.
	 */
	const SEEN_TTL = 600;

	/**
	 * Transient that holds the fingerprint shown and not confirmed yet.
	 */
	const SEEN_OPTION = 'vefbr_sftp_seen';

	/**
	 * The open connection of this request.
	 *
	 * @var SFTP|null
	 */
	private static $session = null;

	/**
	 * The stored connection.
	 *
	 * @return array<string,mixed>
	 */
	public static function data() {
		$data = get_site_option( self::OPTION, array() );

		return is_array( $data ) ? $data : array();
	}

	/**
	 * Whether the server, the user and a password or a key are all set.
	 *
	 * @return bool
	 */
	public static function is_configured() {
		$data = self::data();

		if ( '' === (string) ( $data['host'] ?? '' ) || '' === (string) ( $data['user'] ?? '' ) ) {
			return false;
		}

		return 'key' === ( $data['auth'] ?? '' ) ? '' !== self::secret( 'key' ) : '' !== self::secret( 'pass' );
	}

	/**
	 * Whether the identity of the server is confirmed.
	 *
	 * @return bool
	 */
	public static function is_pinned() {
		$data = self::data();

		return '' !== (string) ( $data['fingerprint'] ?? '' );
	}

	/**
	 * A stored secret, decrypted.
	 *
	 * @param string $name "pass", "key" or "passphrase".
	 * @return string
	 */
	private static function secret( $name ) {
		$data = self::data();

		return empty( $data[ $name ] ) ? '' : VEFBR_Crypto::decrypt( (string) $data[ $name ] );
	}

	/**
	 * Loads the bundled library.
	 *
	 * @return true|WP_Error
	 */
	public static function library() {
		if ( class_exists( SFTP::class, false ) ) {
			return true;
		}

		require_once VEFBR_PLUGIN_DIR . 'vendor-prefixed/autoload.php';

		return class_exists( SFTP::class ) ? true : new WP_Error( 'vefbr_sftp_library', __( 'The SFTP library of the plugin could not be loaded.', 'vefbackuprestore' ) );
	}

	/**
	 * Cleans the folder: a path on the server, absolute or relative to the home folder of the account.
	 *
	 * @param string $path Raw path.
	 * @return string|WP_Error Empty string for the home folder.
	 */
	public static function clean_path( $path ) {
		$path = trim( str_replace( '\\', '/', (string) $path ) );

		if ( 1 === preg_match( '/[\x00-\x1F\x7F]/', $path ) || strlen( $path ) > 400 ) {
			return new WP_Error( 'vefbr_sftp_path', __( 'The folder is not valid.', 'vefbackuprestore' ) );
		}

		$absolute = 0 === strpos( $path, '/' );
		$parts    = array_values( array_filter( explode( '/', $path ), 'strlen' ) );

		if ( in_array( '..', $parts, true ) ) {
			return new WP_Error( 'vefbr_sftp_path', __( 'The folder is not valid.', 'vefbackuprestore' ) );
		}

		$parts = array_values( array_diff( $parts, array( '.' ) ) );
		$clean = implode( '/', $parts );

		return $absolute ? '/' . $clean : $clean;
	}

	/**
	 * The two usual fingerprints of a host key.
	 *
	 * @param string $key Key as phpseclib gives it: "type base64".
	 * @return array<string,string> "sha256" (SHA256:...) and "md5" (MD5:aa:bb:...), empty when the key is unreadable.
	 */
	public static function fingerprints( $key ) {
		$parts = explode( ' ', trim( (string) $key ) );
		$blob  = isset( $parts[1] ) ? base64_decode( $parts[1], true ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reads the public key blob of the server.

		if ( false === $blob || '' === $blob ) {
			return array();
		}

		return array(
			'sha256' => 'SHA256:' . rtrim( base64_encode( hash( 'sha256', $blob, true ) ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the notation of OpenSSH fingerprints.
			'md5'    => 'MD5:' . implode( ':', str_split( hash( 'md5', $blob ), 2 ) ),
		);
	}

	/**
	 * Brings a fingerprint typed or pasted by the webmaster to the form the plugin stores.
	 *
	 * @param string $text Raw text: SHA256:... as shown by OpenSSH, or the old MD5 form aa:bb:...
	 * @return string Empty when it is not a fingerprint.
	 */
	public static function normalize_fingerprint( $text ) {
		$text = trim( (string) $text );

		if ( 1 === preg_match( '/^(?:SHA256:)?([A-Za-z0-9+\/]{43})=?$/', $text, $found ) ) {
			return 'SHA256:' . $found[1];
		}

		if ( 1 === preg_match( '/^(?:MD5:)?((?:[0-9a-f]{2}:){15}[0-9a-f]{2})$/i', $text, $found ) ) {
			return 'MD5:' . strtolower( $found[1] );
		}

		return '';
	}

	/**
	 * Saves the connection. Anything left blank keeps its saved value, unless the server or the account changed:
	 * a secret is never sent to a server it was not typed for, and a new server has to be confirmed again.
	 *
	 * @param array<string,mixed> $in Fields of the form.
	 * @return true|WP_Error
	 */
	public static function save( array $in ) {
		if ( ! VEFBR_Crypto::available() ) {
			return new WP_Error( 'vefbr_crypto', __( 'This server cannot encrypt the connection data (the PHP sodium extension is missing).', 'vefbackuprestore' ) );
		}

		$host = strtolower( trim( isset( $in['host'] ) ? (string) $in['host'] : '' ) );

		if ( 1 !== preg_match( '/^[a-z0-9]([a-z0-9.:-]{0,251}[a-z0-9])?$/', $host ) ) {
			return new WP_Error( 'vefbr_sftp_host', __( 'Enter the name of the server, for instance backup.example.com (without sftp:// and without a folder).', 'vefbackuprestore' ) );
		}

		$port = isset( $in['port'] ) && is_numeric( $in['port'] ) ? (int) $in['port'] : 22;

		if ( $port < 1 || $port > 65535 ) {
			return new WP_Error( 'vefbr_sftp_port', __( 'The port must be a number between 1 and 65535 (22 in most cases).', 'vefbackuprestore' ) );
		}

		$user = trim( sanitize_text_field( isset( $in['user'] ) ? (string) $in['user'] : '' ) );

		if ( '' === $user || strlen( $user ) > 100 ) {
			return new WP_Error( 'vefbr_sftp_user', __( 'Enter the user name.', 'vefbackuprestore' ) );
		}

		$path = self::clean_path( isset( $in['path'] ) ? (string) $in['path'] : '' );

		if ( is_wp_error( $path ) ) {
			return $path;
		}

		$auth = isset( $in['auth'] ) && 'key' === $in['auth'] ? 'key' : 'password';
		$old  = self::data();
		$same = ( $old['host'] ?? '' ) === $host && (int) ( $old['port'] ?? 22 ) === $port && ( $old['user'] ?? '' ) === $user;

		$typed = isset( $in['fingerprint'] ) ? trim( (string) $in['fingerprint'] ) : '';
		$print = '' === $typed ? '' : self::normalize_fingerprint( $typed );

		if ( '' !== $typed && '' === $print ) {
			return new WP_Error( 'vefbr_sftp_fingerprint', __( 'This is not a fingerprint. Paste it as your host gives it, for instance SHA256:Ab12… (or the older form aa:bb:cc:…), or leave the field empty to confirm it at the first connection.', 'vefbackuprestore' ) );
		}

		if ( '' === $print && $same ) {
			$print = (string) ( $old['fingerprint'] ?? '' );
		}

		$new = array(
			'host'        => $host,
			'port'        => $port,
			'user'        => $user,
			'auth'        => $auth,
			'path'        => $path,
			'fingerprint' => $print,
			'saved'       => time(),
		);

		if ( 'key' === $auth ) {
			$key   = isset( $in['key'] ) ? self::clean_key( (string) $in['key'] ) : '';
			$keeps = $same && 'key' === ( $old['auth'] ?? '' );
			$new   = array_merge( $new, self::keep_or_replace( 'key', $key, $keeps, $old ) );
			// The saved passphrase belongs to the saved key: a new key brings its own (or none).
			$new = array_merge( $new, self::keep_or_replace( 'passphrase', isset( $in['passphrase'] ) ? (string) $in['passphrase'] : '', $keeps && '' === $key, $old ) );

			if ( empty( $new['key'] ) ) {
				return new WP_Error( 'vefbr_sftp_key', __( 'Paste the private key.', 'vefbackuprestore' ) );
			}

			$loaded = self::load_key( VEFBR_Crypto::decrypt( $new['key'] ), empty( $new['passphrase'] ) ? '' : VEFBR_Crypto::decrypt( $new['passphrase'] ) );

			if ( is_wp_error( $loaded ) ) {
				return $loaded;
			}
		} else {
			$new = array_merge( $new, self::keep_or_replace( 'pass', isset( $in['pass'] ) ? (string) $in['pass'] : '', $same && 'password' === ( $old['auth'] ?? '' ), $old ) );

			if ( empty( $new['pass'] ) ) {
				return new WP_Error( 'vefbr_sftp_pass', __( 'Enter the password.', 'vefbackuprestore' ) );
			}
		}

		update_site_option( self::OPTION, $new );
		self::reset();

		return true;
	}

	/**
	 * A secret to store: the new one encrypted, or the saved one when the field was left blank and the
	 * account is the same.
	 *
	 * @param string              $name  Name of the secret.
	 * @param string              $typed What was typed.
	 * @param bool                $keep  Whether the saved value may be kept.
	 * @param array<string,mixed> $old   Saved connection.
	 * @return array<string,string>
	 */
	private static function keep_or_replace( $name, $typed, $keep, array $old ) {
		if ( '' !== $typed ) {
			return array( $name => VEFBR_Crypto::encrypt( $typed ) );
		}

		return $keep && ! empty( $old[ $name ] ) ? array( $name => (string) $old[ $name ] ) : array();
	}

	/**
	 * A pasted private key with clean line ends.
	 *
	 * @param string $key Raw text.
	 * @return string
	 */
	private static function clean_key( $key ) {
		$key = trim( str_replace( array( "\r\n", "\r" ), "\n", $key ) );

		return strlen( $key ) > 16384 ? '' : $key;
	}

	/**
	 * Reads a private key.
	 *
	 * @param string $key        Key text.
	 * @param string $passphrase Passphrase, empty if none.
	 * @return object|WP_Error The key object of the library.
	 */
	private static function load_key( $key, $passphrase ) {
		$lib = self::library();

		if ( is_wp_error( $lib ) ) {
			return $lib;
		}

		try {
			$loaded = PublicKeyLoader::load( $key, '' === $passphrase ? false : $passphrase );
		} catch ( Throwable $e ) {
			return new WP_Error( 'vefbr_sftp_key', __( 'The private key cannot be read. Paste the whole key, from the line "-----BEGIN" to the line "-----END", and give its passphrase if it has one.', 'vefbackuprestore' ) );
		}

		if ( ! $loaded instanceof \VEFBR_Vendor\phpseclib3\Crypt\Common\PrivateKey ) {
			return new WP_Error( 'vefbr_sftp_key', __( 'This is a public key. The plugin needs the private key (the file without .pub).', 'vefbackuprestore' ) );
		}

		return $loaded;
	}

	/**
	 * Confirms the identity of the server.
	 *
	 * @param string $fingerprint Fingerprint in the stored form.
	 * @return void
	 */
	public static function pin( $fingerprint ) {
		$data                = self::data();
		$data['fingerprint'] = $fingerprint;
		update_site_option( self::OPTION, $data );
		self::reset();
	}

	/**
	 * Looks at the server and keeps what it presents for a few minutes, so the webmaster can compare it with
	 * the fingerprint given by the host before confirming.
	 *
	 * @return array<string,string>|WP_Error "sha256", "md5" and "type".
	 */
	public static function check_server() {
		$seen = self::inspect();

		if ( is_wp_error( $seen ) ) {
			return $seen;
		}

		$data = self::data();

		set_site_transient(
			self::SEEN_OPTION,
			array_merge(
				$seen,
				array(
					'host' => (string) ( $data['host'] ?? '' ),
					'port' => (int) ( $data['port'] ?? 22 ),
				)
			),
			self::SEEN_TTL
		);

		return $seen;
	}

	/**
	 * The fingerprint shown to the webmaster and not confirmed yet, as long as it still belongs to the saved server.
	 *
	 * @return array<string,string>
	 */
	public static function seen() {
		$seen = get_site_transient( self::SEEN_OPTION );
		$data = self::data();

		if ( ! is_array( $seen ) || ( $seen['host'] ?? '' ) !== ( $data['host'] ?? null ) || (int) ( $seen['port'] ?? 0 ) !== (int) ( $data['port'] ?? 22 ) ) {
			return array();
		}

		return array(
			'sha256' => (string) ( $seen['sha256'] ?? '' ),
			'md5'    => (string) ( $seen['md5'] ?? '' ),
			'type'   => (string) ( $seen['type'] ?? '' ),
		);
	}

	/**
	 * Confirms the fingerprint the webmaster was shown. What is confirmed is exactly what was displayed: if the
	 * server presents another key in between, the next connection is refused.
	 *
	 * @param string $shown Fingerprint sent back by the form.
	 * @return true|WP_Error
	 */
	public static function trust( $shown ) {
		$seen = self::seen();

		if ( empty( $seen['sha256'] ) ) {
			return new WP_Error( 'vefbr_sftp_expired', __( 'The fingerprint shown is too old. Check the server again.', 'vefbackuprestore' ) );
		}

		if ( ! hash_equals( $seen['sha256'], (string) $shown ) ) {
			return new WP_Error( 'vefbr_sftp_expired', __( 'The fingerprint changed since it was shown. Check the server again.', 'vefbackuprestore' ) );
		}

		self::pin( $seen['sha256'] );
		delete_site_transient( self::SEEN_OPTION );

		return true;
	}

	/**
	 * Forgets the confirmed identity (the next connection asks for it again).
	 *
	 * @return void
	 */
	public static function unpin() {
		self::pin( '' );
	}

	/**
	 * Forgets the connection.
	 *
	 * @return void
	 */
	public static function forget_all() {
		delete_site_option( self::OPTION );
		delete_site_transient( self::SEEN_OPTION );
		self::reset();
	}

	/**
	 * Closes the connection of this request.
	 *
	 * @return void
	 */
	public static function reset() {
		if ( null !== self::$session ) {
			try {
				self::$session->disconnect();
			} catch ( Throwable $e ) {
				unset( $e );
			}
		}

		self::$session = null;
	}

	/**
	 * Whether a presented host key is the confirmed one.
	 *
	 * @param string $pinned      Stored fingerprint (SHA256:... or MD5:...).
	 * @param string $presented   Key as phpseclib gives it.
	 * @return bool
	 */
	public static function matches( $pinned, $presented ) {
		$prints = self::fingerprints( $presented );
		$kind   = 0 === strpos( $pinned, 'MD5:' ) ? 'md5' : 'sha256';

		return '' !== $pinned && isset( $prints[ $kind ] ) && hash_equals( $prints[ $kind ], $pinned );
	}

	/**
	 * Looks at the identity of the server without sending any credential.
	 *
	 * @return array<string,string>|WP_Error "sha256", "md5" and "type" of the key the server presents.
	 */
	public static function inspect() {
		$lib = self::library();

		if ( is_wp_error( $lib ) ) {
			return $lib;
		}

		$data = self::data();

		if ( '' === (string) ( $data['host'] ?? '' ) ) {
			return new WP_Error( 'vefbr_sftp_config', __( 'Save the server first.', 'vefbackuprestore' ) );
		}

		try {
			$sftp = new SFTP( (string) $data['host'], (int) ( $data['port'] ?? 22 ), 15 );
			$key  = $sftp->getServerPublicHostKey();
			$sftp->disconnect();
		} catch ( Throwable $e ) {
			return self::unreachable( $data, $e->getMessage() );
		}

		$prints = is_string( $key ) ? self::fingerprints( $key ) : array();

		if ( empty( $prints ) ) {
			return self::unreachable( $data, '' );
		}

		$prints['type'] = (string) strtok( (string) $key, ' ' );

		return $prints;
	}

	/**
	 * The error for a server that cannot be reached.
	 *
	 * @param array<string,mixed> $data   Connection.
	 * @param string              $detail Technical detail.
	 * @return WP_Error
	 */
	private static function unreachable( array $data, $detail ) {
		return new WP_Error(
			'vefbr_sftp_network',
			sprintf(
				/* translators: 1: server, 2: port, 3: technical detail */
				__( 'The server %1$s did not answer on port %2$d. Check the name and the port, and that the server accepts connections from this site. %3$s', 'vefbackuprestore' ),
				(string) ( $data['host'] ?? '' ),
				(int) ( $data['port'] ?? 22 ),
				'' === $detail ? '' : '(' . $detail . ')'
			)
		);
	}

	/**
	 * The open connection, logged in. The server must present the confirmed key before any credential is sent.
	 *
	 * @return SFTP|WP_Error
	 */
	public static function session() {
		if ( null !== self::$session && self::$session->isConnected() ) {
			return self::$session;
		}

		self::$session = null;

		if ( ! self::is_configured() ) {
			return new WP_Error( 'vefbr_sftp_config', __( 'Save the server, the user name and the password or the key first.', 'vefbackuprestore' ) );
		}

		if ( ! self::is_pinned() ) {
			return new WP_Error( 'vefbr_sftp_unpinned', __( 'The identity of the server is not confirmed yet. Use "Check the server" on the Online storage screen.', 'vefbackuprestore' ) );
		}

		$lib = self::library();

		if ( is_wp_error( $lib ) ) {
			return $lib;
		}

		$data = self::data();

		try {
			$sftp = new SFTP( (string) $data['host'], (int) $data['port'], 15 );
			$key  = $sftp->getServerPublicHostKey();

			if ( ! is_string( $key ) ) {
				return self::unreachable( $data, '' );
			}

			if ( ! self::matches( (string) $data['fingerprint'], $key ) ) {
				$sftp->disconnect();

				return new WP_Error( 'vefbr_sftp_hostkey', __( 'The server does not present the key you confirmed: its identity has changed, or this is not your server. Nothing was sent. If you changed the server on purpose, use "Forget the fingerprint" and confirm the new one.', 'vefbackuprestore' ) );
			}

			$credential = 'key' === $data['auth'] ? self::load_key( self::secret( 'key' ), self::secret( 'passphrase' ) ) : self::secret( 'pass' );

			if ( is_wp_error( $credential ) ) {
				return $credential;
			}

			if ( ! $sftp->login( (string) $data['user'], $credential ) ) {
				$sftp->disconnect();

				return new WP_Error( 'vefbr_sftp_login', __( 'The server refused the user name, the password or the key.', 'vefbackuprestore' ) );
			}

			$sftp->setTimeout( 60 );
		} catch ( Throwable $e ) {
			return self::unreachable( $data, $e->getMessage() );
		}

		self::$session = $sftp;

		return $sftp;
	}

	/**
	 * The path of a file or folder on the server, inside the folder of the backups.
	 *
	 * @param string $relative Path inside the folder.
	 * @return string
	 */
	public static function remote_path( $relative ) {
		$data = self::data();
		$base = (string) ( $data['path'] ?? '' );
		$rel  = trim( (string) $relative, '/' );

		if ( '' === $base ) {
			return '' === $rel ? '.' : $rel;
		}

		return '/' === $base ? '/' . $rel : $base . ( '' === $rel ? '' : '/' . $rel );
	}

	/**
	 * Creates the folder of the backups (and its parents) when it does not exist yet.
	 *
	 * @param SFTP $sftp Connection.
	 * @return true|WP_Error
	 */
	public static function ensure_base( SFTP $sftp ) {
		$base = self::remote_path( '' );

		if ( $sftp->is_dir( $base ) ) {
			return true;
		}

		if ( ! $sftp->mkdir( $base, -1, true ) ) {
			return new WP_Error( 'vefbr_sftp_base', __( 'The folder cannot be created on the server. Check the path and that the account may write there.', 'vefbackuprestore' ) );
		}

		return true;
	}

	/**
	 * Checks the connection: login, folder, and that a folder and a file can be created, read back and deleted.
	 *
	 * @return true|WP_Error
	 */
	public static function test() {
		$sftp = self::session();

		if ( is_wp_error( $sftp ) ) {
			return $sftp;
		}

		try {
			$base = self::ensure_base( $sftp );

			if ( is_wp_error( $base ) ) {
				return $base;
			}

			$folder = self::remote_path( 'vefbr-test-' . strtolower( wp_generate_password( 6, false ) ) );
			$sample = 'VEFbackupRestore ' . wp_generate_password( 12, false );
			$error  = null;

			if ( ! $sftp->mkdir( $folder ) ) {
				return new WP_Error( 'vefbr_sftp_write', __( 'The server does not let this account create a folder there.', 'vefbackuprestore' ) );
			}

			if ( ! $sftp->put( $folder . '/test.txt', $sample ) ) {
				$error = new WP_Error( 'vefbr_sftp_write', __( 'The server does not let this account write a file there.', 'vefbackuprestore' ) );
			} elseif ( $sftp->get( $folder . '/test.txt' ) !== $sample ) {
				$error = new WP_Error( 'vefbr_sftp_read', __( 'The server accepted the test file but did not give back the same content.', 'vefbackuprestore' ) );
			}

			$sftp->delete( $folder, true );

			return $error ?? true;
		} catch ( Throwable $e ) {
			self::reset();

			return self::unreachable( self::data(), $e->getMessage() );
		}
	}
}
