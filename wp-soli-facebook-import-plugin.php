<?php
/**
 * Plugin Name: Soli Facebook Import
 * Description: Imports new posts from Soli's own Facebook Page as posts (draft or published), with their images in the media library.
 * Version: 0.1.0
 * Author: Joran Out
 * License: GPL-2.0-or-later
 * Text Domain: soli-facebook-import
 * Domain Path: /languages
 * Requires at least: 6.9
 * Requires PHP: 8.1
 */

namespace Soli\FacebookImport;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SOLI_FACEBOOK_IMPORT__PLUGIN_VERSION', "0.1.0" );
define( 'SOLI_FACEBOOK_IMPORT__PLUGIN_FILE', __FILE__ );
define( 'SOLI_FACEBOOK_IMPORT__PLUGIN_DIR_PATH', plugin_dir_path( __FILE__ ) );

// Graph API version used unless the settings page overrides it. Bump this when
// Meta retires the version; see README.md for how to check.
define( 'SOLI_FACEBOOK_IMPORT__GRAPH_API_VERSION', 'v27.0' );

require_once __DIR__ . '/inc/class-access.php';
require_once __DIR__ . '/inc/class-settings.php';
require_once __DIR__ . '/inc/class-status.php';
require_once __DIR__ . '/inc/class-graph-exception.php';
require_once __DIR__ . '/inc/class-graph-client.php';
require_once __DIR__ . '/inc/class-post-builder.php';
require_once __DIR__ . '/inc/class-title-writer.php';
require_once __DIR__ . '/inc/class-media-importer.php';
require_once __DIR__ . '/inc/class-importer.php';
require_once __DIR__ . '/inc/class-cron.php';
require_once __DIR__ . '/inc/class-admin-page.php';
require_once __DIR__ . '/inc/class-facebook-login.php';
require_once __DIR__ . '/inc/class-admin-notices.php';

add_action( 'init', function () {
	load_plugin_textdomain( 'soli-facebook-import', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );
} );

Access::register();
Cron::register();
( new Admin_Page() )->register();
( new Facebook_Login() )->register();
add_filter( 'wpas_submit_post?', array( Importer::class, 'skip_social_share' ), 10, 2 );
( new Admin_Notices() )->register();

register_activation_hook(
	__FILE__,
	function () {
		Access::grant_to_administrators();
		Cron::schedule();
	}
);
register_deactivation_hook( __FILE__, array( Cron::class, 'unschedule' ) );

add_action( 'init', function () {
	require_once __DIR__ . '/updater.php';

	if ( ! defined( 'WP_GITHUB_FORCE_UPDATE' ) ) {
		define( 'WP_GITHUB_FORCE_UPDATE', true );
	}

	if ( ! is_admin() ) {
		return;
	}

	$config = array(
		'slug'               => plugin_basename( __FILE__ ),
		'proper_folder_name' => dirname( plugin_basename( __FILE__ ) ),
		'api_url'            => 'https://api.github.com/repos/JoranOut/wp-soli-facebook-import-plugin',
		'raw_url'            => 'https://raw.githubusercontent.com/JoranOut/wp-soli-facebook-import-plugin/main',
		'github_url'         => 'https://github.com/JoranOut/wp-soli-facebook-import-plugin',
		// Fallback only. The updater resolves the real download from the GitHub
		// releases API and overrides this with the release's zip asset.
		'zip_url'            => 'https://github.com/JoranOut/wp-soli-facebook-import-plugin/releases/latest/download/wp-soli-facebook-import-plugin.zip',
		'sslverify'          => true,
		'requires'           => '6.9', // oldest branch the e2e suite covers; see package.json wordpress.requiresAtLeast
		// Rewritten at packaging time by the nightly and release workflows to the
		// WordPress version the e2e suite actually ran against. Do not reformat.
		'tested'             => '7.0.4',
		'readme'             => 'README.md',
	);

	new WP_GitHub_Updater( $config );
} );
