<?php
/**
 * Plugin Name: Updater probe (e2e fixture)
 * Description: Lets a test call the updater's PHP hooks in an admin request and read the result as JSON. Only mapped into the wp-env tests environment.
 */

add_action( 'admin_init', function () {
	if ( empty( $_GET['soli_updater_probe'] ) || ! current_user_can( 'update_plugins' ) ) {
		return;
	}

	// The plugin keeps no reference to its updater, so find it on a hook.
	// The image carousel plugin, loaded for album imports, registers its own.
	$updater = null;
	foreach ( $GLOBALS['wp_filter']['plugins_api']->callbacks as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$target = is_array( $callback['function'] ) ? $callback['function'][0] : null;
			if ( is_object( $target ) && 'Soli\\FacebookImport\\WP_GitHub_Updater' === get_class( $target ) ) {
				$updater = $target;
			}
		}
	}

	if ( null === $updater ) {
		wp_send_json( array( 'error' => 'updater not found' ), 500 );
	}

	$slug = $updater->config['slug'];

	switch ( $_GET['soli_updater_probe'] ) {
		case 'check':
			delete_site_transient( 'update_plugins' );
			wp_update_plugins();
			$transient = get_site_transient( 'update_plugins' );
			wp_send_json( array(
				'update'      => isset( $transient->response[ $slug ] ) ? $transient->response[ $slug ] : null,
				'github_hits' => (int) get_site_option( 'soli_mock_github_hits', 0 ),
			) );

		case 'markdown':
			wp_send_json( array( 'html' => $updater->markdown_to_html( wp_unslash( $_GET['markdown'] ) ) ) );

		case 'timeout':
			wp_send_json( array(
				'github' => apply_filters( 'http_request_timeout', 5, trailingslashit( $updater->config['api_url'] ) . 'releases' ),
				'other'  => apply_filters( 'http_request_timeout', 5, 'https://example.org/feed' ),
			) );

		case 'post_install':
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();

			$package = trailingslashit( get_temp_dir() ) . 'soli-probe-package';
			wp_mkdir_p( $package );

			$extras = array(
				'own'          => array( 'plugin' => $slug ),
				'other-plugin' => array( 'plugin' => 'some-other-plugin/some-other-plugin.php' ),
				'theme'        => array( 'theme' => 'twentytwentyfive' ),
				'translation'  => array(),
			);
			$extra = $extras[ $_GET['package'] ];

			ob_start();
			$returned = apply_filters( 'upgrader_post_install', true, $extra, array( 'destination' => $package ) );
			$output = ob_get_clean();

			$package_left_alone = is_dir( $package );
			if ( $package_left_alone ) {
				rmdir( $package );
			}

			wp_send_json( array(
				'returned'           => $returned,
				'output'             => $output,
				'package_left_alone' => $package_left_alone,
			) );
	}
} );
