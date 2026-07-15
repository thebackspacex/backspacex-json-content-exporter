<?php
/**
 * REST API rate limiting and request logging.
 *
 * @package BackspaceX_JSON_Content_Exporter
 */

defined( 'ABSPATH' ) || exit;

final class BSX_JCE_API_Guard {
	private string $option_name = 'bsx_jce_api_settings';
	private string $log_option = 'bsx_jce_api_logs';

	public function check_rate_limit( WP_REST_Request $request ): true|WP_Error {
		$settings = $this->get_settings();
		if ( empty( $settings['rate_limit_enabled'] ) ) {
			return true;
		}
		$limit = min( 1000, max( 10, absint( $settings['rate_limit_per_minute'] ?? 120 ) ) );
		$key = 'bsx_jce_rl_' . md5( $this->client_identifier( $request ) . gmdate( 'YmdHi' ) );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return new WP_Error( 'bsx_jce_rate_limit_exceeded', __( 'API rate limit exceeded. Please try again shortly.', 'backspacex-json-content-exporter' ), array( 'status' => 429 ) );
		}
		set_transient( $key, $count + 1, 90 );
		return true;
	}

	public function log_request( WP_REST_Request $request, int $status ): void {
		$settings = $this->get_settings();
		if ( empty( $settings['request_logging'] ) ) {
			return;
		}
		$logs = get_option( $this->log_option, array() );
		$logs = is_array( $logs ) ? $logs : array();
		array_unshift( $logs, array(
			'time'   => current_time( 'mysql' ),
			'method' => sanitize_text_field( $request->get_method() ),
			'route'  => sanitize_text_field( $request->get_route() ),
			'status' => $status,
			'ip_hash'=> hash( 'sha256', $this->client_identifier( $request ) . wp_salt( 'auth' ) ),
		) );
		$max = min( 500, max( 25, absint( $settings['request_log_limit'] ?? 100 ) ) );
		update_option( $this->log_option, array_slice( $logs, 0, $max ), false );
	}

	private function client_identifier( WP_REST_Request $request ): string {
		$token = (string) $request->get_header( 'X-BSX-JCE-Token' );
		if ( '' !== $token ) {
			return 'token:' . hash( 'sha256', $token );
		}
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		return 'ip:' . $ip;
	}

	private function get_settings(): array {
		$defaults = array( 'rate_limit_enabled' => true, 'rate_limit_per_minute' => 120, 'request_logging' => false, 'request_log_limit' => 100 );
		$settings = get_option( $this->option_name, array() );
		return wp_parse_args( is_array( $settings ) ? $settings : array(), $defaults );
	}
}
