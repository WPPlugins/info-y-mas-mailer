<?php
/**
 * Email alerts when an email fails.
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Email alerts when an email fails. The Pro add-on adds the webhook (n8n…)
 * and the notice when the backup connection is used.
 *
 * To avoid flooding the inbox, each alert type is sent at most once every 15 minutes;
 * the next one says how many were grouped.
 */
class IYM_Mailer_Alerts {

	/**
	 * Délai minimal entre deux alertes identiques, en minutes.
	 */
	const THROTTLE = 15; // Minutes.

	/**
	 * Vrai pendant l'envoi d'une alerte (évite les boucles).
	 *
	 * @var bool
	 */
	public static $sending = false;

	/**
	 * Déclenche une alerte après un échec d'envoi.
	 *
	 * @param int    $log_id Paramètre $log_id.
	 * @param array  $mail_data Données de l’email.
	 * @param array  $attempts Tentatives d’envoi.
	 * @param string $source Source de l’envoi.
	 */
	public static function email_failed( $log_id, array $mail_data, array $attempts, $source ) {
		self::fire( 'email_failed', $log_id, $mail_data, $attempts, $source );
	}

	/**
	 * Is any alert channel active?
	 *
	 * @return mixed Valeur renvoyée.
	 */
	public static function enabled() {
		return (bool) apply_filters( 'iym_mailer_alerts_enabled', (bool) IYM_Mailer_Settings::get( 'alert_email_enabled' ) );
	}

	/**
	 * Envoie une alerte.
	 *
	 * @param string $event Nom de l’événement.
	 * @param int    $log_id Paramètre $log_id.
	 * @param array  $mail_data Données de l’email.
	 * @param array  $attempts Tentatives d’envoi.
	 * @param string $source Source de l’envoi.
	 */
	public static function fire( $event, $log_id, array $mail_data, array $attempts, $source ) {
		if ( self::$sending || ! self::enabled() ) {
			return;
		}

		// Grouping.
		$lock_key  = 'iym_mailer_alert_lock_' . $event;
		$count_key = 'iym_mailer_alert_grouped_' . $event;
		if ( get_transient( $lock_key ) ) {
			update_option( $count_key, (int) get_option( $count_key, 0 ) + 1, false );
			return;
		}
		set_transient( $lock_key, 1, self::THROTTLE * MINUTE_IN_SECONDS );
		$grouped = (int) get_option( $count_key, 0 );
		delete_option( $count_key );

		$payload = self::payload( $event, $log_id, $mail_data, $attempts, $source, $grouped );
		self::deliver( $payload );
	}

	/**
	 * Construit le contenu d'une alerte.
	 *
	 * @param string $event Nom de l’événement.
	 * @param int    $log_id Paramètre $log_id.
	 * @param array  $mail_data Données de l’email.
	 * @param array  $attempts Tentatives d’envoi.
	 * @param string $source Source de l’envoi.
	 * @param int    $grouped Paramètre $grouped.
	 */
	public static function payload( $event, $log_id, array $mail_data, array $attempts, $source, $grouped = 0 ) {
		$last = $attempts ? end( $attempts ) : array();
		return array(
			'event'          => $event,
			'site'           => home_url(),
			'site_name'      => wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			'time'           => gmdate( 'c' ),
			'log_id'         => (int) $log_id,
			'log_url'        => $log_id ? admin_url( 'options-general.php?page=iym-mailer&tab=log&view=' . (int) $log_id ) : '',
			'to'             => isset( $mail_data['to'] ) ? array_values( (array) $mail_data['to'] ) : array(),
			'subject'        => isset( $mail_data['subject'] ) ? (string) $mail_data['subject'] : '',
			'source'         => (string) $source,
			'attempts'       => array_values( $attempts ),
			'error'          => isset( $last['error'] ) ? (string) $last['error'] : '',
			'grouped_before' => (int) $grouped,
		);
	}

