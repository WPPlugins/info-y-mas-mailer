<?php
/**
 * Uninstall: deletes settings, log, saved attachments, transients and scheduled tasks
 * (on every site of a multisite network).
 *
 * @package IYM_Mailer
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/** Removes the plugin data of the current site. */
function iym_mailer_uninstall_site() {
	global $wpdb;

	foreach ( array( 'iym_mailer_settings', 'iym_mailer_db_version', 'iym_mailer_alert_grouped_email_failed', 'iym_mailer_alert_grouped_backup_used', 'iym_alert_grouped_email_failed', 'iym_alert_grouped_backup_used', 'iym_mailer_health', 'iym_mailer_wpms_import_last_id', 'iym_mailer_fluentsmtp_import_last_id', 'iym_mailer_postsmtp_import_last_id', 'iym_mailer_source_case_v1' ) as $iym_mailer_option ) {
		delete_option( $iym_mailer_option );
	}
	foreach ( array( 'iym_mailer_gmail_access_token', 'iym_mailer_alert_lock_email_failed', 'iym_mailer_alert_lock_backup_used' ) as $iym_mailer_transient ) {
		delete_transient( $iym_mailer_transient );
	}
	foreach ( array( 'iym_mailer_purge', 'iym_mailer_retry', 'iym_mailer_summary' ) as $iym_mailer_hook ) {
		wp_clear_scheduled_hook( $iym_mailer_hook );
	}

	$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $wpdb->prefix . 'iym_mailer_log' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- removes the plugin's own table on uninstall.

	// Saved attachments.
	$iym_mailer_up  = wp_upload_dir( null, false );
	$iym_mailer_dir = trailingslashit( $iym_mailer_up['basedir'] ) . 'iym-mailer';
	if ( is_dir( $iym_mailer_dir ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		if ( WP_Filesystem( false, false, true ) ) {
			global $wp_filesystem;
			$wp_filesystem->rmdir( $iym_mailer_dir, true );
		}
	}
}

if ( is_multisite() ) {
	foreach ( get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $iym_mailer_site_id ) {
		switch_to_blog( $iym_mailer_site_id );
		iym_mailer_uninstall_site();
		restore_current_blog();
	}
} else {
	iym_mailer_uninstall_site();
}
