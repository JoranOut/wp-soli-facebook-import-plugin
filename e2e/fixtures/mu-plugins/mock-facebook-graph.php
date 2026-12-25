<?php
/**
 * Plugin Name: Mock Facebook Graph API (e2e fixture)
 * Description: Answers Graph API and fbcdn requests locally, keyed by Page ID, and exposes test state over REST. Only mapped into the wp-env tests environment.
 *
 * Fixture pages (1008 is described further down):
 *   1001 text only            1002 one photo           1003 album of five photos
 *   1004 five posts over three pages                   1005 cursor (second run adds a newer and an older post)
 *   1006 video                1007 photo whose download always fails
 * The token "invalid-token" is rejected with Graph error 190 on every call.
 * The token "business-token" sees no Pages in /me/accounts (access through a
 * Business portfolio) but gets the Page token from /{page}?fields=access_token.
 * OAuth: app 123456 with secret SOLI_FB_E2E_SECRET. Code "good-code" gives
 * "short-user-token", which extends to "long-user-token"; that one lists the
 * fixture Pages in /me/accounts. Code "no-page-code" gives a user without Pages.
 * debug_token reports data access until the option soli_fb_e2e_data_access.
 * 1008 holds posts shaped like real Soli posts, for the title rules.
 * 1009 photos from a foreign host, over http, one above the size limit, and one good one.
 * 1010 a post whose first line carries HTML.
 * 1011 posts from the last days that change on Facebook: the option set through
 * /edit picks the version. Post 1 goes from one photo to two and then to only the
 * second, post 2 changes its text, post 3 is 40 days old and outside the update window.
 * Tokens must come in the Authorization header: a Graph URL carrying access_token
 * or client_secret gets error 100, and oauth/access_token only answers a POST.
 * The option soli_fb_e2e_constants (set through /constants) defines the
 * wp-config.php constants below, as wp-config.php would.
 * Gemini answers by API key: "gemini-key-good…" titles from every model,
 * "gemini-key-perminute…" gives Flash's first call a 429 that asks to retry in 1.2s,
 * "gemini-key-flashquota…" gives 429 on Flash, "gemini-key-rambling…" gives
 * Flash an answer that is not the requested JSON, "gemini-key-down…" fails on
 * every model. A title is "{Flash|Lite}: {first three words of the post}", in
 * JSON only when the request asks for application/json. When the schema offers
 * orchestras, the answer names those that appear in the post, adds Pietenband
 * for a post about Sinterklaas (which the text rules cannot infer), and says
 * "none" otherwise.
 * /orchestras creates the "orkesten" category with children, each with a
 * generated fallback image; /reset removes them.
 */

const SOLI_FB_E2E_REQUESTS = 'soli_fb_e2e_requests';
const SOLI_FB_E2E_MAILS    = 'soli_fb_e2e_mails';
const SOLI_FB_E2E_FLAG     = 'soli_fb_e2e_second_run';
const SOLI_FB_E2E_ACCESS   = 'soli_fb_e2e_data_access';
const SOLI_FB_E2E_APP      = '123456';
const SOLI_FB_E2E_SECRET   = '0123456789abcdef0123456789abcdef';
const SOLI_FB_E2E_GEMINI   = 'soli_fb_e2e_gemini';
const SOLI_FB_E2E_CALLS    = 'soli_fb_e2e_graph_calls';
const SOLI_FB_E2E_DOWNLOADS = 'soli_fb_e2e_downloads';
const SOLI_FB_E2E_CONSTANTS = 'soli_fb_e2e_constants';
const SOLI_FB_E2E_EDIT      = 'soli_fb_e2e_edit';
const SOLI_FB_E2E_NO_TEMPLATE = 'soli_fb_e2e_no_template';

// Stands in for wp-soli-gutenberg-theme's Aankondiging template, unless /template turned it off.
add_filter( 'theme_post_templates', function ( $templates ) {
	if ( ! get_option( SOLI_FB_E2E_NO_TEMPLATE ) ) {
		$templates['single-aankondiging'] = 'Aankondiging';
	}
	return $templates;
} );

foreach ( (array) get_option( SOLI_FB_E2E_CONSTANTS, array() ) as $soli_fb_e2e_name => $soli_fb_e2e_value ) {
	if ( str_starts_with( (string) $soli_fb_e2e_name, 'SOLI_FB_IMPORT_' ) && ! defined( $soli_fb_e2e_name ) ) {
		define( $soli_fb_e2e_name, (string) $soli_fb_e2e_value );
	}
}

