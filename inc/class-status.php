<?php
/**
 * Run history: last run, last success, last error, the failure streak and the
 * per-page cursor of the newest imported post. Sends the failure email.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Status {

	const OPTION = 'soli_fb_import_status';

	/** Consecutive failed runs before the import managers get an email. */
	const MAIL_THRESHOLD = 3;

	const DEFAULTS = array(
		'last_run'             => 0,
		'last_success'         => 0,
		'last_error'           => '',
		'last_error_time'      => 0,
		'consecutive_failures' => 0,
		'failure_mailed'       => false,
		'last_result'          => array(),
		'cursors'              => array(),
		'attempts'             => array(),
		'connected_at'         => 0,
		'connected_by'         => 0,
		'data_access_expires'  => 0,
		'data_access_checked'  => 0,
		'reconnect_mailed'     => false,
		'title_ok_time'        => 0,
		'title_ok_model'       => '',
		'title_error'          => '',
		'title_error_time'     => 0,
	);

	public static function all(): array {
		$stored = get_option( self::OPTION, array() );
		return array_merge( self::DEFAULTS, is_array( $stored ) ? $stored : array() );
	}

	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	private static function save( array $status ): void {
		update_option( self::OPTION, $status, false );
	}

	/**
	 * created_time (Unix) of the newest post imported from this Page.
	 */
	public static function cursor( string $page_id ): int {
		return (int) ( self::get( 'cursors' )[ $page_id ] ?? 0 );
	}

	public static function advance_cursor( string $page_id, int $created ): void {
		$status = self::all();
		if ( $created > (int) ( $status['cursors'][ $page_id ] ?? 0 ) ) {
			$status['cursors'][ $page_id ] = $created;
			self::save( $status );
		}
	}

	public static function record_title_success( string $model ): void {
		$status                   = self::all();
		$status['title_ok_time']  = time();
		$status['title_ok_model'] = $model;
		self::save( $status );
	}

	public static function record_title_error( string $model, string $message ): void {
		$status                     = self::all();
		$status['title_error']      = $model . ': ' . $message;
		$status['title_error_time'] = time();
		self::save( $status );
	}

	/**
	 * Lets the next run look back to the "import posts newer than" date again.
	 * Posts that were imported before are skipped by the dedupe check.
	 */
	public static function reset_cursor( string $page_id ): void {
		$status = self::all();
		if ( isset( $status['cursors'][ $page_id ] ) ) {
			unset( $status['cursors'][ $page_id ] );
			self::save( $status );
		}
	}

	/**
	 * Counts a failed attempt for one Facebook post and returns the new total.
	 */
	public static function count_attempt( string $fb_id ): int {
		$status = self::all();
		$status['attempts'][ $fb_id ] = (int) ( $status['attempts'][ $fb_id ] ?? 0 ) + 1;
		self::save( $status );
		return $status['attempts'][ $fb_id ];
	}

	public static function clear_attempts( string $fb_id ): void {
		$status = self::all();
		if ( isset( $status['attempts'][ $fb_id ] ) ) {
			unset( $status['attempts'][ $fb_id ] );
			self::save( $status );
		}
	}

	public static function record_success( array $result ): void {
		$status                         = self::all();
		$status['last_run']             = time();
		$status['last_success']         = $status['last_run'];
		$status['last_error']           = '';
		$status['consecutive_failures'] = 0;
		$status['failure_mailed']       = false;
		$status['last_result']          = $result;
		self::save( $status );
	}

	public static function record_failure( string $message, array $result = array() ): void {
		$status                         = self::all();
		$status['last_run']             = time();
		$status['last_error']           = $message;
		$status['last_error_time']      = $status['last_run'];
		$status['consecutive_failures'] = (int) $status['consecutive_failures'] + 1;
		$status['last_result']          = $result;

		/**
		 * Number of consecutive failed runs after which the site admin is emailed.
		 *
		 * @param int $threshold Default 3.
		 */
		$threshold = max( 1, (int) apply_filters( 'soli_fb_import_mail_threshold', self::MAIL_THRESHOLD ) );

		// One email per failure streak; the streak ends with the next successful run.
		if ( ! $status['failure_mailed'] && $status['consecutive_failures'] >= $threshold ) {
			$status['failure_mailed'] = self::send_failure_mail( $status );
		}

		self::save( $status );
	}

	public static function record_connection( int $user_id, int $data_access_expires ): void {
		$status                        = self::all();
		$status['connected_at']        = time();
		$status['connected_by']        = $user_id;
		$status['data_access_expires'] = $data_access_expires;
		$status['data_access_checked'] = time();
		$status['reconnect_mailed']    = false;
		self::save( $status );
	}

	/**
	 * Forgets what is known about the previous token, after a new one is saved.
	 */
	public static function forget_connection(): void {
		$status = self::all();
		foreach ( array( 'connected_at', 'connected_by', 'data_access_expires', 'data_access_checked', 'reconnect_mailed' ) as $key ) {
			$status[ $key ] = self::DEFAULTS[ $key ];
		}
		self::save( $status );
	}

	public static function record_data_access( int $expires ): void {
		$status                        = self::all();
		$status['data_access_expires'] = $expires;
		$status['data_access_checked'] = time();
		self::save( $status );
	}

	public static function mark_reconnect_mailed(): void {
		$status                     = self::all();
		$status['reconnect_mailed'] = true;
		self::save( $status );
	}

	public static function has_error(): bool {
		return (int) self::get( 'consecutive_failures' ) > 0;
	}

	public static function reset(): void {
		delete_option( self::OPTION );
	}

	private static function send_failure_mail( array $status ): bool {
		$subject = sprintf(
			/* translators: 1: site name, 2: number of failed runs */
			__( '[%1$s] Facebook import failed %2$d times in a row', 'soli-facebook-import' ),
			wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ),
			$status['consecutive_failures']
		);

		$body = sprintf(
			/* translators: 1: number of failed runs, 2: error message, 3: date of the last successful run, 4: settings page URL */
			__( "The Facebook import has failed %1\$d times in a row. No new Facebook posts are being imported.\n\nLast error:\n%2\$s\n\nLast successful run: %3\$s\n\nCheck the settings and run the import by hand:\n%4\$s\n\nYou get this email once per series of failures. The series ends with the next successful run.", 'soli-facebook-import' ),
			$status['consecutive_failures'],
			$status['last_error'],
			$status['last_success'] ? wp_date( 'Y-m-d H:i', $status['last_success'] ) : __( 'never', 'soli-facebook-import' ),
			Admin_Page::url()
		);

		return (bool) wp_mail( Access::recipients(), $subject, $body );
	}
}
