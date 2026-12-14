<?php
/**
 * Plugin Name:       Info y Más Mailer
 * Description:       Sends WordPress emails through SMTP (IONOS, etc.) or the Gmail API with OAuth 2.0. Includes a test email with diagnostics, an email log, alerts, dashboard status, import from other SMTP plugins and MCP tools for AI.
 * Version:           3.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Info y Más
 * Author URI:        https://infoymas.es
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       info-y-mas-mailer
 * Domain Path:       /languages
 *
 * @package IYM_Mailer
 */

defined( 'ABSPATH' ) || exit;

define( 'IYM_MAILER_VERSION', '3.1.0' );
/** Version of the extension API (hooks) used by the Pro add-on. */
define( 'IYM_MAILER_API', 1 );
define( 'IYM_MAILER_FILE', __FILE__ );
define( 'IYM_MAILER_DIR', plugin_dir_path( __FILE__ ) );

require_once IYM_MAILER_DIR . 'includes/class-iym-mailer-crypto.php';
require_once IYM_MAILER_DIR . 'includes/class-iym-mailer-settings.php';
require_once IYM_MAILER_DIR . 'includes/class-iym-mailer-gmail.php';
require_once IYM_MAILER_DIR . 'includes/class-iym-mailer.php';
require_once IYM_MAILER_DIR . 'includes/class-iym-mailer-logger.php';
require_once IYM_MAILER_DIR . 'includes/class-iym-mailer-alerts.php';
require_once IYM_MAILER_DIR . 'includes/class-iym-mailer-reports.php';
require_once IYM_MAILER_DIR . 'includes/class-iym-mailer-tester.php';
require_once IYM_MAILER_DIR . 'includes/class-iym-mailer-importer.php';
require_once IYM_MAILER_DIR . 'includes/class-iym-mailer-abilities.php';

if ( is_admin() ) {
	require_once IYM_MAILER_DIR . 'includes/class-iym-mailer-admin.php';
	require_once IYM_MAILER_DIR . 'includes/class-iym-mailer-dashboard.php';
}

register_activation_hook( __FILE__, array( 'IYM_Mailer_Logger', 'activate' ) );
register_deactivation_hook(
	__FILE__,
	static function () {
		IYM_Mailer_Logger::deactivate();
	}
);

add_action(
	'plugins_loaded',
	static function () {
		IYM_Mailer::init();
		IYM_Mailer_Logger::init();
		IYM_Mailer_Abilities::init();

		/*
		 * The core is ready: add-ons (Pro) hook in here.
		 * Pro versions older than 1.1.0 use class names that no longer exist: they are not loaded.
		 */
		if ( ! defined( 'IYM_MAILER_PRO_VERSION' ) || version_compare( IYM_MAILER_PRO_VERSION, '1.1.0', '>=' ) ) {
			do_action( 'iym_mailer_loaded' );
		} elseif ( is_admin() ) {
			add_action(
				'admin_notices',
				static function () {
					if ( current_user_can( 'activate_plugins' ) ) {
						echo '<div class="notice notice-error"><p>' . esc_html__( 'Info y Más Mailer Pro is out of date and has been paused: update it to version 1.1.0 or later.', 'info-y-mas-mailer' ) . '</p></div>';
					}
				}
			);
		}
		if ( is_admin() ) {
			IYM_Mailer_Admin::init();
			IYM_Mailer_Dashboard::init();
		}
	}
);

// When settings change, add-ons can reschedule their tasks.
add_action(
	'update_option_' . IYM_Mailer_Settings::OPTION,
	static function () {
		IYM_Mailer_Logger::schedule();
		do_action( 'iym_mailer_settings_updated' );
	}
);
