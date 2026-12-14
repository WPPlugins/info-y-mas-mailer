<?php
/**
 * Settings import from other SMTP plugins (their options and constants).
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Settings import from other SMTP plugins (their options and constants).
 */
class IYM_Mailer_Importer {

	/**
	 * Supported import sources (slug => plugin name).
	 */
	const SOURCES = array(
		'wp-mail-smtp' => 'WP Mail SMTP',
		'fluent-smtp'  => 'FluentSMTP',
		'easy-wp-smtp' => 'Easy WP SMTP',
		'post-smtp'    => 'Post SMTP',
		'gosmtp'       => 'GoSMTP',
		'smtp-mailer'  => 'SMTP Mailer',
	);

	/**
	 * SMTP plugins that conflict if they stay active.
	 */
	const CONFLICTS = array(
		'wp-mail-smtp/wp_mail_smtp.php'     => 'WP Mail SMTP',
		'wp-mail-smtp-pro/wp_mail_smtp.php' => 'WP Mail SMTP Pro',
		'fluent-smtp/fluent-smtp.php'       => 'FluentSMTP',
		'post-smtp/postman-smtp.php'        => 'Post SMTP',
		'easy-wp-smtp/easy-wp-smtp.php'     => 'Easy WP SMTP',
		'gmail-smtp/main.php'               => 'Gmail SMTP',
		'wp-smtp/wp-smtp.php'               => 'WP SMTP',
		'smtp-mailer/main.php'              => 'SMTP Mailer',
		'gosmtp/gosmtp.php'                 => 'GoSMTP',
	);

	/**
	 * Renvoie les autres plugins SMTP actifs.
	 *
	 * @return mixed Valeur renvoyée.
	 */
	public static function active_conflicts() {
		$active = (array) get_option( 'active_plugins', array() );
		$out    = array();
		foreach ( self::CONFLICTS as $file => $name ) {
			if ( in_array( $file, $active, true ) ) {
				$out[ $file ] = $name;
			}
		}
		return $out;
	}