function soli_fb_e2e_response( $body, $code = 200 ) {
	return array(
		'headers'  => array( 'content-type' => 'application/json' ),
		'body'     => is_string( $body ) ? $body : wp_json_encode( $body ),
		'response' => array( 'code' => $code, 'message' => 200 === $code ? 'OK' : 'Error' ),
		'cookies'  => array(),
		'filename' => null,
	);
}

function soli_fb_e2e_error( $code, $message, $http = 400 ) {
	return soli_fb_e2e_response( array( 'error' => array( 'message' => $message, 'type' => 'OAuthException', 'code' => $code, 'fbtrace_id' => 'E2E' ) ), $http );
}

function soli_fb_e2e_cdn( $photo_id, $size ) {
	return "https://scontent.fams1-1.fbcdn.net/v/t39.30808-6/{$photo_id}_{$size}_n.jpg?stp=dst-jpg_s720x720&_nc_cat=1&oh=00_E2E&oe=6750A1B2";
}

function soli_fb_e2e_photo( $photo_id, $caption = '' ) {
	return array(
		'type'        => 'photo',
		'description' => $caption,
		'media'       => array( 'image' => array( 'src' => soli_fb_e2e_cdn( $photo_id, 'small' ), 'width' => 320, 'height' => 240 ) ),
		'target'      => array( 'id' => $photo_id, 'url' => "https://www.facebook.com/photo/?fbid={$photo_id}" ),
	);
}

function soli_fb_e2e_post( $page, $n, $created, $message, $attachments = array() ) {
	$post = array(
		'id'            => "{$page}_{$n}",
		'created_time'  => $created,
		'permalink_url' => "https://www.facebook.com/{$page}/posts/{$n}",
	);
	if ( '' !== $message ) {
		$post['message'] = $message;
	}
	if ( $attachments ) {
		$post['attachments'] = array( 'data' => $attachments );
	}
	return $post;
}

/**
 * The Page's posts, newest first, split into pages of the given size.
 */
