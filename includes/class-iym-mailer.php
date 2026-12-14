<?php
/**
 * Sending engine.
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- propriétés publiques imposées par PHPMailer (cœur de WordPress).

/**
 * Sending engine.
 *
 * Takes over wp_mail() with the `pre_wp_mail` filter, builds the message with PHPMailer
 * (honouring the standard WordPress filters) and sends it through the main method. If it fails and an
 * add-on provides a backup method, it tries that one. Logs the result, alerts and lets add-ons
 * schedule retries.
 */
class IYM_Mailer {

	/**
	 * Enabled during the test email: collects diagnostics.
	 *
	 * @var bool
	 */
	public static $debug = false;
	/**
	 * Journal de débogage de l'email de test.
	 *
	 * @var string
	 */
	public static $debug_log = '';
	/**
	 * Masque les secrets dans le journal de débogage.
	 *
	 * @var int
	 */
	private static $redact = 0;

	/**
	 * Context for the next wp_mail() call (consumed by the first pre_wp_mail).
	 * Keys: force_mailer, parent_id, no_alerts, allow_retry.
	 *
	 * @var array
	 */
	public static $next_context = array();

	/**
	 * Detailed result of the last email handled by the plugin.
	 *
	 * @var mixed
	 */
	public static $last_result = null;

	/**
	 * Enregistre le filtre d'envoi.
	 */
	public static function init() {
		add_filter( 'pre_wp_mail', array( __CLASS__, 'pre_wp_mail' ), 10, 2 );
	}

	/**
	 * Intercepte wp_mail pour utiliser le plugin.
	 *
	 * @param mixed $pre Paramètre $pre.
	 * @param array $atts Attributs de l’email.
	 * @return mixed Valeur renvoyée.
	 */
	public static function pre_wp_mail( $pre, $atts ) {
		$ctx                = self::$next_context;
		self::$next_context = array();

		if ( null !== $pre ) {
			return $pre;
		}

		$mailer = ! empty( $ctx['force_mailer'] ) ? $ctx['force_mailer'] : IYM_Mailer_Settings::get( 'mailer' );
		if ( 'default' === $mailer ) {
			// WordPress sends on its own; logging uses the standard hooks.
			IYM_Mailer_Logger::$hook_context = array(
				'source'    => self::detect_source(),
				'parent_id' => isset( $ctx['parent_id'] ) ? (int) $ctx['parent_id'] : 0,
			);
			return null;
		}

		$ctx['source'] = self::detect_source();
		$result        = self::dispatch( $atts, $ctx );
		return $result['ok'];
	}

