<?php
/**
 * Public REST API.
 *
 * @package BackspaceX_JSON_Content_Exporter
 */

defined( 'ABSPATH' ) || exit;

final class BSX_JCE_REST_API {
	private string $namespace = 'bsx-jce/v1';
	private string $option_name = 'bsx_jce_api_settings';
	private BSX_JCE_Content_Formatter $formatter;
	private BSX_JCE_Sync_Manager $sync_manager;
	private BSX_JCE_Cache_Manager $cache_manager;
	private BSX_JCE_API_Guard $api_guard;

	public function __construct( BSX_JCE_Content_Formatter $formatter, BSX_JCE_Sync_Manager $sync_manager, BSX_JCE_Cache_Manager $cache_manager, BSX_JCE_API_Guard $api_guard ) {
		$this->formatter = $formatter;
		$this->sync_manager = $sync_manager;
		$this->cache_manager = $cache_manager;
		$this->api_guard = $api_guard;
	}

	public function register_hooks(): void {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
		add_filter( 'rest_pre_serve_request', array( $this, 'apply_cors_headers' ), 20, 4 );
		add_filter( 'rest_allowed_cors_headers', array( $this, 'allow_token_header' ) );
	}

	public function allow_token_header( array $headers ): array {
		$headers[] = 'X-BSX-JCE-Token';
		return array_values( array_unique( $headers ) );
	}