function soli_fb_e2e_posts( $page ) {
	switch ( $page ) {
		case '1001':
			return array( array( soli_fb_e2e_post( $page, 1, '2026-10-05T18:30:00+0000', "Zaterdag 12 oktober speelt het Harmonie orkest in de Dorpskerk. Kaarten via de website.\n\nMeer informatie: https://soli.nl/concert?id=12&ref=fb\nTot dan!" ) ) );
		case '1002':
			return array( array( soli_fb_e2e_post( $page, 1, '2026-10-06T09:00:00+0000', 'Nieuwe poster voor het najaarsconcert!', array( soli_fb_e2e_photo( 'ph1002a' ) ) ) ) );
		case '1003':
			$photos = array();
			foreach ( range( 1, 5 ) as $i ) {
				$photos[] = soli_fb_e2e_photo( "ph1003{$i}", "Foto {$i} van het concert" );
			}
			return array( array( soli_fb_e2e_post( $page, 1, '2026-10-07T20:00:00+0000', "Wat een avond! Foto's van het concert.", array( array( 'type' => 'album', 'description' => 'Concert', 'media' => $photos[0]['media'], 'target' => array( 'id' => 'album1003' ), 'subattachments' => array( 'data' => $photos ) ) ) ) ) );
		case '1004':
			return array(
				array( soli_fb_e2e_post( $page, 5, '2026-10-15T10:00:00+0000', 'Paging vijf' ), soli_fb_e2e_post( $page, 4, '2026-10-14T10:00:00+0000', 'Paging vier' ) ),
				array( soli_fb_e2e_post( $page, 3, '2026-10-13T10:00:00+0000', 'Paging drie' ), soli_fb_e2e_post( $page, 2, '2026-10-12T10:00:00+0000', 'Paging twee' ) ),
				array( soli_fb_e2e_post( $page, 1, '2026-10-11T10:00:00+0000', 'Paging een' ) ),
			);
		case '1005':
			$b = soli_fb_e2e_post( $page, 2, '2026-10-10T10:00:00+0000', 'Cursor B' );
			if ( ! get_option( SOLI_FB_E2E_FLAG ) ) {
				return array( array( $b ) );
			}
			return array( array( soli_fb_e2e_post( $page, 3, '2026-10-20T10:00:00+0000', 'Cursor C' ), $b, soli_fb_e2e_post( $page, 1, '2026-10-01T10:00:00+0000', 'Cursor A' ) ) );
		case '1006':
			return array( array( soli_fb_e2e_post( $page, 1, '2026-10-08T12:00:00+0000', 'Bekijk de video van de taptoe', array( array( 'type' => 'video_inline', 'media' => array( 'image' => array( 'src' => soli_fb_e2e_cdn( 'vid1006', 'small' ) ), 'source' => 'https://video.fams1-1.fbcdn.net/v/video1006.mp4' ), 'target' => array( 'id' => 'vid1006' ) ) ) ) ) );
		case '1008':
			return array(
				array(
					soli_fb_e2e_post( $page, 4, '2026-11-04T10:00:00+0000', "MUZIEK OP SCHOOT\nBij voldoende deelname start op vrijdag 11 december een nieuwe serie lessen." ),
					soli_fb_e2e_post( $page, 3, '2026-11-03T10:00:00+0000', 'Trots op ons twirlteam! #Sinterklaas #intocht' ),
					soli_fb_e2e_post( $page, 2, '2026-11-02T10:00:00+0000', "📅 Zondag 15 november: Bigband Festival in De Volharding 🎺\n📍 Haarlem" ),
					soli_fb_e2e_post( $page, 1, '2026-11-01T10:00:00+0000', 'Vandaag liet de  Pietenband,  aangevuld met twirlpietjes,  weer goed van zich horen tijdens de intocht van Sinterklaas in IJmuiden.' ),
				),
			);
		case '1009':
			$foreign          = soli_fb_e2e_photo( '' );
			$foreign['media'] = array( 'image' => array( 'src' => 'https://images.example.org/v/1009_foreign_n.jpg', 'width' => 320, 'height' => 240 ) );
			unset( $foreign['target'] );
			$plain          = soli_fb_e2e_photo( '' );
			$plain['media'] = array( 'image' => array( 'src' => 'http://scontent.fams1-1.fbcdn.net/v/1009_plain_n.jpg', 'width' => 320, 'height' => 240 ) );
			unset( $plain['target'] );
			$photos = array( soli_fb_e2e_photo( 'ph1009ok' ), $foreign, $plain, soli_fb_e2e_photo( 'huge1009' ) );
			return array( array( soli_fb_e2e_post( $page, 1, '2026-10-09T12:00:00+0000', 'Vier foto\'s', array( array( 'type' => 'album', 'description' => 'Album', 'media' => $photos[0]['media'], 'target' => array( 'id' => 'album1009' ), 'subattachments' => array( 'data' => $photos ) ) ) ) ) );
		case '1010':
			return array( array( soli_fb_e2e_post( $page, 1, '2026-10-10T12:00:00+0000', "<img src=x onerror=alert(document.domain)>Open repetitie <b>vrijdag</b> in de Dorpskerk\n\nIedereen is welkom." ) ) );
		case '1007':
			return array( array( soli_fb_e2e_post( $page, 1, '2026-10-09T12:00:00+0000', 'Kapotte foto', array( soli_fb_e2e_photo( 'broken1007' ) ) ) ) );
		case '1011':
			$version = (int) get_option( SOLI_FB_E2E_EDIT, 0 );
			$ago     = fn( $days ) => gmdate( 'Y-m-d\TH:i:sO', ( intdiv( time(), DAY_IN_SECONDS ) - $days ) * DAY_IN_SECONDS + 12 * HOUR_IN_SECONDS );
			$a       = soli_fb_e2e_photo( 'ph1011a', 'Foto A' );
			$b       = soli_fb_e2e_photo( 'ph1011b', 'Foto B' );
			$album   = fn( $photos ) => array( array( 'type' => 'album', 'description' => 'Album', 'media' => $photos[0]['media'], 'target' => array( 'id' => 'album1011' ), 'subattachments' => array( 'data' => $photos ) ) );
			$first   = array(
				array( 'Eerste versie van het bericht', array( $a ) ),
				array( 'Tweede versie, nu met twee foto\'s', $album( array( $a, $b ) ) ),
				array( 'Derde versie, alleen foto B', array( $b ) ),
				array( 'Vierde versie, zonder foto', array() ),
				array( 'Vijfde versie, nog steeds zonder foto', array() ),
			)[ min( $version, 4 ) ];
			return array(
				array(
					soli_fb_e2e_post( $page, 2, $ago( 2 ), $version ? 'Tekst op Facebook aangepast' : 'Tekst die nog verandert' ),
					soli_fb_e2e_post( $page, 1, $ago( 3 ), $first[0], $first[1] ),
					soli_fb_e2e_post( $page, 3, $ago( 40 ), $version ? 'Oud bericht, aangepast' : 'Oud bericht' ),
				),
			);
	}
	return null;
}

function soli_fb_e2e_jpeg( $width, $height, $seed ) {
	$image = imagecreatetruecolor( $width, $height );
	$hash  = crc32( $seed );
	imagefill( $image, 0, 0, imagecolorallocate( $image, $hash & 0xff, ( $hash >> 8 ) & 0xff, ( $hash >> 16 ) & 0xff ) );
	ob_start();
	imagejpeg( $image, null, 80 );
	imagedestroy( $image );
	return ob_get_clean();
}