	/**
	 * Sources dont des réglages existent (même si le plugin est désactivé).
	 *
	 * @return array slug => nom.
	 */
	public static function detected() {
		return array_filter( self::SOURCES, array( __CLASS__, 'available' ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Indique si une configuration importable existe.
	 *
	 * @param string $source Slug de la source.
	 * @return bool true en cas de réussite, false sinon.
	 */
	public static function available( $source = 'wp-mail-smtp' ) {
		return null !== self::options( $source );
	}

	/**
	 * Options enregistrées par une source.
	 *
	 * @param string $source Slug de la source.
	 * @return array|null null s'il n'y a rien à importer.
	 */
	private static function options( $source ) {
		switch ( $source ) {
			case 'wp-mail-smtp':
				$o     = get_option( 'wp_mail_smtp' );
				$found = is_array( $o ) && ! empty( $o['mail'] );
				break;
			case 'fluent-smtp':
				$o     = get_option( 'fluentmail-settings' );
				$found = is_array( $o ) && self::fluent_connection( $o );
				break;
			case 'easy-wp-smtp':
				// 2.x wins: it keeps the 1.x option after its migration.
				$o     = get_option( 'easy_wp_smtp' );
				$found = (bool) self::sub( $o, 'mail' );
				if ( ! $found ) {
					$o     = get_option( 'swpsmtp_options' );
					$found = (bool) self::sub( $o, 'smtp_settings' );
				}
				break;
			case 'post-smtp':
				$o     = get_option( 'postman_options' );
				$found = is_array( $o ) && ( ! empty( $o['hostname'] ) || ! empty( $o['sender_email'] ) || ! empty( $o['transport_type'] ) );
				break;
			case 'gosmtp':
				$o     = get_option( 'gosmtp_options' );
				$found = (bool) self::sub( self::sub( $o, 'mailer' ), 0 );
				break;
			case 'smtp-mailer':
				$o     = get_option( 'smtp_mailer_options' );
				$found = is_array( $o ) && ! empty( $o['smtp_host'] );
				break;
			default:
				return null;
		}
		return $found ? $o : null;
	}

	/**
	 * Valeur texte d'un tableau lu en base ('' si absente ou non scalaire).
	 *
	 * @param mixed      $data Tableau attendu.
	 * @param string|int $key Clé.
	 * @return string Chaîne de caractères.
	 */
	private static function str( $data, $key ) {
		return is_array( $data ) && isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ? (string) $data[ $key ] : '';
	}

	/**
	 * Sous-tableau d'un tableau lu en base (vide si absent ou d'un autre type).
	 *
	 * @param mixed      $data Tableau attendu.
	 * @param string|int $key Clé.
	 * @return array Sous-tableau.
	 */
	private static function sub( $data, $key ) {
		return is_array( $data ) && isset( $data[ $key ] ) && is_array( $data[ $key ] ) ? $data[ $key ] : array();
	}

	/**
	 * Option texte ('' si absente ou d'un autre type).
	 *
	 * @param string $name Nom de l'option.
	 * @return string Chaîne de caractères.
	 */
	private static function text_option( $name ) {
		$value = get_option( $name, '' );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * WP Mail SMTP value, taking its WPMS_* constants into account.
	 *
	 * @param array  $o Paramètre $o.
	 * @param mixed  $group Paramètre $group.
	 * @param string $key Clé (texte).
	 * @param string $constant Paramètre $constant.
	 * @return bool true en cas de réussite, false sinon.
	 */
	private static function val( array $o, $group, $key, $constant = '' ) {
		if ( $constant && defined( $constant ) ) {
			return constant( $constant );
		}
		return isset( $o[ $group ][ $key ] ) ? $o[ $group ][ $key ] : '';
	}

	/**
	 * Decrypts a WP Mail SMTP secret (libsodium + `wp_mail_smtp_mail_key` key).
	 *
	 * @param mixed $value Valeur.
	 * @return mixed Valeur renvoyée.
	 */
	private static function decrypt_wpms( $value ) {
		$value = (string) $value;
		if ( '' === $value ) {
			return '';
		}
		if ( class_exists( '\WPMailSMTP\Helpers\Crypto' ) && method_exists( '\WPMailSMTP\Helpers\Crypto', 'decrypt' ) ) {
			return (string) \WPMailSMTP\Helpers\Crypto::decrypt( $value );
		}
		// Same as WPMailSMTP\Helpers\Crypto: the constant is the raw key; the option is base64.
		if ( defined( 'WPMS_CRYPTO_KEY' ) ) {
			$key = (string) WPMS_CRYPTO_KEY;
		} else {
			$opt = self::text_option( 'wp_mail_smtp_mail_key' );
			$key = $opt ? base64_decode( $opt ) : false; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		}
		$plain = self::sodium_open( $value, $key );
		if ( false !== $plain ) {
			return $plain;
		}
		// Old versions stored the password unencrypted.
		return ( false === base64_decode( $value, true ) ) ? $value : ''; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	}

	/**
	 * Opens a base64( nonce + secretbox ) value (WP Mail SMTP and Easy WP SMTP).
	 *
	 * @param string       $value Valeur chiffrée.
	 * @param string|false $key Clé brute.
	 * @return string|false false en cas d'échec.
	 */
	private static function sodium_open( $value, $key ) {
		$raw = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- décodage d'un secret chiffré importé.
		if ( ! $key || SODIUM_CRYPTO_SECRETBOX_KEYBYTES !== strlen( $key ) || false === $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ) {
			return false;
		}
		return sodium_crypto_secretbox_open(
			substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ),
			$key
		);
	}

	/**
	 * Reads WP Mail SMTP.
	 *
	 * @param array $o Options.
	 * @return array Données communes (voir import()).
	 */
	private static function read_wp_mail_smtp( array $o ) {
		$text = static function ( $value ) {
			return is_scalar( $value ) ? (string) $value : '';
		};

		$method = $text( self::val( $o, 'mail', 'mailer', 'WPMS_MAILER' ) );
		$map    = array(
			'smtp'  => 'smtp',
			'gmail' => 'gmail',
			'mail'  => 'default',
		);
		$data   = array(
			'method'     => $method,
			'mailer'     => isset( $map[ $method ] ) ? $map[ $method ] : '',
			'from_email' => $text( self::val( $o, 'mail', 'from_email', 'WPMS_MAIL_FROM' ) ),
			'from_name'  => $text( self::val( $o, 'mail', 'from_name', 'WPMS_MAIL_FROM_NAME' ) ),
			'force_from' => self::val( $o, 'mail', 'from_email_force', 'WPMS_MAIL_FROM_FORCE' ),
			'smtp'       => array(
				'host'       => $text( self::val( $o, 'smtp', 'host', 'WPMS_SMTP_HOST' ) ),
				'port'       => $text( self::val( $o, 'smtp', 'port', 'WPMS_SMTP_PORT' ) ),
				'encryption' => $text( self::val( $o, 'smtp', 'encryption', 'WPMS_SSL' ) ),
				'auth'       => self::val( $o, 'smtp', 'auth', 'WPMS_SMTP_AUTH' ),
				'user'       => $text( self::val( $o, 'smtp', 'user', 'WPMS_SMTP_USER' ) ),
				'pass'       => defined( 'WPMS_SMTP_PASS' ) ? (string) WPMS_SMTP_PASS : self::decrypt_wpms( self::str( self::sub( $o, 'smtp' ), 'pass' ) ),
			),
		);

		$client_id = $text( self::val( $o, 'gmail', 'client_id', 'WPMS_GMAIL_CLIENT_ID' ) );
		// Without a client ID (one-click setup), import() still has to warn.
		if ( '' !== $client_id || 'gmail' === $method ) {
			$gmail         = self::sub( $o, 'gmail' );
			$data['gmail'] = array(
				'client_id'     => $client_id,
				'client_secret' => $text( self::val( $o, 'gmail', 'client_secret', 'WPMS_GMAIL_CLIENT_SECRET' ) ),
				'refresh_token' => isset( $gmail['refresh_token'] ) && is_string( $gmail['refresh_token'] ) ? $gmail['refresh_token'] : '',
				'email'         => self::str( self::sub( $gmail, 'user_details' ), 'email' ),
			);
		}
		return $data;
	}

	/**
	 * Main FluentSMTP connection (provider settings).
	 *
	 * @param array $o Options.
	 * @return array Provider settings, vide s'il n'y en a pas.
	 */
	private static function fluent_connection( array $o ) {
		$connections = self::sub( $o, 'connections' );
		$key         = self::str( self::sub( $o, 'misc' ), 'default_connection' );
		if ( ! isset( $connections[ $key ] ) ) {
			$key = key( $connections );
		}
		return self::sub( self::sub( $connections, $key ), 'provider_settings' );
	}

	/**
	 * Reads a FluentSMTP secret, decrypting it only if this field is stored encrypted.
	 *
	 * @param array  $o Options.
	 * @param array  $ps Provider settings.
	 * @param string $field Champ.
	 * @param int    $since Version de chiffrement qui a introduit ce champ.
	 * @return string '' si absent ou illisible.
	 */
	private static function fluent_secret( array $o, array $ps, $field, $since ) {
		$value   = self::str( $ps, $field );
		$version = isset( $o['encrypt_version'] ) ? (int) self::str( $o, 'encrypt_version' ) : 1;
		if ( '' === $value || empty( $o['use_encrypt'] ) || 'yes' === self::str( $ps, 'disable_encryption' ) || $version < $since ) {
			return $value;
		}
		$raw = base64_decode( $value, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- décodage d'un secret chiffré importé.
		if ( ! function_exists( 'openssl_decrypt' ) || false === $raw || strlen( $raw ) <= 16 ) {
			return '';
		}
		// Same key and salt as fluentMailEncryptDecrypt(): the fallback strings are FluentSMTP's own, used only to decrypt its data.
		if ( defined( 'FLUENTMAIL_ENCRYPT_KEY' ) ) {
			$key = (string) FLUENTMAIL_ENCRYPT_KEY;
		} else {
			$key = ( defined( 'LOGGED_IN_KEY' ) && '' !== LOGGED_IN_KEY ) ? LOGGED_IN_KEY : 'this-is-a-fallback-key-but-not-secure';
		}
		if ( defined( 'FLUENTMAIL_ENCRYPT_SALT' ) ) {
			$salt = (string) FLUENTMAIL_ENCRYPT_SALT;
		} else {
			$salt = ( defined( 'LOGGED_IN_SALT' ) && '' !== LOGGED_IN_SALT ) ? LOGGED_IN_SALT : 'this-is-a-fallback-salt-but-not-secure';
		}
		$plain = openssl_decrypt( substr( $raw, 16 ), 'aes-256-ctr', $key, 0, substr( $raw, 0, 16 ) );
		if ( ! $plain || substr( $plain, -strlen( $salt ) ) !== $salt ) {
			return '';
		}
		return (string) substr( $plain, 0, -strlen( $salt ) );
	}

	/**
	 * Reads FluentSMTP (main connection).
	 *
	 * @param array $o Options.
	 * @return array Données communes (voir import()).
	 */
	private static function read_fluent_smtp( array $o ) {
		$ps        = self::fluent_connection( $o );
		$provider  = self::str( $ps, 'provider' );
		$map       = array(
			'smtp'    => 'smtp',
			'gmail'   => 'gmail',
			'default' => 'default',
		);
		$data      = array(
			'method'     => $provider,
			'mailer'     => isset( $map[ $provider ] ) ? $map[ $provider ] : '',
			'from_email' => self::str( $ps, 'sender_email' ),
			'from_name'  => wp_specialchars_decode( self::str( $ps, 'sender_name' ), ENT_QUOTES ),
			'force_from' => 'no' !== self::str( $ps, 'force_from_email' ),
			'others'     => count( self::sub( $o, 'connections' ) ) > 1,
		);
		$wp_config = 'wp_config' === self::str( $ps, 'key_store' );

		if ( 'smtp' === $provider ) {
			if ( $wp_config ) {
				// The constants only apply to the server they were set for.
				$bound = ( ! defined( 'FLUENTMAIL_SMTP_HOST' ) || strtolower( trim( self::str( $ps, 'host' ) ) ) === strtolower( trim( (string) FLUENTMAIL_SMTP_HOST ) ) )
					&& ( ! defined( 'FLUENTMAIL_SMTP_PORT' ) || trim( self::str( $ps, 'port' ) ) === trim( (string) FLUENTMAIL_SMTP_PORT ) );
				$user  = $bound && defined( 'FLUENTMAIL_SMTP_USERNAME' ) ? (string) FLUENTMAIL_SMTP_USERNAME : '';
				$pass  = $bound && defined( 'FLUENTMAIL_SMTP_PASSWORD' ) ? (string) FLUENTMAIL_SMTP_PASSWORD : '';
			} else {
				$user = self::str( $ps, 'username' );
				$pass = self::fluent_secret( $o, $ps, 'password', 1 );
			}
			$data['smtp'] = array(
				'host'       => self::str( $ps, 'host' ),
				'port'       => self::str( $ps, 'port' ),
				'encryption' => strtolower( trim( self::str( $ps, 'encryption' ) ) ),
				'auth'       => 'yes' === self::str( $ps, 'auth' ),
				'user'       => $user,
				'pass'       => $pass,
			);
		} elseif ( 'gmail' === $provider ) {
			if ( $wp_config ) {
				$client_id = defined( 'FLUENTMAIL_GMAIL_CLIENT_ID' ) ? (string) FLUENTMAIL_GMAIL_CLIENT_ID : '';
				$secret    = defined( 'FLUENTMAIL_GMAIL_CLIENT_SECRET' ) ? (string) FLUENTMAIL_GMAIL_CLIENT_SECRET : '';
			} else {
				$client_id = self::str( $ps, 'client_id' );
				$secret    = self::fluent_secret( $o, $ps, 'client_secret', 1 );
			}
			$data['gmail'] = array(
				'client_id'     => $client_id,
				'client_secret' => $secret,
				'refresh_token' => self::fluent_secret( $o, $ps, 'refresh_token', 2 ),
				'email'         => '',
			);
		}
		return $data;
	}

	/**
	 * Easy WP SMTP 2.x value: its constant if it applies, otherwise the stored value without slashes.
	 *
	 * @param array  $o Options.
	 * @param string $group Groupe.
	 * @param string $key Clé (texte).
	 * @param string $constant Nom de la constante, sans le préfixe EASY_WP_SMTP_.
	 * @return mixed Valeur.
	 */
	private static function easy_val( array $o, $group, $key, $constant ) {
		$constant = 'EASY_WP_SMTP_' . $constant;
		if ( defined( 'EASY_WP_SMTP_ON' ) && true === EASY_WP_SMTP_ON && defined( $constant ) ) {
			$value = constant( $constant );
			// Same conditions as is_const_defined() in Easy WP SMTP.
			if ( 'from_email_force' === $key ) {
				$applies = 'true' === $value || true === $value;
			} else {
				$applies = $value || in_array( $key, array( 'encryption', 'auth' ), true );
			}
			if ( $applies ) {
				return $value;
			}
		}
		$stored = self::str( self::sub( $o, $group ), $key );
		if ( 'pass' === $key && '' !== $stored ) {
			if ( defined( 'EASY_WP_SMTP_CRYPTO_KEY' ) ) {
				$crypto_key = (string) EASY_WP_SMTP_CRYPTO_KEY;
			} else {
				$crypto_key = base64_decode( self::text_option( 'easy_wp_smtp_mail_key' ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			}
			$stored = (string) self::sodium_open( $stored, $crypto_key );
		}
		return stripslashes( $stored );
	}

	/**
	 * Reads Easy WP SMTP (2.x, or 1.x if there is no 2.x configuration).
	 *
	 * @param array $o Options.
	 * @return array Données communes (voir import()).
	 */
	private static function read_easy_wp_smtp( array $o ) {
		if ( ! isset( $o['mail'] ) ) {
			$smtp = self::sub( $o, 'smtp_settings' );
			return array(
				'method'     => 'smtp',
				'mailer'     => 'smtp',
				'from_email' => self::str( $o, 'from_email_field' ),
				'from_name'  => self::str( $o, 'from_name_field' ),
				'force_from' => true,
				'smtp'       => array(
					'host'       => self::str( $smtp, 'host' ),
					'port'       => self::str( $smtp, 'port' ),
					'encryption' => self::str( $smtp, 'type_encryption' ),
					'auth'       => 'yes' === self::str( $smtp, 'autentication' ),
					'user'       => self::str( $smtp, 'username' ),
					'pass'       => self::easy_legacy_password( self::str( $smtp, 'password' ) ),
				),
			);
		}

		$method = (string) self::easy_val( $o, 'mail', 'mailer', 'MAILER' );
		$method = '' === $method ? 'mail' : $method;
		$map    = array(
			'smtp' => 'smtp',
			'mail' => 'default',
		);
		return array(
			'method'     => $method,
			'mailer'     => isset( $map[ $method ] ) ? $map[ $method ] : '',
			'from_email' => (string) self::easy_val( $o, 'mail', 'from_email', 'MAIL_FROM' ),
			'from_name'  => (string) self::easy_val( $o, 'mail', 'from_name', 'MAIL_FROM_NAME' ),
			'force_from' => self::easy_val( $o, 'mail', 'from_email_force', 'MAIL_FROM_FORCE' ),
			'smtp'       => array(
				'host'       => (string) self::easy_val( $o, 'smtp', 'host', 'SMTP_HOST' ),
				'port'       => (string) self::easy_val( $o, 'smtp', 'port', 'SMTP_PORT' ),
				'encryption' => (string) self::easy_val( $o, 'smtp', 'encryption', 'SSL' ),
				'auth'       => self::easy_val( $o, 'smtp', 'auth', 'SMTP_AUTH' ),
				'user'       => (string) self::easy_val( $o, 'smtp', 'user', 'SMTP_USER' ),
				'pass'       => (string) self::easy_val( $o, 'smtp', 'pass', 'SMTP_PASS' ),
			),
		);
	}

	/**
	 * Easy WP SMTP 1.x password, read as its get_password() does.
	 *
	 * @param string $value Valeur enregistrée.
	 * @return string '' si absent ou illisible.
	 */
	private static function easy_legacy_password( $value ) {
		if ( '' === $value ) {
			return '';
		}
		// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions -- formats de stockage d'Easy WP SMTP 1.x.
		if ( get_option( 'swpsmtp_pass_encrypted' ) ) {
			$key = self::text_option( 'swpsmtp_enc_key' );
			$raw = base64_decode( $value, true );
			if ( ! function_exists( 'openssl_decrypt' ) || '' === $key || false === $raw || strlen( $raw ) <= 16 ) {
				return '';
			}
			// Like Easy WP SMTP, no stripslashes() on this path.
			$plain = (string) openssl_decrypt( substr( $raw, 16 ), 'aes-256-ctr', hash( 'sha256', $key, true ), OPENSSL_RAW_DATA, substr( $raw, 0, 16 ) );
			// No integrity check in this format: a wrong key gives random bytes.
			return 1 === preg_match( '/^[^\x00-\x1F\x7F]*$/Du', $plain ) ? $plain : '';
		}
		$decoded = (string) base64_decode( $value );
		$encoded = base64_encode( $decoded ) === $value && 1 === preg_match( '//u', $decoded );
		// phpcs:enable
		return stripslashes( $encoded ? $decoded : $value );
	}

	/**
	 * Reads Post SMTP.
	 *
	 * @param array $o Options.
	 * @return array Données communes (voir import()).
	 */
	private static function read_post_smtp( array $o ) {
		$method = self::str( $o, 'transport_type' );
		$method = '' === $method ? 'smtp' : $method;
		$map    = array(
			'smtp'      => 'smtp',
			'default'   => 'default',
			'gmail_api' => 'gmail',
		);
		$data   = array(
			'method'     => $method,
			'mailer'     => isset( $map[ $method ] ) ? $map[ $method ] : '',
			'from_email' => self::str( $o, 'sender_email' ),
			'from_name'  => self::str( $o, 'sender_name' ),
			'force_from' => ! empty( $o['prevent_sender_email_override'] ),
			'others'     => 'yes' === self::str( $o, 'fallback_smtp_enabled' ),
		);

		if ( 'smtp' === $method ) {
			$auth  = self::str( $o, 'auth_type' );
			$oauth = 'oauth2' === $auth;
			if ( defined( 'POST_SMTP_AUTH_PASSWORD' ) ) {
				$pass = (string) POST_SMTP_AUTH_PASSWORD;
			} else {
				$stored  = self::str( $o, 'basic_auth_password' );
				$decoded = base64_decode( $stored, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
				$pass    = false === $decoded ? $stored : $decoded;
			}
			$data['smtp'] = array(
				'host'       => self::str( $o, 'hostname' ),
				'port'       => self::str( $o, 'port' ),
				'encryption' => self::str( $o, 'enc_type' ),
				'auth'       => in_array( $auth, array( 'plain', 'login', 'crammd5', 'oauth2' ), true ),
				'user'       => defined( 'POST_SMTP_AUTH_USERNAME' ) ? (string) POST_SMTP_AUTH_USERNAME : self::str( $o, 'basic_auth_username' ),
				'pass'       => $oauth ? '' : $pass,
				'oauth'      => $oauth,
			);
		} elseif ( 'gmail_api' === $method ) {
			$client_id     = self::str( $o, 'oauth_client_id' );
			$token         = get_option( 'postman_auth_token' );
			$vendor        = self::str( $token, 'vendor_name' );
			$data['gmail'] = array(
				'client_id'     => $client_id,
				'client_secret' => self::str( $o, 'oauth_client_secret' ),
				'refresh_token' => '' === $vendor || 'google' === $vendor ? self::str( $token, 'refresh_token' ) : '',
				'email'         => '',
			);
		}
		return $data;
	}

	/**
	 * Reads GoSMTP (main connection).
	 *
	 * @param array $o Options.
	 * @return array Données communes (voir import()).
	 */
	private static function read_gosmtp( array $o ) {
		$main   = self::sub( self::sub( $o, 'mailer' ), 0 );
		$method = self::str( $main, 'mail_type' );
		$map    = array(
			'smtp' => 'smtp',
			'mail' => 'default',
		);
		$data   = array(
			'method'     => $method,
			'mailer'     => isset( $map[ $method ] ) ? $map[ $method ] : '',
			'from_email' => self::str( $o, 'from_email' ),
			'from_name'  => self::str( $o, 'from_name' ),
			'force_from' => ! empty( $o['force_from_email'] ),
			'others'     => count( self::sub( $o, 'mailer' ) ) > 1,
		);
		if ( 'smtp' === $method ) {
			$data['smtp'] = array(
				'host'       => self::str( $main, 'smtp_host' ),
				'port'       => self::str( $main, 'smtp_port' ),
				'encryption' => self::str( $main, 'encryption' ),
				'auth'       => 'Yes' === self::str( $main, 'smtp_auth' ),
				'user'       => self::str( $main, 'smtp_username' ),
				'pass'       => self::str( $main, 'smtp_password' ),
			);
		}
		return $data;
	}

	/**
	 * Reads SMTP Mailer.
	 *
	 * @param array $o Options.
	 * @return array Données communes (voir import()).
	 */
	private static function read_smtp_mailer( array $o ) {
		return array(
			'method'     => 'smtp',
			'mailer'     => 'smtp',
			'from_email' => self::str( $o, 'from_email' ),
			'from_name'  => self::str( $o, 'from_name' ),
			'force_from' => ! empty( $o['force_from_email'] ) || ! empty( $o['force_from_address'] ),
			'smtp'       => array(
				'host'       => self::str( $o, 'smtp_host' ),
				'port'       => self::str( $o, 'smtp_port' ),
				'encryption' => self::str( $o, 'type_of_encryption' ),
				'auth'       => 'true' === self::str( $o, 'smtp_auth' ),
				'user'       => self::str( $o, 'smtp_username' ),
				'pass'       => (string) base64_decode( self::str( $o, 'smtp_password' ), true ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
			),
		);
	}

	/**
	 * Imports the settings.
	 *
	 * @param string $source Slug de la source (voir SOURCES).
	 * @return array|WP_Error imported (imported keys), warnings.
	 */
	public static function import( $source = 'wp-mail-smtp' ) {
		if ( ! isset( self::SOURCES[ $source ] ) ) {
			return new WP_Error( 'iym_unknown_source', __( 'Unknown import source.', 'info-y-mas-mailer' ) );
		}
		$source_name = self::SOURCES[ $source ];
		$o           = self::options( $source );
		if ( null === $o ) {
			/* translators: %s: name of an SMTP plugin. */
			return new WP_Error( 'iym_nothing', sprintf( __( 'No %s settings were found on this site.', 'info-y-mas-mailer' ), $source_name ) );
		}
		$data = call_user_func( array( __CLASS__, 'read_' . str_replace( '-', '_', $source ) ), $o );

		$warnings = array();
		$c        = array();

		if ( '' !== $data['mailer'] ) {
			$c['mailer'] = $data['mailer'];
		} else {
			/* translators: 1: name of an SMTP plugin, 2: name of its sending method. */
			$warnings[] = sprintf( __( 'The %1$s method "%2$s" is not supported by this plugin: check the sending method.', 'info-y-mas-mailer' ), $source_name, sanitize_text_field( $data['method'] ) );
		}
		if ( ! empty( $data['others'] ) ) {
			/* translators: %s: name of an SMTP plugin. */
			$warnings[] = sprintf( __( 'Only the main connection of %s was imported, not its other or backup connections.', 'info-y-mas-mailer' ), $source_name );
		}

		$from = sanitize_email( $data['from_email'] );
		if ( $from ) {
			$c['from_email'] = $from;
		}
		if ( '' !== $data['from_name'] ) {
			$c['from_name'] = sanitize_text_field( $data['from_name'] );
		}
		$c['force_from'] = $data['force_from'] ? 1 : 0;

		if ( ! empty( $data['smtp'] ) && '' !== $data['smtp']['host'] ) {
			$smtp             = $data['smtp'];
			$c['smtp_host']   = sanitize_text_field( $smtp['host'] );
			$port             = (int) $smtp['port'];
			$c['smtp_port']   = $port ? $port : 587;
			$c['smtp_secure'] = in_array( $smtp['encryption'], array( 'ssl', 'tls' ), true ) ? $smtp['encryption'] : 'none';
			$c['smtp_auth']   = $smtp['auth'] ? 1 : 0;
			$c['smtp_user']   = sanitize_text_field( $smtp['user'] );
			// Always written: the previous password must never be sent to the new server.
			$c['smtp_pass'] = $smtp['pass'];
			if ( ! empty( $smtp['oauth'] ) ) {
				$warnings[] = __( 'SMTP with OAuth2 is not supported.', 'info-y-mas-mailer' );
			} elseif ( '' === $smtp['pass'] && $c['smtp_auth'] ) {
				$warnings[] = __( 'The SMTP password could not be read: enter it manually.', 'info-y-mas-mailer' );
			}
		}

		if ( isset( $data['gmail'] ) ) {
			$gmail     = $data['gmail'];
			$client_id = sanitize_text_field( $gmail['client_id'] );
			if ( '' === $client_id ) {
				$warnings[] = __( 'Gmail: no OAuth client was found (a one-click connection cannot be imported). Create your own OAuth client in Google Cloud Console and click "Connect with Google".', 'info-y-mas-mailer' );
			} else {
				// A previous secret or token must never be sent along with another OAuth client.
				$changed               = (string) IYM_Mailer_Settings::get( 'google_client_id' ) !== $client_id;
				$c['google_client_id'] = $client_id;
				if ( '' !== $gmail['client_secret'] ) {
					$c['google_client_secret'] = $gmail['client_secret'];
				} elseif ( $changed ) {
					$c['google_client_secret'] = '';
					$warnings[]                = __( 'The Google client secret could not be read: enter it manually.', 'info-y-mas-mailer' );
				}
				if ( '' !== $gmail['refresh_token'] ) {
					$c['google_refresh_token'] = $gmail['refresh_token'];
					$c['google_email']         = sanitize_email( $gmail['email'] );
					$warnings[]                = __( 'Gmail: the existing connection was imported. If the test fails, add this plugin\'s redirect URI in Google Cloud Console and click "Connect with Google".', 'info-y-mas-mailer' );
				} else {
					if ( $changed ) {
						$c['google_refresh_token'] = '';
						$c['google_email']         = '';
					}
					$warnings[] = __( 'Gmail: add this plugin\'s redirect URI in Google Cloud Console and click "Connect with Google".', 'info-y-mas-mailer' );
				}
			}
		}

		delete_transient( 'iym_mailer_gmail_access_token' );
		IYM_Mailer_Settings::update( $c );

		$secret_keys = array( 'smtp_pass', 'google_client_secret', 'google_refresh_token' );
		return array(
			'imported' => array_values(
				array_map(
					static function ( $k ) use ( $secret_keys ) {
						/* translators: %s: setting key. */
						return in_array( $k, $secret_keys, true ) ? sprintf( __( '%s (encrypted)', 'info-y-mas-mailer' ), $k ) : $k;
					},
					array_keys( $c )
				)
			),
			'warnings' => $warnings,
		);
	}
}
