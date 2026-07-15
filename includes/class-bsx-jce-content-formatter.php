<?php
/**
 * Shared content formatter.
 *
 * @package BackspaceX_JSON_Content_Exporter
 */

defined( 'ABSPATH' ) || exit;

final class BSX_JCE_Content_Formatter {
	public function prepare_post_data(
		WP_Post $post,
		bool $include_acf = true,
		bool $include_taxonomies = true,
		bool $include_custom_fields = true,
		bool $include_content = true
	): array {
		$author = get_userdata( (int) $post->post_author );

		$data = array(
			'id'             => (int) $post->ID,
			'post_type'      => $post->post_type,
			'status'         => $post->post_status,
			'title'          => $this->decode_text( get_the_title( $post ) ),
			'slug'           => $post->post_name,
			'parent_id'      => (int) $post->post_parent,
			'menu_order'     => (int) $post->menu_order,
			'comment_status' => $post->comment_status,
			'ping_status'    => $post->ping_status,
			'excerpt'        => array(
				'raw'      => $post->post_excerpt,
				'rendered' => $this->get_rendered_excerpt( $post ),
			),
			'dates'          => array(
				'created'      => get_post_time( 'c', false, $post ),
				'created_gmt'  => get_post_time( 'c', true, $post ),
				'modified'     => get_post_modified_time( 'c', false, $post ),
				'modified_gmt' => get_post_modified_time( 'c', true, $post ),
			),
			'author'         => array(
				'id'           => $author ? (int) $author->ID : 0,
				'display_name' => $author ? $this->decode_text( $author->display_name ) : '',
			),
			'permalink'      => get_permalink( $post ),
			'featured_image' => $this->get_featured_image_data( $post->ID ),
		);

		if ( $include_content ) {
			$data['content'] = array(
				'raw'      => $post->post_content,
				'rendered' => apply_filters( 'the_content', $post->post_content ),
			);
		}

		if ( $include_taxonomies ) {
			$data['taxonomies'] = $this->get_taxonomy_data( $post );
		}
		if ( $include_acf ) {
			$data['acf'] = $this->get_acf_data( $post->ID );
		}
		if ( $include_custom_fields ) {
			$data['custom_fields'] = $this->get_custom_fields( $post->ID, $include_acf );
		}

		return apply_filters( 'bsx_jce_content_data', $data, $post );
	}

	private function get_rendered_excerpt( WP_Post $post ): string {
		if ( '' !== trim( $post->post_excerpt ) ) {
			return wpautop( wp_kses_post( $post->post_excerpt ) );
		}
		return wp_trim_words(
			wp_strip_all_tags( strip_shortcodes( $post->post_content ) ),
			55,
			'&hellip;'
		);
	}