function soli_fb_e2e_gemini( $url, $args ) {
	$model = preg_match( '#/models/([^/:]+):generateContent$#', (string) wp_parse_url( $url, PHP_URL_PATH ), $m ) ? $m[1] : '';
	$key   = (string) ( $args['headers']['x-goog-api-key'] ?? '' );
	$body  = json_decode( (string) $args['body'], true );
	$text  = (string) ( $body['contents'][0]['parts'][0]['text'] ?? '' );

	$calls   = get_option( SOLI_FB_E2E_GEMINI, array() );
	$calls[] = array(
		'url'    => $url,
		'model'  => $model,
		'key'    => $key,
		'method' => $args['method'] ?? '',
		'prompt' => (string) ( $body['systemInstruction']['parts'][0]['text'] ?? '' ),
		'text'   => $text,
		'body'   => (string) $args['body'],
		'config' => $body['generationConfig'] ?? null,
	);
	update_option( SOLI_FB_E2E_GEMINI, $calls, false );

	$flash = ! str_contains( $model, 'lite' );
	$error = function ( $http, $status, $message, $retry = null ) {
		$details = null === $retry ? array() : array( array( '@type' => 'type.googleapis.com/google.rpc.RetryInfo', 'retryDelay' => $retry ) );
		return soli_fb_e2e_response( array( 'error' => array( 'code' => $http, 'message' => $message, 'status' => $status, 'details' => $details ) ), $http );
	};
	if ( ! str_starts_with( $key, 'gemini-key-' ) ) {
		return $error( 400, 'INVALID_ARGUMENT', 'API key not valid. Please pass a valid API key.' );
	}
	if ( str_starts_with( $key, 'gemini-key-down' ) ) {
		return $flash ? $error( 503, 'UNAVAILABLE', 'The model is overloaded.' ) : $error( 429, 'RESOURCE_EXHAUSTED', 'Quota exceeded for metric generate_content_free_tier_requests.' );
	}
	if ( $flash && str_starts_with( $key, 'gemini-key-flashquota' ) ) {
		return $error( 429, 'RESOURCE_EXHAUSTED', 'Quota exceeded for metric generate_content_free_tier_requests, limit: 20 per day.', '43200s' );
	}
	if ( $flash && str_starts_with( $key, 'gemini-key-perminute' ) && 1 === count( array_filter( $calls, fn( $call ) => $call['model'] === $model ) ) ) {
		return $error( 429, 'RESOURCE_EXHAUSTED', 'Quota exceeded for metric generate_content_free_tier_requests, limit: 5 per minute. Please retry in 1.2s.' );
	}

	$words  = implode( ' ', array_slice( preg_split( '/\s+/u', trim( $text ) ), 0, 3 ) );
	$answer = ( $flash ? 'Flash' : 'Lite' ) . ': ' . $words;
	if ( 'application/json' !== ( $body['generationConfig']['responseMimeType'] ?? '' ) ) {
		$answer = $answer . '.';
	} elseif ( $flash && str_starts_with( $key, 'gemini-key-rambling' ) ) {
		$answer = "Hier zijn drie titels:\n```json\n{\"titles\": [\"Een\", \"Twee\"]}\n```";
	} else {
		$reply = array( 'title' => '"' . $answer . '."' );
		$enum  = $body['generationConfig']['responseJsonSchema']['properties']['orchestras']['items']['enum'] ?? null;
		if ( is_array( $enum ) ) {
			$named = array_values( array_filter( $enum, fn( $name ) => ! in_array( $name, array( 'all', 'none' ), true ) && false !== mb_stripos( $text, $name ) ) );
			if ( false !== mb_stripos( $text, 'sinterklaas' ) && in_array( 'Pietenband', $enum, true ) ) {
				$named[] = 'Pietenband';
			}
			$reply['orchestras'] = $named ? array_values( array_unique( $named ) ) : array( 'none' );
		}
		$answer = wp_json_encode( $reply, JSON_UNESCAPED_UNICODE );
	}

	return soli_fb_e2e_response(
		array(
			'candidates' => array(
				array(
					'content'      => array(
						'role'  => 'model',
						'parts' => array(
							array( 'text' => 'Thinking about a title.', 'thought' => true ),
							array( 'text' => $answer ),
						),
					),
					'finishReason' => 'STOP',
				),
			),
		)
	);
}

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	$host = wp_parse_url( $url, PHP_URL_HOST );

	// Any image host, so a download the plugin should have refused still succeeds here.
	if ( $host && ( str_ends_with( $host, 'fbcdn.net' ) || 'images.example.org' === $host ) ) {
		$downloads   = get_option( SOLI_FB_E2E_DOWNLOADS, array() );
		$downloads[] = $url;
		update_option( SOLI_FB_E2E_DOWNLOADS, $downloads, false );
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( str_contains( $path, 'broken' ) ) {
			return soli_fb_e2e_response( 'Forbidden', 403 );
		}
		$large = str_contains( $path, '_large_' );
		$jpeg  = soli_fb_e2e_jpeg( $large ? 1600 : 320, $large ? 1200 : 240, $path );
		if ( str_contains( $path, 'huge' ) ) {
			// A valid JPEG padded past the plugin's 25 MB limit.
			$jpeg .= str_repeat( "\0", 26 * MB_IN_BYTES );
		}
		if ( ! empty( $args['stream'] ) && ! empty( $args['filename'] ) ) {
			file_put_contents( $args['filename'], $jpeg ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			$response             = soli_fb_e2e_response( '' );
			$response['filename'] = $args['filename'];
			$response['headers']  = array( 'content-type' => 'image/jpeg' );
			return $response;
		}
		return soli_fb_e2e_response( $jpeg );
	}

	if ( 'generativelanguage.googleapis.com' === $host ) {
		return soli_fb_e2e_gemini( $url, $args );
	}

	if ( 'graph.facebook.com' !== $host ) {
		return $pre;
	}

	$log   = get_option( SOLI_FB_E2E_REQUESTS, array() );
	$log[] = $url;
	update_option( SOLI_FB_E2E_REQUESTS, $log, false );

	parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
	$method  = strtoupper( (string) ( $args['method'] ?? 'GET' ) );
	$headers = array_change_key_case( (array) ( $args['headers'] ?? array() ) );
	$auth    = (string) ( $headers['authorization'] ?? '' );
	$token   = str_starts_with( $auth, 'Bearer ' ) ? substr( $auth, 7 ) : '';
	$form    = is_array( $args['body'] ?? null ) ? $args['body'] : array();
	$path    = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
	$parts   = explode( '/', $path ); // [ version, ...edge ]

	$edge = implode( '/', array_slice( $parts, 1 ) );

	$calls   = get_option( SOLI_FB_E2E_CALLS, array() );
	$calls[] = array( 'method' => $method, 'url' => $url, 'auth' => $auth, 'form' => array_keys( $form ) );
	update_option( SOLI_FB_E2E_CALLS, $calls, false );

	if ( isset( $query['access_token'] ) || isset( $query['client_secret'] ) ) {
		return soli_fb_e2e_error( 100, 'e2e mock: a token or secret was sent in the URL.', 400 );
	}

	if ( 'oauth/access_token' === $edge ) {
		if ( 'POST' !== $method ) {
			return soli_fb_e2e_error( 100, 'e2e mock: oauth/access_token expects a POST.', 400 );
		}
		$query = $form;
		if ( SOLI_FB_E2E_APP !== ( $query['client_id'] ?? '' ) || SOLI_FB_E2E_SECRET !== ( $query['client_secret'] ?? '' ) ) {
			return soli_fb_e2e_error( 1, 'Error validating client secret.', 400 );
		}
		if ( 'fb_exchange_token' === ( $query['grant_type'] ?? '' ) ) {
			$long = array( 'short-user-token' => 'long-user-token', 'short-nopage-token' => 'long-nopage-token' );
			return isset( $long[ $query['fb_exchange_token'] ?? '' ] )
				? soli_fb_e2e_response( array( 'access_token' => $long[ $query['fb_exchange_token'] ], 'token_type' => 'bearer', 'expires_in' => 5183944 ) )
				: soli_fb_e2e_error( 190, 'Invalid OAuth access token.', 400 );
		}
		if ( admin_url( 'admin-post.php?action=soli_fb_import_oauth' ) !== ( $query['redirect_uri'] ?? '' ) ) {
			return soli_fb_e2e_error( 100, 'Can\'t load URL: The domain of this URL isn\'t included in the app\'s domains.', 400 );
		}
		$short = array( 'good-code' => 'short-user-token', 'no-page-code' => 'short-nopage-token' );
		return isset( $short[ $query['code'] ?? '' ] )
			? soli_fb_e2e_response( array( 'access_token' => $short[ $query['code'] ], 'token_type' => 'bearer', 'expires_in' => 5183 ) )
			: soli_fb_e2e_error( 100, 'Invalid verification code format.', 400 );
	}

	if ( 'debug_token' === $edge ) {
		if ( SOLI_FB_E2E_APP . '|' . SOLI_FB_E2E_SECRET !== $token ) {
			return soli_fb_e2e_error( 190, 'Invalid OAuth access token signature.', 400 );
		}
		$input = (string) ( $query['input_token'] ?? '' );
		return soli_fb_e2e_response(
			array(
				'data' => array(
					'app_id'                 => SOLI_FB_E2E_APP,
					'type'                   => str_starts_with( $input, 'page-token-' ) ? 'PAGE' : 'USER',
					'is_valid'               => 'invalid-token' !== $input,
					'expires_at'             => 0,
					'data_access_expires_at' => (int) get_option( SOLI_FB_E2E_ACCESS, time() + 90 * DAY_IN_SECONDS ),
				),
			)
		);
	}

	if ( 'long-nopage-token' === $token && 'me/accounts' === $edge ) {
		return soli_fb_e2e_response( array( 'data' => array() ) );
	}

	if ( 'invalid-token' === $token || str_starts_with( $token, 'page-token-invalid' ) ) {
		return soli_fb_e2e_error( 190, 'Error validating access token: Session has expired.', 400 );
	}

	if ( 'me/accounts' === $edge ) {
		// A Page token's "me" is the Page, which has no accounts edge.
		if ( str_starts_with( $token, 'page-token-' ) ) {
			return soli_fb_e2e_error( 100, '(#100) Tried accessing nonexisting field (accounts) on node type (Page)', 400 );
		}
		if ( 'business-token' === $token ) {
			return soli_fb_e2e_response( array( 'data' => array() ) );
		}
		$data = array();
		foreach ( array( '1001', '1002', '1003', '1004', '1005', '1006', '1007', '1008', '1009', '1010', '1011' ) as $id ) {
			$data[] = array( 'id' => $id, 'access_token' => "page-token-{$id}" );
		}
		return soli_fb_e2e_response( array( 'data' => $data ) );
	}

	// Photo nodes: /{version}/?ids=a,b&fields=images
	if ( 1 === count( $parts ) && ! empty( $query['ids'] ) ) {
		$body = array();
		foreach ( explode( ',', $query['ids'] ) as $id ) {
			$body[ $id ] = array(
				'id'     => $id,
				'images' => array(
					array( 'height' => 240, 'width' => 320, 'source' => soli_fb_e2e_cdn( $id, 'small' ) ),
					array( 'height' => 1200, 'width' => 1600, 'source' => soli_fb_e2e_cdn( $id, 'large' ) ),
				),
			);
		}
		return soli_fb_e2e_response( $body );
	}

	if ( 2 === count( $parts ) && 'access_token' === ( $query['fields'] ?? '' ) && 'business-token' === $token ) {
		if ( null === soli_fb_e2e_posts( $parts[1] ) ) {
			return soli_fb_e2e_error( 100, "Object with ID '{$parts[1]}' does not exist.", 400 );
		}
		return soli_fb_e2e_response( array( 'id' => $parts[1], 'access_token' => "page-token-{$parts[1]}" ) );
	}

	if ( 3 === count( $parts ) && 'posts' === $parts[2] ) {
		$page = $parts[1];
		$pages = soli_fb_e2e_posts( $page );
		if ( null === $pages ) {
			return soli_fb_e2e_error( 100, "Object with ID '{$page}' does not exist.", 400 );
		}
		if ( "page-token-{$page}" !== $token ) {
			return soli_fb_e2e_error( 10, 'This endpoint requires the Page access token.', 403 );
		}
		$index = isset( $query['after'] ) ? (int) substr( $query['after'], strlen( 'cursor' ) ) : 0;
		$body  = array( 'data' => $pages[ $index ] ?? array() );
		if ( isset( $pages[ $index + 1 ] ) ) {
			$next                 = $query;
			$next['after']        = 'cursor' . ( $index + 1 );
			// Facebook puts the token into the next link.
			$next['access_token'] = $token;
			$body['paging']       = array(
				'cursors' => array( 'after' => $next['after'] ),
				'next'    => 'https://graph.facebook.com/' . $parts[0] . '/' . $page . '/posts?' . http_build_query( $next ),
			);
		}
		return soli_fb_e2e_response( $body );
	}

	return soli_fb_e2e_error( 100, 'Unknown path in e2e mock: ' . $path, 400 );
}, 10, 3 );

