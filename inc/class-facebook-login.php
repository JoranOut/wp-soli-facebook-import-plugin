<?php
/**
 * "Connect with Facebook": a server-side login that stores a Page token without
 * expiry and renews the app's 90-day data access. Also watches that data access
 * and reminds the import managers before it runs out.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Facebook_Login {

	const ACTION_START    = 'soli_fb_import_connect';
	const ACTION_CALLBACK = 'soli_fb_import_oauth';
	const STATE_TTL       = 15 * MINUTE_IN_SECONDS;
	const REMIND_BEFORE   = 14 * DAY_IN_SECONDS;
	const CHECK_EVERY     = DAY_IN_SECONDS;
	const SCOPES          = 'pages_show_list,pages_read_engagement,pages_read_user_content';

	public function register(): void {
		add_action( 'admin_post_' . self::ACTION_START, array( $this, 'handle_start' ) );
		add_action( 'admin_post_' . self::ACTION_CALLBACK, array( $this, 'handle_callback' ) );
	}

	/**
	 * The exact URL to enter under Valid OAuth Redirect URIs. Meta compares it
	 * in full, query string included.
	 */
	public static function redirect_uri(): string {
		return admin_url( 'admin-post.php?action=' . self::ACTION_CALLBACK );
	}

	public static function is_ready(): bool {
		return Settings::has_app() && '' !== (string) Settings::get( 'page_id' );
	}

	public function handle_start(): void {
		Admin_Page::authorize( self::ACTION_START );

		if ( ! self::is_ready() ) {
			Admin_Page::finish( 'connect_failed', array( 'error' => __( 'Enter the Page ID, App ID and App secret and save them first.', 'soli-facebook-import' ) ) );
		}

		$state = wp_generate_password( 32, false );
		set_transient( self::state_key(), $state, self::STATE_TTL );

		wp_redirect( self::dialog_url( $state ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- facebook.com, built here.
		exit;
	}

	public static function dialog_url( string $state ): string {
		$args = array(
			'client_id'     => (string) Settings::get( 'app_id' ),
			'redirect_uri'  => self::redirect_uri(),
			'state'         => $state,
			'response_type' => 'code',
			// Asks again even when access was granted before; this renews data access.
			'auth_type'     => 'reauthorize',
		);
		$config_id = (string) Settings::get( 'config_id' );
		if ( '' !== $config_id ) {
			$args['config_id'] = $config_id;
		} else {
			$args['scope'] = self::SCOPES;
		}

		return 'https://www.facebook.com/' . rawurlencode( Settings::api_version() ) . '/dialog/oauth?' . http_build_query( $args, '', '&', PHP_QUERY_RFC3986 );
	}

	public function handle_callback(): void {
		if ( ! Access::can() ) {
			wp_die( esc_html__( 'You are not allowed to manage the Facebook import.', 'soli-facebook-import' ), 403 );
		}

		// The state stands in for a nonce: only the dialog this user started can return here.
		$expected = (string) get_transient( self::state_key() );
		delete_transient( self::state_key() );
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $expected || ! hash_equals( $expected, $state ) ) {
			Admin_Page::finish( 'connect_failed', array( 'error' => __( 'The Facebook login could not be verified, or took longer than 15 minutes. Try again.', 'soli-facebook-import' ) ) );
		}

		if ( isset( $_GET['error'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$reason = isset( $_GET['error_description'] ) ? sanitize_text_field( wp_unslash( $_GET['error_description'] ) ) : sanitize_key( wp_unslash( $_GET['error'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			Admin_Page::finish(
				'connect_failed',
				/* translators: %s: reason given by Facebook */
				array( 'error' => sprintf( __( 'Facebook did not grant access: %s', 'soli-facebook-import' ), $reason ) )
			);
		}

		$code = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( '' === $code ) {
			Admin_Page::finish( 'connect_failed', array( 'error' => __( 'Facebook returned without a login code. Try again.', 'soli-facebook-import' ) ) );
		}

		try {
			self::connect( $code );
		} catch ( Graph_Exception $e ) {
			Admin_Page::finish( 'connect_failed', array( 'error' => $e->getMessage() ) );
		}

		Admin_Page::finish( 'connected' );
	}

	/**
	 * Code → short-lived user token → long-lived user token → Page token.
	 *
	 * @throws Graph_Exception
	 */
	public static function connect( string $code ): void {
		if ( Settings::from_constant( 'access_token' ) ) {
			throw new Graph_Exception( __( 'The access token is set in wp-config.php, so a login cannot replace it. Remove the constant first.', 'soli-facebook-import' ) );
		}
		$settings = Settings::all();
		$app      = Graph_Client::for_app( $settings['app_id'], $settings['app_secret'], Settings::api_version() );
		$user     = $app->extend_user_token( $app->exchange_code( $code, self::redirect_uri() ) );

		$page = new Graph_Client( $settings['page_id'], $user, Settings::api_version() );
		$page->use_page_token();
		if ( $page->token() === $user ) {
			throw new Graph_Exception(
				sprintf(
					/* translators: %s: Facebook Page ID */
					__( 'The Facebook account you logged in with cannot reach Page %s. Log in with an account that has a role on that Page, and select the Page when Facebook asks which Pages to share.', 'soli-facebook-import' ),
					$settings['page_id']
				)
			);
		}

		$settings['access_token'] = $page->token();
		Settings::save( $settings );
		Status::record_connection( get_current_user_id(), $app->data_access_expires( $page->token() ) );
		Cron::schedule();
	}

	/**
	 * Asks Facebook when data access ends for the stored token. Needs the app
	 * credentials; without them the date stays unknown.
	 */
	public static function refresh_data_access(): void {
		if ( ! Settings::has_app() || '' === (string) Settings::get( 'access_token' ) ) {
			return;
		}
		$settings = Settings::all();
		$app      = Graph_Client::for_app( $settings['app_id'], $settings['app_secret'], Settings::api_version() );
		Status::record_data_access( $app->data_access_expires( $settings['access_token'] ) );
	}

	/**
	 * Daily from the import run: refreshes the date and mails once when it is
	 * close.
	 */
	public static function daily_check(): void {
		if ( time() - (int) Status::get( 'data_access_checked' ) >= self::CHECK_EVERY ) {
			self::refresh_data_access();
		}
		if ( self::expires_soon() && ! Status::get( 'reconnect_mailed' ) ) {
			if ( self::send_reminder() ) {
				Status::mark_reconnect_mailed();
			}
		}
	}

	public static function expires_soon(): bool {
		$expires = (int) Status::get( 'data_access_expires' );
		return $expires > 0 && $expires - time() < self::REMIND_BEFORE;
	}

	private static function send_reminder(): bool {
		$expires = (int) Status::get( 'data_access_expires' );
		$subject = sprintf(
			/* translators: %s: site name */
			__( '[%s] Reconnect the Facebook import', 'soli-facebook-import' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES )
		);
		$body = sprintf(
			/* translators: 1: date data access ends, 2: settings page URL */
			__( "Facebook ends the import's access to the Page on %1\$s. After that no new Facebook posts are imported.\n\nOpen the settings page and click \"Connect with Facebook\" to renew it for another 90 days:\n%2\$s", 'soli-facebook-import' ),
			wp_date( get_option( 'date_format' ), $expires ),
			Admin_Page::url()
		);
		return (bool) wp_mail( Access::recipients(), $subject, $body );
	}

	private static function state_key(): string {
		return 'soli_fb_import_oauth_' . get_current_user_id();
	}
}
