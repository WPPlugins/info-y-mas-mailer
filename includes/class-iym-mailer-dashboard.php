<?php
/**
 * Dashboard widget: connection status and figures for the last 7 days.
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Dashboard widget: connection status and figures for the last 7 days.
 * The Pro add-on adds the chart and the "Summary" tab.
 */
class IYM_Mailer_Dashboard {

	/**
	 * Couleur des envois réussis dans les graphiques.
	 */
	const C_SENT = '#2271b1';
	/**
	 * Couleur des envois en échec dans les graphiques.
	 */
	const C_FAILED = '#d63638';

	/**
	 * Enregistre le widget du tableau de bord.
	 */
	public static function init() {
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'register_widget' ) );
	}

	/**
	 * Enregistre le widget du tableau de bord.
	 */
	public static function register_widget() {
		if ( current_user_can( 'manage_options' ) ) {
			wp_add_dashboard_widget( 'iym_mailer_widget', __( 'Emails', 'info-y-mas-mailer' ) . ' · Info y Más Mailer', array( __CLASS__, 'render_widget' ) );
		}
	}

	/* ------------------------------------------------------------- pieces */

	/**
	 * Status pills for each connection.
	 *
	 * @return string Chaîne de caractères.
	 */
	public static function pills() {
		$main   = (string) IYM_Mailer_Settings::get( 'mailer' );
		$backup = IYM_Mailer_Settings::backup();
		$labels = array(
			'smtp'  => 'SMTP',
			'gmail' => 'Gmail',
		);
		$html   = '<div class="iym-pills">';
		if ( 'default' === $main ) {
			$html .= '<span class="iym-pill failing"><i></i>' . esc_html__( 'WordPress default sending (no SMTP)', 'info-y-mas-mailer' ) . '</span>';
		}
		foreach ( $labels as $m => $label ) {
			$role = ( $m === $main ) ? __( 'main', 'info-y-mas-mailer' ) : ( ( $m === $backup ) ? __( 'backup', 'info-y-mas-mailer' ) : '' );
			if ( '' === $role ) {
				continue;
			}
			$h     = IYM_Mailer_Reports::health( $m );
			$ready = IYM_Mailer_Settings::mailer_ready( $m );
			if ( ! $ready ) {
				$state = 'failing';
				$text  = __( 'not configured', 'info-y-mas-mailer' );
				$title = 'gmail' === $m ? __( 'The Google account is not connected.', 'info-y-mas-mailer' ) : __( 'The SMTP server is missing.', 'info-y-mas-mailer' );
			} elseif ( 'failing' === $h['state'] ) {
				$state = 'failing';
				/* translators: %s: time since the failure, e.g. "5 mins ago". */
				$text  = sprintf( __( 'failed %s', 'info-y-mas-mailer' ), self::ago( $h['last_fail'] ) );
				$title = $h['last_error'];
			} elseif ( 'ok' === $h['state'] ) {
				$state = 'ok';
				/* translators: %s: time since the last success, e.g. "5 mins ago". */
				$text  = sprintf( __( 'OK %s', 'info-y-mas-mailer' ), self::ago( $h['last_ok'] ) );
				$title = $h['last_fail']
					/* translators: 1: time since the last failure, 2: error message. */
					? sprintf( __( 'Last failure %1$s: %2$s', 'info-y-mas-mailer' ), self::ago( $h['last_fail'] ), $h['last_error'] )
					: __( 'No failures recorded.', 'info-y-mas-mailer' );
			} else {
				$state = '';
				$text  = __( 'nothing sent yet', 'info-y-mas-mailer' );
				$title = __( 'Send a test email to check it.', 'info-y-mas-mailer' );
			}
			if ( 'gmail' === $m && IYM_Mailer_Gmail::is_connected() && IYM_Mailer_Settings::get( 'google_email' ) ) {
				$label = 'Gmail (' . IYM_Mailer_Settings::get( 'google_email' ) . ')';
			}
			$html .= sprintf(
				'<span class="iym-pill %s" title="%s"><i></i><strong>%s</strong> <small>%s · %s</small></span>',
				esc_attr( $state ),
				esc_attr( $title ),
				esc_html( $label ),
				esc_html( $role ),
				esc_html( $text )
			);
		}
		return $html . '</div>';
	}

	/**
	 * Renvoie la durée écoulée depuis une date.
	 *
	 * @param mixed $ts Paramètre $ts.
	 * @return mixed Valeur renvoyée.
	 */
	private static function ago( $ts ) {
		/* translators: %s: human-readable time difference, e.g. "5 mins". */
		return $ts ? sprintf( __( '%s ago', 'info-y-mas-mailer' ), human_time_diff( $ts ) ) : '';
	}

	/* ------------------------------------------------------------- widget */

	/**
	 * Affiche le widget du tableau de bord.
	 */
	public static function render_widget() {
		$s = IYM_Mailer_Reports::stats();
		if ( is_wp_error( $s ) ) {
			return;
		}
		IYM_Mailer_Admin::kses( self::pills() );

		echo '<div class="iym-mini">';
		printf(
			'<span><b style="color:%s">%s</b> %s</span>',
			esc_attr( self::C_SENT ),
			esc_html( number_format_i18n( $s['sent'] ) ),
			esc_html( _n( 'sent', 'sent', (int) $s['sent'], 'info-y-mas-mailer' ) )
		);
		printf(
			'<span><b style="color:%s">%s</b> %s</span>',
			esc_attr( $s['failed'] ? self::C_FAILED : '#1d2327' ),
			esc_html( number_format_i18n( $s['failed'] ) ),
			esc_html( _n( 'failed', 'failed', (int) $s['failed'], 'info-y-mas-mailer' ) )
		);
		printf( '<span><b>%s %%</b> %s</span>', esc_html( number_format_i18n( $s['success_rate'], 1 ) ), esc_html__( 'success', 'info-y-mas-mailer' ) );
		if ( $s['backup_used'] ) {
			printf( '<span><b>%d</b> %s</span>', (int) $s['backup_used'], esc_html__( 'via backup', 'info-y-mas-mailer' ) );
		}
		echo '</div>';
		echo '<p style="margin:0 0 6px;color:#646970;font-size:12px">' . esc_html__( 'Last 7 days', 'info-y-mas-mailer' ) . '</p>';
		/** Extra widget content (Pro adds the chart here). */
		do_action( 'iym_mailer_widget_after_stats', $s );

		if ( $s['pending_retries'] ) {
			/* translators: %d: number of failed emails waiting for an automatic retry. */
			echo '<p>' . esc_html( sprintf( _n( '%d failed email waiting for an automatic retry.', '%d failed emails waiting for an automatic retry.', (int) $s['pending_retries'], 'info-y-mas-mailer' ), (int) $s['pending_retries'] ) ) . '</p>';
		}
		if ( $s['top_errors'] ) {
			echo '<p style="margin:8px 0 0"><strong>' . esc_html__( 'Most frequent error:', 'info-y-mas-mailer' ) . '</strong> ' . esc_html( wp_trim_words( $s['top_errors'][0]['error'], 18 ) ) . ' <small>(' . (int) $s['top_errors'][0]['count'] . '×)</small></p>';
		}

		echo '<div class="iym-actions"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin:0">';
		echo '<input type="hidden" name="action" value="iym_mailer_test" /><input type="hidden" name="mailer" value="" />';
		echo '<input type="hidden" name="to" value="' . esc_attr( wp_get_current_user()->user_email ) . '" />';
		wp_nonce_field( 'iym_mailer_test' );
		echo '<button type="submit" class="button">' . esc_html__( 'Send me a test', 'info-y-mas-mailer' ) . '</button></form>';
		/** Extra widget buttons. */
		do_action( 'iym_mailer_widget_actions', $s );
		echo '<a href="' . esc_url( IYM_Mailer_Admin::url( 'log', $s['failed'] ? array( 'status' => 'failed' ) : array() ) ) . '">' . ( $s['failed'] ? esc_html__( 'See failures', 'info-y-mas-mailer' ) : esc_html__( 'See the log', 'info-y-mas-mailer' ) ) . '</a></div>';
	}
}
