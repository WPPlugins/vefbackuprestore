<?php
/**
 * Encrypts the few secrets the plugin must keep (Google client secret and tokens).
 *
 * Authenticated encryption (libsodium secretbox) with a random key that belongs to this plugin. The key is kept
 * apart from the rows that hold the secrets, and it is never part of a backup, so a backup does not reveal them.
 * The plugin does not read the keys and salts of WordPress. If the key is lost, the secrets can no longer be
 * read and the webmaster simply connects again.
 *
 * @package VEFbackupRestore
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class VEFBR_Crypto {

	/**
	 * Prefix of an encrypted value, to tell it from a clear one and leave room for another format.
	 */
	const PREFIX = 'v2:';

	/**
	 * Option that holds the key of this plugin.
	 */
	const OPTION = 'vefbr_crypto';

	/**
	 * Whether encryption is possible on this server.
	 *
	 * @return bool
	 */
	public static function available() {
		return function_exists( 'sodium_crypto_secretbox' ) && function_exists( 'random_bytes' );
	}

	/**
	 * Encrypts a value.
	 *
	 * @param string $plain Clear value.
	 * @return string Encrypted value, or an empty string when it cannot be encrypted.
	 */
	public static function encrypt( $plain ) {
		if ( ! self::available() || '' === (string) $plain ) {
			return '';
		}

		$nonce  = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = sodium_crypto_secretbox( (string) $plain, $nonce, self::key() );

		return self::PREFIX . base64_encode( $nonce . $cipher ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary-safe storage of ciphertext, not obfuscation.
	}

	/**
	 * Decrypts a value.
	 *
	 * @param string $stored Value produced by encrypt().
	 * @return string Clear value, or an empty string when it is missing or unreadable.
	 */
	public static function decrypt( $stored ) {
		if ( ! self::available() || ! is_string( $stored ) || 0 !== strpos( $stored, self::PREFIX ) ) {
			return '';
		}

		$raw = base64_decode( substr( $stored, strlen( self::PREFIX ) ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- reads ciphertext produced by encrypt().

		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}

		$nonce  = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$cipher = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain  = sodium_crypto_secretbox_open( $cipher, $nonce, self::key() );

		return false === $plain ? '' : $plain;
	}

	/**
	 * The 32-byte key, made once from random bytes.
	 *
	 * @return string
	 */
	private static function key() {
		$secret = get_site_option( self::OPTION, '' );

		if ( ! is_string( $secret ) || 1 !== preg_match( '/^[0-9a-f]{64}$/', $secret ) ) {
			if ( is_multisite() ) {
				add_site_option( self::OPTION, bin2hex( random_bytes( 32 ) ) );
			} else {
				add_option( self::OPTION, bin2hex( random_bytes( 32 ) ), '', false );
			}

			// Read it back: when two requests made a key at the same time, both use the one that was stored.
			$secret = (string) get_site_option( self::OPTION, '' );
		}

		return sodium_crypto_generichash( 'vefbr|' . $secret, '', SODIUM_CRYPTO_SECRETBOX_KEYBYTES );
	}
}