	/**
	 * Delivers an alert through the active channels.
	 *
	 * @param array $p Paramètres.
	 * @return array Result per channel: email (bool|null), webhook (true|string error|null).
	 */
	public static function deliver( array $p ) {
		$out = array(
			'email'   => null,
			'webhook' => null,
		);

		/**
		 * Extra channels (the Pro add-on sends the webhook here and fills $out['webhook']).
		 *
		 * @param array $out Result per channel.
		 * @param array $p   Alert data.
		 */
		$out = (array) apply_filters( 'iym_mailer_alert_deliver', $out, $p );

		if ( IYM_Mailer_Settings::get( 'alert_email_enabled' ) ) {
			$labels = array(
				'email_failed' => __( 'An email failed to send', 'info-y-mas-mailer' ),
				'backup_used'  => __( 'The backup connection was used', 'info-y-mas-mailer' ),
				'test'         => __( 'Test alert', 'info-y-mas-mailer' ),
			);
			$title  = isset( $labels[ $p['event'] ] ) ? $labels[ $p['event'] ] : $p['event'];

			$lines = array();
			/* translators: 1: alert title, 2: site name, 3: site URL. */
			$lines[] = sprintf( __( '%1$s on %2$s (%3$s)', 'info-y-mas-mailer' ), $title, $p['site_name'], $p['site'] );
			$lines[] = '';
			/* translators: %s: recipients. */
			$lines[] = sprintf( __( 'Recipient: %s', 'info-y-mas-mailer' ), implode( ', ', $p['to'] ) );
			/* translators: %s: email subject. */
			$lines[] = sprintf( __( 'Subject: %s', 'info-y-mas-mailer' ), $p['subject'] );
			if ( $p['source'] ) {
				/* translators: %s: plugin or theme that sent the email. */
				$lines[] = sprintf( __( 'Source: %s', 'info-y-mas-mailer' ), $p['source'] );
			}
			$lines[] = '';
			foreach ( $p['attempts'] as $a ) {
				$lines[] = sprintf( '- %s: %s', $a['mailer'], $a['ok'] ? 'OK' : 'ERROR · ' . $a['error'] );
			}
			if ( $p['grouped_before'] ) {
				$lines[] = '';
				/* translators: 1: number of grouped alerts, 2: minutes. */
				$lines[] = sprintf( __( 'In addition, %1$d alerts of the same type were grouped in the last %2$d minutes.', 'info-y-mas-mailer' ), $p['grouped_before'], self::THROTTLE );
			}
			if ( $p['log_url'] ) {
				$lines[] = '';
				/* translators: %s: URL of the log entry. */
				$lines[] = sprintf( __( 'Details: %s', 'info-y-mas-mailer' ), $p['log_url'] );
			}

			self::$sending            = true;
			IYM_Mailer::$next_context = array(
				'no_alerts'   => true,
				'allow_retry' => false,
			);
			try {
				$out['email'] = (bool) wp_mail(
					IYM_Mailer_Settings::recipients( 'alert_email_to' ),
					'[' . $p['site_name'] . '] ' . $title,
					implode( "\n", $lines )
				);
			} finally {
				self::$sending = false;
			}
		}

		return $out;
	}

	/**
	 * Test alert from the admin or the API.
	 *
	 * @return mixed Valeur renvoyée.
	 */
	public static function test() {
		if ( ! self::enabled() ) {
			return new WP_Error( 'iym_alerts_off', __( 'No alert channel is active: enable the email alert in Settings.', 'info-y-mas-mailer' ) );
		}
		return self::deliver(
			self::payload(
				'test',
				0,
				array(
					'to'      => array( 'recipient@example.com' ),
					'subject' => __( 'Sample email', 'info-y-mas-mailer' ),
				),
				array(
					array(
						'mailer' => (string) IYM_Mailer_Settings::get( 'mailer' ),
						'ok'     => false,
						'error'  => __( 'This is a test, nothing has failed.', 'info-y-mas-mailer' ),
						'time'   => gmdate( 'Y-m-d H:i:s' ),
					),
				),
				'iym-mailer'
			)
		);
	}
}
