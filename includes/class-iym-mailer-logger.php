<?php
/**
 * Email log: own table and full detail of every email.
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the plugin's own log table; caching a live log makes no sense.

/**
 * Email log: own table and full detail of every email.
 */
class IYM_Mailer_Logger {

	/**
	 * Version du schéma de la base de données.
	 */
	const DB_VERSION = '2';
	/**
	 * Nom du cron de purge du journal.
	 */
	const CRON_PURGE = 'iym_mailer_purge';

	/**
	 * Disables the wp_mail_* hooks while the engine fires its own (it has already logged).
	 *
	 * @var bool
	 */
	public static $skip_hooks = false;
	/**
	 * Context (source, parent_id) for emails sent by WordPress itself ("default" method).
	 *
	 * @var array
	 */
	public static $hook_context = array();
	/**
	 * Identifiant du dernier envoi journalisé.
	 *
	 * @var int
	 */
	public static $last_id = 0;
	/**
	 * Dernière erreur d'envoi.
	 *
	 * @var string
	 */
	public static $last_error = '';

	/**
	 * Renvoie le nom de la table du journal.
	 *
	 * @return string Chaîne de caractères.
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'iym_mailer_log';
	}

	/**
	 * Enregistre les hooks du journal.
	 */
	public static function init() {
		add_action( 'wp_mail_succeeded', array( __CLASS__, 'on_success' ) );
		add_action( 'wp_mail_failed', array( __CLASS__, 'on_failure' ) );
		add_action( self::CRON_PURGE, array( __CLASS__, 'purge' ) );
		add_action( 'init', array( __CLASS__, 'clear_orphan_crons' ), 99 );

		if ( get_option( 'iym_mailer_db_version' ) !== self::DB_VERSION ) {
			self::create_table();
		}
		self::migrate_source_case();
		self::schedule();
	}

