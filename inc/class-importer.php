<?php
/**
 * One import run: fetches the Page's new posts, oldest first, and creates a
 * post (draft or published, per the settings) for each one not imported yet.
 * Recent posts that changed on Facebook are updated, unless someone edited them here.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Importer {

	const POST_ID_META    = '_soli_fb_post_id';
	const PERMALINK_META  = '_soli_fb_permalink';
	const CREATED_META    = '_soli_fb_created_time';
	const MISSING_META    = '_soli_fb_missing_images';
	const TITLE_META      = '_soli_fb_title_source';
	const SOURCE_META     = '_soli_fb_source_hash';
	const WRITTEN_META    = '_soli_fb_written_hash';
	const TEMPLATE        = 'single-aankondiging';
	const LOCK_OPTION     = 'soli_fb_import_lock';
	const LOCK_TTL        = 15 * MINUTE_IN_SECONDS;
	const MAX_PER_RUN     = 10;
	const MAX_ATTEMPTS    = 3;
	const UPDATE_DAYS     = 30;

	/**
	 * @return array{imported: int, updated: int, kept: int[], skipped: int, waiting: int, errors: string[], locked?: bool}
	 */
	public static function run(): array {
		$result = array(
			'imported' => 0,
			'updated'  => 0,
			'kept'     => array(),
			'skipped'  => 0,
			'waiting'  => 0,
			'errors'   => array(),
		);

		if ( ! Settings::is_configured() ) {
			$result['errors'][] = __( 'The import is not configured: enter a Page ID and an access token.', 'soli-facebook-import' );
			return $result;
		}

		if ( ! self::lock() ) {
			$result['locked'] = true;
			return $result;
		}

		$previous_user = get_current_user_id();
		$author        = self::author();
		if ( ! $previous_user && $author ) {
			// Cron runs without a user; act as the author so capability checks and kses match an editor saving the post.
			wp_set_current_user( $author );
		}

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		}

		try {
			self::import_new_posts( $result, $author );
		} catch ( Graph_Exception $e ) {
			$result['errors'][] = $e->getMessage();
		} finally {
			if ( ! $previous_user ) {
				wp_set_current_user( 0 );
			}
			self::unlock();
		}

		if ( $result['errors'] ) {
			Status::record_failure( implode( "\n", $result['errors'] ), $result );
		} else {
			Status::record_success( $result );
		}

		Facebook_Login::daily_check();

		return $result;
	}

	public static function find_existing( string $fb_id ): int {
		$found = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => array_merge( array_keys( get_post_stati() ), array( 'trash' ) ),
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
				'meta_key'       => self::POST_ID_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $fb_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return $found ? (int) $found[0] : 0;
	}

	/**
	 * @throws Graph_Exception
	 */
	private static function import_new_posts( array &$result, int $author ): void {
		$page_id = (string) Settings::get( 'page_id' );
		$client  = Graph_Client::from_settings();
		$client->use_page_token();

		$cursor    = Status::cursor( $page_id );
		$since_new = max( Settings::since_timestamp(), $cursor );
		$since     = $since_new;
		$days      = self::update_days();
		if ( $days > 0 && $cursor > 0 ) {
			// Reach back past the cursor to see edits to recent posts.
			$since = max( Settings::since_timestamp(), min( $cursor, time() - $days * DAY_IN_SECONDS ) );
		}
		$posts = $client->posts_since( $since );

		// Oldest first, so the cursor never moves past a post that failed.
		usort( $posts, fn( $a, $b ) => Graph_Client::timestamp( $a ) <=> Graph_Client::timestamp( $b ) );

		$media     = new Media_Importer( $client );
		$processed = 0;

		foreach ( $posts as $index => $post ) {
			$fb_id   = (string) $post['id'];
			$created = Graph_Client::timestamp( $post );

			$existing = self::find_existing( $fb_id );
			if ( $existing ) {
				++$result['skipped'];
				Status::advance_cursor( $page_id, $created );
				if ( $processed < self::max_per_run() && self::refresh( $existing, $post, $media, $result ) ) {
					++$processed;
				}
				continue;
			}

			// Older than the cursor and not here: deleted in WordPress, so not imported again.
			if ( $created < $since_new ) {
				continue;
			}

			if ( $processed >= self::max_per_run() ) {
				$result['waiting'] = count( $posts ) - $index;
				break;
			}
			++$processed;

			$found      = $media->collect( $post );
			$downloaded = $media->import( $found['images'] );
			$missing    = count( $found['images'] ) - count( $downloaded['ids'] );

			if ( $downloaded['errors'] ) {
				$attempts = Status::count_attempt( $fb_id );
				array_push( $result['errors'], ...$downloaded['errors'] );

				if ( $attempts < self::MAX_ATTEMPTS ) {
					$result['errors'][] = sprintf(
						/* translators: 1: Facebook post link, 2: attempt number, 3: maximum attempts */
						__( 'Facebook post %1$s was not imported (attempt %2$d of %3$d). It is retried on the next run; newer posts wait for it.', 'soli-facebook-import' ),
						(string) ( $post['permalink_url'] ?? $fb_id ),
						$attempts,
						self::MAX_ATTEMPTS
					);
					break;
				}

				// Give up on the broken images rather than blocking every newer post forever.
				$result['errors'][] = sprintf(
					/* translators: 1: Facebook post link, 2: number of images, 3: number of attempts */
					__( 'Facebook post %1$s was imported without %2$d image(s) after %3$d attempts. Add them by hand.', 'soli-facebook-import' ),
					(string) ( $post['permalink_url'] ?? $fb_id ),
					$missing,
					$attempts
				);
			}

			$post_id = self::create_post( $post, $downloaded['ids'], $found['has_video'], $author, $missing );
			if ( is_wp_error( $post_id ) ) {
				$result['errors'][] = sprintf(
					/* translators: 1: Facebook post id, 2: error message */
					__( 'Could not create a post for Facebook post %1$s: %2$s', 'soli-facebook-import' ),
					$fb_id,
					$post_id->get_error_message()
				);
				break;
			}

			Status::clear_attempts( $fb_id );
			Status::advance_cursor( $page_id, $created );
			++$result['imported'];
		}
	}

	/**
	 * Brings an imported post in line with its Facebook post when that changed.
	 * A post someone edited here (content or featured image) is left alone, and
	 * the title is never touched. Posts imported before this check existed only
	 * get their Facebook state recorded: whether they were edited here is unknown.
	 *
	 * @return bool Whether it did work that counts toward the per-run maximum.
	 */
	private static function refresh( int $post_id, array $post, Media_Importer $media, array &$result ): bool {
		if ( 'trash' === get_post_status( $post_id ) ) {
			return false;
		}

		$signature = Media_Importer::signature( $post );
		$recorded  = (string) get_post_meta( $post_id, self::SOURCE_META, true );
		if ( $recorded === $signature ) {
			return false;
		}
		if ( '' === $recorded ) {
			update_post_meta( $post_id, self::SOURCE_META, $signature );
			return false;
		}
		if ( self::fingerprint( $post_id ) !== (string) get_post_meta( $post_id, self::WRITTEN_META, true ) ) {
			update_post_meta( $post_id, self::SOURCE_META, $signature );
			$result['kept'][] = $post_id;
			return false;
		}

		$fb_id      = (string) $post['id'];
		$permalink  = (string) get_post_meta( $post_id, self::PERMALINK_META, true );
		$found      = $media->collect( $post );
		$downloaded = $media->import( $found['images'] );
		$missing    = count( $found['images'] ) - count( $downloaded['ids'] );

		if ( $downloaded['errors'] ) {
			$attempts = Status::count_attempt( $fb_id );
			array_push( $result['errors'], ...$downloaded['errors'] );
			if ( $attempts < self::MAX_ATTEMPTS ) {
				$result['errors'][] = sprintf(
					/* translators: 1: Facebook post link, 2: attempt number, 3: maximum attempts */
					__( 'Facebook post %1$s changed, but its post here was not updated (attempt %2$d of %3$d). It is retried on the next run.', 'soli-facebook-import' ),
					'' !== $permalink ? $permalink : $fb_id,
					$attempts,
					self::MAX_ATTEMPTS
				);
				return true;
			}
			$result['errors'][] = sprintf(
				/* translators: 1: Facebook post link, 2: number of images, 3: number of attempts */
				__( 'The post for Facebook post %1$s was updated without %2$d image(s) after %3$d attempts. Add them by hand.', 'soli-facebook-import' ),
				'' !== $permalink ? $permalink : $fb_id,
				$missing,
				$attempts
			);
		}

		$updated = wp_update_post(
			wp_slash(
				array(
					'ID'           => $post_id,
					'post_content' => Post_Builder::content( (string) ( $post['message'] ?? '' ), $downloaded['ids'], $found['has_video'], $permalink ),
				) + self::template()
			),
			true
		);
		if ( is_wp_error( $updated ) ) {
			$result['errors'][] = sprintf(
				/* translators: 1: Facebook post id, 2: error message */
				__( 'Could not update the post for Facebook post %1$s: %2$s', 'soli-facebook-import' ),
				$fb_id,
				$updated->get_error_message()
			);
			return true;
		}

		self::attach( $post_id, $downloaded['ids'] );
		if ( $downloaded['ids'] ) {
			set_post_thumbnail( $post_id, $downloaded['ids'][0] );
		} else {
			self::fallback_thumbnail( $post_id );
		}
		if ( $missing > 0 ) {
			update_post_meta( $post_id, self::MISSING_META, $missing );
		} else {
			delete_post_meta( $post_id, self::MISSING_META );
		}

		Status::clear_attempts( $fb_id );
		self::remember( $post_id, $signature );
		++$result['updated'];
		return true;
	}

	/**
	 * A post without a Facebook photo gets a fallback image of one of its
	 * orchestras. An update keeps the one it has when that is still such an
	 * image, so the picture does not change on every Facebook edit.
	 */
	private static function fallback_thumbnail( int $post_id ): void {
		$orchestras = Orchestras::of_post( $post_id );
		if ( in_array( (int) get_post_thumbnail_id( $post_id ), Orchestras::images( $orchestras ), true ) ) {
			return;
		}
		$image = Orchestras::pick_image( $orchestras );
		if ( $image ) {
			set_post_thumbnail( $post_id, $image );
		} else {
			delete_post_thumbnail( $post_id );
		}
	}

	/**
	 * The Aankondiging template, only when the active theme offers it: core
	 * refuses to save any post that names a template the theme does not have.
	 */
	private static function template(): array {
		$templates = wp_get_theme()->get_page_templates( null, 'post' );
		return isset( $templates[ self::TEMPLATE ] ) ? array( 'page_template' => self::TEMPLATE ) : array();
	}

	/**
	 * Records the Facebook state this post now matches, and what the import
	 * wrote, so a later run can tell a Facebook edit from an edit made here.
	 */
	private static function remember( int $post_id, string $signature ): void {
		update_post_meta( $post_id, self::SOURCE_META, $signature );
		update_post_meta( $post_id, self::WRITTEN_META, self::fingerprint( $post_id ) );
	}

	private static function fingerprint( int $post_id ): string {
		clean_post_cache( $post_id );
		return md5( get_post_field( 'post_content', $post_id, 'raw' ) . '|' . (int) get_post_thumbnail_id( $post_id ) );
	}

	private static function attach( int $post_id, array $attachment_ids ): void {
		foreach ( $attachment_ids as $attachment_id ) {
			if ( 0 === (int) get_post_field( 'post_parent', $attachment_id ) ) {
				wp_update_post( array( 'ID' => $attachment_id, 'post_parent' => $post_id ) );
			}
		}
	}

	/**
	 * @return int|\WP_Error
	 */
	private static function create_post( array $post, array $attachment_ids, bool $has_video, int $author, int $missing ) {
		$message   = (string) ( $post['message'] ?? '' );
		$created   = Graph_Client::timestamp( $post );
		$permalink = esc_url_raw( (string) ( $post['permalink_url'] ?? '' ) );
		$date_gmt  = gmdate( 'Y-m-d H:i:s', $created );
		$category  = (int) Settings::get( 'category_id' );
		$title     = Title_Writer::title( $message, $created );

		$postarr = array(
			'post_type'     => 'post',
			'post_status'   => 'draft',
			'post_title'    => $title['title'],
			'post_content'  => Post_Builder::content( $message, $attachment_ids, $has_video, $permalink ),
			'post_author'   => $author,
			'post_date'     => get_date_from_gmt( $date_gmt ),
			'post_date_gmt' => $date_gmt,
			'meta_input'    => array(
				self::POST_ID_META   => (string) $post['id'],
				self::PERMALINK_META => $permalink,
				self::CREATED_META   => (string) ( $post['created_time'] ?? '' ),
				self::TITLE_META     => $title['source'],
			),
		) + self::template();
		$categories = array_values( array_unique( array_filter( array_merge( array( $category ), $title['orchestras'] ) ) ) );
		if ( $categories ) {
			$postarr['post_category'] = $categories;
		}
		if ( $missing > 0 ) {
			$postarr['meta_input'][ self::MISSING_META ] = $missing;
		}

		$post_id = wp_insert_post( wp_slash( $postarr ), true );
		if ( is_wp_error( $post_id ) ) {
			return $post_id;
		}

		self::attach( $post_id, $attachment_ids );
		if ( $attachment_ids ) {
			set_post_thumbnail( $post_id, $attachment_ids[0] );
		} else {
			self::fallback_thumbnail( $post_id );
		}

		// Published only now, so publish hooks see the featured image and attachments.
		if ( Settings::publishes() ) {
			$published = wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ), true );
			if ( is_wp_error( $published ) ) {
				return $published;
			}
		}

		self::remember( $post_id, Media_Importer::signature( $post ) );
		return $post_id;
	}

	/**
	 * Keeps Jetpack Social from sharing an imported post. The post came from
	 * Soli's Facebook Page, so sharing it would put it on the Page a second time.
	 * Jetpack's filter name contains the question mark.
	 */
	public static function skip_social_share( $submit, $post_id ) {
		/**
		 * Whether Jetpack Social may share posts this plugin imported.
		 *
		 * @param bool $share   Default false.
		 * @param int  $post_id Post ID.
		 */
		if ( get_post_meta( (int) $post_id, self::POST_ID_META, true ) && ! apply_filters( 'soli_fb_import_allow_social_share', false, (int) $post_id ) ) {
			return false;
		}
		return $submit;
	}

	private static function author(): int {
		$author = (int) Settings::get( 'author_id' );
		if ( $author && get_userdata( $author ) ) {
			return $author;
		}
		$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID', 'fields' => 'ID' ) );
		return $admins ? (int) $admins[0] : 0;
	}

	private static function update_days(): int {
		/**
		 * How many days back a run looks for Facebook posts that changed. 0 turns updates off.
		 *
		 * @param int $days Default 30.
		 */
		return max( 0, (int) apply_filters( 'soli_fb_import_update_days', self::UPDATE_DAYS ) );
	}

	private static function max_per_run(): int {
		/**
		 * Maximum number of Facebook posts one run imports or updates. The rest waits for the next run.
		 *
		 * @param int $max Default 10.
		 */
		return max( 1, (int) apply_filters( 'soli_fb_import_max_per_run', self::MAX_PER_RUN ) );
	}

	/**
	 * Takes the run lock. add_option() is atomic, so two runs cannot both get it;
	 * a lock older than LOCK_TTL is left over from a crashed run and is taken over.
	 */
	private static function lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}
		$since = (int) get_option( self::LOCK_OPTION );
		if ( $since && time() - $since > self::LOCK_TTL ) {
			update_option( self::LOCK_OPTION, time(), false );
			return true;
		}
		return false;
	}

	private static function unlock(): void {
		delete_option( self::LOCK_OPTION );
	}
}
