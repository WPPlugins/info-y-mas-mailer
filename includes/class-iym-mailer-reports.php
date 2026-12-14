<?php
/**
 * Statistics and status of each connection.
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- live statistics on the plugin's own log table.

/**
 * Statistics and status of each connection.
 */
class IYM_Mailer_Reports {

	/**
	 * Seuils de santé des méthodes d'envoi.
	 */
	const HEALTH = 'iym_mailer_health';

	/**
	 * Stores the last success / failure of each connection (used by the widget).
	 *
	 * @param string $mailer Méthode d’envoi.
	 * @param bool   $ok Paramètre $ok.
	 * @param string $error Erreur.
	 */
	public static function track( $mailer, $ok, $error = '' ) {
		$h = get_option( self::HEALTH, array() );
		$h = is_array( $h ) ? $h : array();
		if ( ! isset( $h[ $mailer ] ) || ! is_array( $h[ $mailer ] ) ) {
			$h[ $mailer ] = array();
		}
		if ( $ok ) {
			$h[ $mailer ]['last_ok'] = time();
		} else {
			$h[ $mailer ]['last_fail']  = time();
			$h[ $mailer ]['last_error'] = mb_substr( (string) $error, 0, 300 );
		}
		update_option( self::HEALTH, $h, false );
	}

	/**
	 * Status of a connection: ok | failing | unknown, with dates.
	 *
	 * @param string $mailer Méthode d’envoi.
	 */
	public static function health( $mailer ) {
		$h    = get_option( self::HEALTH, array() );
		$m    = ( is_array( $h ) && isset( $h[ $mailer ] ) ) ? $h[ $mailer ] : array();
		$ok   = isset( $m['last_ok'] ) ? (int) $m['last_ok'] : 0;
		$fail = isset( $m['last_fail'] ) ? (int) $m['last_fail'] : 0;
		return array(
			'state'      => ( ! $ok && ! $fail ) ? 'unknown' : ( $fail > $ok ? 'failing' : 'ok' ),
			'last_ok'    => $ok,
			'last_fail'  => $fail,
			'last_error' => isset( $m['last_error'] ) ? (string) $m['last_error'] : '',
		);
	}

	/**
	 * Statistics for a period.
	 *
	 * @param string $since Y-m-d (local time). Default: 6 days ago (7 days including today).
	 * @param string $until Y-m-d (local time). Default: today.
	 * @return mixed Valeur renvoyée.
	 */
	public static function stats( $since = '', $until = '' ) {
		global $wpdb;
		$table = IYM_Mailer_Logger::table();
		$tz    = wp_timezone();

		$until_d = $until ? date_create( $until, $tz ) : new DateTime( 'now', $tz );
		$since_d = $since ? date_create( $since, $tz ) : ( clone $until_d )->modify( '-6 days' );
		if ( ! $until_d || ! $since_d ) {
			return new WP_Error( 'iym_bad_date', __( 'Invalid dates (use YYYY-MM-DD).', 'info-y-mas-mailer' ) );
		}
		$since_d->setTime( 0, 0, 0 );
		$until_d->setTime( 23, 59, 59 );
		if ( $since_d > $until_d ) {
			return new WP_Error( 'iym_bad_date', __( 'The start date is after the end date.', 'info-y-mas-mailer' ) );
		}
		// At most two years per query (the log keeps 365 days at most).
		$min = ( clone $until_d )->modify( '-730 days' )->setTime( 0, 0, 0 );
		if ( $since_d < $min ) {
			$since_d = $min;
		}
		$from = get_gmt_from_date( $since_d->format( 'Y-m-d H:i:s' ), 'Y-m-d H:i:s' );
		$to   = get_gmt_from_date( $until_d->format( 'Y-m-d H:i:s' ), 'Y-m-d H:i:s' );

		$by_status = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) n FROM %i WHERE created_at BETWEEN %s AND %s GROUP BY status', $table, $from, $to ), ARRAY_A );
		$by_mailer = $wpdb->get_results( $wpdb->prepare( 'SELECT mailer, status, COUNT(*) n FROM %i WHERE created_at BETWEEN %s AND %s GROUP BY mailer, status', $table, $from, $to ), ARRAY_A );
		$backup    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE created_at BETWEEN %s AND %s AND used_backup = 1', $table, $from, $to ) );
		$retried   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE created_at BETWEEN %s AND %s AND retry_count > 0 AND status = 'sent'", $table, $from, $to ) );
		$pending   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE status = 'failed' AND next_retry IS NOT NULL", $table ) );
		$sources   = $wpdb->get_results( $wpdb->prepare( "SELECT source, COUNT(*) n, SUM(status = 'failed') failed FROM %i WHERE created_at BETWEEN %s AND %s GROUP BY source ORDER BY n DESC LIMIT 10", $table, $from, $to ), ARRAY_A );
		$errors    = $wpdb->get_results( $wpdb->prepare( "SELECT error, COUNT(*) n, MAX(created_at) last FROM %i WHERE created_at BETWEEN %s AND %s AND status = 'failed' GROUP BY error ORDER BY n DESC LIMIT 5", $table, $from, $to ), ARRAY_A );
		// Per day in local time: grouped by UTC hour in SQL and split in PHP (works with MySQL and SQLite).
		$hourly = $wpdb->get_results( $wpdb->prepare( "SELECT SUBSTR(created_at, 1, 13) h, SUM(status = 'sent') sent, SUM(status = 'failed') failed FROM %i WHERE created_at BETWEEN %s AND %s GROUP BY SUBSTR(created_at, 1, 13)", $table, $from, $to ), ARRAY_A );

