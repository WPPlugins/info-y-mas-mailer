<?php
/**
 * Encryption of the secrets stored in the database (libsodium, key derived from the WordPress salts).
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Encryption of the secrets stored in the database (libsodium, key derived from the WordPress salts).
 * If the wp-config.php salts change, the secrets must be entered again.
 */
class IYM_Mailer_Crypto {

	/**
	 * Renvoie la clé de chiffrement.
	 *
	 * @return string Chaîne de caractères.
	 */
	private static function key() {
		return hash( 'sha256', wp_salt( 'auth' ) . 'iym-mailer', true );
	}

	/**
	 * Chiffre un texte.
	 *
	 * @param string $plain Texte en clair.
	 * @return string Chaîne de caractères.
	 */
	public static function encrypt( $plain ) {
		$plain = (string) $plain;
		if ( '' === $plain ) {
			return '';
		}
		$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		// base64 sert au transport d'un texte chiffré (libsodium), pas à masquer du code.
		return 'v1:' . base64_encode( $nonce . sodium_crypto_secretbox( $plain, $nonce, self::key() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- encodage de transport.
	}

	/**
	 * Déchiffre un texte.
	 *
	 * @param string $cipher Texte chiffré.
	 * @return mixed Valeur renvoyée.
	 */
	public static function decrypt( $cipher ) {
		$cipher = (string) $cipher;
		if ( '' === $cipher ) {
			return '';
		}
		if ( 0 !== strpos( $cipher, 'v1:' ) ) {
			return $cipher;
		}
		$raw = base64_decode( substr( $cipher, 3 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- décodage du texte chiffré, pas d'obfuscation.
		if ( false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return '';
		}
		$nonce = substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$ct    = substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
		$plain = sodium_crypto_secretbox_open( $ct, $nonce, self::key() );
		return false === $plain ? '' : $plain;
	}
}
