<?php
/**
 * The plugin's settings, stored in one option. The access token, the app
 * secret and the Gemini API key are never sent back to the browser in full,
 * and a wp-config.php constant keeps each of them out of the database.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Settings {

	const OPTION = 'soli_fb_import_settings';

	const INTERVALS = array( 'soli_fb_import_15min', 'hourly', 'twicedaily', 'daily' );

	const DEFAULTS = array(
		'page_id'        => '',
		'access_token'   => '',
		'api_version'    => '',
		'interval'       => 'hourly',
		'author_id'      => 0,
		'category_id'    => 0,
		'since_date'     => '',
		'app_id'         => '',
		'app_secret'     => '',
		'config_id'      => '',
		'post_status'    => 'draft',
		'gemini_api_key' => '',
	);

	const POST_STATUSES = array( 'draft', 'publish' );

	/** Secrets that a wp-config.php constant of this name overrides. */
	const CONSTANTS = array(
		'access_token'   => 'SOLI_FB_IMPORT_ACCESS_TOKEN',
		'app_secret'     => 'SOLI_FB_IMPORT_APP_SECRET',
		'gemini_api_key' => 'SOLI_FB_IMPORT_GEMINI_API_KEY',
	);

	public static function all(): array {
		$stored   = get_option( self::OPTION, array() );
		$settings = array_merge( self::DEFAULTS, is_array( $stored ) ? $stored : array() );
		foreach ( array_keys( self::CONSTANTS ) as $key ) {
			if ( self::from_constant( $key ) ) {
				$settings[ $key ] = (string) constant( self::CONSTANTS[ $key ] );
			}
		}
		return $settings;
	}

	public static function from_constant( string $key ): bool {
		return isset( self::CONSTANTS[ $key ] ) && defined( self::CONSTANTS[ $key ] ) && '' !== (string) constant( self::CONSTANTS[ $key ] );
	}

	public static function constant_name( string $key ): string {
		return self::CONSTANTS[ $key ] ?? '';
	}

	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	public static function is_configured(): bool {
		$settings = self::all();
		return '' !== $settings['page_id'] && '' !== $settings['access_token'];
	}

	public static function api_version(): string {
		$version = (string) self::get( 'api_version' );
		return '' !== $version ? $version : SOLI_FACEBOOK_IMPORT__GRAPH_API_VERSION;
	}

	/**
	 * Unix timestamp of the "import posts newer than" date, or 0 when unset.
	 */
	public static function since_timestamp(): int {
		$date = (string) self::get( 'since_date' );
		if ( '' === $date ) {
			return 0;
		}
		$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date, wp_timezone() );
		return $parsed ? $parsed->getTimestamp() : 0;
	}

	/**
	 * Validates raw form input against the stored settings.
	 *
	 * An empty token field keeps the stored token, because the form never
	 * receives it back. Returns the settings to store and a list of messages for
	 * fields that were rejected.
	 *
	 * @return array{0: array, 1: string[]}
	 */
	public static function sanitize( array $input ): array {
		$current = self::all();
		$errors  = array();
		foreach ( array_keys( self::CONSTANTS ) as $key ) {
			if ( self::from_constant( $key ) ) {
				unset( $input[ $key ], $input[ 'access_token' === $key ? 'clear_token' : 'clear_' . $key ] );
			}
		}
		$clean   = $current;

		$page_id = trim( (string) ( $input['page_id'] ?? '' ) );
		if ( '' === $page_id || preg_match( '/^\d+$/', $page_id ) ) {
			$clean['page_id'] = $page_id;
		} else {
			$errors[] = __( 'The Page ID must contain digits only.', 'soli-facebook-import' );
		}

		$token = trim( (string) ( $input['access_token'] ?? '' ) );
		if ( ! empty( $input['clear_token'] ) ) {
			$clean['access_token'] = '';
		} elseif ( '' !== $token ) {
			if ( preg_match( '/^[A-Za-z0-9_\-|.]+$/', $token ) ) {
				$clean['access_token'] = $token;
			} else {
				$errors[] = __( 'The access token contains characters a Facebook token never has. It was not saved.', 'soli-facebook-import' );
			}
		}

		$app_id = trim( (string) ( $input['app_id'] ?? '' ) );
		if ( '' === $app_id || preg_match( '/^\d+$/', $app_id ) ) {
			$clean['app_id'] = $app_id;
		} else {
			$errors[] = __( 'The App ID must contain digits only.', 'soli-facebook-import' );
		}

		$secret = trim( (string) ( $input['app_secret'] ?? '' ) );
		if ( ! empty( $input['clear_app_secret'] ) ) {
			$clean['app_secret'] = '';
		} elseif ( '' !== $secret ) {
			if ( preg_match( '/^[A-Fa-f0-9]{32}$/', $secret ) ) {
				$clean['app_secret'] = $secret;
			} else {
				$errors[] = __( 'The App secret must be 32 characters, 0-9 and a-f. It was not saved.', 'soli-facebook-import' );
			}
		}

		$config_id = trim( (string) ( $input['config_id'] ?? '' ) );
		if ( '' === $config_id || preg_match( '/^\d+$/', $config_id ) ) {
			$clean['config_id'] = $config_id;
		} else {
			$errors[] = __( 'The login configuration ID must contain digits only.', 'soli-facebook-import' );
		}

		$gemini = trim( (string) ( $input['gemini_api_key'] ?? '' ) );
		if ( ! empty( $input['clear_gemini_api_key'] ) ) {
			$clean['gemini_api_key'] = '';
		} elseif ( '' !== $gemini ) {
			if ( preg_match( '/^[\x21-\x7E]{20,512}$/', $gemini ) ) {
				$clean['gemini_api_key'] = $gemini;
			} else {
				$errors[] = __( 'The Gemini API key contains characters an API key never has. It was not saved.', 'soli-facebook-import' );
			}
		}

		$version = trim( (string) ( $input['api_version'] ?? '' ) );
		if ( '' === $version || preg_match( '/^v\d+\.\d+$/', $version ) ) {
			$clean['api_version'] = $version;
		} else {
			$errors[] = __( 'The Graph API version must look like v27.0.', 'soli-facebook-import' );
		}

		$status               = (string) ( $input['post_status'] ?? '' );
		$clean['post_status'] = in_array( $status, self::POST_STATUSES, true ) ? $status : self::DEFAULTS['post_status'];

		$interval = (string) ( $input['interval'] ?? '' );
		$clean['interval'] = in_array( $interval, self::INTERVALS, true ) ? $interval : self::DEFAULTS['interval'];

		$author = absint( $input['author_id'] ?? 0 );
		$clean['author_id'] = ( $author && user_can( $author, 'edit_posts' ) ) ? $author : 0;

		$category = absint( $input['category_id'] ?? 0 );
		$clean['category_id'] = ( $category && term_exists( $category, 'category' ) ) ? $category : 0;

		$since = trim( (string) ( $input['since_date'] ?? '' ) );
		if ( '' === $since || \DateTimeImmutable::createFromFormat( '!Y-m-d', $since ) ) {
			$clean['since_date'] = $since;
		} else {
			$errors[] = __( 'The date must be in the format YYYY-MM-DD.', 'soli-facebook-import' );
		}

		return array( $clean, $errors );
	}

	/**
	 * A secret set in wp-config.php is never copied into the option.
	 */
	public static function save( array $settings ): void {
		foreach ( array_keys( self::CONSTANTS ) as $key ) {
			if ( self::from_constant( $key ) ) {
				$settings[ $key ] = '';
			}
		}
		update_option( self::OPTION, $settings, false );
	}

	/**
	 * The last four characters of a stored secret, for display.
	 */
	public static function masked( string $key = 'access_token' ): string {
		$value = (string) self::get( $key );
		if ( '' === $value ) {
			return '';
		}
		return str_repeat( '•', 8 ) . substr( $value, -4 );
	}

	public static function publishes(): bool {
		return 'publish' === self::get( 'post_status' );
	}

	public static function has_app(): bool {
		$settings = self::all();
		return '' !== $settings['app_id'] && '' !== $settings['app_secret'];
	}
}
