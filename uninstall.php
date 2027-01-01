<?php
// Runs when the plugin is deleted from the Plugins screen.
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$ssai_o = get_option( 'ssai_settings' );
if ( is_array( $ssai_o ) && ! empty( $ssai_o['indexnow_key'] ) && preg_match( '/^[a-f0-9]{32}$/', $ssai_o['indexnow_key'] ) ) {
	@unlink( ABSPATH . $ssai_o['indexnow_key'] . '.txt' ); // phpcs:ignore
}
delete_option( 'ssai_settings' );
delete_option( 'ssai_gsc' );
delete_option( 'ssai_gsc_status' );
delete_option( 'ssai_gsc_period' );
wp_clear_scheduled_hook( 'ssai_gsc_live_sync' );
wp_clear_scheduled_hook( 'ssai_bing_daily' );
delete_option( 'ssai_ai_last' );
delete_option( 'ssai_brand' );
delete_option( 'ssai_calendar' );
delete_option( 'ssai_model_note' );
delete_option( 'ssai_google_updates' );
wp_clear_scheduled_hook( 'ssai_fetch_google_updates' );
wp_clear_scheduled_hook( 'ssai_indexnow_send' );
wp_clear_scheduled_hook( 'ssai_weekly_report' );
wp_clear_scheduled_hook( 'ssai_employer_daily' );
global $wpdb;
// Direct query with the post type: get_posts() may be altered by other plugins.
foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'ssai_emp_report' ) ) as $ssai_r ) { // phpcs:ignore WordPress.DB
	if ( 'ssai_emp_report' === get_post_type( (int) $ssai_r ) ) {
		wp_delete_post( (int) $ssai_r, true );
	}
}
foreach ( array( 'ssai_observatory', 'ssai_indexnow_log', 'ssai_indexnow_queue', 'ssai_gsc_import_site', 'ssai_authority', 'ssai_backlinks', 'ssai_backlink_opr', 'ssai_site_audit', 'ssai_aeo_audit', 'ssai_llms_txt', 'ssai_redirect_map', 'ssai_migrate_report', 'ssai_migrate_compare', 'ssai_sitemap_ver', 'ssai_flush_rules', 'ssai_ahrefs', 'ssai_schema_diag', 'ssai_site_map', 'ssai_crypt_ver', 'ssai_weekly', 'ssai_weekly_last', 'ssai_bing', 'ssai_woo', 'ssai_persian', 'ssai_impact_summary', 'ssai_ai_usage', 'ssai_prompts', 'ssai_whitelabel', 'ssai_topics', 'ssai_insight', 'ssai_employer', 'ssai_employer_draft', 'ssai_bing_links', 'ssai_leads', 'ssai_review', 'ssai_ga4', 'ssai_ga4_error', 'ssai_agents', 'ssai_images', 'ssai_relay_ip', 'ssai_ext_last_7', 'ssai_ext_last_28', 'ssai_ext_last_90', 'ssai_ext_last_180', 'ssai_ext_last_480' ) as $opt ) {
	delete_option( $opt );
}

// Remove only this plugin's own data. Yoast / Rank Math fields stay untouched.
foreach ( array( '_ssai_last_ai', '_ssai_score', '_ssai_history', '_ssai_psi', '_ssai_gsc_import', '_ssai_agent_proposals' ) as $key ) {
	delete_post_meta_by_key( $key );
}
// _ssai_meta_description and _ssai_focus_keyword are kept on purpose, so no SEO work is lost
// if the plugin is reinstalled. Delete them manually if you no longer need them.

// The 404 log is temporary data and is removed. Redirects ({prefix}ssai_redirects), the SEO settings
// (ssai_seo) and per-page SEO fields are kept on purpose: deleting them would break old links and lose
// SEO work. Drop the table / option manually if you are sure.
global $wpdb;
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}ssai_404" ); // phpcs:ignore WordPress.DB
delete_option( 'ssai_db_ver' );
delete_option( 'smart_seo_ai_github_token' );
delete_site_transient( 'smart_seo_ai_gh_release' );
