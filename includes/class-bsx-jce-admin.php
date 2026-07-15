<?php
/**
 * Admin interface and JSON export.
 *
 * @package BackspaceX_JSON_Content_Exporter
 */

defined( 'ABSPATH' ) || exit;

final class BSX_JCE_Admin {
	private string $capability = 'manage_options';
	private string $menu_slug = 'bsx-json-content-exporter';
	private string $settings_slug = 'bsx-jce-api-settings';
	private string $option_name = 'bsx_jce_api_settings';
	private BSX_JCE_Content_Formatter $formatter;
	private BSX_JCE_Export_Session $export_session;

	public function __construct( BSX_JCE_Content_Formatter $formatter, BSX_JCE_Export_Session $export_session ) {
		$this->formatter = $formatter;
		$this->export_session = $export_session;
	}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'register_admin_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_action( 'admin_post_bsx_jce_export_json', array( $this, 'handle_json_export' ) );
		add_action( 'admin_post_bsx_jce_regenerate_token', array( $this, 'handle_regenerate_token' ) );
		add_action( 'admin_post_bsx_jce_create_session', array( $this, 'handle_create_session' ) );
		add_action( 'admin_post_bsx_jce_process_session', array( $this, 'handle_process_session' ) );
		add_action( 'admin_post_bsx_jce_delete_session', array( $this, 'handle_delete_session' ) );
		add_action( 'admin_post_bsx_jce_cleanup_sessions', array( $this, 'handle_cleanup_sessions' ) );
		add_action( 'admin_post_bsx_jce_download_session', array( $this, 'handle_download_session' ) );
		add_action( 'admin_post_bsx_jce_export_settings', array( $this, 'handle_export_settings' ) );
		add_action( 'admin_post_bsx_jce_import_settings', array( $this, 'handle_import_settings' ) );
		add_action( 'admin_post_bsx_jce_clear_logs', array( $this, 'handle_clear_logs' ) );
	}

	public function register_admin_menu(): void {
		add_menu_page(
			__( 'BackspaceX JSON Content Exporter', 'backspacex-json-content-exporter' ),
			__( 'BackspaceX Exporter', 'backspacex-json-content-exporter' ),
			$this->capability,
			$this->menu_slug,
			array( $this, 'render_dashboard_page' ),
			'dashicons-database-export',
			58
		);
		add_submenu_page( $this->menu_slug, __( 'JSON Export', 'backspacex-json-content-exporter' ), __( 'JSON Export', 'backspacex-json-content-exporter' ), $this->capability, $this->menu_slug, array( $this, 'render_dashboard_page' ) );
		add_submenu_page( $this->menu_slug, __( 'Export Sessions', 'backspacex-json-content-exporter' ), __( 'Export Sessions', 'backspacex-json-content-exporter' ), $this->capability, 'bsx-jce-export-sessions', array( $this, 'render_sessions_page' ) );
		add_submenu_page( $this->menu_slug, __( 'Diagnostics', 'backspacex-json-content-exporter' ), __( 'Diagnostics', 'backspacex-json-content-exporter' ), $this->capability, 'bsx-jce-diagnostics', array( $this, 'render_diagnostics_page' ) );
		add_submenu_page( $this->menu_slug, __( 'API Settings', 'backspacex-json-content-exporter' ), __( 'API Settings', 'backspacex-json-content-exporter' ), $this->capability, $this->settings_slug, array( $this, 'render_api_settings_page' ) );
	}

	public function register_settings(): void {
		register_setting(
			'bsx_jce_api_settings_group',
			$this->option_name,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize_api_settings' ),
				'default'           => $this->get_default_api_settings(),
			)
		);
	}

	public function sanitize_api_settings( mixed $input ): array {
		$current = $this->get_api_settings();
		if ( ! is_array( $input ) ) {
			return $current;
		}
		$submitted_types = isset( $input['post_types'] ) && is_array( $input['post_types'] ) ? array_map( 'sanitize_key', wp_unslash( $input['post_types'] ) ) : array();
		$allowed_types   = array_keys( $this->get_public_post_types() );
		$origins         = isset( $input['allowed_origins'] ) ? preg_split( '/\r\n|\r|\n/', (string) wp_unslash( $input['allowed_origins'] ) ) : array();
		$clean_origins   = array();
		foreach ( (array) $origins as $origin ) {
			$origin = untrailingslashit( esc_url_raw( trim( (string) $origin ) ) );
			if ( '' !== $origin && wp_http_validate_url( $origin ) ) {
				$clean_origins[] = $origin;
			}
		}
		update_option( 'bsx_jce_last_changed', microtime( true ), false );

		return array(
			'enabled'         => ! empty( $input['enabled'] ),
			'token_required'  => ! empty( $input['token_required'] ),
			'token'           => ! empty( $current['token'] ) ? sanitize_text_field( (string) $current['token'] ) : wp_generate_password( 48, false, false ),
			'post_types'      => array_values( array_intersect( $submitted_types, $allowed_types ) ),
			'cors_enabled'    => ! empty( $input['cors_enabled'] ),
			'allowed_origins' => array_values( array_unique( $clean_origins ) ),
			'collection_full_content' => ! empty( $input['collection_full_content'] ),
			'cache_enabled'   => ! empty( $input['cache_enabled'] ),
			'cache_ttl'       => min( 3600, max( 30, absint( $input['cache_ttl'] ?? 300 ) ) ),
			'rate_limit_enabled' => ! empty( $input['rate_limit_enabled'] ),
			'rate_limit_per_minute' => min( 1000, max( 10, absint( $input['rate_limit_per_minute'] ?? 120 ) ) ),
			'request_logging' => ! empty( $input['request_logging'] ),
			'request_log_limit' => min( 500, max( 25, absint( $input['request_log_limit'] ?? 100 ) ) ),
			'delete_data_on_uninstall' => ! empty( $input['delete_data_on_uninstall'] ),
		);
	}

	public function render_dashboard_page(): void {
		$this->guard();
		$post_types = $this->get_exportable_post_types();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'BackspaceX JSON Content Exporter', 'backspacex-json-content-exporter' ); ?></h1>
			<p><?php esc_html_e( 'Export WordPress content as a Flutter-ready JSON file.', 'backspacex-json-content-exporter' ); ?></p>
			<div style="max-width:820px;margin-top:24px;padding:24px;background:#fff;border:1px solid #dcdcde;border-radius:6px;">
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
					<input type="hidden" name="action" value="bsx_jce_export_json">
					<?php wp_nonce_field( 'bsx_jce_export_json_action', 'bsx_jce_export_nonce' ); ?>
					<table class="form-table" role="presentation"><tbody>
					<tr><th><label for="bsx-jce-post-type"><?php esc_html_e( 'Post Type', 'backspacex-json-content-exporter' ); ?></label></th><td><select id="bsx-jce-post-type" name="post_type" class="regular-text" required>
					<?php foreach ( $post_types as $post_type => $object ) : ?>
						<option value="<?php echo esc_attr( $post_type ); ?>"><?php echo esc_html( $object->labels->name . ' (' . $post_type . ')' ); ?></option>
					<?php endforeach; ?>
					</select></td></tr>
					<tr><th><label for="bsx-jce-post-status"><?php esc_html_e( 'Post Status', 'backspacex-json-content-exporter' ); ?></label></th><td><select id="bsx-jce-post-status" name="post_status" class="regular-text">
						<option value="publish"><?php esc_html_e( 'Published', 'backspacex-json-content-exporter' ); ?></option>
						<option value="draft"><?php esc_html_e( 'Draft', 'backspacex-json-content-exporter' ); ?></option>
						<option value="pending"><?php esc_html_e( 'Pending Review', 'backspacex-json-content-exporter' ); ?></option>
						<option value="private"><?php esc_html_e( 'Private', 'backspacex-json-content-exporter' ); ?></option>
						<option value="future"><?php esc_html_e( 'Scheduled', 'backspacex-json-content-exporter' ); ?></option>
						<option value="any"><?php esc_html_e( 'All Statuses', 'backspacex-json-content-exporter' ); ?></option>
					</select></td></tr>
					<tr><th><label for="bsx-jce-export-mode"><?php esc_html_e( 'Export Mode', 'backspacex-json-content-exporter' ); ?></label></th><td><select id="bsx-jce-export-mode" name="export_mode" class="regular-text"><option value="complete"><?php esc_html_e( 'Complete export (memory-safe streaming)', 'backspacex-json-content-exporter' ); ?></option><option value="batch"><?php esc_html_e( 'Single batch / resumable part', 'backspacex-json-content-exporter' ); ?></option></select><p class="description"><?php esc_html_e( 'Complete export streams data in small batches. Single batch lets you export a specific offset for manual resume.', 'backspacex-json-content-exporter' ); ?></p></td></tr>
					<tr><th><label for="bsx-jce-batch-size"><?php esc_html_e( 'Batch Processing', 'backspacex-json-content-exporter' ); ?></label></th><td><label><?php esc_html_e( 'Batch size', 'backspacex-json-content-exporter' ); ?> <input id="bsx-jce-batch-size" type="number" name="batch_size" value="100" min="10" max="500" step="10"></label><br><label><?php esc_html_e( 'Start offset', 'backspacex-json-content-exporter' ); ?> <input type="number" name="start_offset" value="0" min="0" step="1"></label></td></tr>
					<tr><th><?php esc_html_e( 'Included Data', 'backspacex-json-content-exporter' ); ?></th><td>
						<label><input type="checkbox" name="include_acf" value="1" checked> <?php esc_html_e( 'ACF fields', 'backspacex-json-content-exporter' ); ?></label><br>
						<label><input type="checkbox" name="include_taxonomies" value="1" checked> <?php esc_html_e( 'Taxonomies', 'backspacex-json-content-exporter' ); ?></label><br>
						<label><input type="checkbox" name="include_custom_fields" value="1" checked> <?php esc_html_e( 'Public custom fields', 'backspacex-json-content-exporter' ); ?></label>
					</td></tr>
					</tbody></table>
					<?php submit_button( __( 'Download JSON File', 'backspacex-json-content-exporter' ), 'primary', 'submit', false ); ?>
				</form>
			</div>
		</div>
		<?php
	}


	public function render_sessions_page(): void {
		$this->guard();
		$sessions = array_reverse( $this->export_session->all(), true );
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'Resumable Export Sessions', 'backspacex-json-content-exporter' ); ?></h1>
			<p><?php esc_html_e( 'Create an export session and process it in small batches. This avoids PHP timeout and memory-limit issues on large sites.', 'backspacex-json-content-exporter' ); ?></p>
			<div style="max-width:900px;padding:24px;background:#fff;border:1px solid #dcdcde;border-radius:6px;">
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="bsx_jce_create_session">
				<?php wp_nonce_field( 'bsx_jce_create_session_action', 'bsx_jce_session_nonce' ); ?>
				<table class="form-table"><tbody>
				<tr><th><?php esc_html_e( 'Post Type', 'backspacex-json-content-exporter' ); ?></th><td><select name="post_type"><?php foreach ( $this->get_exportable_post_types() as $post_type => $object ) : ?><option value="<?php echo esc_attr( $post_type ); ?>"><?php echo esc_html( $object->labels->name . ' (' . $post_type . ')' ); ?></option><?php endforeach; ?></select></td></tr>
				<tr><th><?php esc_html_e( 'Status', 'backspacex-json-content-exporter' ); ?></th><td><select name="post_status"><option value="publish">Published</option><option value="draft">Draft</option><option value="pending">Pending</option><option value="private">Private</option><option value="future">Scheduled</option><option value="any">All statuses</option></select></td></tr>
				<tr><th><?php esc_html_e( 'Batch Size', 'backspacex-json-content-exporter' ); ?></th><td><input type="number" name="batch_size" value="100" min="10" max="500" step="10"></td></tr>
				<tr><th><?php esc_html_e( 'Included Data', 'backspacex-json-content-exporter' ); ?></th><td><label><input type="checkbox" name="include_acf" value="1" checked> ACF fields</label><br><label><input type="checkbox" name="include_taxonomies" value="1" checked> Taxonomies</label><br><label><input type="checkbox" name="include_custom_fields" value="1" checked> Public custom fields</label></td></tr>
				</tbody></table>
				<?php submit_button( __( 'Create Export Session', 'backspacex-json-content-exporter' ), 'primary', 'submit', false ); ?>
			</form></div>
			<h2 style="margin-top:30px;"><?php esc_html_e( 'Existing Sessions', 'backspacex-json-content-exporter' ); ?></h2>
			<?php if ( empty( $sessions ) ) : ?><p><?php esc_html_e( 'No export sessions found.', 'backspacex-json-content-exporter' ); ?></p><?php else : ?>
			<table class="widefat striped"><thead><tr><th>Created</th><th>Export</th><th>Progress</th><th>Status</th><th>Actions</th></tr></thead><tbody>
			<?php foreach ( $sessions as $session ) : $percent = (int) $session['total'] > 0 ? min( 100, (int) round( ( (int) $session['exported'] / (int) $session['total'] ) * 100 ) ) : 100; ?>
			<tr><td><?php echo esc_html( wp_date( 'Y-m-d H:i', (int) $session['created_at'] ) ); ?></td><td><?php echo esc_html( $session['post_type'] . ' / ' . $session['post_status'] ); ?></td><td><?php echo esc_html( $session['exported'] . ' / ' . $session['total'] . ' (' . $percent . '%)' ); ?></td><td><strong><?php echo esc_html( ucfirst( $session['status'] ) ); ?></strong></td><td>
			<?php if ( 'complete' !== $session['status'] ) : ?><a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'bsx_jce_process_session', 'session_id' => $session['id'] ), admin_url( 'admin-post.php' ) ), 'bsx_jce_process_session_' . $session['id'] ) ); ?>"><?php esc_html_e( 'Process Next Batch', 'backspacex-json-content-exporter' ); ?></a><?php else : ?><a class="button button-primary" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'bsx_jce_download_session', 'session_id' => $session['id'] ), admin_url( 'admin-post.php' ) ), 'bsx_jce_download_session_' . $session['id'] ) ); ?>"><?php esc_html_e( 'Download JSON', 'backspacex-json-content-exporter' ); ?></a><?php endif; ?>
			<a class="button" href="<?php echo esc_url( wp_nonce_url( add_query_arg( array( 'action' => 'bsx_jce_delete_session', 'session_id' => $session['id'] ), admin_url( 'admin-post.php' ) ), 'bsx_jce_delete_session_' . $session['id'] ) ); ?>" onclick="return confirm('Delete this export session and file?');"><?php esc_html_e( 'Delete', 'backspacex-json-content-exporter' ); ?></a>
			</td></tr><?php endforeach; ?></tbody></table><?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="margin-top:20px;"><input type="hidden" name="action" value="bsx_jce_cleanup_sessions"><?php wp_nonce_field( 'bsx_jce_cleanup_sessions_action' ); ?><?php submit_button( __( 'Clean Up Sessions Older Than 7 Days', 'backspacex-json-content-exporter' ), 'secondary', 'submit', false ); ?></form>
		</div><?php
	}

	public function handle_create_session(): void {
		$this->guard();
		check_admin_referer( 'bsx_jce_create_session_action', 'bsx_jce_session_nonce' );
		$post_type = sanitize_key( wp_unslash( $_POST['post_type'] ?? 'post' ) );
		$post_status = sanitize_key( wp_unslash( $_POST['post_status'] ?? 'publish' ) );
		if ( ! isset( $this->get_exportable_post_types()[ $post_type ] ) || ! in_array( $post_status, array( 'publish', 'draft', 'pending', 'private', 'future', 'any' ), true ) ) {
			wp_die( esc_html__( 'Invalid export session request.', 'backspacex-json-content-exporter' ) );
		}
		$result = $this->export_session->create( array( 'post_type' => $post_type, 'post_status' => $post_status, 'batch_size' => min( 500, max( 10, absint( $_POST['batch_size'] ?? 100 ) ) ), 'include_acf' => ! empty( $_POST['include_acf'] ), 'include_taxonomies' => ! empty( $_POST['include_taxonomies'] ), 'include_custom_fields' => ! empty( $_POST['include_custom_fields'] ) ) );
		if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ) ); }
		wp_safe_redirect( admin_url( 'admin.php?page=bsx-jce-export-sessions' ) ); exit;
	}

	public function handle_process_session(): void {
		$this->guard();
		$id = sanitize_text_field( wp_unslash( $_GET['session_id'] ?? '' ) );
		check_admin_referer( 'bsx_jce_process_session_' . $id );
		$result = $this->export_session->process( $id, $this->formatter );
		if ( is_wp_error( $result ) ) { wp_die( esc_html( $result->get_error_message() ) ); }
		wp_safe_redirect( admin_url( 'admin.php?page=bsx-jce-export-sessions' ) ); exit;
	}

	public function handle_delete_session(): void {
		$this->guard();
		$id = sanitize_text_field( wp_unslash( $_GET['session_id'] ?? '' ) );
		check_admin_referer( 'bsx_jce_delete_session_' . $id );
		$this->export_session->delete( $id );
		wp_safe_redirect( admin_url( 'admin.php?page=bsx-jce-export-sessions' ) ); exit;
	}

	public function handle_cleanup_sessions(): void {
		$this->guard();
		check_admin_referer( 'bsx_jce_cleanup_sessions_action' );
		$this->export_session->cleanup();
		wp_safe_redirect( admin_url( 'admin.php?page=bsx-jce-export-sessions' ) ); exit;
	}

	public function handle_download_session(): void {
		$this->guard();
		$id = sanitize_text_field( wp_unslash( $_GET['session_id'] ?? '' ) );
		check_admin_referer( 'bsx_jce_download_session_' . $id );
		$session = $this->export_session->get( $id );
		if ( ! is_array( $session ) || 'complete' !== ( $session['status'] ?? '' ) ) {
			wp_die( esc_html__( 'The export session is not ready for download.', 'backspacex-json-content-exporter' ) );
		}
		$file = (string) ( $session['file'] ?? '' );
		if ( '' === $file || ! is_readable( $file ) ) {
			wp_die( esc_html__( 'The export file could not be found.', 'backspacex-json-content-exporter' ) );
		}
		while ( ob_get_level() ) { ob_end_clean(); }
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( (string) ( $session['filename'] ?? 'export.json' ) ) . '"' );
		header( 'Content-Length: ' . (string) filesize( $file ) );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	public function render_api_settings_page(): void {
		$this->guard();
		$settings = $this->get_api_settings();
		$post_types = $this->get_public_post_types();
		$selected = is_array( $settings['post_types'] ?? null ) ? $settings['post_types'] : array();
		$origins = is_array( $settings['allowed_origins'] ?? null ) ? implode( "\n", $settings['allowed_origins'] ) : '';
		?>
		<div class="wrap"><h1><?php esc_html_e( 'BackspaceX Exporter API Settings', 'backspacex-json-content-exporter' ); ?></h1><?php settings_errors(); ?>
		<div style="max-width:900px;margin-top:24px;padding:24px;background:#fff;border:1px solid #dcdcde;border-radius:6px;">
		<form method="post" action="options.php"><?php settings_fields( 'bsx_jce_api_settings_group' ); ?>
		<table class="form-table" role="presentation"><tbody>
		<tr><th><?php esc_html_e( 'Public REST API', 'backspacex-json-content-exporter' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( $this->option_name ); ?>[enabled]" value="1" <?php checked( ! empty( $settings['enabled'] ) ); ?>> <?php esc_html_e( 'Enable API', 'backspacex-json-content-exporter' ); ?></label></td></tr>
		<tr><th><?php esc_html_e( 'Allowed Post Types', 'backspacex-json-content-exporter' ); ?></th><td><?php foreach ( $post_types as $post_type => $object ) : ?><label style="display:block;margin-bottom:8px;"><input type="checkbox" name="<?php echo esc_attr( $this->option_name ); ?>[post_types][]" value="<?php echo esc_attr( $post_type ); ?>" <?php checked( in_array( $post_type, $selected, true ) ); ?>> <?php echo esc_html( $object->labels->name . ' (' . $post_type . ')' ); ?></label><?php endforeach; ?></td></tr>
		<tr><th><?php esc_html_e( 'Access Token', 'backspacex-json-content-exporter' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( $this->option_name ); ?>[token_required]" value="1" <?php checked( ! empty( $settings['token_required'] ) ); ?>> <?php esc_html_e( 'Require token', 'backspacex-json-content-exporter' ); ?></label><p><input type="text" class="large-text code" readonly onclick="this.select();" value="<?php echo esc_attr( (string) ( $settings['token'] ?? '' ) ); ?>"></p></td></tr>
		<tr><th><?php esc_html_e( 'CORS', 'backspacex-json-content-exporter' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( $this->option_name ); ?>[cors_enabled]" value="1" <?php checked( ! empty( $settings['cors_enabled'] ) ); ?>> <?php esc_html_e( 'Restrict API access to listed origins', 'backspacex-json-content-exporter' ); ?></label><p><textarea name="<?php echo esc_attr( $this->option_name ); ?>[allowed_origins]" class="large-text code" rows="5" placeholder="https://app.example.com&#10;https://admin.example.com"><?php echo esc_textarea( $origins ); ?></textarea></p><p class="description"><?php esc_html_e( 'Enter one complete origin per line. Native Android/iOS apps usually do not require CORS.', 'backspacex-json-content-exporter' ); ?></p></td></tr>
		<tr><th><?php esc_html_e( 'Rate Limiting', 'backspacex-json-content-exporter' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( $this->option_name ); ?>[rate_limit_enabled]" value="1" <?php checked( ! empty( $settings['rate_limit_enabled'] ) ); ?>> <?php esc_html_e( 'Enable per-client rate limiting', 'backspacex-json-content-exporter' ); ?></label><p><label><?php esc_html_e( 'Requests per minute', 'backspacex-json-content-exporter' ); ?> <input type="number" min="10" max="1000" name="<?php echo esc_attr( $this->option_name ); ?>[rate_limit_per_minute]" value="<?php echo esc_attr( (string) ( $settings['rate_limit_per_minute'] ?? 120 ) ); ?>"></label></p></td></tr>
		<tr><th><?php esc_html_e( 'Request Logging', 'backspacex-json-content-exporter' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( $this->option_name ); ?>[request_logging]" value="1" <?php checked( ! empty( $settings['request_logging'] ) ); ?>> <?php esc_html_e( 'Store a small privacy-safe API request log', 'backspacex-json-content-exporter' ); ?></label><p><label><?php esc_html_e( 'Maximum log entries', 'backspacex-json-content-exporter' ); ?> <input type="number" min="25" max="500" name="<?php echo esc_attr( $this->option_name ); ?>[request_log_limit]" value="<?php echo esc_attr( (string) ( $settings['request_log_limit'] ?? 100 ) ); ?>"></label></p></td></tr>
		<tr><th><?php esc_html_e( 'Collection Content', 'backspacex-json-content-exporter' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( $this->option_name ); ?>[collection_full_content]" value="1" <?php checked( ! empty( $settings['collection_full_content'] ) ); ?>> <?php esc_html_e( 'Include full post content in collection API responses by default', 'backspacex-json-content-exporter' ); ?></label><p class="description"><?php esc_html_e( 'When disabled, collection endpoints remain lightweight. The include_content=true or include_content=false URL parameter can override this setting for an individual request. Single content endpoints continue to include full content by default.', 'backspacex-json-content-exporter' ); ?></p></td></tr>
		<tr><th><?php esc_html_e( 'API Cache', 'backspacex-json-content-exporter' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( $this->option_name ); ?>[cache_enabled]" value="1" <?php checked( ! empty( $settings['cache_enabled'] ) ); ?>> <?php esc_html_e( 'Enable REST API response cache', 'backspacex-json-content-exporter' ); ?></label><p><label><?php esc_html_e( 'Cache lifetime (seconds)', 'backspacex-json-content-exporter' ); ?> <input type="number" min="30" max="3600" step="30" name="<?php echo esc_attr( $this->option_name ); ?>[cache_ttl]" value="<?php echo esc_attr( (string) ( $settings['cache_ttl'] ?? 300 ) ); ?>"></label></p><p class="description"><?php esc_html_e( 'Cache is automatically refreshed when content is updated, trashed, or deleted.', 'backspacex-json-content-exporter' ); ?></p></td></tr>
		<tr><th><?php esc_html_e( 'Uninstall Cleanup', 'backspacex-json-content-exporter' ); ?></th><td><label><input type="checkbox" name="<?php echo esc_attr( $this->option_name ); ?>[delete_data_on_uninstall]" value="1" <?php checked( ! empty( $settings['delete_data_on_uninstall'] ) ); ?>> <?php esc_html_e( 'Delete plugin settings, logs, sync history, and export sessions when the plugin is uninstalled', 'backspacex-json-content-exporter' ); ?></label><p class="description"><?php esc_html_e( 'Leave this disabled to preserve configuration during reinstallations.', 'backspacex-json-content-exporter' ); ?></p></td></tr>
		</tbody></table><?php submit_button( __( 'Save API Settings', 'backspacex-json-content-exporter' ) ); ?></form>
		<hr><h2><?php esc_html_e( 'Regenerate Token', 'backspacex-json-content-exporter' ); ?></h2><form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="bsx_jce_regenerate_token"><?php wp_nonce_field( 'bsx_jce_regenerate_token_action', 'bsx_jce_regenerate_token_nonce' ); ?><?php submit_button( __( 'Regenerate Token', 'backspacex-json-content-exporter' ), 'secondary', 'submit', false ); ?></form>
		<hr><h2><?php esc_html_e( 'Endpoints', 'backspacex-json-content-exporter' ); ?></h2><p><input type="text" class="large-text code" readonly onclick="this.select();" value="<?php echo esc_url( rest_url( 'bsx-jce/v1/post-types' ) ); ?>"></p><p><input type="text" class="large-text code" readonly onclick="this.select();" value="<?php echo esc_url( rest_url( 'bsx-jce/v1/content/post' ) ); ?>"></p>
		</div></div>
		<?php
	}

	public function render_diagnostics_page(): void {
		$this->guard();
		$logs = get_option( 'bsx_jce_api_logs', array() );
		$logs = is_array( $logs ) ? $logs : array();
		?>
		<div class="wrap"><h1><?php esc_html_e( 'BackspaceX Exporter Diagnostics', 'backspacex-json-content-exporter' ); ?></h1>
		<div style="max-width:1000px;padding:24px;background:#fff;border:1px solid #dcdcde;">
		<table class="widefat striped"><tbody>
		<tr><td><?php esc_html_e( 'Plugin Version', 'backspacex-json-content-exporter' ); ?></td><td><?php echo esc_html( BSX_JCE_VERSION ); ?></td></tr>
		<tr><td>PHP</td><td><?php echo esc_html( PHP_VERSION ); ?></td></tr>
		<tr><td>WordPress</td><td><?php echo esc_html( get_bloginfo( 'version' ) ); ?></td></tr>
		<tr><td><?php esc_html_e( 'ACF Available', 'backspacex-json-content-exporter' ); ?></td><td><?php echo function_exists( 'get_fields' ) ? 'Yes' : 'No'; ?></td></tr>
		<tr><td><?php esc_html_e( 'Writable Upload Directory', 'backspacex-json-content-exporter' ); ?></td><td><?php $u=wp_upload_dir(); echo esc_html( empty( $u['error'] ) && wp_is_writable( $u['basedir'] ) ? 'Yes' : 'No' ); ?></td></tr>
		</tbody></table>
		<h2><?php esc_html_e( 'Settings Backup', 'backspacex-json-content-exporter' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" style="display:inline-block;margin-right:12px;"><input type="hidden" name="action" value="bsx_jce_export_settings"><?php wp_nonce_field( 'bsx_jce_export_settings_action' ); ?><?php submit_button( __( 'Download Settings', 'backspacex-json-content-exporter' ), 'secondary', 'submit', false ); ?></form>
		<form method="post" enctype="multipart/form-data" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="bsx_jce_import_settings"><?php wp_nonce_field( 'bsx_jce_import_settings_action' ); ?><input type="file" name="settings_file" accept="application/json,.json" required> <?php submit_button( __( 'Import Settings', 'backspacex-json-content-exporter' ), 'secondary', 'submit', false ); ?></form>
		<h2><?php esc_html_e( 'Recent API Requests', 'backspacex-json-content-exporter' ); ?></h2>
		<table class="widefat striped"><thead><tr><th>Time</th><th>Method</th><th>Route</th><th>Status</th></tr></thead><tbody><?php if ( empty( $logs ) ) : ?><tr><td colspan="4"><?php esc_html_e( 'No request logs available.', 'backspacex-json-content-exporter' ); ?></td></tr><?php else : foreach ( array_slice( $logs, 0, 100 ) as $log ) : ?><tr><td><?php echo esc_html( (string) ( $log['time'] ?? '' ) ); ?></td><td><?php echo esc_html( (string) ( $log['method'] ?? '' ) ); ?></td><td><code><?php echo esc_html( (string) ( $log['route'] ?? '' ) ); ?></code></td><td><?php echo esc_html( (string) ( $log['status'] ?? '' ) ); ?></td></tr><?php endforeach; endif; ?></tbody></table>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"><input type="hidden" name="action" value="bsx_jce_clear_logs"><?php wp_nonce_field( 'bsx_jce_clear_logs_action' ); ?><?php submit_button( __( 'Clear Logs', 'backspacex-json-content-exporter' ), 'delete', 'submit', false ); ?></form>
		</div></div><?php
	}

	public function handle_export_settings(): void {
		$this->guard(); check_admin_referer( 'bsx_jce_export_settings_action' );
		$data = array( 'plugin' => 'BackspaceX JSON Content Exporter', 'version' => BSX_JCE_VERSION, 'settings' => $this->get_api_settings() );
		$json = wp_json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
		nocache_headers(); header( 'Content-Type: application/json; charset=utf-8' ); header( 'Content-Disposition: attachment; filename="bsx-jce-settings-' . gmdate( 'Y-m-d' ) . '.json"' ); echo $json; exit;
	}

	public function handle_import_settings(): void {
		$this->guard(); check_admin_referer( 'bsx_jce_import_settings_action' );
		if ( empty( $_FILES['settings_file']['tmp_name'] ) || ! is_uploaded_file( $_FILES['settings_file']['tmp_name'] ) ) { wp_die( esc_html__( 'No valid settings file was uploaded.', 'backspacex-json-content-exporter' ) ); }
		$raw = file_get_contents( $_FILES['settings_file']['tmp_name'] ); $decoded = json_decode( (string) $raw, true );
		if ( ! is_array( $decoded ) || ! isset( $decoded['settings'] ) || ! is_array( $decoded['settings'] ) ) { wp_die( esc_html__( 'Invalid settings file.', 'backspacex-json-content-exporter' ) ); }
		update_option( $this->option_name, $this->sanitize_api_settings( $decoded['settings'] ), false );
		wp_safe_redirect( admin_url( 'admin.php?page=bsx-jce-diagnostics&imported=1' ) ); exit;
	}

	public function handle_clear_logs(): void {
		$this->guard(); check_admin_referer( 'bsx_jce_clear_logs_action' ); delete_option( 'bsx_jce_api_logs' ); wp_safe_redirect( admin_url( 'admin.php?page=bsx-jce-diagnostics' ) ); exit;
	}

	public function handle_regenerate_token(): void {
		$this->guard();
		check_admin_referer( 'bsx_jce_regenerate_token_action', 'bsx_jce_regenerate_token_nonce' );
		$settings = $this->get_api_settings();
		$settings['token'] = wp_generate_password( 48, false, false );
		update_option( $this->option_name, $settings, false );
		wp_safe_redirect( add_query_arg( array( 'page' => $this->settings_slug, 'settings-updated' => 'true' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	public function handle_json_export(): void {
		$this->guard();
		check_admin_referer( 'bsx_jce_export_json_action', 'bsx_jce_export_nonce' );

		$post_type   = isset( $_POST['post_type'] ) ? sanitize_key( wp_unslash( $_POST['post_type'] ) ) : 'post';
		$post_status = isset( $_POST['post_status'] ) ? sanitize_key( wp_unslash( $_POST['post_status'] ) ) : 'publish';
		$export_mode = isset( $_POST['export_mode'] ) ? sanitize_key( wp_unslash( $_POST['export_mode'] ) ) : 'complete';
		$batch_size  = min( 500, max( 10, absint( $_POST['batch_size'] ?? 100 ) ) );
		$start_offset = max( 0, absint( $_POST['start_offset'] ?? 0 ) );

		$allowed_statuses = array( 'publish', 'draft', 'pending', 'private', 'future', 'any' );
		if ( ! isset( $this->get_exportable_post_types()[ $post_type ] ) || ! in_array( $post_status, $allowed_statuses, true ) || ! in_array( $export_mode, array( 'complete', 'batch' ), true ) ) {
			wp_die( esc_html__( 'Invalid export request.', 'backspacex-json-content-exporter' ) );
		}

		$include_acf           = ! empty( $_POST['include_acf'] );
		$include_taxonomies    = ! empty( $_POST['include_taxonomies'] );
		$include_custom_fields = ! empty( $_POST['include_custom_fields'] );
		$count_object = wp_count_posts( $post_type );
		$total_items = 'any' === $post_status
			? array_sum( array_map( 'intval', get_object_vars( $count_object ) ) )
			: (int) ( $count_object->{$post_status} ?? 0 );
		$export_limit = 'batch' === $export_mode ? $batch_size : max( 0, $total_items - $start_offset );

		$filename = sprintf(
			'bsx-%1$s-%2$s-%3$s-%4$s.json',
			sanitize_file_name( $post_type ),
			sanitize_file_name( $post_status ),
			'batch' === $export_mode ? 'offset-' . $start_offset : 'complete',
			wp_date( 'Y-m-d-His' )
		);

		while ( ob_get_level() ) {
			ob_end_clean();
		}
		@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		nocache_headers();
		header( 'Content-Type: application/json; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Accel-Buffering: no' );

		$meta = array(
			'plugin'          => 'BackspaceX JSON Content Exporter',
			'plugin_version'  => BSX_JCE_VERSION,
			'site_name'       => get_bloginfo( 'name' ),
			'site_url'        => home_url( '/' ),
			'generated_at'    => current_time( 'mysql' ),
			'generated_at_gmt'=> current_time( 'mysql', true ),
			'post_type'       => $post_type,
			'post_status'     => $post_status,
			'export_mode'     => $export_mode,
			'batch_size'      => $batch_size,
			'start_offset'    => $start_offset,
			'total_available' => $total_items,
			'export_limit'    => $export_limit,
		);

		echo '{"export":' . wp_json_encode( $meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE ) . ',"items":['; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		$written = 0;
		$offset  = $start_offset;
		$first   = true;

		while ( $written < $export_limit ) {
			$current_size = min( $batch_size, $export_limit - $written );
			$query = new WP_Query(
				array(
					'post_type'              => $post_type,
					'post_status'            => $post_status,
					'posts_per_page'         => $current_size,
					'offset'                 => $offset,
					'orderby'                => 'ID',
					'order'                  => 'ASC',
					'no_found_rows'          => true,
					'ignore_sticky_posts'    => true,
					'update_post_meta_cache' => true,
					'update_post_term_cache' => true,
				)
			);

			if ( empty( $query->posts ) ) {
				break;
			}

			foreach ( $query->posts as $post ) {
				if ( ! $post instanceof WP_Post ) {
					continue;
				}
				$item = $this->formatter->prepare_post_data( $post, $include_acf, $include_taxonomies, $include_custom_fields );
				$json = wp_json_encode( $item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
				if ( false === $json ) {
					continue;
				}
				echo ( $first ? '' : ',' ) . $json; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				$first = false;
				++$written;
			}
			$offset += count( $query->posts );
			wp_reset_postdata();
			wp_cache_flush_runtime();
			if ( function_exists( 'flush' ) ) {
				flush();
			}
		}

		$next_offset = $start_offset + $written;
		echo '],"result":' . wp_json_encode(
			array(
				'exported_items' => $written,
				'next_offset'    => $next_offset,
				'has_more'       => $next_offset < $total_items,
			),
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
		) . '}'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		exit;
	}

	private function guard(): void {
		if ( ! current_user_can( $this->capability ) ) {
			wp_die( esc_html__( 'You do not have permission to access this page.', 'backspacex-json-content-exporter' ) );
		}
	}

	private function get_default_api_settings(): array {
		return array(
			'enabled' => true,
			'token_required' => false,
			'token' => wp_generate_password( 48, false, false ),
			'post_types' => array( 'post', 'page' ),
			'cors_enabled' => false,
			'allowed_origins' => array(),
			'collection_full_content' => false,
			'cache_enabled' => true,
			'cache_ttl' => 300,
			'rate_limit_enabled' => true,
			'rate_limit_per_minute' => 120,
			'request_logging' => false,
			'request_log_limit' => 100,
			'delete_data_on_uninstall' => false,
		);
	}

	private function get_api_settings(): array {
		$settings = get_option( $this->option_name, array() );
		return wp_parse_args( is_array( $settings ) ? $settings : array(), $this->get_default_api_settings() );
	}

	private function get_exportable_post_types(): array {
		$post_types = get_post_types( array( 'show_ui' => true ), 'objects' );
		foreach ( array( 'attachment', 'wp_block', 'wp_template', 'wp_template_part', 'wp_navigation', 'wp_font_family', 'wp_font_face' ) as $excluded ) {
			unset( $post_types[ $excluded ] );
		}
		return apply_filters( 'bsx_jce_exportable_post_types', $post_types );
	}

	private function get_public_post_types(): array {
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $post_types['attachment'] );
		return $post_types;
	}
}
