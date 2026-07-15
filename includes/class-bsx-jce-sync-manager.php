<?php
/**
 * Incremental sync and deletion tracking.
 *
 * @package BackspaceX_JSON_Content_Exporter
 */

defined( 'ABSPATH' ) || exit;

final class BSX_JCE_Sync_Manager {
	private string $deleted_option = 'bsx_jce_deleted_content';
	private string $changed_option = 'bsx_jce_last_changed';

	public function register_hooks(): void {
		add_action( 'save_post', array( $this, 'mark_changed' ), 10, 3 );
		add_action( 'trashed_post', array( $this, 'track_trashed_post' ), 10, 2 );
		add_action( 'before_delete_post', array( $this, 'track_deleted_post' ), 10, 2 );
	}

	public function mark_changed( int $post_id, WP_Post $post, bool $update ): void {
		unset( $post_id, $post, $update );
		update_option( $this->changed_option, microtime( true ), false );
	}

	public function track_trashed_post( int $post_id, string $previous_status ): void {
		$post = get_post( $post_id );
		if ( $post instanceof WP_Post ) {
			$this->record_deletion( $post, 'trash', $previous_status );
		}
	}

	public function track_deleted_post( int $post_id, WP_Post $post ): void {
		unset( $post_id );
		$this->record_deletion( $post, 'deleted', $post->post_status );
	}

	public function get_deleted_items( string $post_type, string $after = '' ): array {
		$items = get_option( $this->deleted_option, array() );
		if ( ! is_array( $items ) ) {
			return array();
		}

		$after_timestamp = '' !== trim( $after ) ? strtotime( $after ) : false;
		return array_values( array_filter( $items, static function ( $item ) use ( $post_type, $after_timestamp ): bool {
			if ( ! is_array( $item ) || (string) ( $item['post_type'] ?? '' ) !== $post_type ) {
				return false;
			}
			if ( false === $after_timestamp ) {
				return true;
			}
			$item_timestamp = strtotime( (string) ( $item['deleted_at_gmt'] ?? '' ) );
			return false !== $item_timestamp && $item_timestamp > $after_timestamp;
		} ) );
	}

	public function get_last_changed(): string {
		return (string) get_option( $this->changed_option, '1' );
	}

	public function get_last_changed_timestamp(): int {
		$value = (float) get_option( $this->changed_option, time() );
		return max( 1, (int) floor( $value ) );
	}

	private function record_deletion( WP_Post $post, string $action, string $previous_status ): void {
		if ( 'revision' === $post->post_type || 'attachment' === $post->post_type ) {
			return;
		}

		$items = get_option( $this->deleted_option, array() );
		if ( ! is_array( $items ) ) {
			$items = array();
		}

		$items[] = array(
			'id'              => (int) $post->ID,
			'post_type'       => $post->post_type,
			'slug'            => $post->post_name,
			'action'          => $action,
			'previous_status' => $previous_status,
			'deleted_at'      => current_time( 'mysql' ),
			'deleted_at_gmt'  => current_time( 'mysql', true ),
		);

		if ( count( $items ) > 5000 ) {
			$items = array_slice( $items, -5000 );
		}

		update_option( $this->deleted_option, $items, false );
		update_option( $this->changed_option, microtime( true ), false );
	}
}
