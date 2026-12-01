<?php
/**
 * Reads a Facebook Page's posts through the Graph API.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Graph_Client {

	const HOST = 'graph.facebook.com';

	const POST_FIELDS = 'message,created_time,permalink_url,attachments{type,media,subattachments,description,target}';

	const PAGE_SIZE = 25;

	/** Safety stop for paging, so a broken `next` link cannot loop forever. */
	const MAX_PAGES = 40;

	private string $stored_token;

	/** Values that must never reach an error message, such as the app secret. */
	private array $secrets = array();

	private string $app_id     = '';
	private string $app_secret = '';

	public function __construct( private string $page_id, private string $token, private string $version ) {
		$this->stored_token = $token;
	}

	/**
	 * A client for the OAuth calls, authenticated as the app itself.
	 */
	public static function for_app( string $app_id, string $app_secret, string $version ): self {
		$client             = new self( '', '', $version );
		$client->secrets[]  = $app_secret;
		$client->app_id     = $app_id;
		$client->app_secret = $app_secret;
		return $client;
	}

	public function token(): string {
		return $this->token;
	}

	/**
	 * Swaps the code from the login dialog for a short-lived user token.
	 *
	 * @throws Graph_Exception
	 */
	public function exchange_code( string $code, string $redirect_uri ): string {
		$this->secrets[] = $code;
		$body            = $this->post(
			'oauth/access_token',
			array(
				'client_id'     => $this->app_id,
				'client_secret' => $this->app_secret,
				'redirect_uri'  => $redirect_uri,
				'code'          => $code,
			)
		);
		return $this->remember( (string) ( $body['access_token'] ?? '' ) );
	}

	/**
	 * Swaps a short-lived user token for a long-lived one (about 60 days). Page
	 * tokens fetched with a long-lived user token have no expiry date.
	 *
	 * @throws Graph_Exception
	 */
	public function extend_user_token( string $token ): string {
		$this->secrets[] = $token;
		$body            = $this->post(
			'oauth/access_token',
			array(
				'grant_type'        => 'fb_exchange_token',
				'client_id'         => $this->app_id,
				'client_secret'     => $this->app_secret,
				'fb_exchange_token' => $token,
			)
		);
		return $this->remember( (string) ( $body['access_token'] ?? '' ) );
	}

	/**
	 * When the app loses access to the data behind $token (Unix time), or 0 when
	 * Facebook does not say or the token belongs to another app.
	 */
	public function data_access_expires( string $token ): int {
		$this->secrets[] = $token;
		try {
			$body = $this->get(
				$this->url( 'debug_token', array( 'input_token' => $token ) ),
				$this->app_id . '|' . $this->app_secret
			);
		} catch ( Graph_Exception $e ) {
			return 0;
		}
		$data = (array) ( $body['data'] ?? array() );
		if ( empty( $data['is_valid'] ) || (string) ( $data['app_id'] ?? '' ) !== $this->app_id ) {
			return 0;
		}
		return (int) ( $data['data_access_expires_at'] ?? 0 );
	}

	/**
	 * @throws Graph_Exception When Facebook answered without a token.
	 */
	private function remember( string $token ): string {
		if ( '' === $token ) {
			throw new Graph_Exception( __( 'Facebook did not return an access token.', 'soli-facebook-import' ) );
		}
		$this->secrets[] = $token;
		return $token;
	}

	public static function from_settings(): self {
		return new self( (string) Settings::get( 'page_id' ), (string) Settings::get( 'access_token' ), Settings::api_version() );
	}

	/**
	 * Swaps the System User token for the Page's own access token.
	 *
	 * Meta documents `GET /me/accounts` for System User tokens. It leaves out
	 * Pages the user reaches only through a Business portfolio, so the Page node
	 * is asked for its token next. When neither answers, the stored token may
	 * itself be a Page token and is used as entered. The Page token is not
	 * cached: Meta does not document its lifetime when it comes from a System User.
	 *
	 * @throws Graph_Exception When the stored token is rejected outright.
	 */
	public function use_page_token(): void {
		if ( ! $this->page_token_from_accounts() ) {
			$this->page_token_from_page();
		}
	}

	/**
	 * @throws Graph_Exception When the stored token is invalid.
	 */
	private function page_token_from_accounts(): bool {
		$url = $this->url( 'me/accounts', array( 'fields' => 'id,access_token', 'limit' => 100 ) );

		for ( $page = 0; $url && $page < self::MAX_PAGES; $page++ ) {
			try {
				$body = $this->get( $url );
			} catch ( Graph_Exception $e ) {
				// A Page token cannot list accounts; only an invalid token is fatal here.
				if ( in_array( $e->graph_code(), array( 102, 190 ), true ) ) {
					throw $e;
				}
				return false;
			}

			foreach ( (array) ( $body['data'] ?? array() ) as $account ) {
				if ( (string) ( $account['id'] ?? '' ) === $this->page_id && ! empty( $account['access_token'] ) ) {
					$this->token = (string) $account['access_token'];
					return true;
				}
			}

			$url = $this->next_url( $body );
		}

		return false;
	}

	/**
	 * Page access through a Business portfolio does not show in /me/accounts,
	 * but the Page node still hands out its token.
	 */
	private function page_token_from_page(): bool {
		try {
			$body = $this->get( $this->url( rawurlencode( $this->page_id ), array( 'fields' => 'access_token' ) ) );
		} catch ( Graph_Exception $e ) {
			return false;
		}

		if ( empty( $body['access_token'] ) ) {
			return false;
		}

		$this->token = (string) $body['access_token'];
		return true;
	}

	/**
	 * All posts created at or after $since, newest first.
	 *
	 * Follows `paging.next` until a page reaches past $since or there is no next
	 * page. Posts older than $since are dropped here as well, in case the API
	 * ignores the `since` parameter.
	 *
	 * @throws Graph_Exception When any page cannot be read.
	 */
	public function posts_since( int $since ): array {
		$args = array(
			'fields' => self::POST_FIELDS,
			'limit'  => self::PAGE_SIZE,
		);
		if ( $since > 0 ) {
			$args['since'] = $since;
		}

		$url   = $this->url( rawurlencode( $this->page_id ) . '/posts', $args );
		$posts = array();

		for ( $page = 0; $url && $page < self::MAX_PAGES; $page++ ) {
			$body    = $this->get( $url );
			$reached = false;

			foreach ( (array) ( $body['data'] ?? array() ) as $post ) {
				if ( ! is_array( $post ) || empty( $post['id'] ) ) {
					continue;
				}
				if ( $since > 0 && self::timestamp( $post ) < $since ) {
					$reached = true;
					continue;
				}
				$posts[] = $post;
			}

			$url = $reached ? '' : $this->next_url( $body );
		}

		return $posts;
	}

	/**
	 * The largest rendition of each photo, keyed by photo id.
	 *
	 * Post attachments only carry a medium-sized `media.image`; the photo node's
	 * `images` list has every rendition. Photos that cannot be read are left out,
	 * so the caller can fall back to the attachment's own image.
	 *
	 * @param string[] $photo_ids
	 * @return array<string, array{src: string, width: int, height: int}>
	 */
	public function largest_images( array $photo_ids ): array {
		$found = array();

		foreach ( array_chunk( array_values( array_unique( $photo_ids ) ), 50 ) as $chunk ) {
			try {
				$body = $this->get( $this->url( '', array( 'ids' => implode( ',', $chunk ), 'fields' => 'images' ) ) );
			} catch ( Graph_Exception $e ) {
				continue;
			}

			foreach ( $body as $id => $node ) {
				$best = null;
				foreach ( (array) ( $node['images'] ?? array() ) as $image ) {
					$area = (int) ( $image['width'] ?? 0 ) * (int) ( $image['height'] ?? 0 );
					if ( ! empty( $image['source'] ) && ( ! $best || $area > $best['width'] * $best['height'] ) ) {
						$best = array(
							'src'    => (string) $image['source'],
							'width'  => (int) $image['width'],
							'height' => (int) $image['height'],
						);
					}
				}
				if ( $best ) {
					$found[ (string) $id ] = $best;
				}
			}
		}

		return $found;
	}

	public static function timestamp( array $post ): int {
		$time = strtotime( (string) ( $post['created_time'] ?? '' ) );
		return $time ? $time : 0;
	}

	private function url( string $path, array $args ): string {
		$query = http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
		return 'https://' . self::HOST . '/' . rawurlencode( $this->version ) . '/' . $path . ( '' !== $query ? '?' . $query : '' );
	}

	/**
	 * Facebook puts the access token into `paging.next`; it is sent as a header instead.
	 */
	private function next_url( array $body ): string {
		$next = (string) ( $body['paging']['next'] ?? '' );
		if ( ! $this->is_graph_url( $next ) ) {
			return '';
		}
		// Not remove_query_arg(): it decodes and re-encodes the rest of the query, cursors included.
		return rtrim( preg_replace( '/(?<=[?&])access_token=[^&#]*(&|(?=#)|$)/', '', $next ), '?&' );
	}

	private function is_graph_url( string $url ): bool {
		return '' !== $url && 'https' === wp_parse_url( $url, PHP_URL_SCHEME ) && self::HOST === wp_parse_url( $url, PHP_URL_HOST );
	}

	/**
	 * The token travels in the Authorization header, never in the URL, so
	 * anything that logs outgoing URLs does not capture it.
	 *
	 * @throws Graph_Exception
	 */
	private function get( string $url, ?string $token = null ): array {
		return $this->request( 'GET', $url, $token ?? $this->token );
	}

	/**
	 * Form-encoded POST, for calls that carry the app secret.
	 *
	 * @throws Graph_Exception
	 */
	private function post( string $path, array $fields ): array {
		return $this->request( 'POST', $this->url( $path, array() ), '', $fields );
	}

	/**
	 * @throws Graph_Exception
	 */
	private function request( string $method, string $url, string $token, ?array $fields = null ): array {
		$args = array(
			'method'     => $method,
			'timeout'    => 30,
			'user-agent' => 'Soli Facebook Import/' . SOLI_FACEBOOK_IMPORT__PLUGIN_VERSION . '; ' . home_url(),
			'headers'    => array(),
		);
		if ( '' !== $token ) {
			$args['headers']['Authorization'] = 'Bearer ' . $token;
		}
		if ( null !== $fields ) {
			$args['body'] = $fields;
		}
		$response = wp_remote_request( $url, $args );

		if ( is_wp_error( $response ) ) {
			throw new Graph_Exception(
				$this->scrub(
					sprintf(
						/* translators: %s: error message from the HTTP layer */
						__( 'Could not reach Facebook: %s', 'soli-facebook-import' ),
						$response->get_error_message()
					)
				)
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( is_array( $body ) && isset( $body['error'] ) && is_array( $body['error'] ) ) {
			$e = Graph_Exception::from_graph_error( $body['error'], $status );
			throw new Graph_Exception( $this->scrub( $e->getMessage() ), $e->graph_code(), $e->graph_subcode() );
		}

		if ( 200 !== $status || ! is_array( $body ) ) {
			throw new Graph_Exception(
				sprintf(
					/* translators: %d: HTTP status code */
					__( 'Facebook returned an unexpected response (HTTP %d).', 'soli-facebook-import' ),
					$status
				)
			);
		}

		return $body;
	}

	/**
	 * Keeps the token out of anything that gets stored or shown.
	 */
	private function scrub( string $message ): string {
		foreach ( array_merge( array( $this->stored_token, $this->token ), $this->secrets ) as $token ) {
			if ( '' !== $token ) {
				$message = str_replace( $token, '[token]', $message );
			}
		}
		return $message;
	}
}
