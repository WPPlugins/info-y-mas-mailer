<?php
/**
 * OAuth 2.0 authorization with Google and sending through the Gmail API (gmail.send scope).
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * OAuth 2.0 authorization with Google and sending through the Gmail API (gmail.send scope).
 * No SMTP involved: everything goes over HTTPS (port 443), so it works even if the host blocks SMTP ports.
 */
class IYM_Mailer_Gmail {

	/**
	 * Adresse d'autorisation OAuth de Google.
	 */
	const AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
	/**
	 * Adresse d'échange de jetons OAuth de Google.
	 */
	const TOKEN_URL = 'https://oauth2.googleapis.com/token';
	/**
	 * Adresse de révocation des jetons Google.
	 */
	const REVOKE_URL = 'https://oauth2.googleapis.com/revoke';
	/**
	 * Adresse des informations du compte Google.
	 */
	const USERINFO_URL = 'https://www.googleapis.com/oauth2/v3/userinfo';
	/**
	 * Adresse de l'API d'envoi Gmail.
	 */
	const SEND_URL = 'https://gmail.googleapis.com/gmail/v1/users/me/messages/send';
	/**
	 * Autorisation demandée à Google (envoi uniquement).
	 */
	const SCOPE = 'https://www.googleapis.com/auth/gmail.send https://www.googleapis.com/auth/userinfo.email';
	/**
	 * Clé du cache des jetons d'accès.
	 */
	const TOKEN_TRANSIENT = 'iym_mailer_gmail_access_token';

	/**
	 * Redirect URI to register in Google Cloud Console.
	 *
	 * @return mixed Valeur renvoyée.
	 */
	public static function redirect_uri() {
		return admin_url( 'options-general.php?page=iym-mailer' );
	}

	/**
	 * Indique si un compte Gmail est connecté.
	 *
	 * @return string Chaîne de caractères.
	 */
	public static function is_connected() {
		return '' !== (string) IYM_Mailer_Settings::get( 'google_refresh_token' );
	}

