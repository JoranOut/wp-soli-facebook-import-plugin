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

	const FEATURED_IMAGE_BLOCK = 'soli/featured-image';

	/**
	 * First sentence of the first line, without HTML, URLs, hashtags and emoji, and
	 * shortened at a comma or word boundary. Falls back to "Facebook post from
	 * {date}" for posts without text.
	 */
	public static function title( string $message, int $created ): string {
		$line = self::first_line( $message );

		// Cut at the first sentence end, unless that leaves a fragment.
		if ( preg_match( '/^(.+?[.!?])(\s|$)/u', $line, $match ) && mb_strlen( $match[1] ) >= 15 ) {
			$line = $match[1];
		}

		$line = self::shorten( $line );
		if ( '' !== $line ) {
			return $line;
		}

		return sprintf(
			/* translators: %s: date the Facebook post was published */
			__( 'Facebook post from %s', 'soli-facebook-import' ),
			wp_date( get_option( 'date_format' ), $created )
		);
	}

	private static function first_line( string $message ): string {
		foreach ( preg_split( '/\R/u', $message ) as $line ) {
			$line = wp_strip_all_tags( $line );
			$line = preg_replace( '#https?://\S+#iu', '', $line );
			$line = preg_replace( '/(^|\s)#[\p{L}\p{N}_]+/u', '$1', $line );
			$line = preg_replace( '/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}\x{20E3}\x{E0020}-\x{E007F}]/u', '', $line );
			$line = rtrim( trim( preg_replace( '/\s+/u', ' ', $line ) ), ' :' );
			if ( '' !== $line ) {
				return self::unshout( $line );
			}
		}
		return '';
	}

	/**
	 * "MUZIEK OP SCHOOT" becomes "Muziek op schoot". A line with any lowercase
	 * letter is left alone, so names like "VG-concert" keep their capitals.
	 */
	private static function unshout( string $line ): string {
		if ( preg_match( '/\p{Ll}/u', $line ) || preg_match_all( '/\p{Lu}/u', $line ) < 4 ) {
			return $line;
		}
		$lower = mb_strtolower( $line );
		return mb_strtoupper( mb_substr( $lower, 0, 1 ) ) . mb_substr( $lower, 1 );
	}

	/**
	 * Shortens to TITLE_MAX at the last comma or dash when that keeps at least
	 * half, otherwise at the last space.
	 */
	private static function shorten( string $line ): string {
		if ( mb_strlen( $line ) <= self::TITLE_MAX ) {
			return $line;
		}
		$cut  = mb_substr( $line, 0, self::TITLE_MAX );
		$half = self::TITLE_MAX / 2;
		if ( preg_match_all( '/[,;–—]/u', $cut, $marks, PREG_OFFSET_CAPTURE ) ) {
			$last = mb_strlen( substr( $cut, 0, end( $marks[0] )[1] ) );
			if ( $last >= $half ) {
				return rtrim( mb_substr( $cut, 0, $last ) ) . '…';
			}
		}
		$space = mb_strrpos( $cut, ' ' );
		return rtrim( false !== $space && $space > $half ? mb_substr( $cut, 0, $space ) : $cut, " \t,;:-–" ) . '…';
	}

	/**
	 * The featured-image block, the message as paragraphs, a link to Facebook for
	 * a video this plugin skipped, and last the carousel when there is more than
	 * one image.
	 *
	 * @param int[] $carousel_ids Attachment ids; the carousel is added for two or more.
	 */
	public static function content( string $message, array $carousel_ids, bool $has_video, string $permalink ): string {
		$blocks = array( self::featured_image() );

		foreach ( preg_split( '/\R{2,}/u', trim( $message ) ) as $paragraph ) {
			$paragraph = trim( $paragraph );
			if ( '' === $paragraph ) {
				continue;
			}
			$html     = make_clickable( nl2br( esc_html( $paragraph ), false ) );
			$blocks[] = self::paragraph( $html );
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

		if ( count( $carousel_ids ) > 1 ) {
			$blocks[] = self::carousel( $carousel_ids );
		}

		return implode( "\n\n", $blocks );
	}

	/**
	 * The block wp-soli-featured-image-plugin puts at the top of every new post
	 * through the post type template, locked in place like the template locks it.
	 * WordPress applies that template only to empty posts, so an imported post
	 * needs it written into its content.
	 */
	private static function featured_image(): string {
		return serialize_block(
			array(
				'blockName'    => self::FEATURED_IMAGE_BLOCK,
				'attrs'        => array(
					'lock' => array(
						'move'   => true,
						'remove' => true,
					),
				),
				'innerBlocks'  => array(),
				'innerHTML'    => '',
				'innerContent' => array(),
			)
		);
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
