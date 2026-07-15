<?php
/**
 * Uninstall cleanup for BackspaceX JSON Content Exporter.
 *
 * @package BackspaceX_JSON_Content_Exporter
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$settings = get_option( 'bsx_jce_api_settings', array() );
if ( ! is_array( $settings ) || empty( $settings['delete_data_on_uninstall'] ) ) {
	return;
}

$sessions = get_option( 'bsx_jce_export_sessions', array() );
if ( is_array( $sessions ) ) {
	foreach ( $sessions as $session ) {
		$file = is_array( $session ) ? (string) ( $session['file'] ?? '' ) : '';
		if ( '' !== $file && file_exists( $file ) ) {
			wp_delete_file( $file );
		}
	}
}

foreach ( array(
	'bsx_jce_api_settings',
	'bsx_jce_api_logs',
	'bsx_jce_deleted_content',
	'bsx_jce_export_sessions',
	'bsx_jce_last_changed',
	'bsx_jce_version',
) as $option_name ) {
	delete_option( $option_name );
}

$uploads = wp_upload_dir();
$export_dir = trailingslashit( (string) ( $uploads['basedir'] ?? '' ) ) . 'bsx-jce-exports';
if ( is_dir( $export_dir ) ) {
	foreach ( glob( trailingslashit( $export_dir ) . '*' ) ?: array() as $file ) {
		if ( is_file( $file ) ) {
			wp_delete_file( $file );
		}
	}
	@rmdir( $export_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir
}
