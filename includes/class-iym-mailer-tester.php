<?php
/**
 * Test email with diagnostics (used by the admin and by the API / MCP).
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Test email with diagnostics (used by the admin and by the API / MCP).
 */
class IYM_Mailer_Tester {

	/**
	 * Envoie un email de test et renvoie le diagnostic.
	 *
	 * @param string $to     Recipient.
	 * @param string $mailer '' = normal configuration (main + backup); 'smtp' or 'gmail' = that connection only.
	 * @return array ok, to, mode, mailer, attempts, error, log_id, diagnostics.
	 */
	public static function run( $to, $mailer = '' ) {
		$mailer = in_array( $mailer, array( 'smtp', 'gmail' ), true ) ? $mailer : '';

		$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		if ( $mailer ) {
			/* translators: %s: connection (smtp or gmail). */
			$mode = sprintf( __( '%s only', 'info-y-mas-mailer' ), $mailer );
		} else {
			/* translators: %s: main connection. */
			$mode = sprintf( __( 'main (%s)', 'info-y-mas-mailer' ), IYM_Mailer_Settings::get( 'mailer' ) );
			if ( IYM_Mailer_Settings::backup() ) {
				/* translators: %s: backup connection. */
				$mode .= ' + ' . sprintf( __( 'backup (%s)', 'info-y-mas-mailer' ), IYM_Mailer_Settings::backup() );
			}
		}
		/* translators: 1: site name, 2: site URL. */
		$body = sprintf( __( 'This is a test email sent from %1$s (%2$s).', 'info-y-mas-mailer' ), $site, home_url() ) . "\n\n"
			/* translators: %s: tested connection. */
			. sprintf( __( 'Tested connection: %s', 'info-y-mas-mailer' ), $mode ) . "\n"
			/* translators: %s: date and time. */
			. sprintf( __( 'Date: %s', 'info-y-mas-mailer' ), wp_date( 'Y-m-d H:i:s' ) ) . "\n\n"
			. __( 'If you receive it, the configuration works.', 'info-y-mas-mailer' ) . "\n";

		IYM_Mailer::$debug        = true;
		IYM_Mailer::$debug_log    = '';
		IYM_Mailer::$last_result  = null;
		IYM_Mailer::$next_context = array(
			'force_mailer' => $mailer,
			'no_alerts'    => true,
			'allow_retry'  => false,
		);

		$error = '';
		$catch = static function ( $e ) use ( &$error ) {
			$error = $e->get_error_message();
		};
		add_action( 'wp_mail_failed', $catch );
		/* translators: %s: site name. */
		$ok = wp_mail( $to, sprintf( __( 'Info y Más Mailer test · %s', 'info-y-mas-mailer' ), $site ), $body );
		remove_action( 'wp_mail_failed', $catch );

		IYM_Mailer::$debug = false;
		$r                 = IYM_Mailer::$last_result;

		return array(
			'ok'          => (bool) $ok,
			'to'          => $to,
			'mode'        => $mode,
			'mailer'      => $r ? $r['mailer'] : (string) IYM_Mailer_Settings::get( 'mailer' ),
			'attempts'    => $r ? $r['attempts'] : array(),
			'error'       => $ok ? '' : ( $r && $r['error'] ? $r['error'] : $error ),
			'log_id'      => $r ? (int) $r['log_id'] : (int) IYM_Mailer_Logger::$last_id,
			'diagnostics' => IYM_Mailer::$debug_log,
		);
	}
}
