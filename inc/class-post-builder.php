<?php
/**
 * Turns a Facebook post into a WordPress title and block content.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Post_Builder {

	const TITLE_MAX = 80;

	const CAROUSEL_BLOCK = 'soli/image-carousel';

	/**
	 * First sentence of the first line, without URLs, shortened on a word
	 * boundary. Falls back to "Facebook post from {date}" for posts without text.
	 */
	public static function title( string $message, int $created ): string {
		$lines = preg_split( '/\R/u', $message );
		$line  = '';
		foreach ( $lines as $candidate ) {
			$candidate = trim( preg_replace( '#https?://\S+#iu', '', $candidate ) );
			if ( '' !== $candidate ) {
				$line = $candidate;
				break;
			}
		}

		// Cut at the first sentence end, unless that leaves a fragment.
		if ( preg_match( '/^(.+?[.!?])(\s|$)/u', $line, $match ) && mb_strlen( $match[1] ) >= 15 ) {
			$line = $match[1];
		}

		$line = trim( preg_replace( '/\s+/u', ' ', $line ) );

		if ( mb_strlen( $line ) > self::TITLE_MAX ) {
			$cut  = mb_substr( $line, 0, self::TITLE_MAX );
			$last = mb_strrpos( $cut, ' ' );
			$line = rtrim( false !== $last && $last > self::TITLE_MAX / 2 ? mb_substr( $cut, 0, $last ) : $cut, " \t,;:-–" ) . '…';
		}

		if ( '' !== $line ) {
			return $line;
		}

		return sprintf(
			/* translators: %s: date the Facebook post was published */
			__( 'Facebook post from %s', 'soli-facebook-import' ),
			wp_date( get_option( 'date_format' ), $created )
		);
	}

	/**
	 * Paragraph blocks for the message, then the carousel when there is more than
	 * one image, then a link to Facebook for a video this plugin skipped.
	 *
	 * @param int[] $carousel_ids Attachment ids; the carousel is added for two or more.
	 */
	public static function content( string $message, array $carousel_ids, bool $has_video, string $permalink ): string {
		$blocks = array();

		foreach ( preg_split( '/\R{2,}/u', trim( $message ) ) as $paragraph ) {
			$paragraph = trim( $paragraph );
			if ( '' === $paragraph ) {
				continue;
			}
			$html     = make_clickable( nl2br( esc_html( $paragraph ), false ) );
			$blocks[] = self::paragraph( $html );
		}

		if ( count( $carousel_ids ) > 1 ) {
			$blocks[] = self::carousel( $carousel_ids );
		}

		if ( $has_video && '' !== $permalink ) {
			$blocks[] = self::paragraph(
				sprintf(
					/* translators: %s: link to the Facebook post */
					esc_html__( 'This post contains a video. %s', 'soli-facebook-import' ),
					'<a href="' . esc_url( $permalink ) . '">' . esc_html__( 'Watch it on Facebook', 'soli-facebook-import' ) . '</a>'
				)
			);
		}

		return implode( "\n\n", $blocks );
	}

	private static function paragraph( string $html ): string {
		$inner = '<p>' . $html . '</p>';
		return serialize_block(
			array(
				'blockName'    => 'core/paragraph',
				'attrs'        => array(),
				'innerBlocks'  => array(),
				'innerHTML'    => $inner,
				'innerContent' => array( $inner ),
			)
		);
	}

	/**
	 * The comment the carousel's editor saves: a self-closing dynamic block whose
	 * `images` attribute holds `{id, url, alt}` objects (see `toImage()` in the
	 * carousel's edit.js). render.php only trusts `id`; `url` is the editor's
	 * preview hint, the medium size like the editor stores.
	 */
	public static function carousel( array $attachment_ids ): string {
		$images = array();
		foreach ( $attachment_ids as $id ) {
			$url      = wp_get_attachment_image_url( $id, 'medium' );
			$images[] = array(
				'id'  => (int) $id,
				'url' => $url ? $url : (string) wp_get_attachment_url( $id ),
				'alt' => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
			);
		}

		return serialize_block(
			array(
				'blockName'    => self::CAROUSEL_BLOCK,
				'attrs'        => array( 'images' => $images ),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
	}
}
