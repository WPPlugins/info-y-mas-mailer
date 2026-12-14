<?php
/**
 * Plugin settings: reading, validation and encryption of the secrets.
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plugin settings.
 *
 * Any key can be set in wp-config.php with an IYM_MAILER_<KEY> constant, e.g.:
 *   define( 'IYM_MAILER_SMTP_PASS', 'my-password' );
 */
class IYM_Mailer_Settings {

	/**
	 * Nom de l'option WordPress utilisée.
	 */
	const OPTION = 'iym_mailer_settings';

	/**
	 * Secret keys (stored encrypted and never displayed). Extendable by add-ons.
	 *
	 * @return mixed Valeur renvoyée.
	 */
	public static function secret_keys() {
		return (array) apply_filters( 'iym_mailer_secret_keys', array( 'smtp_pass', 'google_client_secret', 'google_refresh_token' ) );
	}

	/**
	 * Form checkboxes (unchecked = 0).
	 *
	 * @return mixed Valeur renvoyée.
	 */
	public static function boolean_keys() {
		return (array) apply_filters( 'iym_mailer_boolean_keys', array( 'force_from', 'smtp_auth', 'log_enabled', 'store_content', 'alert_email_enabled' ) );
	}

	/** Keys that can be changed through the API (abilities / MCP). Never the secrets. */
	public static function public_keys() {
		return (array) apply_filters(
			'iym_mailer_public_keys',
			array( 'mailer', 'from_email', 'from_name', 'force_from', 'smtp_host', 'smtp_port', 'smtp_secure', 'smtp_auth', 'smtp_user', 'log_enabled', 'log_retention', 'store_content', 'alert_email_enabled', 'alert_email_to' )
		);
	}

	/**
	 * Méthodes d'envoi reconnues.
	 */
	const MAILERS = array( 'smtp', 'gmail', 'default' );

	/**
	 * Vrai pendant l'enregistrement brut des réglages.
	 *
	 * @var bool
	 */
	private static $raw_save = false;

	/**
	 * Renvoie les réglages par défaut.
	 *
	 * @return mixed Valeur renvoyée.
	 */
	public static function defaults() {
		$d = array(
			// No connection until configured; a wp-config.php server alone selects SMTP.
			'mailer'               => defined( 'IYM_MAILER_SMTP_HOST' ) ? 'smtp' : 'default', // smtp | gmail | default.
			'from_email'           => '',
			'from_name'            => '',
			'force_from'           => 1,
			'smtp_host'            => '',
			'smtp_port'            => 587,
			'smtp_secure'          => 'tls', // tls | ssl | none.
			'smtp_auth'            => 1,
			'smtp_user'            => '',
			'smtp_pass'            => '',
			'google_client_id'     => '',
			'google_client_secret' => '',
			'google_refresh_token' => '',
			'google_email'         => '',
			'log_enabled'          => 1,
			'log_retention'        => 30,
			'store_content'        => 1,
			'alert_email_enabled'  => 0,
			'alert_email_to'       => '',
		);
		return (array) apply_filters( 'iym_mailer_settings_defaults', $d );
	}

	/**
	 * Stored values (secrets encrypted).
	 *
	 * @return bool true en cas de réussite, false sinon.
	 */
	public static function raw() {
		$o = get_option( self::OPTION, array() );
		return wp_parse_args( is_array( $o ) ? $o : array(), self::defaults() );
	}

	/**
	 * Effective value (the wp-config constant wins; secrets decrypted).
	 *
	 * @param string $key Clé (texte).
	 * @return bool true en cas de réussite, false sinon.
	 */
	public static function get( $key ) {
		$const = 'IYM_MAILER_' . strtoupper( $key );
		if ( defined( $const ) ) {
			return constant( $const );
		}
		$all = self::raw();
		$v   = isset( $all[ $key ] ) ? $all[ $key ] : '';
		return in_array( $key, self::secret_keys(), true ) ? IYM_Mailer_Crypto::decrypt( $v ) : $v;
	}

	/**
	 * Indique si un réglage est verrouillé.
	 *
	 * @param string $key Clé (texte).
	 * @return string Chaîne de caractères.
	 */
	public static function locked( $key ) {
		return defined( 'IYM_MAILER_' . strtoupper( $key ) );
	}

