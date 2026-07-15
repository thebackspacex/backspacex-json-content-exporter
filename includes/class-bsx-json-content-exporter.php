<?php
/**
 * Main plugin bootstrap.
 *
 * @package BackspaceX_JSON_Content_Exporter
 */

defined( 'ABSPATH' ) || exit;

final class BSX_JSON_Content_Exporter {
	private static ?BSX_JSON_Content_Exporter $instance = null;

	private function __construct() {}
	private function __clone() {}

	public function __wakeup(): void {
		throw new Exception( 'BackspaceX JSON Content Exporter cannot be unserialized.' );
	}

	public static function get_instance(): BSX_JSON_Content_Exporter {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	public function run(): void {
		add_action( 'plugins_loaded', array( $this, 'load_textdomain' ) );
		add_action( 'plugins_loaded', array( $this, 'load_dependencies' ) );
	}

	public function load_textdomain(): void {
		load_plugin_textdomain(
			'backspacex-json-content-exporter',
			false,
			dirname( BSX_JCE_BASENAME ) . '/languages'
		);
	}

	public function load_dependencies(): void {
		require_once BSX_JCE_PATH . 'includes/class-bsx-jce-content-formatter.php';
		require_once BSX_JCE_PATH . 'includes/class-bsx-jce-rest-api.php';
		require_once BSX_JCE_PATH . 'includes/class-bsx-jce-sync-manager.php';
		require_once BSX_JCE_PATH . 'includes/class-bsx-jce-cache-manager.php';
		require_once BSX_JCE_PATH . 'includes/class-bsx-jce-export-session.php';
		require_once BSX_JCE_PATH . 'includes/class-bsx-jce-api-guard.php';

		$formatter    = new BSX_JCE_Content_Formatter();
		$sync_manager = new BSX_JCE_Sync_Manager();
		$sync_manager->register_hooks();
		$cache_manager = new BSX_JCE_Cache_Manager( $sync_manager );
		$api_guard = new BSX_JCE_API_Guard();
		$rest_api = new BSX_JCE_REST_API( $formatter, $sync_manager, $cache_manager, $api_guard );
		$rest_api->register_hooks();

		if ( is_admin() ) {
			require_once BSX_JCE_PATH . 'includes/class-bsx-jce-admin.php';
			$export_session = new BSX_JCE_Export_Session();
			$admin = new BSX_JCE_Admin( $formatter, $export_session );
			$admin->register_hooks();
		}
	}
}