add_action( 'transition_post_status', function ( $new, $old, $post ) {
	if ( 'publish' === $new && 'publish' !== $old && get_post_meta( $post->ID, '_soli_fb_post_id', true ) ) {
		update_post_meta( $post->ID, '_soli_fb_e2e_thumb_at_publish', get_post_thumbnail_id( $post->ID ) ? 'yes' : 'no' );
	}
}, 10, 3 );

// Capture mail instead of sending it; wp-env has no mail server.
add_filter( 'pre_wp_mail', function ( $return, $atts ) {
	$mails   = get_option( SOLI_FB_E2E_MAILS, array() );
	$mails[] = array( 'to' => $atts['to'], 'subject' => $atts['subject'], 'message' => $atts['message'] );
	update_option( SOLI_FB_E2E_MAILS, $mails, false );
	return true;
}, 10, 2 );

function soli_fb_e2e_imported_posts() {
	$ids = get_posts(
		array(
			'post_type'      => 'post',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'orderby'        => 'date',
			'order'          => 'ASC',
			'meta_key'       => '_soli_fb_post_id',
		)
	);
	return array_map(
		function ( $id ) {
			$post     = get_post( $id );
			$featured = (int) get_post_thumbnail_id( $id );
			$meta     = $featured ? wp_get_attachment_metadata( $featured ) : array();
			return array(
				'id'             => $id,
				'title'          => $post->post_title,
				'status'         => $post->post_status,
				'date_gmt'       => $post->post_date_gmt,
				'author'         => (int) $post->post_author,
				'categories'     => wp_get_post_categories( $id ),
				'content'        => $post->post_content,
				'featured'       => $featured,
				// What Jetpack Social's filter answers for this post, and whether the
				// featured image was already set when the post was published.
				'social_share'   => apply_filters( 'wpas_submit_post?', true, $id, 'facebook', '' ),
				'thumb_at_publish' => get_post_meta( $id, '_soli_fb_e2e_thumb_at_publish', true ),
				'featured_width' => (int) ( $meta['width'] ?? 0 ),
				'attached'       => get_posts( array( 'post_type' => 'attachment', 'post_parent' => $id, 'fields' => 'ids', 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) ),
				'fb_id'          => get_post_meta( $id, '_soli_fb_post_id', true ),
				'title_source'   => get_post_meta( $id, '_soli_fb_title_source', true ),
				'template'       => get_post_meta( $id, '_wp_page_template', true ),
				'category_names' => wp_get_post_categories( $id, array( 'fields' => 'names' ) ),
				'permalink'      => get_post_meta( $id, '_soli_fb_permalink', true ),
				'created_time'   => get_post_meta( $id, '_soli_fb_created_time', true ),
				'missing_images' => (int) get_post_meta( $id, '_soli_fb_missing_images', true ),
				'modified_gmt'   => $post->post_modified_gmt,
				'preview'        => get_preview_post_link( $id ),
				'link'           => get_permalink( $id ),
			);
		},
		$ids
	);
}

