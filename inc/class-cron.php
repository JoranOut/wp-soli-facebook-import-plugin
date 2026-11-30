<?php
/**
 * Schedules the import on WP-Cron at the interval from the settings.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Cron {

	const HOOK = 'soli_fb_import_run';

	public static function register(): void {
		add_filter( 'cron_schedules', array( self::class, 'add_schedules' ) );
		add_action( self::HOOK, array( Importer::class, 'run' ) );
		add_action( 'admin_init', array( self::class, 'ensure_scheduled' ) );
	}

	public static function add_schedules( array $schedules ): array {
		$schedules['soli_fb_import_15min'] = array(
			'interval' => 15 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every 15 minutes', 'soli-facebook-import' ),
		);
		return $schedules;
	}

	/**
	 * (Re)schedules the event when the plugin is configured, and removes it when
	 * it is not. Safe to call repeatedly.
	 */
	public static function schedule(): void {
		if ( ! Settings::is_configured() ) {
			self::unschedule();
			return;
		}

		$interval = (string) Settings::get( 'interval' );
		$event    = wp_get_scheduled_event( self::HOOK );
		if ( $event && $event->schedule === $interval ) {
			return;
		}

		self::unschedule();
		wp_schedule_event( time() + MINUTE_IN_SECONDS, $interval, self::HOOK );
	}

	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Restores a missing event, for example after a database restore or when
	 * the plugin was configured before this check existed.
	 */
	public static function ensure_scheduled(): void {
		if ( Settings::is_configured() && ! wp_next_scheduled( self::HOOK ) ) {
			self::schedule();
		}
	}

	/**
	 * Seconds between runs for the configured interval.
	 */
	public static function interval_seconds(): int {
		$schedules = wp_get_schedules();
		return (int) ( $schedules[ (string) Settings::get( 'interval' ) ]['interval'] ?? HOUR_IN_SECONDS );
	}

	/**
	 * True when a configured import has not run for well over its interval,
	 * which means WP-Cron is not firing (no traffic, or DISABLE_WP_CRON without
	 * a system cron).
	 */
	public static function is_overdue(): bool {
		if ( ! Settings::is_configured() ) {
			return false;
		}
		$last = (int) Status::get( 'last_run' );
		$next = wp_next_scheduled( self::HOOK );
		$late = 3 * self::interval_seconds() + HOUR_IN_SECONDS;

		if ( $last ) {
			return time() - $last > $late;
		}
		return $next && time() - $next > $late;
	}
}
