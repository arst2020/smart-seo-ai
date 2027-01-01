<?php
/**
 * Plugin Name:       Smart SEO AI Assistant
 * Description:       ساخت NFPSMART — افزونه کامل سئو با هوش مصنوعی رایگان: عنوان و متا، Schema (کسب‌وکار، مقاله، محصول ووکامرس)، نقشه سایت، ریدایرکت و ۴۰۴، Breadcrumb، بررسی محتوا، AEO/GEO، سرچ کنسول و بک‌لینک؛ سازگار با المنتور و WPML/Polylang؛ جایگزین Rank Math با انتقال اطلاعات. همه تغییرات فقط با تأیید مدیر.
 * Version:           3.11.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            ARST (NFPSMART)
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       smart-seo-ai
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SSAI_VERSION', '3.11.0' );
define( 'SSAI_FILE', __FILE__ );
define( 'SSAI_DIR', plugin_dir_path( __FILE__ ) );
define( 'SSAI_URL', plugin_dir_url( __FILE__ ) );

require_once SSAI_DIR . 'includes/class-ssai-crypt.php';
require_once SSAI_DIR . 'includes/class-ssai-settings.php';
require_once SSAI_DIR . 'includes/class-ssai-content.php';
require_once SSAI_DIR . 'includes/class-ssai-persian.php';
require_once SSAI_DIR . 'includes/class-ssai-ai-client.php';
require_once SSAI_DIR . 'includes/class-ssai-ai-usage.php';
require_once SSAI_DIR . 'includes/class-ssai-analyzer.php';
require_once SSAI_DIR . 'includes/class-ssai-applier.php';
require_once SSAI_DIR . 'includes/class-ssai-admin.php';
require_once SSAI_DIR . 'includes/class-ssai-frontend.php';
require_once SSAI_DIR . 'includes/class-ssai-elementor.php';
require_once SSAI_DIR . 'includes/class-ssai-avada.php';
require_once SSAI_DIR . 'includes/class-ssai-guidelines.php';
require_once SSAI_DIR . 'includes/class-ssai-gsc.php';
require_once SSAI_DIR . 'includes/class-ssai-gsc-relay.php';
require_once SSAI_DIR . 'includes/class-ssai-gsc-live.php';
require_once SSAI_DIR . 'includes/class-ssai-report.php';
require_once SSAI_DIR . 'includes/class-ssai-gsc-import.php';
require_once SSAI_DIR . 'includes/class-ssai-health.php';
require_once SSAI_DIR . 'includes/class-ssai-site.php';
require_once SSAI_DIR . 'includes/class-ssai-aeo.php';
require_once SSAI_DIR . 'includes/class-ssai-seo.php';
require_once SSAI_DIR . 'includes/class-ssai-schema.php';
require_once SSAI_DIR . 'includes/class-ssai-sitemap.php';
require_once SSAI_DIR . 'includes/class-ssai-redirects.php';
require_once SSAI_DIR . 'includes/class-ssai-permalinks.php';
require_once SSAI_DIR . 'includes/class-ssai-migrate.php';
require_once SSAI_DIR . 'includes/class-ssai-seo-admin.php';
require_once SSAI_DIR . 'includes/class-ssai-dashboard.php';
require_once SSAI_DIR . 'includes/class-ssai-schema-builder.php';
require_once SSAI_DIR . 'includes/class-ssai-linkfix.php';
require_once SSAI_DIR . 'includes/class-ssai-ahrefs.php';
require_once SSAI_DIR . 'includes/class-ssai-bulk-schema.php';
require_once SSAI_DIR . 'includes/class-ssai-studio.php';
require_once SSAI_DIR . 'includes/class-ssai-designer.php';
require_once SSAI_DIR . 'includes/class-ssai-tech.php';
require_once SSAI_DIR . 'includes/class-ssai-updater.php';
require_once SSAI_DIR . 'includes/class-ssai-roles.php';
require_once SSAI_DIR . 'includes/class-ssai-local.php';
require_once SSAI_DIR . 'includes/class-ssai-indexing.php';
require_once SSAI_DIR . 'includes/class-ssai-rank.php';
require_once SSAI_DIR . 'includes/class-ssai-ui.php';
require_once SSAI_DIR . 'includes/class-ssai-changelog.php';
require_once SSAI_DIR . 'includes/class-ssai-history.php';
require_once SSAI_DIR . 'includes/class-ssai-map.php';
require_once SSAI_DIR . 'includes/class-ssai-api.php';
require_once SSAI_DIR . 'includes/class-ssai-impact.php';
require_once SSAI_DIR . 'includes/class-ssai-decay.php';
require_once SSAI_DIR . 'includes/class-ssai-woo.php';
require_once SSAI_DIR . 'includes/class-ssai-weekly.php';
require_once SSAI_DIR . 'includes/class-ssai-topics.php';
require_once SSAI_DIR . 'includes/class-ssai-bing.php';
require_once SSAI_DIR . 'includes/class-ssai-leads.php';
require_once SSAI_DIR . 'includes/class-ssai-ga4.php';
require_once SSAI_DIR . 'includes/class-ssai-agents.php';
require_once SSAI_DIR . 'includes/class-ssai-ext.php';
require_once SSAI_DIR . 'includes/class-ssai-images.php';
require_once SSAI_DIR . 'includes/class-ssai-review.php';
require_once SSAI_DIR . 'includes/class-ssai-more.php';
require_once SSAI_DIR . 'includes/class-ssai-schema-bulk.php';
require_once SSAI_DIR . 'includes/class-ssai-insight.php';
require_once SSAI_DIR . 'includes/class-ssai-employer.php';

register_activation_hook(
	__FILE__,
	function () {
		SSAI_Settings::activate();
		SSAI_Redirects::install();
		update_option( 'ssai_flush_rules', 1, true );
	}
);
register_deactivation_hook( __FILE__, array( 'SSAI_Guidelines', 'deactivate' ) );
register_deactivation_hook( __FILE__, function () { wp_clear_scheduled_hook( 'ssai_rank_daily' ); wp_clear_scheduled_hook( 'ssai_history_daily' ); wp_clear_scheduled_hook( 'ssai_weekly_report' ); wp_clear_scheduled_hook( 'ssai_employer_daily' ); wp_clear_scheduled_hook( 'ssai_gsc_live_sync' ); wp_clear_scheduled_hook( 'ssai_bing_daily' ); } );

add_action( 'plugins_loaded', array( 'SSAI_Crypt', 'init' ), 0 );

add_action(
	'plugins_loaded',
	function () {
		SSAI_Settings::init();
		SSAI_Admin::init();
		// SSAI_Frontend (simple meta output of 1.x) is replaced by SSAI_SEO.
		SSAI_Elementor::init();
		SSAI_Guidelines::init();
		SSAI_GSC::init();
		SSAI_GSC_Relay::init();
		SSAI_GSC_Live::init();
		SSAI_Report::init();
		SSAI_GSC_Import::init();
		SSAI_Health::init();
		SSAI_Site::init();
		SSAI_AEO::init();
		SSAI_SEO::init();
		SSAI_Schema::init();
		SSAI_Sitemap::init();
		SSAI_Redirects::init();
		SSAI_Permalinks::init();
		SSAI_Migrate::init();
		SSAI_SEO_Admin::init();
		SSAI_Schema_Builder::init();
		SSAI_Linkfix::init();
		SSAI_Ahrefs::init();
		SSAI_Bulk_Schema::init();
		SSAI_Studio::init();
		SSAI_Designer::init();
		SSAI_Tech::init();
		SSAI_Roles::init();
		SSAI_Local::init();
		SSAI_Indexing::init();
		SSAI_Rank::init();
		SSAI_UI::init();
		SSAI_Changelog::init();
		SSAI_History::init();
		SSAI_Map::init();
		SSAI_API::init();
		SSAI_Impact::init();
		SSAI_Decay::init();
		SSAI_Woo::init();
		SSAI_Weekly::init();
		SSAI_Topics::init();
		SSAI_Bing::init();
		SSAI_Leads::init();
		SSAI_GA4::init();
		SSAI_Agents::init();
		SSAI_Ext::init();
		SSAI_Images::init();
		SSAI_Review::init();
		SSAI_More::init();
		SSAI_Schema_Bulk::init();
		SSAI_Insight::init();
		SSAI_Employer::init();
		SSAI_Persian::init();
		new SSAI_Updater( SSAI_FILE, 'arst2020/smart-seo-ai', SSAI_VERSION, 'smart-seo-ai' );
	}
);
