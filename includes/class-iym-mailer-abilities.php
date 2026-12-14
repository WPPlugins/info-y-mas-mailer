<?php
/**
 * Abilities API (WordPress 6.9+) → exposed as MCP tools by the MCP Adapter plugin.
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Abilities API (WordPress 6.9+) → exposed as MCP tools by the MCP Adapter plugin.
 * The free version publishes the read-only ones; the Pro add-on adds those that modify or send.
 *
 * All require `manage_options`. None returns passwords or tokens.
 */
class IYM_Mailer_Abilities {

	/**
	 * Identifiant de la catégorie des capacités.
	 */
	const CATEGORY = 'iym-mailer';

	/**
	 * Enregistre les capacités du plugin pour l'API.
	 */
	public static function init() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register' ) );
	}

	/**
	 * Indique si les capacités sont disponibles.
	 *
	 * @return mixed Valeur renvoyée.
	 */
	public static function available() {
		return function_exists( 'wp_register_ability' );
	}

	/**
	 * Enregistre la catégorie des capacités.
	 */
	public static function register_category() {
		if ( function_exists( 'wp_register_ability_category' ) ) {
			wp_register_ability_category(
				self::CATEGORY,
				array(
					'label'       => __( 'Email (Info y Más Mailer)', 'info-y-mas-mailer' ),
					'description' => __( 'WordPress email sending over SMTP or Gmail: status, tests, log, statistics and settings.', 'info-y-mas-mailer' ),
				)
			);
		}
	}

	/**
	 * Vérifie les droits pour une capacité.
	 *
	 * @return mixed Valeur renvoyée.
	 */
	public static function can() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Renvoie les métadonnées d'une capacité.
	 *
	 * @param bool $read_only Paramètre $read_only.
	 * @param bool $destructive Paramètre $destructive.
	 * @param bool $idempotent Paramètre $idempotent.
	 */
	public static function meta( $read_only, $destructive = false, $idempotent = false ) {
		return array(
			'annotations'  => array(
				'readonly'    => $read_only,
				'destructive' => $destructive,
				'idempotent'  => $idempotent,
			),
			'show_in_rest' => true,
			'mcp'          => array(
				'public' => true,
				'type'   => 'tool',
			),
		);
	}

	/**
	 * Construit un schéma d'objet JSON.
	 *
	 * @param array $props Paramètre $props.
	 * @param array $required Paramètre $required.
	 * @return mixed Valeur renvoyée.
	 */
	public static function obj( array $props = array(), array $required = array() ) {
		$s = array(
			'type'                 => 'object',
			'properties'           => $props ? $props : new stdClass(),
			'additionalProperties' => false,
			'default'              => array(),
		);
		if ( $required ) {
			$s['required'] = $required;
			unset( $s['default'] );
		}
		return $s;
	}

	/**
	 * Enregistre toutes les capacités.
	 */
	public static function register() {
		$cat = self::CATEGORY;

		wp_register_ability(
			'iym-mailer/get-status',
			array(
				'label'               => __( 'Email sending status', 'info-y-mas-mailer' ),
				'description'         => 'Returns the main and backup sending methods and whether they are configured, the Gmail connection status, the sender, statistics for the last 7 days and the latest errors. Use it to diagnose the site\'s email problems.',
				'category'            => $cat,
				'input_schema'        => self::obj(),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( __CLASS__, 'get_status' ),
				'permission_callback' => array( __CLASS__, 'can' ),
				'meta'                => self::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'iym-mailer/get-settings',
			array(
				'label'               => __( 'Read email settings', 'info-y-mas-mailer' ),
				'description'         => 'Returns all the email plugin settings. Passwords and tokens are never returned: only whether they are set (smtp_pass_set, google_connected).',
				'category'            => $cat,
				'input_schema'        => self::obj(),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( 'IYM_Mailer_Settings', 'public_view' ),
				'permission_callback' => array( __CLASS__, 'can' ),
				'meta'                => self::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'iym-mailer/list-logs',
			array(
				'label'               => __( 'Search the email log', 'info-y-mas-mailer' ),
				'description'         => 'Lists sent or failed emails, newest first, without the message body. Optional filters: status, search (recipient, subject or sender), source (plugin that sent it, e.g. woocommerce), since/until (YYYY-MM-DD). Use get-log to see a full email.',
				'category'            => $cat,
				'input_schema'        => self::obj(
					array(
						'status' => array(
							'type' => 'string',
							'enum' => array( 'sent', 'failed' ),
						),
						'search' => array( 'type' => 'string' ),
						'source' => array( 'type' => 'string' ),
						'since'  => array(
							'type'        => 'string',
							'description' => 'YYYY-MM-DD (site time).',
						),
						'until'  => array(
							'type'        => 'string',
							'description' => 'YYYY-MM-DD (site time).',
						),
						'limit'  => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 200,
							'default' => 20,
						),
						'offset' => array(
							'type'    => 'integer',
							'minimum' => 0,
							'default' => 0,
						),
					)
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( __CLASS__, 'list_logs' ),
				'permission_callback' => array( __CLASS__, 'can' ),
				'meta'                => self::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'iym-mailer/get-log',
			array(
				'label'               => __( 'View a logged email', 'info-y-mas-mailer' ),
				'description'         => 'Returns a full log entry: recipients, headers, sending attempts with their errors, attachments and, if include_body is true and it was saved, the message body (it may contain personal data or access links).',
				'category'            => $cat,
				'input_schema'        => self::obj(
					array(
						'id'           => array(
							'type'    => 'integer',
							'minimum' => 1,
						),
						'include_body' => array(
							'type'    => 'boolean',
							'default' => false,
						),
					),
					array( 'id' )
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( __CLASS__, 'get_log' ),
				'permission_callback' => array( __CLASS__, 'can' ),
				'meta'                => self::meta( true, false, true ),
			)
		);

		wp_register_ability(
			'iym-mailer/get-stats',
			array(
				'label'               => __( 'Email statistics', 'info-y-mas-mailer' ),
				'description'         => 'Sent and failed totals, success rate, backup usage, retries, breakdown by method, by source (plugin) and by day, and the most frequent errors. Last 7 days by default.',
				'category'            => $cat,
				'input_schema'        => self::obj(
					array(
						'since' => array(
							'type'        => 'string',
							'description' => 'YYYY-MM-DD',
						),
						'until' => array(
							'type'        => 'string',
							'description' => 'YYYY-MM-DD',
						),
					)
				),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => array( __CLASS__, 'get_stats' ),
				'permission_callback' => array( __CLASS__, 'can' ),
				'meta'                => self::meta( true, false, true ),
			)
		);
	}

	/* ----------------------------------------------------------- callbacks */

	/**
	 * Renvoie l'état du plugin.
	 */
	public static function get_status() {
		$mailer = (string) IYM_Mailer_Settings::get( 'mailer' );
		$backup = IYM_Mailer_Settings::backup();
		$stats  = IYM_Mailer_Reports::stats();
		$fails  = IYM_Mailer_Logger::query(
			array(
				'status' => 'failed',
				'limit'  => 5,
			)
		);

		return array(
			'site'                => home_url(),
			'plugin_version'      => IYM_MAILER_VERSION,
			'mailer'              => $mailer,
			'mailer_ready'        => IYM_Mailer_Settings::mailer_ready( $mailer ),
			'backup_mailer'       => $backup,
			'backup_ready'        => $backup ? IYM_Mailer_Settings::mailer_ready( $backup ) : false,
			'from_email'          => (string) IYM_Mailer_Settings::get( 'from_email' ),
			'from_name'           => (string) IYM_Mailer_Settings::get( 'from_name' ),
			'smtp_host'           => (string) IYM_Mailer_Settings::get( 'smtp_host' ),
			'gmail_connected'     => IYM_Mailer_Gmail::is_connected(),
			'gmail_account'       => (string) IYM_Mailer_Settings::get( 'google_email' ),
			'conflicting_plugins' => array_values( IYM_Mailer_Importer::active_conflicts() ),
			'last_7_days'         => is_wp_error( $stats ) ? null : array(
				'sent'            => $stats['sent'],
				'failed'          => $stats['failed'],
				'success_rate'    => $stats['success_rate'],
				'backup_used'     => $stats['backup_used'],
				'pending_retries' => $stats['pending_retries'],
			),
			'recent_failures'     => array_map( array( __CLASS__, 'summary_row' ), $fails['rows'] ),
		);
	}



	/**
	 * Liste les envois du journal.
	 *
	 * @param array $input Données reçues.
	 */
	public static function list_logs( $input ) {
		$input = is_array( $input ) ? $input : array();
		$args  = array_intersect_key( $input, array_flip( array( 'status', 'search', 'source', 'since', 'until', 'limit', 'offset' ) ) );
		if ( ! isset( $args['limit'] ) ) {
			$args['limit'] = 20;
		}
		$args['limit'] = min( 200, (int) $args['limit'] );
		$res           = IYM_Mailer_Logger::query( $args );
		return array(
			'total'  => $res['total'],
			'offset' => isset( $args['offset'] ) ? (int) $args['offset'] : 0,
			'items'  => array_map( array( __CLASS__, 'summary_row' ), $res['rows'] ),
		);
	}

	/**
	 * Renvoie un envoi du journal.
	 *
	 * @param array $input Données reçues.
	 * @return mixed Valeur renvoyée.
	 */
	public static function get_log( $input ) {
		$row = IYM_Mailer_Logger::get( isset( $input['id'] ) ? (int) $input['id'] : 0 );
		if ( ! $row ) {
			return new WP_Error( 'iym_not_found', __( 'Entry not found.', 'info-y-mas-mailer' ) );
		}
		$out                 = self::summary_row( $row );
		$out['from']         = $row['from_email'];
		$out['cc']           = $row['cc_email'];
		$out['bcc']          = $row['bcc_email'];
		$out['reply_to']     = $row['reply_to'];
		$out['content_type'] = $row['content_type'];
		$out['headers']      = isset( $row['payload']['headers'] ) ? (array) $row['payload']['headers'] : array();
		$out['attempts']     = $row['attempts'];
		$out['attachments']  = $row['attachments'];
		$out['body_stored']  = isset( $row['payload']['message'] ) && null !== $row['payload']['message'];
		$out['parent_id']    = $row['parent_id'];
		if ( ! empty( $input['include_body'] ) && $out['body_stored'] ) {
			$out['body'] = (string) $row['payload']['message'];
		}
		return $out;
	}

	/**
	 * Renvoie les statistiques d'envoi.
	 *
	 * @param array $input Données reçues.
	 * @return bool true en cas de réussite, false sinon.
	 */
	public static function get_stats( $input ) {
		$input = is_array( $input ) ? $input : array();
		return IYM_Mailer_Reports::stats( isset( $input['since'] ) ? $input['since'] : '', isset( $input['until'] ) ? $input['until'] : '' );
	}



	/**
	 * Log row in compact format.
	 *
	 * @param array $r Requête REST.
	 */
	public static function summary_row( array $r ) {
		return array(
			'id'          => (int) $r['id'],
			'date'        => get_date_from_gmt( $r['created_at'], 'Y-m-d H:i:s' ),
			'status'      => $r['status'],
			'to'          => $r['to_email'],
			'subject'     => $r['subject'],
			'mailer'      => $r['mailer'],
			'used_backup' => (bool) $r['used_backup'],
			'source'      => $r['source'],
			'error'       => (string) $r['error'],
			'retries'     => (int) $r['retry_count'],
			'next_retry'  => $r['next_retry'] ? get_date_from_gmt( $r['next_retry'], 'Y-m-d H:i:s' ) : null,
		);
	}
}