	/**
	 * Sends an email (wp_mail $atts format) with the main method and, if it fails, with the backup one.
	 *
	 * @param array $atts to, subject, message, headers, attachments.
	 * @param array $ctx  force_mailer, source, parent_id, log_id (update an existing row), is_retry,
	 *                    fire_hooks (bool), no_alerts (bool), allow_retry (bool).
	 * @return array ok, mailer, attempts, error, log_id.
	 */
	public static function dispatch( array $atts, array $ctx = array() ) {
		$forced  = ! empty( $ctx['force_mailer'] ) ? $ctx['force_mailer'] : '';
		$primary = $forced ? $forced : IYM_Mailer_Settings::get( 'mailer' );
		if ( 'default' === $primary ) {
			$primary = 'smtp';
		}
		$chain = array( $primary );
		if ( ! $forced ) {
			/**
			 * Connections to try, in order. The Pro add-on adds the backup connection here.
			 *
			 * @param string[] $chain   Sending methods, starting with the main one.
			 * @param string   $primary Main method.
			 * @param array    $ctx     Sending context.
			 */
			$chain = array_values( array_unique( (array) apply_filters( 'iym_mailer_chain', $chain, $primary, $ctx ) ) );
		}

		$attempts = array();
		$ok       = false;
		$used     = '';
		$error    = '';

		foreach ( $chain as $mailer ) {
			if ( self::$debug ) {
				/* translators: %s: connection (smtp or gmail). */
				self::$debug_log .= '=== ' . sprintf( __( 'Attempt with %s', 'info-y-mas-mailer' ), $mailer ) . " ===\n";
			}
			$r          = self::attempt( $mailer, $atts );
			$failed     = is_wp_error( $r );
			$attempts[] = array(
				'mailer' => $mailer,
				'ok'     => ! $failed,
				'error'  => $failed ? $r->get_error_message() : '',
				'time'   => gmdate( 'Y-m-d H:i:s' ),
			);
			$used       = $mailer;
			IYM_Mailer_Reports::track( $mailer, ! $failed, $failed ? $r->get_error_message() : '' );
			if ( ! $failed ) {
				$ok = true;
				break;
			}
			$error = $r->get_error_message();
			if ( self::$debug ) {
				/* translators: 1: connection, 2: error message. */
				self::$debug_log .= '>>> ' . sprintf( __( '%1$s failed: %2$s', 'info-y-mas-mailer' ), $mailer, $error ) . "\n";
			}
		}

		$mail_data = self::mail_data( $atts );
		$source    = isset( $ctx['source'] ) ? (string) $ctx['source'] : '';

		$log_id = IYM_Mailer_Logger::record(
			$atts,
			array(
				'ok'          => $ok,
				'mailer'      => $used,
				'attempts'    => $attempts,
				'error'       => $ok ? '' : $error,
				'source'      => $source,
				'parent_id'   => isset( $ctx['parent_id'] ) ? (int) $ctx['parent_id'] : 0,
				'log_id'      => isset( $ctx['log_id'] ) ? (int) $ctx['log_id'] : 0,
				'allow_retry' => ! isset( $ctx['allow_retry'] ) || $ctx['allow_retry'],
			)
		);

		if ( ! isset( $ctx['fire_hooks'] ) || $ctx['fire_hooks'] ) {
			IYM_Mailer_Logger::$skip_hooks = true;
			try {
				if ( $ok ) {
					do_action( 'wp_mail_succeeded', $mail_data ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook, fired like wp_mail() does.
				} else {
					do_action( 'wp_mail_failed', new WP_Error( 'wp_mail_failed', $error, $mail_data ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook, fired like wp_mail() does.
				}
			} finally {
				IYM_Mailer_Logger::$skip_hooks = false;
			}
		}

		if ( empty( $ctx['no_alerts'] ) && ! $ok ) {
			IYM_Mailer_Alerts::email_failed( $log_id, $mail_data, $attempts, $source );
		}

		self::$last_result = array(
			'ok'       => $ok,
			'mailer'   => $used,
			'attempts' => $attempts,
			'error'    => $ok ? '' : $error,
			'log_id'   => (int) $log_id,
		);

		/**
		 * After every email handled by the plugin (log already written).
		 *
		 * @param array $result    ok, mailer, attempts, error, log_id.
		 * @param array $mail_data Email data (to, subject, message, headers, attachments).
		 * @param array $ctx       Sending context (includes source).
		 */
		do_action( 'iym_mailer_after_dispatch', self::$last_result, $mail_data, array_merge( $ctx, array( 'source' => $source ) ) );

		return self::$last_result;
	}

	/**
	 * One sending attempt with a given method. true or WP_Error.
	 *
	 * @param string $mailer Méthode d’envoi.
	 * @param array  $atts Attributs de l’email.
	 * @return bool true en cas de réussite, false sinon.
	 */
	public static function attempt( $mailer, array $atts ) {
		try {
			$pm = self::build( $atts, $mailer );
		} catch ( \Exception $e ) {
			return new WP_Error( 'iym_build', $e->getMessage() );
		}

		if ( 'smtp' === $mailer ) {
			if ( ! IYM_Mailer_Settings::mailer_ready( 'smtp' ) ) {
				return new WP_Error( 'iym_smtp_config', __( 'SMTP is not configured (the server is missing).', 'info-y-mas-mailer' ) );
			}
			self::apply_smtp( $pm );
			try {
				$pm->send();
				return true;
			} catch ( \Exception $e ) {
				return new WP_Error( 'iym_smtp', $e->getMessage() );
			} finally {
				$pm->smtpClose();
			}
		}

		if ( 'gmail' === $mailer ) {
			try {
				// With 'sendmail' PHPMailer includes To, Subject and Bcc in the MIME headers, which is what
				// the Gmail API needs to know whom to send to.
				$pm->Mailer = 'sendmail';
				$pm->preSend();
				$mime = $pm->getSentMIMEMessage();
			} catch ( \Exception $e ) {
				return new WP_Error( 'iym_mime', $e->getMessage() );
			}
			$r = IYM_Mailer_Gmail::send_raw( $mime );
			if ( self::$debug ) {
				self::$debug_log .= is_wp_error( $r )
					? 'Gmail API: ' . $r->get_error_message() . "\n"
					/* translators: %s: Gmail message ID. */
					: 'Gmail API: ' . sprintf( __( 'message accepted (id %s)', 'info-y-mas-mailer' ), $r ) . "\n";
			}
			return is_wp_error( $r ) ? $r : true;
		}

		return new WP_Error( 'iym_mailer', sprintf( /* translators: %s: connection name. */ __( 'Unknown sending method: %s', 'info-y-mas-mailer' ), $mailer ) );
	}

	/* ------------------------------------------------------- building */

	/**
	 * Charge PHPMailer.
	 */
	private static function load_phpmailer() {
		if ( ! class_exists( '\PHPMailer\PHPMailer\PHPMailer', false ) ) {
			require_once ABSPATH . WPINC . '/PHPMailer/PHPMailer.php';
			require_once ABSPATH . WPINC . '/PHPMailer/SMTP.php';
			require_once ABSPATH . WPINC . '/PHPMailer/Exception.php';
		}
	}

	/**
	 * Builds a PHPMailer from the wp_mail() arguments, reproducing its logic
	 * (headers, wp_mail_from / wp_mail_from_name / wp_mail_content_type / wp_mail_charset filters,
	 * attachments and the phpmailer_init hook) so other plugins keep working.
	 *
	 * @param array  $atts Attributs de l’email.
	 * @param string $mailer Méthode d’envoi.
	 * @return bool true en cas de réussite, false sinon.
	 */
	public static function build( array $atts, $mailer ) {
		self::load_phpmailer();

		$to          = isset( $atts['to'] ) ? $atts['to'] : array();
		$subject     = isset( $atts['subject'] ) ? (string) $atts['subject'] : '';
		$message     = isset( $atts['message'] ) ? (string) $atts['message'] : '';
		$headers     = isset( $atts['headers'] ) ? $atts['headers'] : array();
		$attachments = isset( $atts['attachments'] ) ? $atts['attachments'] : array();

		if ( ! is_array( $to ) ) {
			$to = explode( ',', (string) $to );
		}
		if ( ! is_array( $attachments ) ) {
			$attachments = explode( "\n", str_replace( "\r\n", "\n", (string) $attachments ) );
		}
		if ( ! is_array( $headers ) ) {
			$headers = explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );
		}

		$pm             = new \PHPMailer\PHPMailer\PHPMailer( true );
		$pm::$validator = static function ( $email ) {
			return (bool) is_email( $email );
		};

		$from_email   = '';
		$from_name    = '';
		$has_from     = false;
		$cc           = array();
		$bcc          = array();
		$reply_to     = array();
		$custom       = array();
		$content_type = '';
		$charset      = '';
		$boundary     = '';

		foreach ( $headers as $line ) {
			$line = trim( (string) $line );
			if ( '' === $line || false === strpos( $line, ':' ) ) {
				continue;
			}
			list( $name, $value ) = explode( ':', $line, 2 );
			$name                 = trim( $name );
			$value                = trim( $value );

			switch ( strtolower( $name ) ) {
				case 'from':
					list( $from_email, $from_name ) = self::parse_addr( $value );
					$has_from                       = '' !== $from_email;
					break;
				case 'cc':
					$cc = array_merge( $cc, self::split_list( $value ) );
					break;
				case 'bcc':
					$bcc = array_merge( $bcc, self::split_list( $value ) );
					break;
				case 'reply-to':
					$reply_to = array_merge( $reply_to, self::split_list( $value ) );
					break;
				case 'content-type':
					if ( false !== strpos( $value, ';' ) ) {
						list( $type, $params ) = explode( ';', $value, 2 );
						$content_type          = trim( $type );
						if ( preg_match( '/charset\s*=\s*"?([^";\s]+)/i', $params, $m ) ) {
							$charset = $m[1];
						}
						if ( preg_match( '/boundary\s*=\s*"?([^";\s]+)/i', $params, $m ) ) {
							$boundary = $m[1];
						}
					} elseif ( '' !== $value ) {
						$content_type = $value;
					}
					break;
				default:
					$custom[] = array( $name, $value );
			}
		}

		// WordPress default sender + standard filters.
		if ( '' === $from_name ) {
			$from_name = 'WordPress';
		}
		if ( '' === $from_email ) {
			$host       = wp_parse_url( network_home_url(), PHP_URL_HOST );
			$from_email = 'wordpress@';
			if ( null !== $host ) {
				$from_email .= ( 0 === strpos( $host, 'www.' ) ) ? substr( $host, 4 ) : $host;
			}
		}
		$from_email = apply_filters( 'wp_mail_from', $from_email ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook, fired like wp_mail() does.
		$from_name  = apply_filters( 'wp_mail_from_name', $from_name ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook, fired like wp_mail() does.

		// Sender configured in the plugin.
		$cfg_email = sanitize_email( IYM_Mailer_Settings::get( 'from_email' ) );
		$cfg_name  = (string) IYM_Mailer_Settings::get( 'from_name' );
		$force     = (bool) IYM_Mailer_Settings::get( 'force_from' );
		$generic   = 0 === strpos( (string) $from_email, 'wordpress@' );
		if ( $cfg_email && ( $force || ! $has_from || $generic ) ) {
			$from_email = $cfg_email;
			if ( '' !== $cfg_name ) {
				$from_name = $cfg_name;
			}
		} elseif ( '' !== $cfg_name && ( $force || 'WordPress' === $from_name ) ) {
			$from_name = $cfg_name;
		}
		if ( 'gmail' === $mailer && $generic && ! $cfg_email ) {
			$gmail = (string) IYM_Mailer_Settings::get( 'google_email' );
			if ( $gmail ) {
				$from_email = $gmail;
			}
		}

		$pm->setFrom( $from_email, $from_name, false );

		foreach ( array(
			'to'       => $to,
			'cc'       => $cc,
			'bcc'      => $bcc,
			'reply_to' => $reply_to,
		) as $type => $list ) {
			foreach ( (array) $list as $addr ) {
				list( $email, $name ) = self::parse_addr( $addr );
				if ( '' === $email ) {
					continue;
				}
				try {
					switch ( $type ) {
						case 'to':
							$pm->addAddress( $email, $name );
							break;
						case 'cc':
							$pm->addCC( $email, $name );
							break;
						case 'bcc':
							$pm->addBCC( $email, $name );
							break;
						case 'reply_to':
							$pm->addReplyTo( $email, $name );
							break;
					}
				} catch ( \PHPMailer\PHPMailer\Exception $e ) {
					continue;
				}
			}
		}

		$pm->Subject = $subject;
		$pm->Body    = $message;

		if ( '' === $content_type ) {
			$content_type = 'text/plain';
		}
		$content_type    = apply_filters( 'wp_mail_content_type', $content_type ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook, fired like wp_mail() does.
		$pm->ContentType = $content_type;
		if ( 'text/html' === $content_type ) {
			$pm->isHTML( true );
		}
		if ( '' === $charset ) {
			$charset = get_bloginfo( 'charset' );
		}
		$pm->CharSet = apply_filters( 'wp_mail_charset', $charset ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook, fired like wp_mail() does.

		foreach ( $custom as $h ) {
			$pm->addCustomHeader( $h[0], $h[1] );
		}
		if ( false !== stripos( $content_type, 'multipart' ) && '' !== $boundary ) {
			$pm->addCustomHeader( sprintf( 'Content-Type: %s; boundary="%s"', $content_type, $boundary ) );
		}

		foreach ( $attachments as $filename => $attachment ) {
			$attachment = trim( (string) $attachment );
			if ( '' === $attachment ) {
				continue;
			}
			try {
				$pm->addAttachment( $attachment, is_string( $filename ) ? $filename : '' );
			} catch ( \PHPMailer\PHPMailer\Exception $e ) {
				continue;
			}
		}

		// Compatibility: other plugins can adjust the message (AltBody, embedded images, DKIM…).
		do_action_ref_array( 'phpmailer_init', array( &$pm ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook, fired like wp_mail() does.

		return $pm;
	}

	/**
	 * Configures PHPMailer for SMTP with the plugin settings (applied after phpmailer_init).
	 *
	 * @param mixed $pm Paramètre $pm.
	 */
	private static function apply_smtp( $pm ) {
		$pm->isSMTP();
		$pm->Host    = trim( (string) IYM_Mailer_Settings::get( 'smtp_host' ) );
		$pm->Port    = (int) IYM_Mailer_Settings::get( 'smtp_port' );
		$pm->Timeout = 20;
		// Total limit per SMTP command (PHPMailer defaults to 300 s): a hung server does not block the page for 5 minutes.
		$pm->getSMTPInstance()->Timelimit = 30;

		$secure = IYM_Mailer_Settings::get( 'smtp_secure' );
		if ( 'ssl' === $secure || 'tls' === $secure ) {
			$pm->SMTPSecure  = $secure;
			$pm->SMTPAutoTLS = true;
		} else {
			$pm->SMTPSecure  = '';
			$pm->SMTPAutoTLS = false;
		}

		if ( IYM_Mailer_Settings::get( 'smtp_auth' ) ) {
			$pm->SMTPAuth = true;
			$pm->Username = IYM_Mailer_Settings::get( 'smtp_user' );
			$pm->Password = IYM_Mailer_Settings::get( 'smtp_pass' );
		} else {
			$pm->SMTPAuth = false;
		}

		// Return-Path: the authenticated mailbox if it is an email (IONOS rejects foreign senders).
		$user = (string) IYM_Mailer_Settings::get( 'smtp_user' );
		if ( is_email( $user ) ) {
			$pm->Sender = $user;
		} elseif ( is_email( $pm->From ) ) {
			$pm->Sender = $pm->From;
		}

		if ( self::$debug ) {
			$pm->SMTPDebug   = 2;
			$pm->Debugoutput = array( __CLASS__, 'debug_output' );
		}
	}

	/**
	 * Collects the SMTP dialogue, hiding the credentials.
	 *
	 * @param string $str Ligne du dialogue SMTP.
	 */
	public static function debug_output( $str ) {
		$s      = rtrim( (string) $str );
		$hidden = __( '[hidden]', 'info-y-mas-mailer' );
		$s      = preg_replace( '/(AUTH (?:PLAIN|XOAUTH2)) \S+/', '$1 ' . $hidden, $s );
		if ( self::$redact > 0 && false !== strpos( $s, 'CLIENT -> SERVER:' ) ) {
			$s = 'CLIENT -> SERVER: ' . $hidden;
			--self::$redact;
		}
		if ( preg_match( '/CLIENT -> SERVER: AUTH LOGIN$/', $s ) ) {
			self::$redact = 2;
		}
		self::$debug_log .= $s . "\n";
	}

	/* ------------------------------------------------------------ helpers */

	/**
	 * Email data in the format WordPress passes to wp_mail_succeeded / wp_mail_failed.
	 *
	 * @param array $atts Attributs de l’email.
	 */
	public static function mail_data( array $atts ) {
		$to = isset( $atts['to'] ) ? $atts['to'] : array();
		return array(
			'to'          => is_array( $to ) ? $to : explode( ',', (string) $to ),
			'subject'     => isset( $atts['subject'] ) ? (string) $atts['subject'] : '',
			'message'     => isset( $atts['message'] ) ? (string) $atts['message'] : '',
			'headers'     => isset( $atts['headers'] ) ? $atts['headers'] : array(),
			'attachments' => isset( $atts['attachments'] ) ? $atts['attachments'] : array(),
		);
	}

	/**
	 * Plugin or theme that called wp_mail().
	 *
	 * @return string Chaîne de caractères.
	 */
	public static function detect_source() {
		$file = '';
		// Not debugging: finds which plugin or theme called wp_mail(), to show it as the "Source" in the log.
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, 40 ) as $frame ) { // phpcs:ignore WordPress.PHP.DevelopmentFunctions
			if ( isset( $frame['function'] ) && 'wp_mail' === $frame['function'] && empty( $frame['class'] ) ) {
				$file = isset( $frame['file'] ) ? wp_normalize_path( $frame['file'] ) : '';
				break;
			}
		}
		if ( '' === $file ) {
			return '';
		}
		$self = wp_normalize_path( IYM_MAILER_DIR );
		if ( 0 === strpos( $file, $self ) ) {
			return 'iym-mailer';
		}
		$map = array(
			wp_normalize_path( WP_PLUGIN_DIR ) . '/'    => '',
			wp_normalize_path( WPMU_PLUGIN_DIR ) . '/'  => 'mu:',
			wp_normalize_path( get_theme_root() ) . '/' => 'theme:',
		);
		foreach ( $map as $dir => $prefix ) {
			if ( 0 === strpos( $file, $dir ) ) {
				$rel  = substr( $file, strlen( $dir ) );
				$slug = strtok( $rel, '/' );
				return $prefix . preg_replace( '/\.php$/', '', (string) $slug );
			}
		}
		if ( false !== strpos( $file, '/wp-includes/' ) || false !== strpos( $file, '/wp-admin/' ) || false !== strpos( $file, '/wp-login.php' ) ) {
			return 'wordpress'; // phpcs:ignore WordPress.WP.CapitalPDangit -- internal identifier, must stay lowercase.
		}
		return 'other';
	}

	/**
	 * "Name <email>" → array( email, name ).
	 *
	 * @param mixed $str Paramètre $str.
	 * @return array Tableau associatif.
	 */
	public static function parse_addr( $str ) {
		$str = trim( (string) $str );
		if ( preg_match( '/^(.*)<([^>]+)>\s*$/', $str, $m ) ) {
			return array( trim( $m[2] ), trim( trim( $m[1] ), " \t\"'" ) );
		}
		return array( $str, '' );
	}

	/**
	 * Splits a comma-separated list, without splitting quoted parts.
	 *
	 * @param mixed $value Valeur.
	 * @return mixed Valeur renvoyée.
	 */
	public static function split_list( $value ) {
		$parts = preg_split( '/,(?=(?:[^"]*"[^"]*")*[^"]*$)/', (string) $value );
		$out   = array();
		foreach ( (array) $parts as $p ) {
			$p = trim( $p );
			if ( '' !== $p ) {
				$out[] = $p;
			}
		}
		return $out;
	}
}

// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