	/**
	 * Une seule fois : harmonise la casse de l'origine du cœur dans le journal.
	 */
	private static function migrate_source_case() {
		if ( get_option( 'iym_mailer_source_case_v1' ) ) {
			return;
		}
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off fix in the plugin's own table.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET source = %s WHERE BINARY source = %s', $table, 'wordpress', 'WordPress' ) ); // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- legacy value to match.
		update_option( 'iym_mailer_source_case_v1', 1 );
	}

	/**
	 * Planifie le nettoyage du journal.
	 */
	public static function schedule() {
		if ( ! wp_next_scheduled( self::CRON_PURGE ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_PURGE );
		}
	}

	/** Scheduled tasks from older versions (or Pro) that nobody handles anymore. */
	public static function clear_orphan_crons() {
		foreach ( array( 'iym_mailer_retry', 'iym_mailer_summary' ) as $hook ) {
			if ( ! has_action( $hook ) && wp_next_scheduled( $hook ) ) {
				wp_clear_scheduled_hook( $hook );
			}
		}
	}

	/**
	 * Crée le journal à l'activation du plugin.
	 */
	public static function activate() {
		self::create_table();
		self::schedule();
	}

	/**
	 * Nettoie le journal à la désactivation.
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_PURGE );
	}

	/**
	 * Crée la table du journal.
	 */
	private static function create_table() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		$sql     = "CREATE TABLE {$table} (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			created_at datetime NOT NULL,
			updated_at datetime NULL,
			to_email text NOT NULL,
			cc_email text NULL,
			bcc_email text NULL,
			from_email varchar(255) NOT NULL DEFAULT '',
			reply_to text NULL,
			subject varchar(255) NOT NULL DEFAULT '',
			content_type varchar(50) NOT NULL DEFAULT '',
			status varchar(10) NOT NULL DEFAULT 'sent',
			mailer varchar(20) NOT NULL DEFAULT '',
			used_backup tinyint(1) NOT NULL DEFAULT 0,
			attempts longtext NULL,
			error text NULL,
			source varchar(100) NOT NULL DEFAULT '',
			payload longtext NULL,
			attachments text NULL,
			retry_count tinyint(3) unsigned NOT NULL DEFAULT 0,
			next_retry datetime NULL,
			parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY created_at (created_at),
			KEY status (status),
			KEY next_retry (next_retry)
		) {$charset};";
		dbDelta( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange -- creates the plugin's own table.
		update_option( 'iym_mailer_db_version', self::DB_VERSION );
	}

	/* ------------------------------------------------------------ writing */

	/**
	 * Logs (or updates, if $info['log_id']) an email handled by the engine.
	 *
	 * @param array $atts Attributs de l’email.
	 * @param array $info Informations.
	 * @return int Row ID (0 if the log is disabled).
	 */
	public static function record( array $atts, array $info ) {
		global $wpdb;
		$table  = self::table();
		$now    = current_time( 'mysql', true );
		$ok     = ! empty( $info['ok'] );
		$log_id = isset( $info['log_id'] ) ? (int) $info['log_id'] : 0;

		if ( $log_id ) {
			$row = self::get( $log_id );
			if ( ! $row ) {
				return 0;
			}
			$attempts = array_merge( (array) $row['attempts'], (array) $info['attempts'] );
			$count    = (int) $row['retry_count'] + 1;
			/** Next retry (UTC datetime) after a new attempt on the same entry; null = none. */
			$next = apply_filters( 'iym_mailer_retry_next', null, $ok, $count, $row );
			$wpdb->update(
				$table,
				array(
					'updated_at'  => $now,
					'status'      => $ok ? 'sent' : 'failed',
					'mailer'      => (string) $info['mailer'],
					'used_backup' => ( $ok && count( (array) $info['attempts'] ) > 1 ) ? 1 : 0,
					'attempts'    => wp_json_encode( $attempts ),
					'error'       => $ok ? '' : mb_substr( (string) $info['error'], 0, 2000 ),
					'retry_count' => $count,
					'next_retry'  => $next,
				),
				array( 'id' => $log_id )
			);
			self::$last_id    = $log_id;
			self::$last_error = $ok ? '' : (string) $info['error'];
			return $log_id;
		}

		self::$last_error = $ok ? '' : (string) $info['error'];
		if ( ! IYM_Mailer_Settings::get( 'log_enabled' ) ) {
			self::$last_id = 0;
			return 0;
		}

		$fields = self::extract( $atts );
		$store  = (bool) IYM_Mailer_Settings::get( 'store_content' );

		$payload  = array(
			'to'          => $fields['to_list'],
			'subject'     => $fields['subject'],
			'headers'     => $fields['headers'],
			'message'     => $store ? $fields['message'] : null,
			'attachments' => array(),
		);
		$att_meta = array();
		/** Saved attachment copies: index => path. Made by the Pro add-on. */
		$stored = (array) apply_filters( 'iym_mailer_store_attachments', array(), $fields['attachments'] );
		foreach ( $fields['attachments'] as $i => $a ) {
			$copy                     = isset( $stored[ $i ] ) ? $stored[ $i ] : '';
			$payload['attachments'][] = array(
				'name'   => $a['name'],
				'path'   => $a['path'],
				'stored' => $copy,
			);
			$att_meta[]               = array(
				'name'   => $a['name'],
				'size'   => $a['size'],
				'stored' => '' !== $copy,
			);
		}

		/** First retry (UTC datetime) for a failed email; null = none. Scheduled by the Pro add-on. */
		$next = $ok ? null : apply_filters( 'iym_mailer_retry_first', null, $info, $store );

		$wpdb->insert(
			$table,
			array(
				'created_at'   => $now,
				'to_email'     => $fields['to'],
				'cc_email'     => $fields['cc'],
				'bcc_email'    => $fields['bcc'],
				'from_email'   => mb_substr( $fields['from'], 0, 255 ),
				'reply_to'     => $fields['reply_to'],
				'subject'      => mb_substr( $fields['subject'], 0, 255 ),
				'content_type' => mb_substr( $fields['content_type'], 0, 50 ),
				'status'       => $ok ? 'sent' : 'failed',
				'mailer'       => (string) ( isset( $info['mailer'] ) ? $info['mailer'] : '' ),
				'used_backup'  => ( $ok && isset( $info['attempts'] ) && count( (array) $info['attempts'] ) > 1 ) ? 1 : 0,
				'attempts'     => wp_json_encode( isset( $info['attempts'] ) ? $info['attempts'] : array() ),
				'error'        => $ok ? '' : mb_substr( (string) $info['error'], 0, 2000 ),
				'source'       => mb_substr( isset( $info['source'] ) ? (string) $info['source'] : '', 0, 100 ),
				'payload'      => wp_json_encode( $payload ),
				'attachments'  => wp_json_encode( $att_meta ),
				'retry_count'  => 0,
				'next_retry'   => $next,
				'parent_id'    => isset( $info['parent_id'] ) ? (int) $info['parent_id'] : 0,
			)
		);
		self::$last_id = (int) $wpdb->insert_id;
		return self::$last_id;
	}

	/**
	 * Emails sent by WordPress itself ("default" method).
	 *
	 * @param array $mail_data Données de l’email.
	 */
	public static function on_success( $mail_data ) {
		if ( self::$skip_hooks ) {
			return;
		}
		self::record_hook( is_array( $mail_data ) ? $mail_data : array(), true, '' );
	}

	/**
	 * Journalise un échec d'envoi.
	 *
	 * @param mixed $error Erreur.
	 */
	public static function on_failure( $error ) {
		if ( self::$skip_hooks ) {
			return;
		}
		$data = ( $error instanceof WP_Error ) ? $error->get_error_data() : array();
		$msg  = ( $error instanceof WP_Error ) ? $error->get_error_message() : '';
		self::record_hook( is_array( $data ) ? $data : array(), false, $msg );
	}

	/**
	 * Journalise un envoi à partir du hook d'envoi.
	 *
	 * @param array $mail_data Données de l’email.
	 * @param bool  $ok Paramètre $ok.
	 * @param mixed $error Erreur.
	 */
	private static function record_hook( array $mail_data, $ok, $error ) {
		$ctx                = self::$hook_context;
		self::$hook_context = array();
		self::record(
			$mail_data,
			array(
				'ok'          => $ok,
				'mailer'      => 'default',
				'attempts'    => array(
					array(
						'mailer' => 'default',
						'ok'     => $ok,
						'error'  => $error,
						'time'   => gmdate( 'Y-m-d H:i:s' ),
					),
				),
				'error'       => $error,
				'source'      => isset( $ctx['source'] ) ? $ctx['source'] : '',
				'parent_id'   => isset( $ctx['parent_id'] ) ? $ctx['parent_id'] : 0,
				'allow_retry' => false,
			)
		);
	}

	/**
	 * Readable fields from the wp_mail() arguments.
	 *
	 * @param array $atts Attributs de l’email.
	 */
	private static function extract( array $atts ) {
		$to = isset( $atts['to'] ) ? $atts['to'] : array();
		if ( ! is_array( $to ) ) {
			$to = explode( ',', (string) $to );
		}
		$to = array_values( array_filter( array_map( 'trim', array_map( 'strval', $to ) ) ) );

		$headers = isset( $atts['headers'] ) ? $atts['headers'] : array();
		if ( ! is_array( $headers ) ) {
			$headers = explode( "\n", str_replace( "\r\n", "\n", (string) $headers ) );
		}
		$headers = array_values( array_filter( array_map( 'trim', array_map( 'strval', $headers ) ) ) );

		$h = array(
			'from'         => '',
			'cc'           => array(),
			'bcc'          => array(),
			'reply-to'     => array(),
			'content-type' => '',
		);
		foreach ( $headers as $line ) {
			if ( false === strpos( $line, ':' ) ) {
				continue;
			}
			list( $name, $value ) = explode( ':', $line, 2 );
			$name                 = strtolower( trim( $name ) );
			$value                = trim( $value );
			if ( in_array( $name, array( 'cc', 'bcc', 'reply-to' ), true ) ) {
				$h[ $name ] = array_merge( $h[ $name ], IYM_Mailer::split_list( $value ) );
			} elseif ( 'from' === $name || 'content-type' === $name ) {
				$h[ $name ] = $value;
			}
		}

		$from = $h['from'];
		if ( '' === $from || IYM_Mailer_Settings::get( 'force_from' ) ) {
			$cfg = (string) IYM_Mailer_Settings::get( 'from_email' );
			if ( '' !== $cfg ) {
				$name = (string) IYM_Mailer_Settings::get( 'from_name' );
				$from = '' !== $name ? $name . ' <' . $cfg . '>' : $cfg;
			}
		}

		$ct = $h['content-type'];
		if ( '' === $ct ) {
			$ct = (string) apply_filters( 'wp_mail_content_type', 'text/plain' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WordPress core hook.
		}
		$ct = strtolower( trim( strtok( $ct, ';' ) ) );

		$attachments = isset( $atts['attachments'] ) ? $atts['attachments'] : array();
		if ( ! is_array( $attachments ) ) {
			$attachments = explode( "\n", str_replace( "\r\n", "\n", (string) $attachments ) );
		}
		$att = array();
		foreach ( $attachments as $fname => $path ) {
			$path = trim( (string) $path );
			if ( '' === $path ) {
				continue;
			}
			$att[] = array(
				'name' => is_string( $fname ) ? $fname : wp_basename( $path ),
				'path' => $path,
				'size' => is_readable( $path ) ? (int) filesize( $path ) : 0,
			);
		}

		return array(
			'to_list'      => $to,
			'to'           => implode( ', ', $to ),
			'cc'           => implode( ', ', $h['cc'] ),
			'bcc'          => implode( ', ', $h['bcc'] ),
			'reply_to'     => implode( ', ', $h['reply-to'] ),
			'from'         => $from,
			'subject'      => isset( $atts['subject'] ) ? (string) $atts['subject'] : '',
			'message'      => isset( $atts['message'] ) ? (string) $atts['message'] : '',
			'headers'      => $headers,
			'content_type' => $ct,
			'attachments'  => $att,
		);
	}

	/* ------------------------------------------------------------ attachments */

	/**
	 * Renvoie le dossier des pièces jointes.
	 *
	 * @return string Chaîne de caractères.
	 */
	public static function attachments_dir() {
		$up = wp_upload_dir( null, false );
		return trailingslashit( wp_normalize_path( $up['basedir'] ) ) . 'iym-mailer';
	}

	/**
	 * Supprime les pièces jointes stockées.
	 *
	 * @param array $payload Paramètre $payload.
	 */
	private static function delete_stored_files( array $payload ) {
		$base = self::attachments_dir();
		$dirs = array();
		foreach ( isset( $payload['attachments'] ) ? (array) $payload['attachments'] : array() as $a ) {
			if ( ! empty( $a['stored'] ) && 0 === strpos( wp_normalize_path( $a['stored'] ), $base . '/' ) && file_exists( $a['stored'] ) ) {
				wp_delete_file( $a['stored'] );
				$dirs[ dirname( $a['stored'] ) ] = true;
			}
		}
		$fs = self::filesystem();
		foreach ( array_keys( $dirs ) as $d ) {
			if ( $fs ) {
				$fs->rmdir( $d ); // Only removes it if it is empty.
			}
		}
	}

	/**
	 * Supprime un dossier et son contenu.
	 *
	 * @param string $dir Dossier.
	 */
	private static function rrmdir( $dir ) {
		$fs = self::filesystem();
		if ( $fs && is_dir( $dir ) ) {
			$fs->rmdir( $dir, true );
		}
	}

	/**
	 * Direct WP_Filesystem (the attachments live under wp-content/uploads).
	 *
	 * @return mixed Valeur renvoyée.
	 */
	private static function filesystem() {
		global $wp_filesystem;
		if ( empty( $wp_filesystem ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			if ( ! WP_Filesystem( false, false, true ) ) {
				return null;
			}
		}
		return $wp_filesystem;
	}

	/* -------------------------------------------------------------- reading */

	/**
	 * A full entry (attempts, payload and attachments decoded) or null.
	 *
	 * @param int $id Identifiant.
	 * @return mixed Valeur renvoyée.
	 */
	public static function get( $id ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return $row ? self::decode( $row ) : null;
	}

	/**
	 * Décode une ligne du journal.
	 *
	 * @param array $row Ligne de la base de données.
	 * @return mixed Valeur renvoyée.
	 */
	private static function decode( array $row ) {
		foreach ( array( 'attempts', 'payload', 'attachments' ) as $k ) {
			$v         = isset( $row[ $k ] ) ? json_decode( (string) $row[ $k ], true ) : null;
			$row[ $k ] = is_array( $v ) ? $v : array();
		}
		foreach ( array( 'id', 'used_backup', 'retry_count', 'parent_id' ) as $k ) {
			$row[ $k ] = (int) $row[ $k ];
		}
		return $row;
	}

	/**
	 * Log search.
	 *
	 * @param array $args status (sent|failed), search, source, mailer, since, until (Y-m-d or Y-m-d H:i:s, UTC),
	 *                    ids (array), limit, offset, fields ('list' without payload | 'full').
	 * @return array rows, total.
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$table = self::table();
		$where = array( '1=1' );
		$vals  = array();

		if ( ! empty( $args['status'] ) && in_array( $args['status'], array( 'sent', 'failed' ), true ) ) {
			$where[] = 'status = %s';
			$vals[]  = $args['status'];
		}
		if ( ! empty( $args['search'] ) ) {
			$like    = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';
			$where[] = '(to_email LIKE %s OR cc_email LIKE %s OR subject LIKE %s OR from_email LIKE %s)';
			array_push( $vals, $like, $like, $like, $like );
		}
		if ( ! empty( $args['source'] ) ) {
			$where[] = 'source = %s';
			$vals[]  = (string) $args['source'];
		}
		if ( ! empty( $args['mailer'] ) ) {
			$where[] = 'mailer = %s';
			$vals[]  = (string) $args['mailer'];
		}
		if ( ! empty( $args['since'] ) ) {
			$where[] = 'created_at >= %s';
			$vals[]  = self::to_mysql( $args['since'], false );
		}
		if ( ! empty( $args['until'] ) ) {
			$where[] = 'created_at <= %s';
			$vals[]  = self::to_mysql( $args['until'], true );
		}
		if ( ! empty( $args['ids'] ) ) {
			$ids     = array_map( 'absint', (array) $args['ids'] );
			$where[] = 'id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
			$vals    = array_merge( $vals, $ids );
		}

		$w      = implode( ' AND ', $where );
		$limit  = isset( $args['limit'] ) ? max( 1, min( 5000, (int) $args['limit'] ) ) : 50;
		$offset = isset( $args['offset'] ) ? max( 0, (int) $args['offset'] ) : 0;
		$cols   = ( isset( $args['fields'] ) && 'full' === $args['fields'] ) ? '*'
			: 'id, created_at, updated_at, to_email, cc_email, bcc_email, from_email, reply_to, subject, content_type, status, mailer, used_backup, attempts, error, source, attachments, retry_count, next_retry, parent_id';

		// $w only contains the placeholders built above and $cols is a fixed list: every value goes through prepare().
		$count_sql = "SELECT COUNT(*) FROM %i WHERE {$w}";
		$rows_sql  = "SELECT {$cols} FROM %i WHERE {$w} ORDER BY id DESC LIMIT %d OFFSET %d";

		// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$total = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, array_merge( array( $table ), $vals ) ) );
		$rows  = $wpdb->get_results( $wpdb->prepare( $rows_sql, array_merge( array( $table ), $vals, array( $limit, $offset ) ) ), ARRAY_A );
		// phpcs:enable WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return array(
			'rows'  => array_map( array( __CLASS__, 'decode' ), (array) $rows ),
			'total' => $total,
		);
	}

	/**
	 * Input date (Y-m-d, site local time) → UTC datetime.
	 *
	 * @param mixed $date Date.
	 * @param mixed $end Paramètre $end.
	 * @return mixed Valeur renvoyée.
	 */
	private static function to_mysql( $date, $end ) {
		$date = trim( (string) $date );
		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
			$date .= $end ? ' 23:59:59' : ' 00:00:00';
		}
		return get_gmt_from_date( $date, 'Y-m-d H:i:s' );
	}

	/* ------------------------------------------------------------ cleanup */

	/**
	 * Supprime les envois plus anciens que la durée de conservation.
	 */
	public static function purge() {
		global $wpdb;
		$table  = self::table();
		$days   = max( 1, (int) IYM_Mailer_Settings::get( 'log_retention' ) );
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - $days * DAY_IN_SECONDS );

		$with_files = $wpdb->get_results( $wpdb->prepare( 'SELECT payload FROM %i WHERE created_at < %s AND attachments LIKE %s', $table, $cutoff, '%"stored":true%' ), ARRAY_A );
		foreach ( (array) $with_files as $r ) {
			$p = json_decode( (string) $r['payload'], true );
			if ( is_array( $p ) ) {
				self::delete_stored_files( $p );
			}
		}
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s', $table, $cutoff ) );
	}

	/**
	 * Supprime des envois du journal.
	 *
	 * @param array $ids Identifiants concernés.
	 * @return mixed Valeur renvoyée.
	 */
	public static function delete( array $ids ) {
		global $wpdb;
		$n = 0;
		foreach ( array_map( 'absint', $ids ) as $id ) {
			$row = self::get( $id );
			if ( $row ) {
				self::delete_stored_files( $row['payload'] );
				$n += (int) $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
			}
		}
		return $n;
	}

	/**
	 * Vide le journal.
	 */
	public static function clear() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'TRUNCATE TABLE %i', self::table() ) );
		self::rrmdir( self::attachments_dir() );
		// Empty log: the histories imported by Pro can be imported again.
		foreach ( array( 'iym_mailer_wpms_import_last_id', 'iym_mailer_fluentsmtp_import_last_id', 'iym_mailer_postsmtp_import_last_id' ) as $cursor ) {
			delete_option( $cursor );
		}
	}

	/**
	 * Supprime les fichiers stockés lors de la désinstallation.
	 */
	public static function uninstall_files() {
		self::rrmdir( self::attachments_dir() );
	}
}
