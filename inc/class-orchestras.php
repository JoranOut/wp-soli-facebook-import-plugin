<?php
/**
 * The orchestras and groups a post can be about: the child categories of the
 * category with slug "orkesten", which wp-soli-featured-image-plugin shows as
 * checkboxes in its block, each with an optional fallback image.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Orchestras {

	const PARENT_SLUG = 'orkesten';

	/** Gemini's answer for a post about the whole association. */
	const ALL = 'all';

	/** Gemini's answer when no group fits. */
	const NONE = 'none';

	/**
	 * @return array<int, string> Term id => name, sorted by name. Empty without the "orkesten" category.
	 */
	public static function all(): array {
		$parent = get_term_by( 'slug', self::PARENT_SLUG, 'category' );
		if ( ! $parent || is_wp_error( $parent ) ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => 'category',
				'hide_empty' => false,
				'child_of'   => $parent->term_id,
				'orderby'    => 'name',
			)
		);
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		$orchestras = array();
		foreach ( $terms as $term ) {
			$orchestras[ (int) $term->term_id ] = html_entity_decode( $term->name, ENT_QUOTES, 'UTF-8' );
		}
		return $orchestras;
	}

	/**
	 * The orchestras Gemini named. "all", "none" or no known name selects every
	 * orchestra, so a post about the whole association shows under each group.
	 *
	 * @param string[]           $names
	 * @param array<int, string> $orchestras
	 * @return int[]
	 */
	public static function from_names( array $names, array $orchestras ): array {
		$wanted = array_map( fn( $name ) => mb_strtolower( trim( (string) $name ) ), $names );
		$ids    = array_keys( array_filter( $orchestras, fn( $name ) => in_array( mb_strtolower( $name ), $wanted, true ) ) );
		return $ids ? $ids : array_keys( $orchestras );
	}

	/**
	 * Without Gemini: the orchestras whose name appears in the text as a whole
	 * word, or every orchestra when none does.
	 *
	 * @param array<int, string> $orchestras
	 * @return int[]
	 */
	public static function from_text( string $message, array $orchestras ): array {
		$ids = array();
		foreach ( $orchestras as $id => $name ) {
			if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $name, '/' ) . '(?![\p{L}\p{N}])/iu', $message ) ) {
				$ids[] = $id;
			}
		}
		return $ids ? $ids : array_keys( $orchestras );
	}

	/**
	 * The orchestra categories among a post's categories.
	 *
	 * @return int[]
	 */
	public static function of_post( int $post_id ): array {
		return array_values( array_intersect( array_map( 'intval', wp_get_post_categories( $post_id ) ), array_keys( self::all() ) ) );
	}

	/**
	 * Fallback images of these orchestras: only those switched on in the
	 * featured-image plugin's settings, with an image that still exists. The
	 * term metas are that plugin's (soli_featured_image_enabled/_id).
	 *
	 * @param int[] $ids
	 * @return int[]
	 */
	public static function images( array $ids ): array {
		$images = array();
		foreach ( $ids as $id ) {
			if ( ! get_term_meta( $id, 'soli_featured_image_enabled', true ) ) {
				continue;
			}
			$image = (int) get_term_meta( $id, 'soli_featured_image_id', true );
			if ( $image && wp_attachment_is_image( $image ) ) {
				$images[] = $image;
			}
		}
		return array_values( array_unique( $images ) );
	}

	/**
	 * A random fallback image, as the featured-image block picks one in the
	 * editor. 0 when none of the orchestras has one.
	 *
	 * @param int[] $ids
	 */
	public static function pick_image( array $ids ): int {
		$images = self::images( $ids );
		return $images ? $images[ array_rand( $images ) ] : 0;
	}
}
