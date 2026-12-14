<?php
/**
 * Admin page: Settings → Info y Más Mailer Tabs: Settings · Test email · Log · Tools (add-ons can add more).
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin page: Settings → Info y Más Mailer
 * Tabs: Settings · Test email · Log · Tools (add-ons can add more).
 */
class IYM_Mailer_Admin {

	/**
	 * Identifiant de la page d'administration.
	 */
	const SLUG = 'iym-mailer';

	/**
	 * Enregistre les hooks d'administration.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', array( __CLASS__, 'register_settings' ) );
		add_action( 'admin_init', array( __CLASS__, 'maybe_oauth_callback' ) );
		add_action( 'admin_notices', array( __CLASS__, 'conflict_notice' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );

		foreach ( array( 'test', 'connect', 'disconnect', 'clear_log', 'bulk', 'import', 'test_alerts' ) as $a ) {
			add_action( 'admin_post_iym_mailer_' . $a, array( __CLASS__, 'handle_' . $a ) );
		}
		add_filter( 'plugin_action_links_' . plugin_basename( IYM_MAILER_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * CSS and JS on the plugin page and on the dashboard (widget).
	 *
	 * @param string $hook Nom du hook.
	 */
	public static function assets( $hook ) {
		if ( ! in_array( $hook, array( 'index.php', 'settings_page_' . self::SLUG ), true ) ) {
			return;
		}
		wp_enqueue_style( 'iym-mailer-admin', plugins_url( 'assets/admin.css', IYM_MAILER_FILE ), array(), IYM_MAILER_VERSION );
		if ( 'settings_page_' . self::SLUG === $hook ) {
			wp_enqueue_script( 'iym-mailer-admin', plugins_url( 'assets/admin.js', IYM_MAILER_FILE ), array(), IYM_MAILER_VERSION, true );
		}
	}