	/**
	 * Is this sending method configured?
	 *
	 * @param string $mailer Méthode d’envoi.
	 * @return string Chaîne de caractères.
	 */
	public static function mailer_ready( $mailer ) {
		if ( 'smtp' === $mailer ) {
			return '' !== trim( (string) self::get( 'smtp_host' ) );
		}
		if ( 'gmail' === $mailer ) {
			return '' !== (string) self::get( 'google_client_id' ) && '' !== (string) self::get( 'google_refresh_token' );
		}
		return 'default' === $mailer;
	}

	/**
	 * Effective backup connection ('' if none). Provided by the Pro add-on.
	 *
	 * @return string Chaîne de caractères.
	 */
	public static function backup() {
		return (string) apply_filters( 'iym_mailer_backup', '' );
	}

	/**
	 * Direct write (encrypts secrets, bypasses sanitize).
	 *
	 * @param array $changes Modifications à appliquer.
	 */
	public static function update( array $changes ) {
		$all = self::raw();
		foreach ( $changes as $k => $v ) {
			$all[ $k ] = ( in_array( $k, self::secret_keys(), true ) && '' !== $v ) ? IYM_Mailer_Crypto::encrypt( $v ) : $v;
		}
		self::$raw_save = true;
		update_option( self::OPTION, $all );
		self::$raw_save = false;
	}

	/**
	 * Partial, validated update (used by the API / MCP).
	 * Only accepts public keys. Returns the resulting public settings or WP_Error.
	 *
	 * @param array $changes Modifications à appliquer.
	 * @return mixed Valeur renvoyée.
	 */
	public static function update_public( array $changes ) {
		$unknown = array_diff( array_keys( $changes ), self::public_keys() );
		if ( $unknown ) {
			return new WP_Error( 'iym_bad_keys', sprintf( /* translators: %s: setting keys. */ __( 'Keys not allowed: %s', 'info-y-mas-mailer' ), implode( ', ', $unknown ) ) );
		}
		$old = self::raw();
		$new = self::normalize( array_merge( $old, $changes ), $old );
		// The saved password must never be sent to another server.
		if ( ! self::locked( 'smtp_host' ) && 0 !== strcasecmp( $new['smtp_host'], $old['smtp_host'] ) && ! array_key_exists( 'smtp_pass', $changes ) ) {
			if ( self::locked( 'smtp_pass' ) ) {
				return new WP_Error( 'iym_locked_pass', sprintf( /* translators: %s: setting keys. */ __( 'Keys not allowed: %s', 'info-y-mas-mailer' ), 'smtp_host (IYM_MAILER_SMTP_PASS)' ) );
			}
			$new['smtp_pass'] = '';
		}
		self::$raw_save = true;
		update_option( self::OPTION, $new );
		self::$raw_save = false;
		return self::public_view();
	}

	/**
	 * Visible settings without secrets (secrets are reported as set yes/no).
	 *
	 * @return mixed Valeur renvoyée.
	 */
	public static function public_view() {
		$out = array();
		foreach ( self::public_keys() as $k ) {
			$out[ $k ] = self::get( $k );
		}
		foreach ( self::boolean_keys() as $k ) {
			if ( array_key_exists( $k, $out ) ) {
				$out[ $k ] = (bool) $out[ $k ];
			}
		}
		$out['smtp_port']            = (int) $out['smtp_port'];
		$out['log_retention']        = (int) $out['log_retention'];
		$out['smtp_pass_set']        = '' !== (string) self::get( 'smtp_pass' );
		$out['google_client_id_set'] = '' !== (string) self::get( 'google_client_id' );
		$out['google_connected']     = '' !== (string) self::get( 'google_refresh_token' );
		$out['google_email']         = (string) self::get( 'google_email' );
		$out['locked_by_wp_config']  = array_values( array_filter( array_keys( self::defaults() ), array( __CLASS__, 'locked' ) ) );
		return $out;
	}

