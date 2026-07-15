<?php
/**
 * Plugin Name: BackspaceX JSON Content Exporter
 * Plugin URI: https://backspacex.com/
 * Description: Export WordPress content, ACF fields, taxonomies, custom fields, and media as Flutter-ready JSON files and REST API responses.
 * Version: 1.0.0
 * Author: BackspaceX
 * Author URI: https://backspacex.com/
 * Text Domain: backspacex-json-content-exporter
 * Domain Path: /languages
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

defined( 'ABSPATH' ) || exit;

define( 'BSX_JCE_VERSION', '1.0.0' );
define( 'BSX_JCE_FILE', __FILE__ );
define( 'BSX_JCE_BASENAME', plugin_basename( __FILE__ ) );
define( 'BSX_JCE_PATH', plugin_dir_path( __FILE__ ) );
define( 'BSX_JCE_URL', plugin_dir_url( __FILE__ ) );

require_once BSX_JCE_PATH . 'includes/class-bsx-json-content-exporter.php';

function bsx_jce_activate(): void {
	if ( version_compare( PHP_VERSION, '8.1', '<' ) ) {
		deactivate_plugins( BSX_JCE_BASENAME );
		wp_die( esc_html__( 'BackspaceX JSON Content Exporter requires PHP 8.1 or newer.', 'backspacex-json-content-exporter' ) );
	}

	if ( version_compare( get_bloginfo( 'version' ), '6.5', '<' ) ) {
		deactivate_plugins( BSX_JCE_BASENAME );
		wp_die( esc_html__( 'BackspaceX JSON Content Exporter requires WordPress 6.5 or newer.', 'backspacex-json-content-exporter' ) );
	}

	$settings = get_option( 'bsx_jce_api_settings', array() );
	if ( ! is_array( $settings ) ) {
		$settings = array();
	}

	$defaults = array(
		'enabled'         => true,
		'token_required'  => false,
		'token'           => wp_generate_password( 48, false, false ),
		'post_types'      => array( 'post', 'page' ),
		'cors_enabled'    => false,
		'allowed_origins' => array(),
		'cache_enabled'   => true,
		'cache_ttl'       => 300,
		'rate_limit_enabled' => true,
		'rate_limit_per_minute' => 120,
		'request_logging' => false,
		'request_log_limit' => 100,
		'delete_data_on_uninstall' => false,
	);

	update_option( 'bsx_jce_api_settings', wp_parse_args( $settings, $defaults ), false );
	update_option( 'bsx_jce_last_changed', microtime( true ), false );
	update_option( 'bsx_jce_version', BSX_JCE_VERSION, false );
	flush_rewrite_rules();
}

function bsx_jce_deactivate(): void {
	flush_rewrite_rules();
}

register_activation_hook( __FILE__, 'bsx_jce_activate' );
register_deactivation_hook( __FILE__, 'bsx_jce_deactivate' );

BSX_JSON_Content_Exporter::get_instance()->run();