	public function register_routes(): void {
		register_rest_route( $this->namespace, '/post-types', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array( $this, 'get_post_types' ),
			'permission_callback' => array( $this, 'check_api_access' ),
		) );
		register_rest_route( $this->namespace, '/content/(?P<post_type>[a-zA-Z0-9_-]+)', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array( $this, 'get_content_collection' ),
			'permission_callback' => array( $this, 'check_api_access' ),
			'args' => $this->get_collection_arguments(),
		) );
		register_rest_route( $this->namespace, '/deleted/(?P<post_type>[a-zA-Z0-9_-]+)', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array( $this, 'get_deleted_content' ),
			'permission_callback' => array( $this, 'check_api_access' ),
			'args' => array(
				'post_type' => array( 'required' => true, 'sanitize_callback' => 'sanitize_key' ),
				'after' => array( 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
			),
		) );
		register_rest_route( $this->namespace, '/content/(?P<post_type>[a-zA-Z0-9_-]+)/(?P<id>\d+)', array(
			'methods' => WP_REST_Server::READABLE,
			'callback' => array( $this, 'get_single_content' ),
			'permission_callback' => array( $this, 'check_api_access' ),
			'args' => array(
				'post_type' => array( 'required' => true, 'sanitize_callback' => 'sanitize_key' ),
				'id' => array( 'required' => true, 'sanitize_callback' => 'absint' ),
				'include_acf' => array( 'default' => true, 'sanitize_callback' => 'rest_sanitize_boolean' ),
				'include_taxonomies' => array( 'default' => true, 'sanitize_callback' => 'rest_sanitize_boolean' ),
				'include_custom_fields' => array( 'default' => true, 'sanitize_callback' => 'rest_sanitize_boolean' ),
				'include_content' => array( 'default' => true, 'sanitize_callback' => 'rest_sanitize_boolean' ),
			),
		) );
	}

	public function check_api_access( WP_REST_Request $request ): true|WP_Error {
		$rate = $this->api_guard->check_rate_limit( $request );
		if ( is_wp_error( $rate ) ) {
			$this->api_guard->log_request( $request, 429 );
			return $rate;
		}
		$settings = $this->get_api_settings();
		if ( empty( $settings['enabled'] ) ) {
			$this->api_guard->log_request( $request, 403 );
			return new WP_Error( 'bsx_jce_api_disabled', __( 'The API is currently disabled.', 'backspacex-json-content-exporter' ), array( 'status' => 403 ) );
		}
		if ( ! empty( $settings['cors_enabled'] ) && ! $this->is_origin_allowed( $request, $settings ) ) {
			$this->api_guard->log_request( $request, 403 );
			return new WP_Error( 'bsx_jce_origin_not_allowed', __( 'This origin is not allowed to access the API.', 'backspacex-json-content-exporter' ), array( 'status' => 403 ) );
		}
		if ( empty( $settings['token_required'] ) ) {
			return true;
		}
		$provided = (string) $request->get_header( 'X-BSX-JCE-Token' );
		if ( '' === $provided ) {
			$provided = sanitize_text_field( (string) $request->get_param( 'access_token' ) );
		}
		$saved = (string) ( $settings['token'] ?? '' );
		if ( '' === $provided || '' === $saved || ! hash_equals( $saved, $provided ) ) {
			$this->api_guard->log_request( $request, 401 );
			return new WP_Error( 'bsx_jce_invalid_token', __( 'A valid API access token is required.', 'backspacex-json-content-exporter' ), array( 'status' => 401 ) );
		}
		$this->api_guard->log_request( $request, 200 );
		return true;
	}

	public function apply_cors_headers( bool $served, WP_HTTP_Response $result, WP_REST_Request $request, WP_REST_Server $server ): bool {
		if ( ! str_starts_with( $request->get_route(), '/' . $this->namespace . '/' ) ) {
			return $served;
		}
		$settings = $this->get_api_settings();
		if ( empty( $settings['cors_enabled'] ) ) {
			return $served;
		}
		$origin = get_http_origin();
		if ( $origin && $this->origin_in_list( $origin, (array) ( $settings['allowed_origins'] ?? array() ) ) ) {
			header( 'Access-Control-Allow-Origin: ' . esc_url_raw( $origin ) );
			header( 'Vary: Origin', false );
			header( 'Access-Control-Allow-Methods: GET, OPTIONS' );
			header( 'Access-Control-Allow-Headers: Authorization, Content-Type, X-WP-Nonce, X-BSX-JCE-Token' );
		}
		return $served;
	}

	public function get_post_types( WP_REST_Request $request ): WP_REST_Response {
		$cached = $this->get_cached_response( $request );
		if ( $cached instanceof WP_REST_Response ) {
			return $cached;
		}

		$items = array();
		foreach ( $this->get_allowed_post_types() as $name => $object ) {
			$count = wp_count_posts( $name );
			$items[] = array(
				'name' => $name,
				'label' => $object->label,
				'singular_name' => $object->labels->singular_name,
				'hierarchical' => (bool) $object->hierarchical,
				'published' => isset( $count->publish ) ? (int) $count->publish : 0,
				'endpoint' => rest_url( $this->namespace . '/content/' . $name ),
			);
		}
		$data = array(
			'api' => array(
				'name' => 'BackspaceX JSON Content Exporter',
				'version' => BSX_JCE_VERSION,
				'namespace' => $this->namespace,
				'generated_at' => current_time( 'mysql' ),
				'generated_gmt' => current_time( 'mysql', true ),
				'total_types' => count( $items ),
				'acf_available' => function_exists( 'get_fields' ),
			),
			'post_types' => $items,
		);

		return $this->create_cached_response( $request, $data );
	}

	public function get_content_collection( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_type = sanitize_key( (string) $request['post_type'] );
		if ( ! $this->is_allowed_post_type( $post_type ) ) {
			return new WP_Error( 'bsx_jce_invalid_post_type', __( 'The requested post type is not available.', 'backspacex-json-content-exporter' ), array( 'status' => 404 ) );
		}

		$cached = $this->get_cached_response( $request );
		if ( $cached instanceof WP_REST_Response ) {
			return $cached;
		}

		$page = max( 1, absint( $request->get_param( 'page' ) ) );
		$per_page = min( 100, max( 1, absint( $request->get_param( 'per_page' ) ) ) );
		$order = strtoupper( sanitize_key( (string) $request->get_param( 'order' ) ) );
		if ( ! in_array( $order, array( 'ASC', 'DESC' ), true ) ) {
			$order = 'DESC';
		}
		$args = array(
			'post_type' => $post_type,
			'post_status' => 'publish',
			'posts_per_page' => $per_page,
			'paged' => $page,
			'orderby' => $this->map_orderby( sanitize_key( (string) $request->get_param( 'orderby' ) ) ),
			'order' => $order,
			'ignore_sticky_posts' => true,
			'update_post_meta_cache' => true,
			'update_post_term_cache' => true,
		);
		$search = trim( (string) $request->get_param( 'search' ) );
		if ( '' !== $search ) {
			$args['s'] = $search;
		}
		$modified_after = trim( (string) $request->get_param( 'modified_after' ) );
		$date_query = $this->build_date_query(
			'' !== $modified_after ? $modified_after : (string) $request->get_param( 'after' ),
			(string) $request->get_param( 'before' ),
			'' !== $modified_after ? 'post_modified_gmt' : 'post_date'
		);
		if ( $date_query ) {
			$args['date_query'] = $date_query;
		}
		$args = apply_filters( 'bsx_jce_rest_query_args', $args, $request );
		$query = new WP_Query( $args );
		$items = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$items[] = $this->formatter->prepare_post_data(
					$post,
					rest_sanitize_boolean( $request->get_param( 'include_acf' ) ),
					rest_sanitize_boolean( $request->get_param( 'include_taxonomies' ) ),
					rest_sanitize_boolean( $request->get_param( 'include_custom_fields' ) ),
					rest_sanitize_boolean( $request->get_param( 'include_content' ) )
				);
			}
		}
		wp_reset_postdata();
		$total = (int) $query->found_posts;
		$pages = (int) $query->max_num_pages;
		if ( $total > 0 && $page > $pages ) {
			return new WP_Error( 'bsx_jce_invalid_page', __( 'The requested page exceeds the available pages.', 'backspacex-json-content-exporter' ), array( 'status' => 400 ) );
		}
		$data = array(
			'meta' => array(
				'plugin' => 'BackspaceX JSON Content Exporter',
				'plugin_version' => BSX_JCE_VERSION,
				'post_type' => $post_type,
				'page' => $page,
				'per_page' => $per_page,
				'total_items' => $total,
				'total_pages' => $pages,
				'generated_at' => current_time( 'mysql' ),
				'generated_at_gmt' => current_time( 'mysql', true ),
				'sync_mode' => '' !== $modified_after ? 'incremental' : 'full',
				'content_included' => rest_sanitize_boolean( $request->get_param( 'include_content' ) ),
			),
			'items' => $items,
		);

		return $this->create_cached_response( $request, $data, array(
			'X-WP-Total'      => (string) $total,
			'X-WP-TotalPages' => (string) $pages,
		) );
	}

	public function get_deleted_content( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_type = sanitize_key( (string) $request['post_type'] );
		if ( ! $this->is_allowed_post_type( $post_type ) ) {
			return new WP_Error( 'bsx_jce_invalid_post_type', __( 'The requested post type is not available.', 'backspacex-json-content-exporter' ), array( 'status' => 404 ) );
		}

		$cached = $this->get_cached_response( $request );
		if ( $cached instanceof WP_REST_Response ) {
			return $cached;
		}

		$after = sanitize_text_field( (string) $request->get_param( 'after' ) );
		$items = $this->sync_manager->get_deleted_items( $post_type, $after );
		$data = array(
			'meta' => array(
				'plugin_version' => BSX_JCE_VERSION,
				'post_type' => $post_type,
				'after' => $after,
				'total_items' => count( $items ),
				'generated_at_gmt' => current_time( 'mysql', true ),
			),
			'items' => $items,
		);

		return $this->create_cached_response( $request, $data );
	}

	public function get_single_content( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$post_type = sanitize_key( (string) $request['post_type'] );
		$post_id = absint( $request['id'] );
		if ( ! $this->is_allowed_post_type( $post_type ) ) {
			return new WP_Error( 'bsx_jce_invalid_post_type', __( 'The requested post type is not available.', 'backspacex-json-content-exporter' ), array( 'status' => 404 ) );
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || $post->post_type !== $post_type || 'publish' !== $post->post_status ) {
			return new WP_Error( 'bsx_jce_content_not_found', __( 'The requested content could not be found.', 'backspacex-json-content-exporter' ), array( 'status' => 404 ) );
		}

		$cached = $this->get_cached_response( $request );
		if ( $cached instanceof WP_REST_Response ) {
			return $cached;
		}

		$data = array(
			'meta' => array(
				'plugin' => 'BackspaceX JSON Content Exporter',
				'plugin_version' => BSX_JCE_VERSION,
				'generated_at' => current_time( 'mysql' ),
				'generated_at_gmt' => current_time( 'mysql', true ),
			),
			'item' => $this->formatter->prepare_post_data(
				$post,
				rest_sanitize_boolean( $request->get_param( 'include_acf' ) ),
				rest_sanitize_boolean( $request->get_param( 'include_taxonomies' ) ),
				rest_sanitize_boolean( $request->get_param( 'include_custom_fields' ) ),
				rest_sanitize_boolean( $request->get_param( 'include_content' ) )
			),
		);

		return $this->create_cached_response( $request, $data, array(), (int) get_post_modified_time( 'U', true, $post ) );
	}

	private function get_collection_arguments(): array {
		return array(
			'post_type' => array( 'required' => true, 'sanitize_callback' => 'sanitize_key' ),
			'page' => array( 'default' => 1, 'sanitize_callback' => 'absint' ),
			'per_page' => array( 'default' => 20, 'sanitize_callback' => 'absint' ),
			'search' => array( 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
			'orderby' => array( 'default' => 'date', 'sanitize_callback' => 'sanitize_key' ),
			'order' => array( 'default' => 'desc', 'sanitize_callback' => 'sanitize_key' ),
			'after' => array( 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
			'before' => array( 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
			'modified_after' => array( 'default' => '', 'sanitize_callback' => 'sanitize_text_field' ),
			'include_acf' => array( 'default' => true, 'sanitize_callback' => 'rest_sanitize_boolean' ),
			'include_taxonomies' => array( 'default' => true, 'sanitize_callback' => 'rest_sanitize_boolean' ),
			'include_custom_fields' => array( 'default' => true, 'sanitize_callback' => 'rest_sanitize_boolean' ),
			'include_content' => array( 'default' => $this->get_collection_content_default(), 'sanitize_callback' => 'rest_sanitize_boolean' ),
		);
	}



	/**
	 * Returns the saved default for full content in collection responses.
	 *
	 * Individual requests may override this with include_content=true or false.
	 */
	private function get_collection_content_default(): bool {
		$settings = $this->get_api_settings();

		return ! empty( $settings['collection_full_content'] );
	}

	private function get_cached_response( WP_REST_Request $request ): ?WP_REST_Response {
		$settings = $this->get_api_settings();
		if ( empty( $settings['cache_enabled'] ) ) {
			return null;
		}

		$key = $this->cache_manager->build_key( $request );
		$cached = $this->cache_manager->get( $key );
		if ( null === $cached || ! isset( $cached['data'], $cached['etag'], $cached['last_modified'] ) ) {
			return null;
		}

		if ( $this->cache_manager->is_not_modified( $request, (string) $cached['etag'], (string) $cached['last_modified'] ) ) {
			$response = new WP_REST_Response( null, 304 );
		} else {
			$response = new WP_REST_Response( $cached['data'], 200 );
		}

		foreach ( (array) ( $cached['headers'] ?? array() ) as $name => $value ) {
			$response->header( (string) $name, (string) $value );
		}
		$this->apply_cache_headers( $response, (string) $cached['etag'], (string) $cached['last_modified'], 'HIT', (int) $settings['cache_ttl'] );
		return $response;
	}

	private function create_cached_response( WP_REST_Request $request, array $data, array $headers = array(), ?int $last_modified = null ): WP_REST_Response {
		$settings = $this->get_api_settings();
		$validators = $this->cache_manager->create_validators( $data, $last_modified );
		$etag = (string) $validators['etag'];
		$modified = (string) $validators['last_modified'];

		if ( $this->cache_manager->is_not_modified( $request, $etag, $modified ) ) {
			$response = new WP_REST_Response( null, 304 );
		} else {
			$response = new WP_REST_Response( $data, 200 );
		}

		foreach ( $headers as $name => $value ) {
			$response->header( (string) $name, (string) $value );
		}

		$cache_status = 'BYPASS';
		if ( ! empty( $settings['cache_enabled'] ) ) {
			$key = $this->cache_manager->build_key( $request );
			$this->cache_manager->set( $key, array(
				'data'          => $data,
				'headers'       => $headers,
				'etag'          => $etag,
				'last_modified' => $modified,
			), (int) $settings['cache_ttl'] );
			$cache_status = 'MISS';
		}

		$this->apply_cache_headers( $response, $etag, $modified, $cache_status, ! empty( $settings['cache_enabled'] ) ? (int) $settings['cache_ttl'] : 0 );
		return $response;
	}

	private function apply_cache_headers( WP_REST_Response $response, string $etag, string $last_modified, string $status, int $ttl ): void {
		$settings = $this->get_api_settings();
		$visibility = ! empty( $settings['token_required'] ) ? 'private' : 'public';
		$response->header( 'ETag', $etag );
		$response->header( 'Last-Modified', $last_modified );
		$response->header( 'Cache-Control', $visibility . ', max-age=' . max( 0, $ttl ) . ', must-revalidate' );
		$response->header( 'X-BSX-JCE-Cache', $status );
	}

	private function get_api_settings(): array {
		$defaults = array( 'enabled' => true, 'token_required' => false, 'token' => '', 'post_types' => array( 'post', 'page' ), 'cors_enabled' => false, 'allowed_origins' => array(), 'collection_full_content' => false, 'cache_enabled' => true, 'cache_ttl' => 300, 'rate_limit_enabled' => true, 'rate_limit_per_minute' => 120, 'request_logging' => false, 'request_log_limit' => 100 );
		$settings = get_option( $this->option_name, array() );
		return wp_parse_args( is_array( $settings ) ? $settings : array(), $defaults );
	}

	private function get_allowed_post_types(): array {
		$settings = $this->get_api_settings();
		$selected = is_array( $settings['post_types'] ?? null ) ? array_map( 'sanitize_key', $settings['post_types'] ) : array();
		$public = get_post_types( array( 'public' => true ), 'objects' );
		unset( $public['attachment'] );
		$allowed = array();
		foreach ( $selected as $name ) {
			if ( isset( $public[ $name ] ) ) {
				$allowed[ $name ] = $public[ $name ];
			}
		}
		return apply_filters( 'bsx_jce_rest_post_types', $allowed );
	}

	private function is_allowed_post_type( string $post_type ): bool {
		return isset( $this->get_allowed_post_types()[ $post_type ] );
	}

	private function map_orderby( string $orderby ): string {
		$map = array( 'id' => 'ID', 'date' => 'date', 'modified' => 'modified', 'title' => 'title', 'slug' => 'name', 'menu_order' => 'menu_order' );
		return $map[ $orderby ] ?? 'date';
	}

	private function build_date_query( string $after, string $before, string $column = 'post_date' ): array {
		$query = array();
		if ( '' !== trim( $after ) && false !== strtotime( $after ) ) {
			$query['after'] = wp_date( 'Y-m-d H:i:s', strtotime( $after ) );
		}
		if ( '' !== trim( $before ) && false !== strtotime( $before ) ) {
			$query['before'] = wp_date( 'Y-m-d H:i:s', strtotime( $before ) );
		}
		if ( empty( $query ) ) {
			return array();
		}
		$query['inclusive'] = true;
		$query['column'] = in_array( $column, array( 'post_date', 'post_modified_gmt' ), true ) ? $column : 'post_date';
		return array( $query );
	}

	private function is_origin_allowed( WP_REST_Request $request, array $settings ): bool {
		$origin = get_http_origin();
		if ( ! $origin ) {
			return true;
		}
		return $this->origin_in_list( $origin, (array) ( $settings['allowed_origins'] ?? array() ) );
	}

	private function origin_in_list( string $origin, array $allowed ): bool {
		$origin = untrailingslashit( $origin );
		foreach ( $allowed as $item ) {
			if ( hash_equals( untrailingslashit( (string) $item ), $origin ) ) {
				return true;
			}
		}
		return false;
	}
}
