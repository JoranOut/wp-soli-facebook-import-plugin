<?php
/**
 * The capability that guards the settings page, the run and connect actions,
 * the admin notices and the mails. Administrators get it through their role;
 * other users get it from whatever manages roles and capabilities on the site.
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Access {

	const CAP = 'soli_fb_import_manage';

	/** Bumped when the default grant changes, so admin_init applies it once more. */
	const VERSION        = 1;
	const VERSION_OPTION = 'soli_fb_import_access_version';

	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'ensure_role_grant' ) );
	}

	public static function can(): bool {
		return current_user_can( self::CAP );
	}

	public static function grant_to_administrators(): void {
		$role = get_role( 'administrator' );
		if ( $role ) {
			$role->add_cap( self::CAP );
		}
		update_option( self::VERSION_OPTION, self::VERSION, false );
	}

	/**
	 * Covers sites where the plugin was active before the capability existed,
	 * since the activation hook does not run on an update. Runs once per VERSION,
	 * so a deliberate removal from the role is not undone on every page load.
	 */
	public static function ensure_role_grant(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) < self::VERSION ) {
			self::grant_to_administrators();
		}
	}

	/**
	 * Email addresses of everyone with the capability, or the site admin email
	 * when nobody has it.
	 *
	 * @return string[]
	 */
	public static function recipients(): array {
		$emails = array();
		foreach ( get_users( array( 'capability' => self::CAP ) ) as $user ) {
			if ( is_email( $user->user_email ) ) {
				$emails[] = $user->user_email;
			}
		}
		return $emails ? array_values( array_unique( $emails ) ) : array( (string) get_option( 'admin_email' ) );
	}

	/**
	 * Removes the capability from every role and every user. Used by uninstall.php.
	 */
	public static function remove_all(): void {
		foreach ( wp_roles()->role_objects as $role ) {
			$role->remove_cap( self::CAP );
		}
		foreach ( get_users( array( 'capability' => self::CAP ) ) as $user ) {
			$user->remove_cap( self::CAP );
		}
		delete_option( self::VERSION_OPTION );
	}
}
