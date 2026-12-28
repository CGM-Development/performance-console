<?php
/**
 * Plugin Name: Performance Console
 * Description: Production-oriented WordPress performance diagnostics, database/plugin fault detection, slow-query attribution, server/cache/job checks, RUM and safe remediation.
 * Version:     3.7.1
 * Requires at least: 6.4
 * Requires PHP: 7.4
 * Author:      CGMagazine
 * License:     GPL-2.0-or-later
 * Text Domain: performance-console
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'PFC_VERSION', '3.7.1' );
define( 'PFC_FILE', __FILE__ );
define( 'PFC_DIR', plugin_dir_path( __FILE__ ) );
define( 'PFC_URL', plugin_dir_url( __FILE__ ) );
define( 'PFC_BASENAME', plugin_basename( __FILE__ ) );

require_once PFC_DIR . 'includes/class-pfc-utils.php';
require_once PFC_DIR . 'includes/class-pfc-db.php';
require_once PFC_DIR . 'includes/class-pfc-bootstrap.php';
require_once PFC_DIR . 'includes/class-pfc-change-impact.php';
require_once PFC_DIR . 'includes/class-pfc-budget.php';
require_once PFC_DIR . 'includes/class-pfc-cacheability.php';
require_once PFC_DIR . 'includes/class-pfc-asset-ledger.php';
require_once PFC_DIR . 'includes/class-pfc-attribution.php';
require_once PFC_DIR . 'includes/class-pfc-index-repair.php';
require_once PFC_DIR . 'includes/class-pfc-runtime-levers.php';
require_once PFC_DIR . 'includes/class-pfc-cron-repair.php';
require_once PFC_DIR . 'includes/class-pfc-autoload-budget.php';
require_once PFC_DIR . 'includes/class-pfc-bootstrap-timeline.php';
require_once PFC_DIR . 'includes/class-pfc-sql-inspector.php';
require_once PFC_DIR . 'includes/class-pfc-http-inspector.php';
require_once PFC_DIR . 'includes/class-pfc-profiler.php';
require_once PFC_DIR . 'includes/class-pfc-callback-profiler.php';
require_once PFC_DIR . 'includes/class-pfc-bricks-inspector.php';
require_once PFC_DIR . 'includes/class-pfc-profile-comparison.php';
require_once PFC_DIR . 'includes/class-pfc-request-cache.php';
require_once PFC_DIR . 'includes/class-pfc-workload-advisor.php';
require_once PFC_DIR . 'includes/class-pfc-ai-export.php';
require_once PFC_DIR . 'includes/class-pfc-cache-diagnostics.php';
require_once PFC_DIR . 'includes/class-pfc-object-cache-pro.php';
require_once PFC_DIR . 'includes/class-pfc-rest.php';
require_once PFC_DIR . 'includes/class-pfc-growth.php';
require_once PFC_DIR . 'includes/class-pfc-cleanup.php';
require_once PFC_DIR . 'includes/class-pfc-page-capture.php';
require_once PFC_DIR . 'includes/class-pfc-mcp-access.php';
require_once PFC_DIR . 'includes/class-pfc-mcp-tokens.php';
PFC_MCP_Access::init();
if ( is_admin() ) {
    require_once PFC_DIR . 'includes/class-pfc-mcp-admin.php';
    PFC_MCP_Admin::init();
}
require_once PFC_DIR . 'includes/class-pfc-mcp.php';
PFC_MCP::init();

register_activation_hook( __FILE__, array( 'PFC_DB', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'PFC_DB', 'deactivate' ) );

add_action( 'plugins_loaded', static function () {
    PFC_DB::maybe_upgrade();
    // Registered before anything else can read heartbeat or revision settings.
    PFC_Runtime_Levers::apply();
    PFC_Profiler::init();
    PFC_Object_Cache_Pro::init();
    PFC_REST::init();
    PFC_Growth::init();
    PFC_Cleanup::init();
    PFC_Page_Capture::init();

    if ( is_admin() ) {
        require_once PFC_DIR . 'includes/class-pfc-regression.php';
        require_once PFC_DIR . 'includes/class-pfc-admin.php';
        require_once PFC_DIR . 'includes/class-pfc-optimize.php';
        PFC_Admin::init();
        PFC_Optimize::init();
        PFC_Regression::init();
        PFC_Bootstrap::maybe_install();
    }

    if ( defined( 'WP_CLI' ) && WP_CLI ) {
        PFC_REST::load_diagnostics();
        require_once PFC_DIR . 'includes/class-pfc-cli.php';
        PFC_CLI::register();
    }
} );
