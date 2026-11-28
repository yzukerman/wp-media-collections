<?php
/**
 * Plugin Name:       WP Media Collections
 * Plugin URI:        https://github.com/yzukerman/wp-media-collections
 * Description:       Virtual, non-destructive image collections for the WordPress Media Library and Gallery picker.
 * Version:           0.1.0
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * Author:            Yuval Zukerman
 * License:           MIT
 * Text Domain:       wp-media-collections
 *
 * @package WPMC
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WPMC_VERSION', '0.1.0' );
define( 'WPMC_PLUGIN_FILE', __FILE__ );
define( 'WPMC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPMC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once WPMC_PLUGIN_DIR . 'includes/class-schema.php';
require_once WPMC_PLUGIN_DIR . 'includes/class-permissions.php';
require_once WPMC_PLUGIN_DIR . 'includes/class-taxonomy.php';
require_once WPMC_PLUGIN_DIR . 'includes/class-query-filters.php';
require_once WPMC_PLUGIN_DIR . 'includes/class-smart-collections.php';
require_once WPMC_PLUGIN_DIR . 'includes/class-rest-controller.php';
require_once WPMC_PLUGIN_DIR . 'includes/class-admin.php';

register_activation_hook( __FILE__, array( 'WPMC\\Schema', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WPMC\\Schema', 'deactivate' ) );

/**
 * Bootstraps plugin components.
 *
 * @return void
 */
function wpmc_init(): void {
	WPMC\Schema::maybe_upgrade();
	WPMC\Taxonomy::init();
	WPMC\Query_Filters::init();
	WPMC\Smart_Collections::init();
	WPMC\REST_Controller::init();
	WPMC\Admin::init();
}
add_action( 'plugins_loaded', 'wpmc_init' );