add_action( 'rest_api_init', function () {
	$admin = function () {
		return current_user_can( 'manage_options' );
	};

	register_rest_route( 'soli-fb-e2e/v1', '/state', array(
		'methods'             => 'GET',
		'permission_callback' => $admin,
		'callback'            => function () {
			$event = wp_get_scheduled_event( 'soli_fb_import_run' );
			return array(
				'requests' => get_option( SOLI_FB_E2E_REQUESTS, array() ),
				'gemini'   => get_option( SOLI_FB_E2E_GEMINI, array() ),
				'calls'    => get_option( SOLI_FB_E2E_CALLS, array() ),
				'downloads' => get_option( SOLI_FB_E2E_DOWNLOADS, array() ),
				'mails'    => get_option( SOLI_FB_E2E_MAILS, array() ),
				'posts'    => soli_fb_e2e_imported_posts(),
				'media_count' => count( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_soli_fb_media_key' ) ) ),
				'schedule' => $event ? $event->schedule : null,
				'settings' => get_option( 'soli_fb_import_settings' ),
				'status'   => get_option( 'soli_fb_import_status' ),
			);
		},
	) );

	register_rest_route( 'soli-fb-e2e/v1', '/reset', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function () {
			$media = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_soli_fb_media_key' ) );
			foreach ( $media as $id ) {
				wp_delete_attachment( $id, true );
			}
			$posts = get_posts( array( 'post_type' => 'post', 'post_status' => array_merge( array_keys( get_post_stati() ), array( 'trash' ) ), 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_soli_fb_post_id' ) );
			foreach ( $posts as $id ) {
				wp_delete_post( $id, true );
			}
			foreach ( array( 'soli_fb_import_settings', 'soli_fb_import_status', 'soli_fb_import_lock', SOLI_FB_E2E_REQUESTS, SOLI_FB_E2E_MAILS, SOLI_FB_E2E_FLAG, SOLI_FB_E2E_ACCESS, SOLI_FB_E2E_GEMINI, SOLI_FB_E2E_CALLS, SOLI_FB_E2E_DOWNLOADS, SOLI_FB_E2E_CONSTANTS, SOLI_FB_E2E_EDIT, SOLI_FB_E2E_NO_TEMPLATE ) as $option ) {
				delete_option( $option );
			}
			soli_fb_e2e_remove_orchestras();
			wp_clear_scheduled_hook( 'soli_fb_import_run' );
			return array( 'deleted_posts' => count( $posts ), 'deleted_media' => count( $media ) );
		},
	) );

	register_rest_route( 'soli-fb-e2e/v1', '/data-access', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $request ) {
			update_option( SOLI_FB_E2E_ACCESS, (int) $request['expires'], false );
			// Make the next import run ask Facebook again.
			$status = get_option( 'soli_fb_import_status', array() );
			$status['data_access_checked'] = 0;
			update_option( 'soli_fb_import_status', $status, false );
			return true;
		},
	) );

	// Creates or resets a test user with the given role; "grant" gives it the
	// capability directly, the way a role or access plugin would.
	register_rest_route( 'soli-fb-e2e/v1', '/user', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $request ) {
			$login = sanitize_user( (string) $request['login'] );
			$user  = get_user_by( 'login', $login );
			$id    = $user ? $user->ID : wp_create_user( $login, 'password', $login . '@example.org' );
			$user  = new WP_User( $id );
			$user->set_role( (string) $request['role'] );
			$user->remove_cap( 'soli_fb_import_manage' );
			if ( ! empty( $request['grant'] ) ) {
				$user->add_cap( 'soli_fb_import_manage' );
			}
			return array( 'id' => $id, 'email' => $user->user_email );
		},
	) );

	// Values for the wp-config.php constants, defined from the next request on.
	register_rest_route( 'soli-fb-e2e/v1', '/constants', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $request ) {
			update_option( SOLI_FB_E2E_CONSTANTS, (array) $request['constants'], false );
			return true;
		},
	) );

	// The "orkesten" category with the given children; `images` names those with an enabled fallback image.
	register_rest_route( 'soli-fb-e2e/v1', '/orchestras', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $request ) {
			return soli_fb_e2e_create_orchestras( (array) $request['names'], (array) $request['images'] );
		},
	) );

	// Whether the active theme offers the Aankondiging template.
	register_rest_route( 'soli-fb-e2e/v1', '/template', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $request ) {
			update_option( SOLI_FB_E2E_NO_TEMPLATE, $request['offered'] ? 0 : 1, false );
			return true;
		},
	) );

	// The version of the Page 1011 posts that Facebook returns from now on.
	register_rest_route( 'soli-fb-e2e/v1', '/edit', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function ( WP_REST_Request $request ) {
			update_option( SOLI_FB_E2E_EDIT, (int) $request['version'], false );
			return true;
		},
	) );

	register_rest_route( 'soli-fb-e2e/v1', '/second-run', array(
		'methods'             => 'POST',
		'permission_callback' => $admin,
		'callback'            => function () {
			update_option( SOLI_FB_E2E_FLAG, 1, false );
			return true;
		},
	) );
} );