	/**
	 * Settings API callback (admin form).
	 *
	 * @param array $in Valeurs soumises.
	 * @return bool true en cas de réussite, false sinon.
	 */
	public static function sanitize( $in ) {
		$old = self::raw();
		if ( self::$raw_save || ! is_array( $in ) ) {
			return is_array( $in ) ? $in : $old;
		}
		// In a form, an unchecked checkbox is not submitted.
		foreach ( self::boolean_keys() as $k ) {
			$in[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}
		// Google displays app passwords in space-separated groups (a locked server field is not submitted).
		$host = self::locked( 'smtp_host' ) ? self::get( 'smtp_host' ) : ( isset( $in['smtp_host'] ) ? $in['smtp_host'] : '' );
		if ( isset( $in['smtp_pass'] ) && 'smtp.gmail.com' === strtolower( trim( (string) $host ) ) ) {
			$in['smtp_pass'] = preg_replace( '/\s+|\xC2\xA0/', '', (string) $in['smtp_pass'] );
		}
		// Secrets typed in the form: empty = keep.
		foreach ( array_diff( self::secret_keys(), array( 'google_refresh_token' ) ) as $k ) {
			if ( isset( $in[ $k ] ) && '' !== $in[ $k ] ) {
				// add_option() re-sanitizes our own output, so never encrypt twice; options.php has already unslashed.
				if ( 0 !== strpos( (string) $in[ $k ], 'v1:' ) || '' === IYM_Mailer_Crypto::decrypt( $in[ $k ] ) ) {
					$in[ $k ] = IYM_Mailer_Crypto::encrypt( $in[ $k ] );
				}
			} else {
				unset( $in[ $k ] );
			}
		}
		return self::normalize( array_merge( $old, $in ), $old );
	}

	/**
	 * Validates and normalizes a full set of values.
	 *
	 * @param array $in Valeurs soumises.
	 * @param array $old Valeurs précédentes.
	 * @return mixed Valeur renvoyée.
	 */
	private static function normalize( array $in, array $old ) {
		$new = $old;

		$new['mailer'] = in_array( $in['mailer'], self::MAILERS, true ) ? $in['mailer'] : 'smtp';

		$new['from_email'] = sanitize_email( $in['from_email'] );
		$new['from_name']  = sanitize_text_field( $in['from_name'] );

		$new['smtp_host']   = sanitize_text_field( trim( (string) $in['smtp_host'] ) );
		$new['smtp_port']   = max( 1, min( 65535, (int) $in['smtp_port'] ) );
		$new['smtp_secure'] = in_array( $in['smtp_secure'], array( 'tls', 'ssl', 'none' ), true ) ? $in['smtp_secure'] : 'tls';
		$new['smtp_user']   = sanitize_text_field( trim( (string) $in['smtp_user'] ) );

		foreach ( self::boolean_keys() as $k ) {
			$new[ $k ] = empty( $in[ $k ] ) ? 0 : 1;
		}

		foreach ( self::secret_keys() as $k ) {
			$new[ $k ] = isset( $in[ $k ] ) ? $in[ $k ] : ( isset( $old[ $k ] ) ? $old[ $k ] : '' );
		}

		$new['google_client_id'] = sanitize_text_field( trim( (string) $in['google_client_id'] ) );
		if ( $new['google_client_id'] !== $old['google_client_id'] ) {
			// Another OAuth client invalidates the previous refresh token.
			$new['google_refresh_token'] = '';
			$new['google_email']         = '';
			delete_transient( 'iym_mailer_gmail_access_token' );
		}

		$new['log_retention'] = max( 1, min( 365, (int) $in['log_retention'] ) );

		$new['alert_email_to'] = self::sanitize_email_list( $in['alert_email_to'] );

		// Add-ons validate their own keys.
		return (array) apply_filters( 'iym_mailer_normalize_settings', $new, $in, $old );
	}

	/**
	 * Nettoie une liste d'adresses email.
	 *
	 * @param mixed $value Valeur.
	 * @return string Chaîne de caractères.
	 */
	public static function sanitize_email_list( $value ) {
		$out = array();
		foreach ( preg_split( '/[,;\s]+/', (string) $value ) as $e ) {
			$e = sanitize_email( $e );
			if ( is_email( $e ) ) {
				$out[] = $e;
			}
		}
		return implode( ', ', array_unique( $out ) );
	}

	/**
	 * Recipient list, falling back to the administrator email.
	 *
	 * @param string $key Clé (texte).
	 * @return string Chaîne de caractères.
	 */
	public static function recipients( $key ) {
		$v = trim( (string) self::get( $key ) );
		return '' !== $v ? array_map( 'trim', explode( ',', $v ) ) : array( get_option( 'admin_email' ) );
	}
}
