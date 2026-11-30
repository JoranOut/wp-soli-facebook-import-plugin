<?php
/**
 * A failed Graph API call, with Meta's error code translated into a message an
 * editor can act on.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Graph_Exception extends \RuntimeException {

	public function __construct( string $message, private int $graph_code = 0, private int $graph_subcode = 0 ) {
		parent::__construct( $message );
	}

	public function graph_code(): int {
		return $this->graph_code;
	}

	public function graph_subcode(): int {
		return $this->graph_subcode;
	}

	/**
	 * Builds the exception from the `error` object of a Graph API response.
	 */
	public static function from_graph_error( array $error, int $http_status ): self {
		$code    = (int) ( $error['code'] ?? 0 );
		$subcode = (int) ( $error['error_subcode'] ?? 0 );
		$detail  = sanitize_text_field( (string) ( $error['message'] ?? '' ) );

		// Codes from https://developers.facebook.com/docs/graph-api/guides/error-handling.
		if ( 190 === $code && 492 === $subcode ) {
			$hint = __( 'The System User behind the access token has no suitable role on this Page. Assign the Page to the System User in Meta Business Manager.', 'soli-facebook-import' );
		} elseif ( 190 === $code || 102 === $code ) {
			$hint = __( 'The access token is invalid or has expired. Generate a new System User token in Meta Business Manager and save it on the settings page.', 'soli-facebook-import' );
		} elseif ( 3 === $code || 10 === $code || ( $code >= 200 && $code <= 299 ) ) {
			$hint = __( 'The access token lacks a required permission or has no access to this Page. Check the permissions of the System User token and its access to the Page.', 'soli-facebook-import' );
		} elseif ( in_array( $code, array( 4, 17, 32, 613, 80001 ), true ) ) {
			$hint = __( 'Facebook is rate limiting requests. The import tries again on its next run.', 'soli-facebook-import' );
		} elseif ( in_array( $code, array( 1, 2, 341, 368 ), true ) ) {
			$hint = __( 'Facebook reported a temporary problem. The import tries again on its next run.', 'soli-facebook-import' );
		} elseif ( 100 === $code ) {
			$hint = __( 'Facebook rejected the request. Check the Page ID and the Graph API version.', 'soli-facebook-import' );
		} else {
			$hint = __( 'The Graph API returned an error.', 'soli-facebook-import' );
		}

		$message = sprintf(
			/* translators: 1: explanation, 2: Graph API error code, 3: HTTP status, 4: Meta's own error message */
			__( '%1$s (Graph API error %2$s, HTTP %3$d: %4$s)', 'soli-facebook-import' ),
			$hint,
			$subcode ? $code . '/' . $subcode : (string) $code,
			$http_status,
			$detail
		);

		return new self( $message, $code, $subcode );
	}
}
