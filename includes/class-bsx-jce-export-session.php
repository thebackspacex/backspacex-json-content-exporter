<?php
/**
 * Resumable export session manager.
 *
 * @package BackspaceX_JSON_Content_Exporter
 */

defined( 'ABSPATH' ) || exit;

final class BSX_JCE_Export_Session {
	private string $option_name = 'bsx_jce_export_sessions';

	public function create( array $args ): array|WP_Error {
		$session_id = wp_generate_uuid4();
		$paths      = $this->get_paths();
		if ( is_wp_error( $paths ) ) {
			return $paths;
		}

		$filename = sprintf( 'bsx-%s-%s-%s.json', sanitize_file_name( $args['post_type'] ), sanitize_file_name( $args['post_status'] ), gmdate( 'Ymd-His' ) );
		$file     = trailingslashit( $paths['dir'] ) . $session_id . '-' . $filename;
		$handle   = fopen( $file, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return new WP_Error( 'bsx_jce_file_create_failed', __( 'The export file could not be created.', 'backspacex-json-content-exporter' ) );
		}

		$meta = array(
			'plugin'           => 'BackspaceX JSON Content Exporter',
			'plugin_version'   => BSX_JCE_VERSION,
			'site_name'        => get_bloginfo( 'name' ),
			'site_url'         => home_url( '/' ),
			'generated_at'     => current_time( 'mysql' ),
			'generated_at_gmt' => current_time( 'mysql', true ),
			'post_type'        => $args['post_type'],
			'post_status'      => $args['post_status'],
			'batch_size'       => $args['batch_size'],
		);
		fwrite( $handle, '{"export":' . wp_json_encode( $meta, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . ',"items":[' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose

		$session = array(
			'id'                    => $session_id,
			'filename'              => $filename,
			'file'                  => $file,
			'post_type'             => $args['post_type'],
			'post_status'           => $args['post_status'],
			'batch_size'            => $args['batch_size'],
			'offset'                => 0,
			'exported'              => 0,
			'total'                 => $this->count_posts( $args['post_type'], $args['post_status'] ),
			'include_acf'           => $args['include_acf'],
			'include_taxonomies'    => $args['include_taxonomies'],
			'include_custom_fields' => $args['include_custom_fields'],
			'status'                => 'pending',
			'created_at'            => time(),
			'updated_at'            => time(),
			'first_item'            => true,
		);
		$this->save( $session );
		return $session;
	}

	public function process( string $session_id, BSX_JCE_Content_Formatter $formatter ): array|WP_Error {
		$session = $this->get( $session_id );
		if ( ! $session ) {
			return new WP_Error( 'bsx_jce_session_missing', __( 'Export session not found.', 'backspacex-json-content-exporter' ) );
		}
		if ( 'complete' === $session['status'] ) {
			return $session;
		}

		$query = new WP_Query(
			array(
				'post_type'              => $session['post_type'],
				'post_status'            => $session['post_status'],
				'posts_per_page'         => $session['batch_size'],
				'offset'                 => $session['offset'],
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_meta_cache' => true,
				'update_post_term_cache' => true,
			)
		);

		$handle = fopen( $session['file'], 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		if ( false === $handle ) {
			return new WP_Error( 'bsx_jce_file_open_failed', __( 'The export file could not be opened.', 'backspacex-json-content-exporter' ) );
		}

		$processed = 0;
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$item = $formatter->prepare_post_data( $post, (bool) $session['include_acf'], (bool) $session['include_taxonomies'], (bool) $session['include_custom_fields'] );
			$json = wp_json_encode( $item, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE );
			if ( false === $json ) {
				continue;
			}
			fwrite( $handle, ( $session['first_item'] ? '' : ',' ) . $json ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			$session['first_item'] = false;
			++$processed;
		}
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		wp_reset_postdata();
		wp_cache_flush_runtime();

		$session['offset']     += count( $query->posts );
		$session['exported']   += $processed;
		$session['updated_at']  = time();
		$session['status']      = $session['offset'] >= $session['total'] || empty( $query->posts ) ? 'complete' : 'processing';

		if ( 'complete' === $session['status'] ) {
			$handle = fopen( $session['file'], 'ab' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
			if ( false !== $handle ) {
				fwrite( $handle, '],"result":' . wp_json_encode( array( 'exported_items' => $session['exported'], 'completed_at_gmt' => gmdate( 'c' ) ), JSON_UNESCAPED_SLASHES ) . '}' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
				fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			}
		}

		$this->save( $session );
		return $session;
	}

	public function delete( string $session_id ): bool {
		$sessions = $this->all();
		if ( ! isset( $sessions[ $session_id ] ) ) {
			return false;
		}
		$file = (string) ( $sessions[ $session_id ]['file'] ?? '' );
		if ( $file && file_exists( $file ) ) {
			wp_delete_file( $file );
		}
		unset( $sessions[ $session_id ] );
		update_option( $this->option_name, $sessions, false );
		return true;
	}

	public function cleanup( int $max_age = WEEK_IN_SECONDS ): int {
		$count = 0;
		foreach ( $this->all() as $id => $session ) {
			if ( (int) ( $session['updated_at'] ?? 0 ) < time() - $max_age && $this->delete( (string) $id ) ) {
				++$count;
			}
		}
		return $count;
	}

	public function get( string $session_id ): ?array {
		$sessions = $this->all();
		return isset( $sessions[ $session_id ] ) && is_array( $sessions[ $session_id ] ) ? $sessions[ $session_id ] : null;
	}

	public function all(): array {
		$sessions = get_option( $this->option_name, array() );
		return is_array( $sessions ) ? $sessions : array();
	}

	private function save( array $session ): void {
		$sessions                  = $this->all();
		$sessions[ $session['id'] ] = $session;
		update_option( $this->option_name, $sessions, false );
	}

	private function count_posts( string $post_type, string $post_status ): int {
		$count = wp_count_posts( $post_type );
		return 'any' === $post_status ? array_sum( array_map( 'intval', get_object_vars( $count ) ) ) : (int) ( $count->{$post_status} ?? 0 );
	}

	private function get_paths(): array|WP_Error {
		$uploads = wp_upload_dir();
		if ( ! empty( $uploads['error'] ) ) {
			return new WP_Error( 'bsx_jce_upload_dir_error', (string) $uploads['error'] );
		}
		$dir = trailingslashit( $uploads['basedir'] ) . 'bsx-jce-exports';
		$url = trailingslashit( $uploads['baseurl'] ) . 'bsx-jce-exports';
		if ( ! wp_mkdir_p( $dir ) ) {
			return new WP_Error( 'bsx_jce_dir_create_failed', __( 'The export directory could not be created.', 'backspacex-json-content-exporter' ) );
		}
		if ( ! file_exists( trailingslashit( $dir ) . 'index.php' ) ) {
			file_put_contents( trailingslashit( $dir ) . 'index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! file_exists( trailingslashit( $dir ) . '.htaccess' ) ) {
			file_put_contents( trailingslashit( $dir ) . '.htaccess', "Deny from all\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		if ( ! file_exists( trailingslashit( $dir ) . 'web.config' ) ) {
			file_put_contents( trailingslashit( $dir ) . 'web.config', '<configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		}
		return array( 'dir' => $dir, 'url' => $url );
	}
}