function soli_fb_e2e_create_orchestras( array $names, array $with_image ) {
	require_once ABSPATH . 'wp-admin/includes/image.php';
	soli_fb_e2e_remove_orchestras();
	$parent = wp_insert_term( 'Orkesten', 'category', array( 'slug' => 'orkesten' ) );
	$result = array();
	foreach ( $names as $name ) {
		$term = wp_insert_term( (string) $name, 'category', array( 'parent' => $parent['term_id'] ) );
		$id   = (int) $term['term_id'];
		$image = 0;
		if ( in_array( $name, $with_image, true ) ) {
			$upload = wp_upload_bits( 'orkest-' . sanitize_title( $name ) . '.jpg', null, soli_fb_e2e_jpeg( 400, 300, (string) $name ) );
			$image  = wp_insert_attachment( array( 'post_mime_type' => 'image/jpeg', 'post_title' => (string) $name, 'post_status' => 'inherit' ), $upload['file'] );
			wp_update_attachment_metadata( $image, wp_generate_attachment_metadata( $image, $upload['file'] ) );
			update_post_meta( $image, '_soli_fb_e2e_orchestra', 1 );
			update_term_meta( $id, 'soli_featured_image_enabled', 1 );
			update_term_meta( $id, 'soli_featured_image_id', $image );
		}
		$result[ (string) $name ] = array( 'id' => $id, 'image' => (int) $image );
	}
	return $result;
}

function soli_fb_e2e_remove_orchestras() {
	foreach ( get_posts( array( 'post_type' => 'attachment', 'post_status' => 'any', 'posts_per_page' => -1, 'fields' => 'ids', 'meta_key' => '_soli_fb_e2e_orchestra' ) ) as $id ) {
		wp_delete_attachment( $id, true );
	}
	$parent = get_term_by( 'slug', 'orkesten', 'category' );
	if ( $parent ) {
		foreach ( get_term_children( $parent->term_id, 'category' ) as $child ) {
			wp_delete_term( $child, 'category' );
		}
		wp_delete_term( $parent->term_id, 'category' );
	}
}
