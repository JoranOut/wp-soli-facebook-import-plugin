<?php
/**
 * Shows a failing or stalled import on every admin screen, so a broken token
 * does not go unnoticed until someone opens the settings page.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Admin_Notices {

	public function register(): void {
		add_action( 'admin_notices', array( $this, 'render' ) );
	}

	public function render(): void {
		if ( ! Access::can() ) {
			return;
		}
		$screen = get_current_screen();
		if ( $screen && 'settings_page_' . Admin_Page::SLUG === $screen->id ) {
			return; // The settings page shows the full status itself.
		}

		$link = '<a href="' . esc_url( Admin_Page::url() ) . '">' . esc_html__( 'Open the Facebook import settings', 'soli-facebook-import' ) . '</a>';

		if ( Status::has_error() ) {
			$lines = explode( "\n", (string) Status::get( 'last_error' ) );
			printf(
				'<div class="notice notice-error" id="soli-fb-import-error-notice"><p><strong>%s</strong> %s</p><p>%s</p></div>',
				esc_html__( 'The Facebook import is failing.', 'soli-facebook-import' ),
				esc_html( $lines[0] . ( count( $lines ) > 1 ? ' …' : '' ) ),
				$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			);
		} elseif ( Facebook_Login::expires_soon() ) {
			printf(
				'<div class="notice notice-warning" id="soli-fb-import-reconnect-notice"><p>%s</p><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: date data access ends */
						__( 'Facebook ends the import\'s access to the Page on %s. Connect with Facebook again to renew it.', 'soli-facebook-import' ),
						wp_date( get_option( 'date_format' ), (int) Status::get( 'data_access_expires' ) )
					)
				),
				$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			);
		} elseif ( Cron::is_overdue() ) {
			$last = (int) Status::get( 'last_run' );
			printf(
				'<div class="notice notice-warning" id="soli-fb-import-overdue-notice"><p>%s</p><p>%s</p></div>',
				esc_html(
					$last
						? sprintf( /* translators: %s: date of the last run */ __( 'The Facebook import has not run since %s. WP-Cron does not seem to fire on this site.', 'soli-facebook-import' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $last ) )
						: __( 'The Facebook import has never run. WP-Cron does not seem to fire on this site.', 'soli-facebook-import' )
				),
				$link // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
			);
		}
	}
}
