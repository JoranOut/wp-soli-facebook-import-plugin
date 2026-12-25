<?php
/**
 * Picks the title of an imported post and the orchestras it is about. With a
 * Gemini API key it asks Gemini Flash, then Flash-Lite, in one call for both,
 * and falls back to the rules in Post_Builder::title() and
 * Orchestras::from_text() when neither answers. Gemini never blocks an import.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Title_Writer {

	const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

	/** Tried in this order. Override with the filter soli_fb_import_gemini_models. */
	const MODELS = array( 'gemini-3.8-flash', 'gemini-3.5-flash-lite' );

	const SOURCE_RULES = 'rules';

	const MAX_INPUT = 4000;

	/** maxLength is left out: Gemini ignores it, so clean() checks the length. */
	const SCHEMA = array(
		'type'                 => 'object',
		'properties'           => array(
			'title' => array(
				'type'        => 'string',
				'description' => 'The title, at most 70 characters.',
			),
		),
		'required'             => array( 'title' ),
		'additionalProperties' => false,
	);

	const PROMPT = 'You write the headline for a news post on the website of Muziekvereniging Soli, a music association in Driehuis, the Netherlands. The post is a copy of a post from the association\'s Facebook Page, given below. Write one headline in the language of the post (usually Dutch), at most 70 characters. '
		. 'Write it the way a marketer would: short, lively and positive, so people want to read on. Lead with the highlight or the feeling, with Soli, an orchestra or the audience as the subject. Never summarise the post in a flat, factual sentence. '
		. 'Wrong: Er waren dit weekend twee concerten. Right: Druk concertweekend voor Soli. '
		. 'Wrong: De Bigband speelde zaterdag in de Dorpskerk. Right: Bigband laat de Dorpskerk swingen. '
		. 'Wrong: Op 14 december is het kerstconcert. Right: Kerstconcert op 14 december: zet het in je agenda. '
		. 'Keep a name or date when it is the news, as for a concert that is coming up. Stay true to the post: no facts, numbers or superlatives it does not support. '
		. 'No emoji, no hashtags, no quotation marks (an apostrophe, as in Soli\'s, is fine), no exclamation marks, no full stop at the end, no clickbait questions or teasers.';

	const TITLE_REPLY = ' Reply with JSON: {"title": "..."}.';

	/** A per-minute limit asks to wait a few seconds; a daily limit asks for hours and ends the model's run. */
	const MAX_RETRY_DELAY = 30;

	/** Seconds one import may spend waiting for per-minute limits. */
	const MAX_TOTAL_WAIT = 90;

	private static int $waited = 0;

	/** Models that ran out of quota or were overloaded during this request; skipped for the rest of the run. */
	private static array $exhausted = array();

	const ORCHESTRA_PROMPT = ' Also say which orchestras or groups of the association the post is about, choosing only from this list: %s. Answer ["all"] when the post is about the whole association or every group, and ["none"] when no group in the list fits. Reply with JSON: {"title": "...", "orchestras": ["..."]}.';

	/**
	 * @return array{title: string, source: string, orchestras: int[]}
	 */
	public static function title( string $message, int $created ): array {
		$title      = '';
		$source     = self::SOURCE_RULES;
		$names      = null;
		$orchestras = Orchestras::all();

		$key = (string) Settings::get( 'gemini_api_key' );
		if ( '' !== $key && '' !== trim( $message ) ) {
			foreach ( self::models() as $model ) {
				if ( isset( self::$exhausted[ $model ] ) ) {
					continue;
				}
				$result = self::ask( $key, $model, $message, $orchestras );
				if ( is_wp_error( $result ) && self::wait_for_retry( $result ) ) {
					$result = self::ask( $key, $model, $message, $orchestras );
				}
				if ( is_wp_error( $result ) ) {
					if ( in_array( $result->get_error_code(), array( 'quota', 'unavailable' ), true ) ) {
						self::$exhausted[ $model ] = true;
					}
					Status::record_title_error( $model, $result->get_error_message() );
					continue;
				}
				$title  = $result['title'];
				$names  = $result['orchestras'];
				$source = $model;
				Status::record_title_success( $model );
				break;
			}
		}

		if ( '' === $title ) {
			$title = Post_Builder::title( $message, $created );
		}

		// The import runs as a user with unfiltered_html, so markup from the post or a filter would reach the title unescaped.
		$title = trim( wp_strip_all_tags( (string) apply_filters( 'soli_fb_import_title', $title, $message, $created, $source ) ) );
		if ( '' === $title ) {
			$title = Post_Builder::title( '', $created );
		}

		return array(
			'title'      => $title,
			'source'     => $source,
			'orchestras' => null === $names ? Orchestras::from_text( $message, $orchestras ) : Orchestras::from_names( $names, $orchestras ),
		);
	}

	public static function models(): array {
		$models = apply_filters( 'soli_fb_import_gemini_models', self::MODELS );
		return array_values( array_filter( array_map( 'strval', (array) $models ), fn( $model ) => (bool) preg_match( '/^[a-z0-9.\-]+$/', $model ) ) );
	}

	/**
	 * The title schema, plus an orchestras list limited to the known names
	 * when the site has orchestra categories.
	 *
	 * @param array<int, string> $orchestras
	 */
	private static function schema( array $orchestras ): array {
		$schema = self::SCHEMA;
		if ( $orchestras ) {
			$schema['properties']['orchestras'] = array(
				'type'        => 'array',
				'description' => 'The orchestras or groups the post is about.',
				'items'       => array(
					'type' => 'string',
					'enum' => array_merge( array_values( $orchestras ), array( Orchestras::ALL, Orchestras::NONE ) ),
				),
			);
			$schema['required'][] = 'orchestras';
		}
		return $schema;
	}

	/**
	 * @param array<int, string> $orchestras
	 */
	private static function prompt( array $orchestras ): string {
		return self::PROMPT . ( $orchestras ? sprintf( self::ORCHESTRA_PROMPT, implode( ', ', $orchestras ) ) : self::TITLE_REPLY );
	}

	/**
	 * @param array<int, string> $orchestras
	 * @return array{title: string, orchestras: string[]|null}|\WP_Error The cleaned title and the names
	 *         Gemini chose; null names when the site has no orchestras or the answer left them out.
	 */
	private static function ask( string $key, string $model, string $message, array $orchestras = array() ) {
		$body = array(
			'systemInstruction' => array( 'parts' => array( array( 'text' => self::prompt( $orchestras ) ) ) ),
			'contents'          => array(
				array(
					'role'  => 'user',
					'parts' => array( array( 'text' => mb_substr( trim( $message ), 0, self::MAX_INPUT ) ) ),
				),
			),
			'generationConfig'  => array(
				'responseMimeType'   => 'application/json',
				'responseJsonSchema' => self::schema( $orchestras ),
				// Room for the model's own thinking, which counts towards this limit.
				'maxOutputTokens'    => 1024,
			),
		);

		$response = wp_remote_post(
			sprintf( self::ENDPOINT, rawurlencode( $model ) ),
			array(
				'timeout' => 20,
				'headers' => array(
					'Content-Type'   => 'application/json',
					'x-goog-api-key' => $key,
				),
				'body'    => wp_json_encode( $body ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new \WP_Error( 'http', self::scrub( $response->get_error_message(), $key ) );
		}

		$status  = (int) wp_remote_retrieve_response_code( $response );
		$decoded = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$decoded = is_array( $decoded ) ? $decoded : array();

		if ( 200 !== $status ) {
			$detail = (string) ( $decoded['error']['message'] ?? '' );
			$text   = sprintf(
				/* translators: 1: HTTP status code, 2: message from Gemini */
				__( 'HTTP %1$d: %2$s', 'soli-facebook-import' ),
				$status,
				'' !== $detail ? $detail : __( 'no details', 'soli-facebook-import' )
			);
			$code = array( 429 => 'quota', 503 => 'unavailable' )[ $status ] ?? 'http';
			return new \WP_Error( $code, self::scrub( $text, $key ), array( 'retry_after' => self::retry_delay( $decoded ) ) );
		}

		$text = '';
		foreach ( $decoded['candidates'][0]['content']['parts'] ?? array() as $part ) {
			if ( empty( $part['thought'] ) && isset( $part['text'] ) ) {
				$text .= (string) $part['text'];
			}
		}

		$answer = json_decode( $text, true );
		$title  = is_array( $answer ) && is_string( $answer['title'] ?? null ) ? self::clean( $answer['title'] ) : '';
		if ( '' === $title ) {
			$reason = (string) ( $decoded['promptFeedback']['blockReason'] ?? $decoded['candidates'][0]['finishReason'] ?? '' );
			return new \WP_Error(
				'unusable',
				'' !== $reason
					/* translators: %s: reason code from Gemini, such as SAFETY */
					? sprintf( __( 'no usable title (%s)', 'soli-facebook-import' ), $reason )
					: __( 'no usable title', 'soli-facebook-import' )
			);
		}
		$names = null;
		if ( $orchestras && is_array( $answer['orchestras'] ?? null ) ) {
			$names = array_values( array_filter( $answer['orchestras'], 'is_string' ) );
		}
		return array(
			'title'      => $title,
			'orchestras' => $names,
		);
	}

	/**
	 * Sleeps through a per-minute limit when Gemini says the wait is short and
	 * this import has not waited too long yet.
	 */
	private static function wait_for_retry( \WP_Error $error ): bool {
		$delay = (float) ( $error->get_error_data()['retry_after'] ?? 0 );
		if ( 'quota' !== $error->get_error_code() || $delay <= 0 || $delay > self::MAX_RETRY_DELAY ) {
			return false;
		}
		$seconds = (int) ceil( $delay ) + 1;
		if ( self::$waited + $seconds > self::MAX_TOTAL_WAIT ) {
			return false;
		}
		self::$waited += $seconds;
		sleep( (int) apply_filters( 'soli_fb_import_gemini_retry_sleep', $seconds ) );
		return true;
	}

	/**
	 * Seconds Gemini asks to wait, from RetryInfo or from "Please retry in 8.6s." in the message.
	 */
	private static function retry_delay( array $decoded ): float {
		foreach ( (array) ( $decoded['error']['details'] ?? array() ) as $detail ) {
			if ( is_array( $detail ) && isset( $detail['retryDelay'] ) && preg_match( '/^(\d+(?:\.\d+)?)s$/', (string) $detail['retryDelay'], $match ) ) {
				return (float) $match[1];
			}
		}
		if ( preg_match( '/retry in (\d+(?:\.\d+)?)s/i', (string) ( $decoded['error']['message'] ?? '' ), $match ) ) {
			return (float) $match[1];
		}
		return 0.0;
	}

	/**
	 * One line of plain text, without quotes, Markdown or a closing full stop.
	 * Empty when the answer is not something that can be a title.
	 */
	public static function clean( string $text ): string {
		$lines = array_values( array_filter( array_map( 'trim', preg_split( '/\R/u', wp_strip_all_tags( $text ) ) ) ) );
		if ( 1 !== count( $lines ) ) {
			return '';
		}
		$title = preg_replace( '/^(title|titel)\s*:\s*/iu', '', $lines[0] );
		$title = trim( $title, " \t*_#\"'“”‘’«»" );
		$title = rtrim( $title, '.' );
		$title = trim( preg_replace( '/\s+/u', ' ', $title ) );

		$length = mb_strlen( $title );
		return ( $length >= 3 && $length <= 100 ) ? $title : '';
	}

	private static function scrub( string $message, string $key ): string {
		return '' !== $key ? str_replace( $key, '[key]', $message ) : $message;
	}
}