	/**
	 * Ajoute les liens dans la liste des extensions.
	 *
	 * @param array $links Paramètre $links.
	 * @return mixed Valeur renvoyée.
	 */
	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'info-y-mas-mailer' ) . '</a>' );
		return $links;
	}

	/**
	 * Renvoie l'adresse d'un onglet de la page de réglages.
	 *
	 * @param string $tab Onglet.
	 * @param array  $args Arguments de la requête.
	 * @return mixed Valeur renvoyée.
	 */
	public static function url( $tab = 'settings', array $args = array() ) {
		return add_query_arg(
			array_merge(
				array(
					'page' => self::SLUG,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( 'options-general.php' )
		);
	}

	/**
	 * Ajoute le menu d'administration.
	 */
	public static function menu() {
		add_options_page( 'Info y Más Mailer', 'Info y Más Mailer', 'manage_options', self::SLUG, array( __CLASS__, 'render_page' ) );
	}

	/**
	 * Enregistre les réglages.
	 */
	public static function register_settings() {
		register_setting(
			'iym_mailer_group',
			IYM_Mailer_Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( 'IYM_Mailer_Settings', 'sanitize' ),
				'default'           => IYM_Mailer_Settings::defaults(),
			)
		);
	}

	/* -------------------------------------------------------------- notices */

	/**
	 * Enregistre un message à afficher.
	 *
	 * @param mixed  $type Paramètre $type.
	 * @param string $msg Message.
	 */
	public static function set_notice( $type, $msg ) {
		set_transient( 'iym_mailer_notice_' . get_current_user_id(), array( $type, $msg ), 120 );
	}

	/**
	 * Affiche les messages enregistrés.
	 */
	private static function print_notice() {
		$key = 'iym_mailer_notice_' . get_current_user_id();
		$n   = get_transient( $key );
		if ( $n ) {
			delete_transient( $key );
			printf( '<div class="notice notice-%s is-dismissible"><p>%s</p></div>', esc_attr( $n[0] ), nl2br( esc_html( $n[1] ) ) );
		}
	}

	/**
	 * Affiche un avertissement si un autre plugin SMTP est actif.
	 */
	public static function conflict_notice() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'plugins', 'settings_page_' . self::SLUG ), true ) ) {
			return;
		}
		$c = IYM_Mailer_Importer::active_conflicts();
		if ( $c ) {
			printf(
				'<div class="notice notice-warning"><p><strong>Info y Más Mailer:</strong> %s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: names of other active SMTP plugins. */
						__( '%s is active. Two SMTP plugins at the same time can cause duplicate or failed emails: deactivate it once you have imported its settings (Tools tab).', 'info-y-mas-mailer' ),
						implode( ', ', $c )
					)
				)
			);
		}
	}

	/**
	 * Vérifie le nonce et les droits avant une action.
	 *
	 * @param mixed $nonce Paramètre $nonce.
	 */
	public static function guard( $nonce ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'info-y-mas-mailer' ), 403 );
		}
		check_admin_referer( $nonce );
	}

	/**
	 * Redirige vers un onglet après une action.
	 *
	 * @param string $tab Onglet.
	 * @param array  $args Arguments de la requête.
	 */
	public static function back( $tab = 'settings', array $args = array() ) {
		wp_safe_redirect( self::url( $tab, $args ) );
		exit;
	}

	/* -------------------------------------------------------------- escaping */

	/**
	 * Echoes a pre-built fragment (fields, badges, pills), filtered by wp_kses() at output time.
	 *
	 * @param string $html Fragment.
	 */
	public static function kses( $html ) {
		$common = array(
			'class'      => true,
			'id'         => true,
			'style'      => true,
			'title'      => true,
			'data-*'     => true,
			'aria-label' => true,
			'aria-live'  => true,
		);
		$tags   = array(
			'a'      => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
			'br'     => array(),
			'button' => array(
				'type'     => true,
				'name'     => true,
				'value'    => true,
				'disabled' => true,
			),
			'div'    => array(),
			'em'     => array(),
			'i'      => array(),
			'input'  => array(
				'type'         => true,
				'name'         => true,
				'value'        => true,
				'placeholder'  => true,
				'autocomplete' => true,
				'accept'       => true,
				'checked'      => true,
				'disabled'     => true,
				'readonly'     => true,
				'required'     => true,
			),
			'label'  => array( 'for' => true ),
			'option' => array(
				'value'    => true,
				'selected' => true,
			),
			'p'      => array(),
			'select' => array(
				'name'     => true,
				'disabled' => true,
				'required' => true,
			),
			'small'  => array(),
			'span'   => array(),
			'strong' => array(),
		);
		foreach ( $tags as $tag => $attributes ) {
			$tags[ $tag ] = $attributes + $common;
		}
		// Older supported WordPress versions strip "display" from style attributes.
		$css = static function ( $properties ) {
			$properties[] = 'display';
			return $properties;
		};
		add_filter( 'safe_style_css', $css );
		echo wp_kses( $html, $tags );
		remove_filter( 'safe_style_css', $css );
	}

	/* --------------------------------------------------------------- OAuth */

	/** Google redirects back to the settings page with ?code=...&state=... */
	public static function maybe_oauth_callback() {
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- protected by the OAuth state below.
		if ( self::SLUG !== $page ) {
			return;
		}
		if ( ! isset( $_GET['code'] ) && ! isset( $_GET['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$skey  = 'iym_mailer_oauth_state_' . get_current_user_id();
		$saved = get_transient( $skey );
		delete_transient( $skey );
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended

		if ( ! $saved || ! hash_equals( (string) $saved, $state ) ) {
			self::set_notice( 'error', __( 'Invalid response from Google (wrong or expired state). Please try again.', 'info-y-mas-mailer' ) );
			self::back();
		}
		if ( isset( $_GET['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			/* translators: %s: error code returned by Google. */
			self::set_notice( 'error', sprintf( __( 'Google refused the connection: %s', 'info-y-mas-mailer' ), sanitize_text_field( wp_unslash( $_GET['error'] ) ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			self::back();
		}

		$res = IYM_Mailer_Gmail::handle_code( sanitize_text_field( wp_unslash( $_GET['code'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		self::set_notice( is_wp_error( $res ) ? 'error' : 'success', is_wp_error( $res ) ? $res->get_error_message() : __( 'Gmail connected.', 'info-y-mas-mailer' ) );
		self::back();
	}

	/**
	 * Lance la connexion Gmail.
	 */
	public static function handle_connect() {
		self::guard( 'iym_mailer_connect' );
		if ( '' === (string) IYM_Mailer_Settings::get( 'google_client_id' ) || '' === (string) IYM_Mailer_Settings::get( 'google_client_secret' ) ) {
			self::set_notice( 'error', __( 'Save the Google Client ID and Client Secret first.', 'info-y-mas-mailer' ) );
			self::back();
		}
		add_filter(
			'allowed_redirect_hosts',
			static function ( $hosts ) {
				$hosts[] = 'accounts.google.com';
				return $hosts;
			}
		);
		wp_safe_redirect( IYM_Mailer_Gmail::auth_url() );
		exit;
	}

	/**
	 * Déconnecte Gmail.
	 */
	public static function handle_disconnect() {
		self::guard( 'iym_mailer_disconnect' );
		IYM_Mailer_Gmail::disconnect();
		self::set_notice( 'success', __( 'Gmail disconnected.', 'info-y-mas-mailer' ) );
		self::back();
	}

	/* ------------------------------------------------------------- actions */

	/**
	 * Envoie l'email de test.
	 */
	public static function handle_test() {
		self::guard( 'iym_mailer_test' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		$to     = isset( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : '';
		$mailer = isset( $_POST['mailer'] ) ? sanitize_key( wp_unslash( $_POST['mailer'] ) ) : '';
		// phpcs:enable
		if ( ! is_email( $to ) ) {
			self::set_notice( 'error', __( 'Enter a valid recipient email.', 'info-y-mas-mailer' ) );
			self::back( 'test' );
		}
		set_transient( 'iym_mailer_test_result_' . get_current_user_id(), IYM_Mailer_Tester::run( $to, $mailer ), 10 * MINUTE_IN_SECONDS );
		self::back( 'test' );
	}

	/**
	 * Envoie une alerte de test.
	 */
	public static function handle_test_alerts() {
		self::guard( 'iym_mailer_test_alerts' );
		$r = IYM_Mailer_Alerts::test();
		if ( is_wp_error( $r ) ) {
			self::set_notice( 'error', $r->get_error_message() );
		} else {
			$parts = array();
			if ( null !== $r['email'] ) {
				$parts[] = $r['email'] ? __( 'Email: sent', 'info-y-mas-mailer' ) : __( 'Email: failed (see the log)', 'info-y-mas-mailer' );
			}
			if ( null !== $r['webhook'] ) {
				/* translators: %s: error returned by the webhook. */
				$parts[] = true === $r['webhook'] ? __( 'Webhook: OK', 'info-y-mas-mailer' ) : sprintf( __( 'Webhook: error · %s', 'info-y-mas-mailer' ), $r['webhook'] );
			}
			$bad = ( false === $r['email'] ) || ( null !== $r['webhook'] && true !== $r['webhook'] );
			self::set_notice( $bad ? 'warning' : 'success', __( 'Test alert.', 'info-y-mas-mailer' ) . ' ' . implode( ' · ', $parts ) );
		}
		self::back( 'tools' );
	}

	/**
	 * Importe la configuration d'un autre plugin SMTP.
	 */
	public static function handle_import() {
		self::guard( 'iym_mailer_import' );
		$source = isset( $_POST['source'] ) ? sanitize_key( wp_unslash( $_POST['source'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified in guard().
		$r      = IYM_Mailer_Importer::import( $source );
		if ( is_wp_error( $r ) ) {
			self::set_notice( 'error', $r->get_error_message() );
		} else {
			$name = IYM_Mailer_Importer::SOURCES[ $source ];
			/* translators: 1: name of an SMTP plugin, 2: list of imported setting keys. */
			$msg = sprintf( __( 'Settings imported from %1$s: %2$s.', 'info-y-mas-mailer' ), $name, implode( ', ', $r['imported'] ) );
			if ( $r['warnings'] ) {
				$msg .= "\n" . implode( "\n", $r['warnings'] );
			}
			/* translators: %s: name of an SMTP plugin. */
			$msg .= "\n" . sprintf( __( 'Send a test email and, if it works, deactivate %s.', 'info-y-mas-mailer' ), $name );
			self::set_notice( $r['warnings'] ? 'warning' : 'success', $msg );
		}
		self::back( 'tools' );
	}

	/**
	 * Vide le journal.
	 */
	public static function handle_clear_log() {
		self::guard( 'iym_mailer_clear_log' );
		IYM_Mailer_Logger::clear();
		self::set_notice( 'success', __( 'Log cleared.', 'info-y-mas-mailer' ) );
		self::back( 'log' );
	}

	/**
	 * Exécute une action groupée sur le journal.
	 */
	public static function handle_bulk() {
		self::guard( 'iym_mailer_bulk' );
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified in guard().
		$ids    = isset( $_POST['ids'] ) ? array_map( 'absint', (array) $_POST['ids'] ) : array();
		$action = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		// phpcs:enable
		if ( ! $ids ) {
			self::set_notice( 'warning', __( 'No email selected.', 'info-y-mas-mailer' ) );
			self::back( 'log' );
		}
		if ( 'delete' === $action ) {
			$n = IYM_Mailer_Logger::delete( $ids );
			/* translators: %d: number of deleted log entries. */
			self::set_notice( 'success', sprintf( _n( '%d entry deleted.', '%d entries deleted.', $n, 'info-y-mas-mailer' ), $n ) );
		} else {
			/** Bulk actions added by add-ons (e.g. "resend" in Pro). */
			do_action( 'iym_mailer_bulk_action', $action, $ids );
		}
		self::back( 'log' );
	}

	/**
	 * Log filters from a request.
	 *
	 * @param array $src Source.
	 * @return mixed Valeur renvoyée.
	 */
	public static function log_filters( array $src ) {
		$args = array();
		foreach ( array( 'status', 'search', 'source', 'since', 'until' ) as $k ) {
			if ( isset( $src[ $k ] ) && '' !== $src[ $k ] ) {
				$args[ $k ] = sanitize_text_field( wp_unslash( $src[ $k ] ) );
			}
		}
		foreach ( array( 'since', 'until' ) as $k ) {
			if ( isset( $args[ $k ] ) && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $args[ $k ] ) ) {
				unset( $args[ $k ] );
			}
		}
		return $args;
	}

	/* --------------------------------------------------------------- pages */

	/**
	 * Affiche la page de réglages.
	 */
	public static function render_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		/** Page tabs (add-ons can add their own: slug => title). */
		$tabs    = (array) apply_filters(
			'iym_mailer_admin_tabs',
			array(
				'settings' => __( 'Settings', 'info-y-mas-mailer' ),
				'test'     => __( 'Test email', 'info-y-mas-mailer' ),
				'log'      => __( 'Log', 'info-y-mas-mailer' ),
				'tools'    => __( 'Tools', 'info-y-mas-mailer' ),
			)
		);
		$default = (string) apply_filters( 'iym_mailer_default_tab', 'settings' );
		$tab     = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : $default; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( ! isset( $tabs[ $tab ] ) ) {
			$tab = $default;
		}

		echo '<div class="wrap"><h1>Info y Más Mailer</h1>';
		self::print_notice();
		echo '<h2 class="nav-tab-wrapper">';
		foreach ( $tabs as $slug => $label ) {
			printf( '<a href="%s" class="nav-tab%s">%s</a>', esc_url( self::url( $slug ) ), $slug === $tab ? ' nav-tab-active' : '', esc_html( $label ) );
		}
		echo '</h2>';

		switch ( $tab ) {
			case 'test':
				self::tab_test();
				break;
			case 'log':
				isset( $_GET['view'] ) ? self::tab_log_detail( absint( $_GET['view'] ) ) : self::tab_log(); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				break;
			case 'tools':
				self::tab_tools();
				break;
			case 'settings':
				self::tab_settings();
				break;
			default:
				/** Content of a tab added by an add-on. */
				do_action( 'iym_mailer_render_tab_' . $tab );
		}
		echo '</div>';
	}

	/* ---- form helpers ---- */

	/**
	 * Renvoie le nom d'un champ de réglage.
	 *
	 * @param string $key Clé (texte).
	 * @return string Chaîne de caractères.
	 */
	public static function field_name( $key ) {
		return IYM_Mailer_Settings::OPTION . '[' . $key . ']';
	}

	/**
	 * Affiche une note pour un réglage verrouillé.
	 *
	 * @param string $key Clé (texte).
	 * @return string Chaîne de caractères.
	 */
	public static function locked_note( $key ) {
		return IYM_Mailer_Settings::locked( $key ) ? ' <em>' . esc_html__( '(defined in wp-config.php)', 'info-y-mas-mailer' ) . '</em>' : '';
	}

	/**
	 * Affiche un champ de saisie.
	 *
	 * @param string $key Clé (texte).
	 * @param string $type Paramètre $type.
	 * @param string $css_class Paramètre $css_class.
	 * @param string $placeholder Paramètre $placeholder.
	 */
	public static function input( $key, $type = 'text', $css_class = 'regular-text', $placeholder = '' ) {
		$secret = in_array( $key, IYM_Mailer_Settings::secret_keys(), true );
		$value  = $secret ? '' : IYM_Mailer_Settings::get( $key );
		if ( $secret && '' !== (string) IYM_Mailer_Settings::get( $key ) ) {
			$placeholder = __( '•••••••• (saved; leave empty to keep it)', 'info-y-mas-mailer' );
		}
		return sprintf(
			'<input type="%s" class="%s" name="%s" value="%s" placeholder="%s" autocomplete="off"%s />%s',
			esc_attr( $type ),
			esc_attr( $css_class ),
			esc_attr( self::field_name( $key ) ),
			esc_attr( $value ),
			esc_attr( $placeholder ),
			IYM_Mailer_Settings::locked( $key ) ? ' disabled' : '',
			self::locked_note( $key )
		);
	}

	/**
	 * Affiche une case à cocher.
	 *
	 * @param string $key Clé (texte).
	 * @param string $label Libellé.
	 */
	public static function checkbox( $key, $label ) {
		return sprintf(
			'<label><input type="checkbox" name="%s" value="1"%s%s /> %s</label>',
			esc_attr( self::field_name( $key ) ),
			checked( (bool) IYM_Mailer_Settings::get( $key ), true, false ),
			IYM_Mailer_Settings::locked( $key ) ? ' disabled' : '',
			esc_html( $label )
		);
	}

	/**
	 * Affiche une liste déroulante.
	 *
	 * @param string $key Clé (texte).
	 * @param array  $options Options.
	 * @return string Chaîne de caractères.
	 */
	public static function select( $key, array $options ) {
		$html = '<select name="' . esc_attr( self::field_name( $key ) ) . '"' . ( IYM_Mailer_Settings::locked( $key ) ? ' disabled' : '' ) . '>';
		foreach ( $options as $v => $l ) {
			$html .= sprintf( '<option value="%s"%s>%s</option>', esc_attr( $v ), selected( (string) IYM_Mailer_Settings::get( $key ), (string) $v, false ), esc_html( $l ) );
		}
		return $html . '</select>' . self::locked_note( $key );
	}

	/**
	 * Affiche une ligne de formulaire.
	 *
	 * @param string $label Libellé.
	 * @param mixed  $inner Paramètre $inner.
	 * @param string $desc Paramètre $desc.
	 */
	public static function row( $label, $inner, $desc = '' ) {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>';
		self::kses( $inner );
		if ( '' !== $desc ) {
			echo '<p class="description">' . wp_kses(
				$desc,
				array(
					'code'   => array(),
					'strong' => array(),
					'a'      => array(
						'href'   => array(),
						'target' => array(),
						'rel'    => array(),
					),
				)
			) . '</p>';
		}
		echo '</td></tr>';
	}

	/**
	 * Renvoie un badge coloré.
	 *
	 * @param mixed $text Paramètre $text.
	 * @param mixed $color Paramètre $color.
	 * @return string Chaîne de caractères.
	 */
	public static function badge( $text, $color ) {
		return sprintf( '<span style="display:inline-block;padding:1px 8px;border-radius:10px;font-size:12px;background:%s;color:#fff">%s</span>', esc_attr( $color ), esc_html( $text ) );
	}

	/**
	 * Renvoie le badge d'état d'un envoi.
	 *
	 * @param array $r Requête REST.
	 * @return mixed Valeur renvoyée.
	 */
	public static function status_badge( array $r ) {
		$html = 'sent' === $r['status'] ? self::badge( __( 'Sent', 'info-y-mas-mailer' ), '#00a32a' ) : self::badge( __( 'Failed', 'info-y-mas-mailer' ), '#b32d2e' );
		if ( ! empty( $r['used_backup'] ) ) {
			$html .= ' ' . self::badge( __( 'Backup', 'info-y-mas-mailer' ), '#dba617' );
		}
		if ( ! empty( $r['retry_count'] ) ) {
			/* translators: %d: number of retries. */
			$html .= ' ' . self::badge( sprintf( _n( '%d retry', '%d retries', (int) $r['retry_count'], 'info-y-mas-mailer' ), (int) $r['retry_count'] ), '#72aee6' );
		}
		if ( 'failed' === $r['status'] && ! empty( $r['next_retry'] ) ) {
			/* translators: %s: time of the next retry. */
			$html .= '<br><small>' . esc_html( sprintf( __( 'Retry: %s', 'info-y-mas-mailer' ), get_date_from_gmt( $r['next_retry'], 'H:i' ) ) ) . '</small>';
		}
		return $html;
	}

	/* ---- Settings tab ---- */

	/**
	 * Affiche l'onglet des réglages.
	 */
	private static function tab_settings() {
		$mailer = IYM_Mailer_Settings::get( 'mailer' );
		?>
		<form method="post" action="options.php" id="iym-settings-form" data-iym-mailer="<?php echo esc_attr( $mailer ); ?>">
			<?php settings_fields( 'iym_mailer_group' ); ?>

			<h2><?php esc_html_e( 'Sending method', 'info-y-mas-mailer' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				// "Gmail (simple)" is only a preset of the SMTP method: same value, recognised by the server name.
				$gmail_host   = 'smtp.gmail.com' === strtolower( trim( (string) IYM_Mailer_Settings::get( 'smtp_host' ) ) );
				$gmail_preset = 'smtp' === $mailer && $gmail_host;
				$radios       = '';
				foreach (
					array(
						array( 'smtp', __( 'Standard SMTP (IONOS, OVH, etc.)', 'info-y-mas-mailer' ), false ),
						array( 'smtp', __( 'Gmail (simple: app password)', 'info-y-mas-mailer' ), true ),
						array( 'gmail', __( 'Gmail / Google Workspace (advanced: API with OAuth 2.0)', 'info-y-mas-mailer' ), false ),
						array( 'default', __( 'WordPress default (not recommended)', 'info-y-mas-mailer' ), false ),
					) as list( $val, $label, $is_preset )
				) {
					$disabled = IYM_Mailer_Settings::locked( 'mailer' ) || ( $is_preset && IYM_Mailer_Settings::locked( 'smtp_host' ) && ! $gmail_host );
					$radios  .= sprintf(
						'<label style="display:block;margin-bottom:4px"><input type="radio" class="iym-mailer-radio" name="%s" value="%s"%s%s%s /> %s</label>',
						esc_attr( self::field_name( 'mailer' ) ),
						esc_attr( $val ),
						$is_preset ? ' data-iym-preset="gmail"' : '',
						checked( $is_preset ? $gmail_preset : $mailer === $val && ! ( 'smtp' === $val && $gmail_preset ), true, false ),
						$disabled ? ' disabled' : '',
						esc_html( $label )
					);
				}
				self::row( __( 'Send with', 'info-y-mas-mailer' ), $radios . self::locked_note( 'mailer' ) );
				/** Extra rows after "Send with" (Pro: backup connection). */
				do_action( 'iym_mailer_settings_method_rows' );
				self::row( __( 'From email', 'info-y-mas-mailer' ), self::input( 'from_email', 'email' ), __( 'Must be a mailbox your provider allows you to send from.', 'info-y-mas-mailer' ) );
				self::row( __( 'From name', 'info-y-mas-mailer' ), self::input( 'from_name' ) );
				self::row( __( 'Force sender', 'info-y-mas-mailer' ), self::checkbox( 'force_from', __( 'Always use this sender (recommended: avoids rejections for senders outside your domain)', 'info-y-mas-mailer' ) ) );
				?>
			</table>

			<div id="iym-smtp">
				<h2>SMTP</h2>
				<div id="iym-gmail-simple">
					<ol>
						<li><?php esc_html_e( 'Turn on 2-Step Verification on your Google account.', 'info-y-mas-mailer' ); ?></li>
						<li>
							<?php
							echo wp_kses(
								/* translators: %s: link to the Google app passwords page. */
								sprintf( __( 'Create an app password at %s.', 'info-y-mas-mailer' ), '<a href="https://myaccount.google.com/apppasswords" target="_blank" rel="noopener">myaccount.google.com/apppasswords</a>' ),
								array(
									'a' => array(
										'href'   => array(),
										'target' => array(),
										'rel'    => array(),
									),
								)
							);
							?>
						</li>
						<li><?php esc_html_e( 'Enter your full Gmail address as Username and as From email, and the 16-character code as Password. Fill in the password: if you leave it empty, the one saved for your previous provider is kept.', 'info-y-mas-mailer' ); ?></li>
						<li><?php esc_html_e( 'Save the changes and send a test from the "Test email" tab.', 'info-y-mas-mailer' ); ?></li>
					</ol>
					<p class="description">
						<?php esc_html_e( 'Google Workspace administrators may block app passwords. An app password gives broader access to your account than the send-only OAuth permission; you can revoke it at any time in your Google account.', 'info-y-mas-mailer' ); ?>
					</p>
				</div>
				<table class="form-table" role="presentation">
					<?php
					self::row( __( 'SMTP server', 'info-y-mas-mailer' ), self::input( 'smtp_host' ), __( 'IONOS Spain: <code>smtp.ionos.es</code> (port 587 with TLS, or 465 with SSL).', 'info-y-mas-mailer' ) );
					self::row( __( 'Port', 'info-y-mas-mailer' ), self::input( 'smtp_port', 'number', 'small-text' ) );
					self::row(
						__( 'Encryption', 'info-y-mas-mailer' ),
						self::select(
							'smtp_secure',
							array(
								'tls'  => __( 'TLS (STARTTLS, port 587)', 'info-y-mas-mailer' ),
								'ssl'  => __( 'SSL (port 465)', 'info-y-mas-mailer' ),
								'none' => __( 'None (not recommended)', 'info-y-mas-mailer' ),
							)
						)
					);
					self::row( __( 'Authentication', 'info-y-mas-mailer' ), self::checkbox( 'smtp_auth', __( 'The server requires a username and password', 'info-y-mas-mailer' ) ) );
					self::row( __( 'Username', 'info-y-mas-mailer' ), self::input( 'smtp_user' ), __( 'With IONOS this is the full email address.', 'info-y-mas-mailer' ) );
					self::row( __( 'Password', 'info-y-mas-mailer' ), self::input( 'smtp_pass', 'password' ), __( 'Stored encrypted. You can also define it in <code>wp-config.php</code>: <code>define( \'IYM_MAILER_SMTP_PASS\', \'…\' );</code>', 'info-y-mas-mailer' ) );
					?>
				</table>
			</div>

			<div id="iym-gmail">
				<h2><?php esc_html_e( 'Gmail (OAuth 2.0)', 'info-y-mas-mailer' ); ?></h2>
				<ol>
					<?php
					foreach (
						array(
							array( 'https://console.cloud.google.com/projectcreate', __( 'Create a project', 'info-y-mas-mailer' ), __( 'In Google Cloud Console.', 'info-y-mas-mailer' ) ),
							array( 'https://console.cloud.google.com/apis/library/gmail.googleapis.com', __( 'Enable the Gmail API', 'info-y-mas-mailer' ), __( 'Check that the right project is selected.', 'info-y-mas-mailer' ) ),
							array( 'https://console.cloud.google.com/auth/overview', __( 'Configure the consent screen', 'info-y-mas-mailer' ), __( 'Choose "Internal" for your own Google Workspace organization; otherwise choose "External" and then publish the app "In production" (in "Testing" the token expires after 7 days). With "External" and an unverified app, Google may show a warning when you connect.', 'info-y-mas-mailer' ) ),
							array( 'https://console.cloud.google.com/auth/clients', __( 'Create an OAuth client', 'info-y-mas-mailer' ), __( 'Choose the "Web application" type and add the Redirect URI shown below, copied exactly, to "Authorized redirect URIs".', 'info-y-mas-mailer' ) ),
							array( '', '', __( 'Download the JSON file of the client as soon as you create it (the secret may not be shown again) and import it below. You can also paste the Client ID and Client Secret by hand.', 'info-y-mas-mailer' ) ),
							array( '', '', __( 'Save changes, then click "Connect with Google".', 'info-y-mas-mailer' ) ),
						) as list( $url, $title, $text )
					) {
						echo '<li>';
						if ( '' !== $url ) {
							echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener"><strong>' . esc_html( $title ) . '</strong></a>. ';
						}
						echo esc_html( $text ) . '</li>';
					}
					?>
				</ol>
				<table class="form-table" role="presentation">
					<?php
					self::row(
						__( 'Redirect URI', 'info-y-mas-mailer' ),
						'<input type="text" id="iym-redirect-uri" class="large-text code" readonly value="' . esc_attr( IYM_Mailer_Gmail::redirect_uri() ) . '" data-iym-select />'
						. '<button type="button" class="button" data-iym-copy="iym-redirect-uri" data-msg-copied="' . esc_attr__( 'Copied.', 'info-y-mas-mailer' ) . '" data-msg-manual="' . esc_attr__( 'Automatic copy is not available: the text is selected, copy it with Ctrl+C (Cmd+C on Mac).', 'info-y-mas-mailer' ) . '">' . esc_html__( 'Copy', 'info-y-mas-mailer' ) . '</button> <span aria-live="polite"></span>'
					);
					// No "name" attribute on the file input: assets/admin.js reads it and it is never submitted.
					self::row(
						__( 'JSON file', 'info-y-mas-mailer' ),
						'<label for="iym-gmail-json">' . esc_html__( 'Import the OAuth client JSON file', 'info-y-mas-mailer' ) . '</label><br />'
						. '<input type="file" id="iym-gmail-json" accept=".json" data-redirect-uri="' . esc_attr( IYM_Mailer_Gmail::redirect_uri() ) . '"'
						. ' data-msg-invalid="' . esc_attr__( 'This is not a valid OAuth client JSON file. Nothing was changed.', 'info-y-mas-mailer' ) . '"'
						. ' data-msg-installed="' . esc_attr__( 'This is a "Desktop app" client: a "Web application" client is required. Nothing was changed.', 'info-y-mas-mailer' ) . '"'
						. ' data-msg-id="' . esc_attr__( 'Client ID filled in.', 'info-y-mas-mailer' ) . '"'
						. ' data-msg-secret="' . esc_attr__( 'Client Secret filled in.', 'info-y-mas-mailer' ) . '"'
						. ' data-msg-locked-id="' . esc_attr__( 'The Client ID is locked (defined in wp-config.php): it was not changed.', 'info-y-mas-mailer' ) . '"'
						. ' data-msg-locked-secret="' . esc_attr__( 'The Client Secret is locked (defined in wp-config.php): it was not changed.', 'info-y-mas-mailer' ) . '"'
						. ' data-msg-save="' . esc_attr__( 'Save changes, then click "Connect with Google".', 'info-y-mas-mailer' ) . '"'
						. ' data-msg-uri="' . esc_attr__( 'Warning: the file does not include the Redirect URI of this site. Add it to "Authorized redirect URIs" of the client in Google.', 'info-y-mas-mailer' ) . '"'
						. ' /><div id="iym-gmail-json-msg" aria-live="polite"></div>',
						__( 'The file is read in your browser and is not uploaded. It contains the client secret: afterwards, delete it or keep it in a safe place.', 'info-y-mas-mailer' )
					);
					self::row( __( 'Client ID', 'info-y-mas-mailer' ), self::input( 'google_client_id', 'text', 'large-text' ) );
					self::row( __( 'Client Secret', 'info-y-mas-mailer' ), self::input( 'google_client_secret', 'password' ) );

					if ( IYM_Mailer_Gmail::is_connected() ) {
						$email  = IYM_Mailer_Settings::get( 'google_email' );
						$status = self::badge( __( 'Connected', 'info-y-mas-mailer' ), '#00a32a' )
							/* translators: %s: Google account email. */
							. ( $email ? ' ' . sprintf( esc_html__( 'as %s', 'info-y-mas-mailer' ), '<strong>' . esc_html( $email ) . '</strong>' ) : '' ) . ' · '
							. '<a href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=iym_mailer_disconnect' ), 'iym_mailer_disconnect' ) ) . '">' . esc_html__( 'Disconnect', 'info-y-mas-mailer' ) . '</a>';
					} else {
						$status = self::badge( __( 'Not connected', 'info-y-mas-mailer' ), '#b32d2e' ) . ' '
							. '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=iym_mailer_connect' ), 'iym_mailer_connect' ) ) . '">' . esc_html__( 'Connect with Google', 'info-y-mas-mailer' ) . '</a>'
							. '<p><strong>' . esc_html__( 'Before connecting, click "Save changes" at the bottom of the page: importing or pasting the Client ID and Client Secret does not save them.', 'info-y-mas-mailer' ) . '</strong></p>';
					}
					self::row( __( 'Status', 'info-y-mas-mailer' ), $status, __( 'Requested permission: <code>gmail.send</code> (send only; it cannot read your mail).', 'info-y-mas-mailer' ) );
					?>
				</table>
				<p class="description">
					<?php esc_html_e( 'Gmail replaces the sender with the connected account unless the configured email is a verified alias of that account.', 'info-y-mas-mailer' ); ?>
				</p>
			</div>

			<h2><?php esc_html_e( 'Log', 'info-y-mas-mailer' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::row( __( 'Log emails', 'info-y-mas-mailer' ), self::checkbox( 'log_enabled', __( 'Save every email in the log', 'info-y-mas-mailer' ) ) );
				self::row( __( 'Content', 'info-y-mas-mailer' ), self::checkbox( 'store_content', __( 'Save the email body', 'info-y-mas-mailer' ) ), __( 'Lets you see the content of each email in the log. Keep in mind it may contain personal data or access links (e.g. password resets).', 'info-y-mas-mailer' ) );
				self::row( __( 'Keep for (days)', 'info-y-mas-mailer' ), self::input( 'log_retention', 'number', 'small-text' ) );
				/** Extra rows in the Log section (Pro: attachments and retries). */
				do_action( 'iym_mailer_settings_log_rows' );
				?>
			</table>

			<h2><?php esc_html_e( 'Alerts', 'info-y-mas-mailer' ); ?></h2>
			<table class="form-table" role="presentation">
				<?php
				self::row( __( 'Email alert', 'info-y-mas-mailer' ), self::checkbox( 'alert_email_enabled', __( 'Send an email when an email fails', 'info-y-mas-mailer' ) ), __( 'If the connection itself is failing, this alert may not get out either.', 'info-y-mas-mailer' ) );
				self::row( __( 'Send alerts to', 'info-y-mas-mailer' ), self::input( 'alert_email_to', 'text', 'regular-text', get_option( 'admin_email' ) ), __( 'Several emails separated by commas. Empty = administrator email.', 'info-y-mas-mailer' ) );
				/** Extra Alerts rows (Pro: webhook and backup notice). */
				do_action( 'iym_mailer_settings_alert_rows' );
				?>
			</table>
			<p class="description">
				<?php
				/* translators: %d: minutes. */
				echo esc_html( sprintf( __( 'Alerts of the same type are grouped: at most one every %d minutes.', 'info-y-mas-mailer' ), (int) IYM_Mailer_Alerts::THROTTLE ) );
				?>
			</p>

			<?php
			/** Extra form sections (Pro: weekly summary). */
			do_action( 'iym_mailer_settings_sections' );
			submit_button( __( 'Save changes', 'info-y-mas-mailer' ) );
			?>
		</form>
		<?php self::pro_box(); ?>

		<?php
	}

	/* ---- Test tab ---- */

	/**
	 * Affiche l'onglet de test.
	 */
	private static function tab_test() {
		$user = wp_get_current_user();
		$key  = 'iym_mailer_test_result_' . get_current_user_id();
		$res  = get_transient( $key );
		$opts = array( '' => IYM_Mailer_Settings::backup() ? __( 'Normal configuration (main + backup)', 'info-y-mas-mailer' ) : __( 'Normal configuration (main)', 'info-y-mas-mailer' ) );
		if ( IYM_Mailer_Settings::mailer_ready( 'smtp' ) ) {
			$opts['smtp'] = __( 'SMTP only', 'info-y-mas-mailer' );
		}
		if ( IYM_Mailer_Settings::mailer_ready( 'gmail' ) ) {
			$opts['gmail'] = __( 'Gmail only', 'info-y-mas-mailer' );
		}
		?>
		<h2><?php esc_html_e( 'Send a test email', 'info-y-mas-mailer' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="iym_mailer_test" />
			<?php wp_nonce_field( 'iym_mailer_test' ); ?>
			<table class="form-table" role="presentation">
				<?php
				self::row( __( 'Send to', 'info-y-mas-mailer' ), '<input type="email" class="regular-text" name="to" required value="' . esc_attr( $user->user_email ) . '" />' );
				$sel = '<select name="mailer">';
				foreach ( $opts as $v => $l ) {
					$sel .= '<option value="' . esc_attr( $v ) . '">' . esc_html( $l ) . '</option>';
				}
				$sel .= '</select>';
				self::row( __( 'Connection', 'info-y-mas-mailer' ), $sel, __( 'Test each connection on its own to make sure all of them work.', 'info-y-mas-mailer' ) );
				?>
			</table>
			<?php submit_button( __( 'Send test', 'info-y-mas-mailer' ), 'primary', 'submit', false ); ?>
		</form>

		<?php
		if ( ! $res ) {
			return;
		}
		delete_transient( $key );
		echo '<h2>' . esc_html__( 'Result', 'info-y-mas-mailer' ) . '</h2>';
		if ( $res['ok'] ) {
			printf(
				'<div class="notice notice-success inline"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: 1: recipient, 2: connection used, 3: test mode. */
						__( 'Email sent to %1$s via %2$s (%3$s). Check the inbox and the spam folder.', 'info-y-mas-mailer' ),
						$res['to'],
						$res['mailer'],
						$res['mode']
					)
				)
			);
		} else {
			printf( '<div class="notice notice-error inline"><p><strong>%s</strong> %s</p></div>', esc_html__( 'Error:', 'info-y-mas-mailer' ), esc_html( $res['error'] ? $res['error'] : __( 'Unknown failure.', 'info-y-mas-mailer' ) ) );
		}
		if ( count( $res['attempts'] ) > 1 || ! $res['ok'] ) {
			echo '<ul>';
			foreach ( $res['attempts'] as $a ) {
				printf( '<li><strong>%s</strong>: %s</li>', esc_html( $a['mailer'] ), $a['ok'] ? 'OK' : esc_html( __( 'error', 'info-y-mas-mailer' ) . ' · ' . $a['error'] ) );
			}
			echo '</ul>';
		}
		if ( '' !== trim( (string) $res['diagnostics'] ) ) {
			echo '<h3>' . esc_html__( 'Diagnostics', 'info-y-mas-mailer' ) . '</h3><pre style="background:#f6f7f7;border:1px solid #c3c4c7;padding:12px;max-height:420px;overflow:auto;white-space:pre-wrap">' . esc_html( $res['diagnostics'] ) . '</pre>';
		}
		if ( ! $res['ok'] ) {
			echo '<p class="description">' . esc_html__( 'Common IONOS errors: "Could not authenticate" = wrong username or password; "Could not connect" = port blocked by the host (try 465/SSL or use Gmail, which works over HTTPS); "Sender address rejected" = the sender is not a mailbox of the account.', 'info-y-mas-mailer' ) . '</p>';
		}
	}

	/* ---- Log tab ---- */

	/**
	 * Affiche l'onglet du journal.
	 */
	private static function tab_log() {
		$input = array();
		foreach ( array( 'status', 'search', 'source', 'since', 'until' ) as $k ) {
			if ( isset( $_GET[ $k ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filters.
				// Slashed again: log_filters() expects request-like input and unslashes it.
				$input[ $k ] = wp_slash( sanitize_text_field( wp_unslash( $_GET[ $k ] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			}
		}
		$filters = self::log_filters( $input );
		$per     = 50;
		$paged   = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$res     = IYM_Mailer_Logger::query(
			array_merge(
				$filters,
				array(
					'limit'  => $per,
					'offset' => ( $paged - 1 ) * $per,
				)
			)
		);
		$v       = static function ( $k ) use ( $filters ) {
			return isset( $filters[ $k ] ) ? $filters[ $k ] : '';
		};

		if ( ! IYM_Mailer_Settings::get( 'log_enabled' ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'The log is disabled in Settings.', 'info-y-mas-mailer' ) . '</p></div>';
		}
		?>
		<form method="get" style="margin:16px 0;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
			<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>" />
			<input type="hidden" name="tab" value="log" />
			<select name="status">
				<option value=""><?php esc_html_e( 'All statuses', 'info-y-mas-mailer' ); ?></option>
				<option value="sent" <?php selected( $v( 'status' ), 'sent' ); ?>><?php esc_html_e( 'Sent', 'info-y-mas-mailer' ); ?></option>
				<option value="failed" <?php selected( $v( 'status' ), 'failed' ); ?>><?php esc_html_e( 'Failed', 'info-y-mas-mailer' ); ?></option>
			</select>
			<input type="search" name="search" placeholder="<?php esc_attr_e( 'Recipient, subject…', 'info-y-mas-mailer' ); ?>" value="<?php echo esc_attr( $v( 'search' ) ); ?>" />
			<label><?php echo esc_html_x( 'From', 'date range start', 'info-y-mas-mailer' ); ?> <input type="date" name="since" value="<?php echo esc_attr( $v( 'since' ) ); ?>" /></label>
			<label><?php echo esc_html_x( 'To', 'date range end', 'info-y-mas-mailer' ); ?> <input type="date" name="until" value="<?php echo esc_attr( $v( 'until' ) ); ?>" /></label>
			<?php submit_button( __( 'Filter', 'info-y-mas-mailer' ), 'secondary', '', false ); ?>
			<?php if ( $filters ) : ?>
				<a href="<?php echo esc_url( self::url( 'log' ) ); ?>"><?php esc_html_e( 'Clear filters', 'info-y-mas-mailer' ); ?></a>
			<?php endif; ?>
		</form>

		<?php
		/** Log toolbar (Pro: CSV export). */
		do_action( 'iym_mailer_log_toolbar', $filters );
		?>
		<p>
			<?php
			/* translators: %s: number of emails. */
			echo esc_html( sprintf( _n( '%s email.', '%s emails.', (int) $res['total'], 'info-y-mas-mailer' ), number_format_i18n( $res['total'] ) ) );
			?>
		</p>

		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" id="iym-bulk">
			<input type="hidden" name="action" value="iym_mailer_bulk" />
			<?php wp_nonce_field( 'iym_mailer_bulk' ); ?>
			<div class="tablenav top">
				<select name="bulk_action">
					<?php
					/** Bulk actions: value => label. */
					$bulk = (array) apply_filters( 'iym_mailer_bulk_actions', array( 'delete' => __( 'Delete from log', 'info-y-mas-mailer' ) ) );
					foreach ( $bulk as $val => $label ) {
						printf( '<option value="%s">%s</option>', esc_attr( $val ), esc_html( $label ) );
					}
					?>
				</select>
				<?php submit_button( __( 'Apply', 'info-y-mas-mailer' ), 'secondary', '', false, array( 'data-iym-confirm' => __( 'Apply to the selected emails?', 'info-y-mas-mailer' ) ) ); ?>
			</div>
			<table class="widefat striped">
				<thead>
					<tr>
						<td class="check-column"><input type="checkbox" class="iym-cb-all" /></td>
						<th><?php esc_html_e( 'Date', 'info-y-mas-mailer' ); ?></th>
						<th><?php esc_html_e( 'Status', 'info-y-mas-mailer' ); ?></th>
						<th><?php esc_html_e( 'Recipient', 'info-y-mas-mailer' ); ?></th>
						<th><?php esc_html_e( 'Subject', 'info-y-mas-mailer' ); ?></th>
						<th><?php esc_html_e( 'Source', 'info-y-mas-mailer' ); ?></th>
						<th><?php esc_html_e( 'Method', 'info-y-mas-mailer' ); ?></th>
						<th><?php esc_html_e( 'Error', 'info-y-mas-mailer' ); ?></th>
					</tr>
				</thead>
				<tbody>
				<?php if ( ! $res['rows'] ) : ?>
					<tr><td colspan="8"><?php esc_html_e( 'No emails to show.', 'info-y-mas-mailer' ); ?></td></tr>
				<?php endif; ?>
				<?php foreach ( $res['rows'] as $r ) : ?>
					<tr>
						<th class="check-column"><input type="checkbox" class="iym-cb" name="ids[]" value="<?php echo (int) $r['id']; ?>" /></th>
						<td><?php echo esc_html( get_date_from_gmt( $r['created_at'], 'Y-m-d H:i' ) ); ?></td>
						<td><?php self::kses( self::status_badge( $r ) ); ?></td>
						<td><?php echo esc_html( $r['to_email'] ); ?></td>
						<td>
							<a href="<?php echo esc_url( self::url( 'log', array( 'view' => $r['id'] ) ) ); ?>"><?php echo esc_html( '' !== $r['subject'] ? $r['subject'] : __( '(no subject)', 'info-y-mas-mailer' ) ); ?></a>
							<?php
							if ( $r['parent_id'] ) {
								/* translators: %d: original log entry ID. */
								echo ' <small>' . esc_html( sprintf( __( '(resend of #%d)', 'info-y-mas-mailer' ), (int) $r['parent_id'] ) ) . '</small>';
							}
							?>
						</td>
						<td><?php echo esc_html( $r['source'] ); ?></td>
						<td><?php echo esc_html( $r['mailer'] ); ?></td>
						<td><?php echo esc_html( wp_trim_words( (string) $r['error'], 14 ) ); ?></td>
					</tr>
				<?php endforeach; ?>
				</tbody>
			</table>
		</form>
		<?php
		$pages = (int) ceil( $res['total'] / $per );
		if ( $pages > 1 ) {
			echo '<div class="tablenav"><div class="tablenav-pages">' . wp_kses_post(
				paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', self::url( 'log', array_map( 'rawurlencode', $filters ) ) ),
						'format'  => '',
						'current' => $paged,
						'total'   => $pages,
					)
				)
			) . '</div></div>';
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:24px" data-iym-confirm="<?php esc_attr_e( 'Clear the whole log (and the saved attachments)?', 'info-y-mas-mailer' ); ?>">
			<input type="hidden" name="action" value="iym_mailer_clear_log" />
			<?php wp_nonce_field( 'iym_mailer_clear_log' ); ?>
			<?php submit_button( __( 'Clear log', 'info-y-mas-mailer' ), 'delete', '', false ); ?>
		</form>
		<?php
	}

	/**
	 * Affiche le détail d'un envoi.
	 *
	 * @param int $id Identifiant.
	 */
	private static function tab_log_detail( $id ) {
		$r = IYM_Mailer_Logger::get( $id );
		echo '<p><a href="' . esc_url( self::url( 'log' ) ) . '">' . esc_html__( '← Back to the log', 'info-y-mas-mailer' ) . '</a></p>';
		if ( ! $r ) {
			echo '<p>' . esc_html__( 'Entry not found.', 'info-y-mas-mailer' ) . '</p>';
			return;
		}
		$p       = $r['payload'];
		$has_msg = isset( $p['message'] ) && null !== $p['message'];

		echo '<h2>' . esc_html( '' !== $r['subject'] ? $r['subject'] : __( '(no subject)', 'info-y-mas-mailer' ) ) . ' <small>#' . (int) $r['id'] . '</small></h2>';
		echo '<table class="widefat striped" style="max-width:900px"><tbody>';
		$last = $r['updated_at']
			/* translators: %s: date and time of the last attempt. */
			? ' <small>' . esc_html( sprintf( __( '(last attempt %s)', 'info-y-mas-mailer' ), get_date_from_gmt( $r['updated_at'], 'Y-m-d H:i:s' ) ) ) . '</small>'
			: '';
		$rows = array(
			__( 'Status', 'info-y-mas-mailer' )   => self::status_badge( $r ),
			__( 'Date', 'info-y-mas-mailer' )     => esc_html( get_date_from_gmt( $r['created_at'], 'Y-m-d H:i:s' ) ) . $last,
			__( 'From', 'info-y-mas-mailer' )     => esc_html( $r['from_email'] ),
			__( 'To', 'info-y-mas-mailer' )       => esc_html( $r['to_email'] ),
			'CC'                                  => esc_html( $r['cc_email'] ),
			'BCC'                                 => esc_html( $r['bcc_email'] ),
			__( 'Reply-To', 'info-y-mas-mailer' ) => esc_html( $r['reply_to'] ),
			__( 'Source', 'info-y-mas-mailer' )   => esc_html( $r['source'] ),
			__( 'Method', 'info-y-mas-mailer' )   => esc_html( $r['mailer'] ),
			__( 'Format', 'info-y-mas-mailer' )   => esc_html( $r['content_type'] ),
		);
		if ( $r['parent_id'] ) {
			$rows[ __( 'Resend of', 'info-y-mas-mailer' ) ] = '<a href="' . esc_url( self::url( 'log', array( 'view' => $r['parent_id'] ) ) ) . '">#' . (int) $r['parent_id'] . '</a>';
		}
		if ( $r['error'] ) {
			$rows[ __( 'Error', 'info-y-mas-mailer' ) ] = '<span style="color:#b32d2e">' . esc_html( $r['error'] ) . '</span>';
		}
		foreach ( $rows as $label => $html ) {
			if ( '' === $html ) {
				continue;
			}
			echo '<tr><th style="width:140px">' . esc_html( $label ) . '</th><td>';
			self::kses( $html );
			echo '</td></tr>';
		}
		echo '</tbody></table>';

		if ( $r['attempts'] ) {
			echo '<h3>' . esc_html__( 'Attempts', 'info-y-mas-mailer' ) . '</h3><ol>';
			foreach ( $r['attempts'] as $a ) {
				printf(
					'<li>%s · <strong>%s</strong> · %s</li>',
					esc_html( get_date_from_gmt( $a['time'], 'Y-m-d H:i:s' ) ),
					esc_html( $a['mailer'] ),
					$a['ok'] ? '<span style="color:#00a32a">OK</span>' : '<span style="color:#b32d2e">' . esc_html( $a['error'] ) . '</span>'
				);
			}
			echo '</ol>';
		}

		if ( $r['attachments'] ) {
			echo '<h3>' . esc_html__( 'Attachments', 'info-y-mas-mailer' ) . '</h3><ul>';
			foreach ( $r['attachments'] as $a ) {
				printf(
					'<li>%s <small>(%s%s)</small></li>',
					esc_html( $a['name'] ),
					esc_html( size_format( (int) $a['size'] ) ),
					$a['stored'] ? ', ' . esc_html__( 'copy saved', 'info-y-mas-mailer' ) : ''
				);
			}
			echo '</ul>';
		}

		if ( ! empty( $p['headers'] ) ) {
			echo '<details style="margin:12px 0"><summary>' . esc_html__( 'Headers', 'info-y-mas-mailer' ) . '</summary><pre style="background:#f6f7f7;padding:8px;white-space:pre-wrap">' . esc_html( implode( "\n", (array) $p['headers'] ) ) . '</pre></details>';
		}

		echo '<h3>' . esc_html__( 'Content', 'info-y-mas-mailer' ) . '</h3>';
		if ( ! $has_msg ) {
			echo '<p><em>' . esc_html__( 'The content of this email was not saved.', 'info-y-mas-mailer' ) . '</em></p>';
		} elseif ( 'text/html' === $r['content_type'] ) {
			// Sandboxed iframe: no scripts, no access to the admin session.
			// The CSP blocks remote resources (tracking pixels, external styles) in the preview.
			$csp = '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; img-src data:">';
			// esc_attr() does not re-encode existing entities, which srcdoc would then decode once too many.
			echo '<iframe sandbox="" srcdoc="' . esc_attr( str_replace( '&', '&amp;', $csp . (string) $p['message'] ) ) . '" style="width:100%;max-width:900px;height:500px;border:1px solid #c3c4c7;background:#fff"></iframe>';
			echo '<p class="description">' . esc_html__( 'Remote images and other external content are blocked in this preview.', 'info-y-mas-mailer' ) . '</p>';
		} else {
			echo '<pre style="background:#fff;border:1px solid #c3c4c7;padding:12px;max-width:900px;white-space:pre-wrap">' . esc_html( (string) $p['message'] ) . '</pre>';
		}

		/** After the email detail (Pro: resend / forward). */
		do_action( 'iym_mailer_log_detail_after', $r );
	}

	/* ---- Tools tab ---- */

	/**
	 * Affiche l'onglet des outils.
	 */
	private static function tab_tools() {
		$post = admin_url( 'admin-post.php' );

		echo '<h2>' . esc_html__( 'Import from another SMTP plugin', 'info-y-mas-mailer' ) . '</h2>';
		$sources = IYM_Mailer_Importer::detected();
		foreach ( $sources as $source => $name ) {
			if ( in_array( $source, array( 'wp-mail-smtp', 'fluent-smtp', 'post-smtp' ), true ) ) {
				/* translators: %s: name of an SMTP plugin. */
				$intro = __( '%s settings were found. The method, sender, SMTP details (including the password, if it can be decrypted) and the Gmail client will be imported. The current values of those fields will be overwritten.', 'info-y-mas-mailer' );
			} else {
				/* translators: %s: name of an SMTP plugin. */
				$intro = __( '%s settings were found. The method, sender and SMTP details (including the password, if it can be decrypted) will be imported. The current values of those fields will be overwritten.', 'info-y-mas-mailer' );
			}
			echo '<p>' . esc_html( sprintf( $intro, $name ) ) . '</p>';
			echo '<form method="post" action="' . esc_url( $post ) . '" data-iym-confirm="' . esc_attr__( 'Import and overwrite the current settings?', 'info-y-mas-mailer' ) . '"><input type="hidden" name="action" value="iym_mailer_import" /><input type="hidden" name="source" value="' . esc_attr( $source ) . '" />';
			wp_nonce_field( 'iym_mailer_import' );
			/* translators: %s: name of an SMTP plugin. */
			submit_button( sprintf( __( 'Import from %s', 'info-y-mas-mailer' ), $name ), 'secondary', '', false );
			echo '</form>';
		}
		if ( ! $sources ) {
			echo '<p>' . esc_html__( 'No settings from a supported SMTP plugin were found on this site.', 'info-y-mas-mailer' ) . '</p>';
			/* translators: %s: names of the supported SMTP plugins. */
			echo '<p>' . esc_html( sprintf( __( 'Supported plugins: %s.', 'info-y-mas-mailer' ), implode( ', ', IYM_Mailer_Importer::SOURCES ) ) ) . '</p>';
		}

		echo '<h2>' . esc_html__( 'Alerts', 'info-y-mas-mailer' ) . '</h2><p>' . esc_html__( 'Send a test alert through the active channels.', 'info-y-mas-mailer' ) . '</p>';
		echo '<form method="post" action="' . esc_url( $post ) . '"><input type="hidden" name="action" value="iym_mailer_test_alerts" />';
		wp_nonce_field( 'iym_mailer_test_alerts' );
		submit_button( __( 'Test alerts', 'info-y-mas-mailer' ), 'secondary', '', false );
		echo '</form>';

		/** Extra Tools sections (Pro: history, summary, license). */
		do_action( 'iym_mailer_tools_sections' );

		echo '<h2>' . esc_html__( 'AI tools (MCP)', 'info-y-mas-mailer' ) . '</h2>';
		if ( ! IYM_Mailer_Abilities::available() ) {
			echo '<p>';
			self::kses( self::badge( __( 'Not available', 'info-y-mas-mailer' ), '#b32d2e' ) );
			echo ' ' . esc_html__( 'Requires WordPress 6.9 or later (Abilities API).', 'info-y-mas-mailer' ) . '</p>';
		} else {
			$adapter = class_exists( '\WP\MCP\Plugin' ) || class_exists( '\WP\MCP\Core\McpAdapter' );
			echo '<p>';
			self::kses( self::badge( __( 'Abilities API active', 'info-y-mas-mailer' ), '#00a32a' ) . ' ' );
			self::kses( $adapter ? self::badge( __( 'MCP Adapter active', 'info-y-mas-mailer' ), '#00a32a' ) : self::badge( __( 'MCP Adapter not found', 'info-y-mas-mailer' ), '#dba617' ) );
			echo '</p>';
			if ( ! $adapter ) {
				printf(
					'<p>%s</p>',
					wp_kses(
						/* translators: %s: link to the MCP Adapter plugin. */
						sprintf( __( 'Install the %s plugin to use these tools from Claude, n8n or other MCP clients.', 'info-y-mas-mailer' ), '<a href="https://github.com/WordPress/mcp-adapter" target="_blank" rel="noopener">MCP Adapter</a>' ),
						array(
							'a' => array(
								'href'   => array(),
								'target' => array(),
								'rel'    => array(),
							),
						)
					)
				);
			}
			echo '<p>' . esc_html__( 'Published tools (they require an administrator user, e.g. with an application password):', 'info-y-mas-mailer' );
			if ( ! self::pro_active() ) {
				echo ' ' . esc_html__( 'the free version includes the read-only ones; Pro adds sending, resending and settings.', 'info-y-mas-mailer' );
			}
			echo '</p><ul style="list-style:disc;padding-left:20px">';
			$list = function_exists( 'wp_get_abilities' ) ? wp_get_abilities() : array();
			foreach ( $list as $ab ) {
				if ( 0 === strpos( $ab->get_name(), 'iym-mailer/' ) ) {
					printf( '<li><code>%s</code> · %s</li>', esc_html( $ab->get_name() ), esc_html( $ab->get_label() ) );
				}
			}
			echo '</ul>';
		}

		echo '<h2>' . esc_html__( 'wp-config.php constants', 'info-y-mas-mailer' ) . '</h2>';
		echo '<p>' . wp_kses( __( 'Any setting can be set with an <code>IYM_MAILER_&lt;KEY&gt;</code> constant, which takes priority and locks the field. Example for IONOS:', 'info-y-mas-mailer' ), array( 'code' => array() ) ) . '</p>';
		echo '<pre style="background:#f6f7f7;padding:12px;max-width:700px">' . esc_html(
			"define( 'IYM_MAILER_MAILER', 'smtp' );\ndefine( 'IYM_MAILER_SMTP_HOST', 'smtp.ionos.es' );\ndefine( 'IYM_MAILER_SMTP_PORT', 587 );\ndefine( 'IYM_MAILER_SMTP_SECURE', 'tls' );\ndefine( 'IYM_MAILER_SMTP_USER', 'contact@example.com' );\ndefine( 'IYM_MAILER_SMTP_PASS', '…' );"
		) . '</pre>';
	}

	/* ----------------------------------------------------------------- Pro */

	/**
	 * Indique si l'extension Pro est active.
	 *
	 * @return mixed Valeur renvoyée.
	 */
	public static function pro_active() {
		return defined( 'IYM_MAILER_PRO_VERSION' );
	}

	/** Discreet Pro presentation (only on the plugin page and only if Pro is not installed). */
	public static function pro_box() {
		if ( self::pro_active() ) {
			return;
		}
		?>
		<div style="margin-top:24px;max-width:780px;background:#fff;border:1px solid #c3c4c7;border-left:4px solid #2271b1;padding:12px 16px">
			<h3 style="margin:0 0 6px">Info y Más Mailer Pro</h3>
			<p style="margin:0 0 8px"><?php esc_html_e( 'For sites where no email can be lost:', 'info-y-mas-mailer' ); ?></p>
			<ul style="list-style:disc;padding-left:20px;margin:0 0 8px">
				<li><?php echo wp_kses( __( '<strong>Backup connection</strong>: if SMTP fails, the email goes out through Gmail (or the other way round).', 'info-y-mas-mailer' ), array( 'strong' => array() ) ); ?></li>
				<li><?php echo wp_kses( __( '<strong>Automatic retries</strong> of failed emails.', 'info-y-mas-mailer' ), array( 'strong' => array() ) ); ?></li>
				<li><?php esc_html_e( 'Resend from the log, attachment copies and CSV export.', 'info-y-mas-mailer' ); ?></li>
				<li><?php echo wp_kses( __( '<strong>Webhook</strong> alerts (n8n…), weekly summary and a statistics tab with charts.', 'info-y-mas-mailer' ), array( 'strong' => array() ) ); ?></li>
				<li><?php esc_html_e( 'Email history import from WP Mail SMTP Pro, FluentSMTP and Post SMTP, and MCP tools for sending and settings.', 'info-y-mas-mailer' ); ?></li>
			</ul>
			<p style="margin:0"><a href="https://infoymas.es/info-y-mas-mailer-pro/" target="_blank" rel="noopener"><?php esc_html_e( 'Learn more', 'info-y-mas-mailer' ); ?></a></p>
		</div>
		<?php
	}
}
