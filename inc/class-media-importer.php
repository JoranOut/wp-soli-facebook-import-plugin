<?php
/**
 * Finds the images in a Facebook post and copies them into the media library.
 * fbcdn URLs are signed and expire, so images are always downloaded, never
 * linked.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Media_Importer {

	const KEY_META = '_soli_fb_media_key';

	/** Attachment types that are a photo of the Page's own, not a link preview. */
	const PHOTO_TYPES = array( 'photo', 'cover_photo', 'profile_media' );

	public function __construct( private Graph_Client $client ) {}

	/**
	 * The post's photos in Facebook's order, and whether it also had a video.
	 *
	 * @return array{images: array<int, array{key: string, src: string, caption: string}>, has_video: bool}
	 */
	public function collect( array $post ): array {
		$items     = array();
		$has_video = false;

		foreach ( (array) ( $post['attachments']['data'] ?? array() ) as $attachment ) {
			$children = (array) ( $attachment['subattachments']['data'] ?? array() );
			foreach ( $children ? $children : array( $attachment ) as $item ) {
				$type = (string) ( $item['type'] ?? '' );
				if ( str_contains( $type, 'video' ) || ! empty( $item['media']['source'] ) ) {
					$has_video = true;
					continue;
				}
				$src = (string) ( $item['media']['image']['src'] ?? '' );
				if ( '' !== $src && in_array( $type, self::PHOTO_TYPES, true ) ) {
					$items[] = $item;
				}
			}
		}

		$photo_ids = array_filter( array_map( fn( $item ) => (string) ( $item['target']['id'] ?? '' ), $items ) );
		$largest   = $photo_ids ? $this->client->largest_images( $photo_ids ) : array();

		$images = array();
		foreach ( $items as $item ) {
			$photo_id = (string) ( $item['target']['id'] ?? '' );
			$src      = $largest[ $photo_id ]['src'] ?? (string) $item['media']['image']['src'];
			$images[] = array(
				// The photo id is stable; a URL path is the fallback for photos without one.
				'key'     => '' !== $photo_id ? 'photo:' . $photo_id : 'url:' . md5( (string) wp_parse_url( $src, PHP_URL_PATH ) ),
				'src'     => $src,
				'caption' => sanitize_textarea_field( (string) ( $item['description'] ?? '' ) ),
			);
		}

		return array(
			'images'    => $images,
			'has_video' => $has_video,
		);
	}

	/**
	 * Downloads every image, reusing attachments an earlier attempt already made.
	 *
	 * @return array{ids: int[], errors: string[]} Attachment ids in order, and one message per failed image.
	 */
	public function import( array $images ): array {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$ids    = array();
		$errors = array();

		foreach ( $images as $image ) {
			$existing = $this->find( $image['key'] );
			if ( $existing ) {
				$ids[] = $existing;
				continue;
			}

			$result = $this->sideload( $image );
			if ( is_wp_error( $result ) ) {
				$errors[] = sprintf(
					/* translators: 1: file name, 2: error message */
					__( 'Image %1$s could not be downloaded: %2$s', 'soli-facebook-import' ),
					self::file_name( $image['src'], $image['key'] ),
					$result->get_error_message()
				);
				continue;
			}
			$ids[] = $result;
		}

		return array(
			'ids'    => $ids,
			'errors' => $errors,
		);
	}

	private function find( string $key ): int {
		$found = get_posts(
			array(
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::KEY_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $key, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return $found ? (int) $found[0] : 0;
	}

	/**
	 * @return int|\WP_Error Attachment id.
	 */
	private function sideload( array $image ) {
		$tmp = download_url( $image['src'], 60 );
		if ( is_wp_error( $tmp ) ) {
			return $tmp;
		}

		$file = array(
			'name'     => self::file_name( $image['src'], $image['key'] ),
			'tmp_name' => $tmp,
		);

		$id = media_handle_sideload( $file, 0, null, array( 'post_excerpt' => $image['caption'] ) );
		if ( is_wp_error( $id ) ) {
			wp_delete_file( $tmp );
			return $id;
		}

		update_post_meta( $id, self::KEY_META, $image['key'] );
		return (int) $id;
	}

	/**
	 * The file name from the URL path. fbcdn paths end in a name such as
	 * `12345_678_n.jpg`; anything without an image extension gets a generated one.
	 */
	private static function file_name( string $src, string $key ): string {
		$name = sanitize_file_name( wp_basename( (string) wp_parse_url( $src, PHP_URL_PATH ) ) );
		if ( ! preg_match( '/\.(jpe?g|png|gif|webp)$/i', $name ) ) {
			$name = 'facebook-' . sanitize_file_name( str_replace( ':', '-', $key ) ) . '.jpg';
		}
		return $name;
	}
}
