<?php
/**
 * REST response cache and conditional request helpers.
 *
 * @package BackspaceX_JSON_Content_Exporter
 */

defined( 'ABSPATH' ) || exit;

final class BSX_JCE_Cache_Manager {
	private string $prefix = 'bsx_jce_cache_';
	private BSX_JCE_Sync_Manager $sync_manager;

	public function __construct( BSX_JCE_Sync_Manager $sync_manager ) {
		$this->sync_manager = $sync_manager;
	}

	public function build_key( WP_REST_Request $request ): string {
		$params = $request->get_params();
		unset( $params['access_token'] );
		ksort( $params );

		$payload = array(
			'route'        => $request->get_route(),
			'params'       => $params,
			'last_changed' => $this->sync_manager->get_last_changed(),
			'version'      => BSX_JCE_VERSION,
		);

		return $this->prefix . md5( wp_json_encode( $payload ) ?: serialize( $payload ) );
	}

	public function get( string $key ): ?array {
		$cached = get_transient( $key );
		return is_array( $cached ) ? $cached : null;
	}

	public function set( string $key, array $payload, int $ttl ): void {
		set_transient( $key, $payload, max( 1, $ttl ) );
	}

	public function create_validators( array $data, ?int $last_modified = null ): array {
		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
		$etag = '"' . md5( false === $json ? serialize( $data ) : $json ) . '"';

		if ( null === $last_modified || $last_modified < 1 ) {
			$last_modified = $this->sync_manager->get_last_changed_timestamp();
		}

		return array(
			'etag'          => $etag,
			'last_modified' => gmdate( 'D, d M Y H:i:s', $last_modified ) . ' GMT',
		);
	}

	public function is_not_modified( WP_REST_Request $request, string $etag, string $last_modified ): bool {
		$if_none_match = trim( (string) $request->get_header( 'if-none-match' ) );
		if ( '' !== $if_none_match && hash_equals( $etag, $if_none_match ) ) {
			return true;
		}

		$if_modified_since = trim( (string) $request->get_header( 'if-modified-since' ) );
		if ( '' === $if_modified_since ) {
			return false;
		}

		$requested_timestamp = strtotime( $if_modified_since );
		$response_timestamp  = strtotime( $last_modified );

		return false !== $requested_timestamp
			&& false !== $response_timestamp
			&& $requested_timestamp >= $response_timestamp;
	}
}