	private function get_featured_image_data( int $post_id ): ?array {
		$attachment_id = get_post_thumbnail_id( $post_id );
		if ( ! $attachment_id ) {
			return null;
		}
		$metadata = wp_get_attachment_metadata( $attachment_id );
		return array(
			'id'          => (int) $attachment_id,
			'url'         => wp_get_attachment_image_url( $attachment_id, 'full' ),
			'alt'         => get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ),
			'title'       => $this->decode_text( get_the_title( $attachment_id ) ),
			'caption'     => wp_get_attachment_caption( $attachment_id ),
			'description' => get_post_field( 'post_content', $attachment_id ),
			'mime_type'   => get_post_mime_type( $attachment_id ),
			'width'       => is_array( $metadata ) && isset( $metadata['width'] ) ? (int) $metadata['width'] : null,
			'height'      => is_array( $metadata ) && isset( $metadata['height'] ) ? (int) $metadata['height'] : null,
		);
	}

	private function get_taxonomy_data( WP_Post $post ): array {
		$data = array();
		foreach ( get_object_taxonomies( $post->post_type, 'names' ) as $taxonomy_name ) {
			$taxonomy = get_taxonomy( $taxonomy_name );
			if ( ! $taxonomy || ! $taxonomy->public ) {
				continue;
			}
			$terms = wp_get_post_terms( $post->ID, $taxonomy_name );
			if ( is_wp_error( $terms ) ) {
				continue;
			}
			$items = array();
			foreach ( $terms as $term ) {
				if ( ! $term instanceof WP_Term ) {
					continue;
				}
				$link = get_term_link( $term );
				$items[] = array(
					'id'          => (int) $term->term_id,
					'name'        => $this->decode_text( $term->name ),
					'slug'        => $term->slug,
					'description' => $term->description,
					'parent_id'   => (int) $term->parent,
					'count'       => (int) $term->count,
					'link'        => is_wp_error( $link ) ? null : $link,
				);
			}
			$data[ $taxonomy_name ] = array(
				'name'         => $taxonomy_name,
				'label'        => $this->decode_text( $taxonomy->label ),
				'hierarchical' => (bool) $taxonomy->hierarchical,
				'terms'        => $items,
			);
		}
		return $data;
	}

	private function get_acf_data( int $post_id ): array {
		if ( ! function_exists( 'get_fields' ) ) {
			return array();
		}
		$fields = get_fields( $post_id );
		if ( ! is_array( $fields ) ) {
			return array();
		}
		$data = array();
		foreach ( $fields as $key => $value ) {
			$data[ $key ] = $this->normalize_value( $value );
		}
		return $data;
	}

	private function get_custom_fields( int $post_id, bool $exclude_acf_fields = false ): array {
		$all_meta = get_post_meta( $post_id );
		if ( ! is_array( $all_meta ) ) {
			return array();
		}
		$data = array();
		$acf_keys = $exclude_acf_fields ? $this->get_acf_field_names( $post_id ) : array();
		foreach ( $all_meta as $key => $values ) {
			if ( str_starts_with( $key, '_' ) || in_array( $key, $acf_keys, true ) ) {
				continue;
			}
			$normalized = array();
			foreach ( (array) $values as $value ) {
				$normalized[] = $this->normalize_value( maybe_unserialize( $value ) );
			}
			$data[ $key ] = 1 === count( $normalized ) ? $normalized[0] : $normalized;
		}
		return $data;
	}

	private function get_acf_field_names( int $post_id ): array {
		if ( ! function_exists( 'get_field_objects' ) ) {
			return array();
		}

		$fields = get_field_objects( $post_id, false, false );
		if ( ! is_array( $fields ) ) {
			return array();
		}

		$names = array();
		foreach ( $fields as $field ) {
			if ( is_array( $field ) && ! empty( $field['name'] ) ) {
				$names[] = sanitize_key( (string) $field['name'] );
			}
		}

		return array_values( array_unique( $names ) );
	}

	private function decode_text( mixed $value ): string {
		return wp_specialchars_decode( (string) $value, ENT_QUOTES );
	}

	private function normalize_value( mixed $value ): mixed {
		if ( null === $value || is_scalar( $value ) ) {
			return $value;
		}
		if ( $value instanceof WP_Post ) {
			return array(
				'id'        => (int) $value->ID,
				'post_type' => $value->post_type,
				'status'    => $value->post_status,
				'title'     => $this->decode_text( get_the_title( $value ) ),
				'slug'      => $value->post_name,
				'permalink' => get_permalink( $value ),
			);
		}
		if ( $value instanceof WP_Term ) {
			$link = get_term_link( $value );
			return array(
				'id'          => (int) $value->term_id,
				'taxonomy'    => $value->taxonomy,
				'name'        => $this->decode_text( $value->name ),
				'slug'        => $value->slug,
				'description' => $value->description,
				'parent_id'   => (int) $value->parent,
				'link'        => is_wp_error( $link ) ? null : $link,
			);
		}
		if ( $value instanceof WP_User ) {
			return array(
				'id'           => (int) $value->ID,
				'display_name' => $this->decode_text( $value->display_name ),
			);
		}
		if ( $value instanceof DateTimeInterface ) {
			return $value->format( DATE_ATOM );
		}
		if ( is_array( $value ) ) {
			$data = array();
			foreach ( $value as $key => $item ) {
				$data[ $key ] = $this->normalize_value( $item );
			}
			return $data;
		}
		if ( is_object( $value ) ) {
			return $this->normalize_value( get_object_vars( $value ) );
		}
		return (string) $value;
	}
}