	/**
	 * Google authorization URL (stores an anti-CSRF `state`).
	 *
	 * @return string Chaîne de caractères.
	 */
	public static function auth_url() {
		$state = wp_generate_password( 32, false );
		set_transient( 'iym_mailer_oauth_state_' . get_current_user_id(), $state, 10 * MINUTE_IN_SECONDS );

		$params = array(
			'client_id'              => IYM_Mailer_Settings::get( 'google_client_id' ),
			'redirect_uri'           => self::redirect_uri(),
			'response_type'          => 'code',
			'scope'                  => self::SCOPE,
			'access_type'            => 'offline',
			'prompt'                 => 'consent',
			'include_granted_scopes' => 'true',
			'state'                  => $state,
		);
		return self::AUTH_URL . '?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Exchanges the `code` for tokens and stores the refresh token (encrypted).
	 *
	 * @param string $code Code.
	 * @return bool true en cas de réussite, false sinon.
	 */
	public static function handle_code( $code ) {
		$res = self::token_request(
			array(
				'grant_type'   => 'authorization_code',
				'code'         => $code,
				'redirect_uri' => self::redirect_uri(),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		if ( empty( $res['refresh_token'] ) ) {
			return new WP_Error(
				'iym_no_refresh',
				__( 'Google did not return a refresh token. Revoke the app\'s access at https://myaccount.google.com/permissions and connect again.', 'info-y-mas-mailer' )
			);
		}

		$access = $res['access_token'];
		set_transient( self::TOKEN_TRANSIENT, IYM_Mailer_Crypto::encrypt( $access ), max( 60, (int) $res['expires_in'] - 60 ) );

		$email = '';
		$info  = wp_remote_get(
			self::USERINFO_URL,
			array(
				'timeout' => 15,
				'headers' => array( 'Authorization' => 'Bearer ' . $access ),
			)
		);
		if ( ! is_wp_error( $info ) && 200 === wp_remote_retrieve_response_code( $info ) ) {
			$data  = json_decode( wp_remote_retrieve_body( $info ), true );
			$email = isset( $data['email'] ) ? sanitize_email( $data['email'] ) : '';
		}

		IYM_Mailer_Settings::update(
			array(
				'google_refresh_token' => $res['refresh_token'],
				'google_email'         => $email,
			)
		);
		return true;
	}

	/**
	 * Valid access token (cached or renewed with the refresh token).
	 *
	 * @return mixed Valeur renvoyée.
	 */
	public static function access_token() {
		$cached = get_transient( self::TOKEN_TRANSIENT );
		$cached = $cached ? IYM_Mailer_Crypto::decrypt( $cached ) : '';
		if ( '' !== $cached ) {
			return $cached;
		}
		$refresh = IYM_Mailer_Settings::get( 'google_refresh_token' );
		if ( '' === (string) $refresh ) {
			return new WP_Error( 'iym_not_connected', __( 'Gmail is not connected. Go to Settings → Info y Más Mailer and click "Connect with Google".', 'info-y-mas-mailer' ) );
		}

		$res = self::token_request(
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $refresh,
			)
		);
		if ( is_wp_error( $res ) ) {
			$data = $res->get_error_data();
			if ( is_array( $data ) && isset( $data['error'] ) && 'invalid_grant' === $data['error'] ) {
				return new WP_Error(
					'iym_invalid_grant',
					__( 'Access to Google has expired or was revoked. If the OAuth app is in "Testing" mode, the token expires after 7 days: switch it to "In production" (or "Internal" with Google Workspace) and connect again.', 'info-y-mas-mailer' )
				);
			}
			return $res;
		}
		set_transient( self::TOKEN_TRANSIENT, IYM_Mailer_Crypto::encrypt( $res['access_token'] ), max( 60, (int) $res['expires_in'] - 60 ) );
		return $res['access_token'];
	}

	/**
	 * Sends an already built MIME message through the Gmail API. Returns the message ID or WP_Error.
	 *
	 * @param mixed $mime Paramètre $mime.
	 * @param bool  $retry Paramètre $retry.
	 * @return bool true en cas de réussite, false sinon.
	 */
	public static function send_raw( $mime, $retry = true ) {
		$token = self::access_token();
		if ( is_wp_error( $token ) ) {
			return $token;
		}

		// base64url imposé par l'API Gmail pour le champ « raw » du message (RFC 4648).
		$raw = rtrim( strtr( base64_encode( $mime ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- format imposé par l'API Gmail.
		$res = wp_remote_post(
			self::SEND_URL,
			array(
				'timeout' => 30,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( array( 'raw' => $raw ) ),
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( $code >= 200 && $code < 300 ) {
			$body = json_decode( wp_remote_retrieve_body( $res ), true );
			return ( is_array( $body ) && ! empty( $body['id'] ) ) ? (string) $body['id'] : 'ok';
		}
		if ( 401 === $code && $retry ) {
			delete_transient( self::TOKEN_TRANSIENT );
			return self::send_raw( $mime, false );
		}

		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		$msg  = isset( $body['error']['message'] ) ? $body['error']['message'] : wp_remote_retrieve_body( $res );
		return new WP_Error( 'iym_gmail_api', sprintf( 'Gmail API (HTTP %d): %s', $code, $msg ) );
	}

	/** Revokes the token at Google and deletes the local data. */
	public static function disconnect() {
		$refresh = IYM_Mailer_Settings::get( 'google_refresh_token' );
		if ( '' !== (string) $refresh ) {
			wp_remote_post(
				self::REVOKE_URL,
				array(
					'timeout' => 15,
					'body'    => array( 'token' => $refresh ),
				)
			);
		}
		delete_transient( self::TOKEN_TRANSIENT );
		IYM_Mailer_Settings::update(
			array(
				'google_refresh_token' => '',
				'google_email'         => '',
			)
		);
	}

	/**
	 * Envoie une demande de jeton à Google.
	 *
	 * @param array $params Paramètre $params.
	 * @return mixed Valeur renvoyée.
	 */
	private static function token_request( array $params ) {
		$params['client_id']     = IYM_Mailer_Settings::get( 'google_client_id' );
		$params['client_secret'] = IYM_Mailer_Settings::get( 'google_client_secret' );

		$res = wp_remote_post(
			self::TOKEN_URL,
			array(
				'timeout' => 20,
				'body'    => $params,
			)
		);
		if ( is_wp_error( $res ) ) {
			return $res;
		}

		$code = (int) wp_remote_retrieve_response_code( $res );
		$body = json_decode( wp_remote_retrieve_body( $res ), true );
		if ( 200 !== $code || ! is_array( $body ) || empty( $body['access_token'] ) ) {
			$err  = is_array( $body ) && isset( $body['error'] ) ? $body['error'] : 'unknown';
			$desc = is_array( $body ) && isset( $body['error_description'] ) ? $body['error_description'] : '';
			return new WP_Error(
				'iym_token',
				trim( sprintf( 'Google OAuth (%s) %s', $err, $desc ) ),
				array( 'error' => $err )
			);
		}
		if ( ! isset( $body['expires_in'] ) ) {
			$body['expires_in'] = 3600;
		}
		return $body;
	}
}