		$days   = array();
		$cursor = clone $since_d;
		while ( $cursor <= $until_d ) {
			$days[ $cursor->format( 'Y-m-d' ) ] = array(
				'date'   => $cursor->format( 'Y-m-d' ),
				'sent'   => 0,
				'failed' => 0,
			);
			$cursor->modify( '+1 day' );
		}
		foreach ( (array) $hourly as $r ) {
			$d = get_date_from_gmt( $r['h'] . ':00:00', 'Y-m-d' );
			if ( isset( $days[ $d ] ) ) {
				$days[ $d ]['sent']   += (int) $r['sent'];
				$days[ $d ]['failed'] += (int) $r['failed'];
			}
		}

		$sent   = 0;
		$failed = 0;
		foreach ( (array) $by_status as $r ) {
			if ( 'sent' === $r['status'] ) {
				$sent = (int) $r['n'];
			} elseif ( 'failed' === $r['status'] ) {
				$failed = (int) $r['n'];
			}
		}
		$mailers = array();
		foreach ( (array) $by_mailer as $r ) {
			$m = '' !== $r['mailer'] ? $r['mailer'] : 'unknown';
			if ( ! isset( $mailers[ $m ] ) ) {
				$mailers[ $m ] = array(
					'mailer' => $m,
					'sent'   => 0,
					'failed' => 0,
				);
			}
			$mailers[ $m ][ 'sent' === $r['status'] ? 'sent' : 'failed' ] += (int) $r['n'];
		}

		$total = $sent + $failed;
		return array(
			'since'            => $since_d->format( 'Y-m-d' ),
			'until'            => $until_d->format( 'Y-m-d' ),
			'total'            => $total,
			'sent'             => $sent,
			'failed'           => $failed,
			'success_rate'     => $total ? round( 100 * $sent / $total, 1 ) : 100.0,
			'backup_used'      => $backup,
			'sent_after_retry' => $retried,
			'pending_retries'  => $pending,
			'by_mailer'        => array_values( $mailers ),
			'by_source'        => array_map(
				static function ( $r ) {
					return array(
						'source' => '' !== $r['source'] ? $r['source'] : 'unknown',
						'total'  => (int) $r['n'],
						'failed' => (int) $r['failed'],
					);
				},
				(array) $sources
			),
			'top_errors'       => array_map(
				static function ( $r ) {
					return array(
						'error' => (string) $r['error'],
						'count' => (int) $r['n'],
						'last'  => get_date_from_gmt( $r['last'], 'Y-m-d H:i:s' ),
					);
				},
				(array) $errors
			),
			'daily'            => array_values( $days ),
		);
	}

	/**
	 * Statistics for the period and for the previous period of the same length (for comparison).
	 *
	 * @param int $days Nombre de jours.
	 */
	public static function compare( $days ) {
		$days  = max( 1, (int) $days );
		$tz    = wp_timezone();
		$until = new DateTime( 'now', $tz );
		$since = ( clone $until )->modify( '-' . ( $days - 1 ) . ' days' );
		$cur   = self::stats( $since->format( 'Y-m-d' ), $until->format( 'Y-m-d' ) );
		$p_end = ( clone $since )->modify( '-1 day' );
		$p_beg = ( clone $p_end )->modify( '-' . ( $days - 1 ) . ' days' );
		$prev  = self::stats( $p_beg->format( 'Y-m-d' ), $p_end->format( 'Y-m-d' ) );
		return array(
			'current'  => $cur,
			'previous' => $prev,
		);
	}
}
