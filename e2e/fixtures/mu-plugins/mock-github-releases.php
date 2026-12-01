<?php
/**
 * Plugin Name: Mock GitHub releases (e2e fixture)
 * Description: Answers the updater's GitHub API calls locally so the changelog tests run without network. Only mapped into the wp-env tests environment.
 */

/**
 * Lets a test drop the cached update check before forcing a new one.
 *
 * WordPress throttles its own update checks, and a wp-cli run (which has no
 * admin hooks, so this updater never contributes to it) can leave a transient
 * saying there is nothing to update. A test that then asserts on the update
 * row fails for a reason that has nothing to do with the code under test.
 */
add_action( 'admin_init', function () {
	if ( isset( $_GET['soli_reset_updates'] ) ) {
		delete_site_transient( 'update_plugins' );

		// The updater caches GitHub's answers for six hours, keyed by plugin.
		foreach ( (array) get_option( 'active_plugins', array() ) as $plugin ) {
			delete_site_transient( md5( $plugin ) . '_releases' );
			delete_site_transient( md5( $plugin ) . '_github_data' );
		}

		// Every reset picks the scenario, so a test cannot inherit one.
		$scenario = isset( $_GET['soli_mock_scenario'] ) ? sanitize_key( $_GET['soli_mock_scenario'] ) : '';
		update_site_option( 'soli_mock_scenario', $scenario );
		update_site_option( 'soli_mock_github_hits', 0 );
	}
} );

add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	// wp_update_plugins() asks api.wordpress.org first and gives up entirely,
	// without firing pre_set_site_transient_update_plugins, when that call
	// fails. Answer it locally so the updater's own filter always runs.
	if ( false !== strpos( $url, 'api.wordpress.org/plugins/update-check' ) ) {
		return array(
			'headers'  => array(),
			'body'     => wp_json_encode( array( 'plugins' => array(), 'no_update' => array(), 'translations' => array() ) ),
			'response' => array( 'code' => 200, 'message' => 'OK' ),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	if ( false === strpos( $url, 'api.github.com/repos/JoranOut/wp-soli-facebook-import-plugin' ) ) {
		return $pre;
	}

	update_site_option( 'soli_mock_github_hits', 1 + (int) get_site_option( 'soli_mock_github_hits', 0 ) );

	$asset = function ( $tag ) {
		return array( array(
			'name'                 => 'wp-soli-facebook-import-plugin.zip',
			'browser_download_url' => "https://github.com/JoranOut/wp-soli-facebook-import-plugin/releases/download/{$tag}/wp-soli-facebook-import-plugin.zip",
		) );
	};

	if ( false !== strpos( $url, '/releases' ) ) {
		$body = array(
			array( 'tag_name' => 'v9.0.0-nightly.120', 'draft' => false, 'prerelease' => true, 'published_at' => '2026-09-20T02:00:00Z', 'assets' => $asset( 'v9.0.0-nightly.120' ),
				'body' => "Automated nightly build from main branch.\n\n## Changes\n\n- Nightly change one\n- Nightly change two\n" ),
			array( 'tag_name' => 'v9.0.0-nightly.119', 'draft' => false, 'prerelease' => true, 'published_at' => '2026-09-19T02:00:00Z', 'assets' => $asset( 'v9.0.0-nightly.119' ), 'body' => '- Older nightly' ),
			array( 'tag_name' => 'v9.0.0', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-09-18T10:00:00Z', 'assets' => $asset( 'v9.0.0' ),
				'body' => "## Changes\n\n- Stable change **bold**\n- Second stable change\n\n---\n\n**Full Changelog:** https://github.com/JoranOut/wp-soli-facebook-import-plugin/compare/v8.9.0...v9.0.0" ),
			array( 'tag_name' => 'v8.9.0', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-09-01T10:00:00Z', 'assets' => $asset( 'v8.9.0' ),
				'body' => "Automated nightly build from main branch.\n\n**Version:** 8.9.0\n**Build:** 42 commits on main\n**Built from:** abc123 on 2026-09-01\n\n## Changes\n\n- Previous stable <script>alert(1)</script>\n\n---\n\nThis is a pre-release build for testing purposes." ),
			array( 'tag_name' => 'v9.1.0', 'draft' => true, 'prerelease' => false, 'published_at' => null, 'assets' => array(), 'body' => 'Draft must not appear' ),
		);

		// Hostile or broken releases, each newer than v9.0.0 unless noted.
		$zip = function ( $url ) {
			return array( array( 'name' => 'wp-soli-facebook-import-plugin.zip', 'browser_download_url' => $url ) );
		};

		switch ( get_site_option( 'soli_mock_scenario', '' ) ) {
			case 'malformed-tag':
				$body[] = array( 'tag_name' => 'v10.0.0-beta', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-09-21T10:00:00Z', 'assets' => $asset( 'v10.0.0-beta' ), 'body' => '- Malformed tag' );
				$body[] = array( 'tag_name' => 'v11.0.0"><b>x', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-09-21T10:00:00Z', 'assets' => $asset( 'v11.0.0' ), 'body' => '- Malformed tag' );
				break;

			case 'foreign-asset':
				$body[] = array( 'tag_name' => 'v9.9.0', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-09-21T10:00:00Z', 'body' => '- Other host',
					'assets' => $zip( 'https://evil.example/JoranOut/wp-soli-facebook-import-plugin/releases/download/v9.9.0/wp-soli-facebook-import-plugin.zip' ) );
				$body[] = array( 'tag_name' => 'v9.8.0', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-09-21T10:00:00Z', 'body' => '- Other repo',
					'assets' => $zip( 'https://github.com/JoranOut/some-other-repo/releases/download/v9.8.0/wp-soli-facebook-import-plugin.zip' ) );
				$body[] = array( 'tag_name' => 'v9.7.0', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-09-21T10:00:00Z', 'body' => '- Repo name used as a prefix',
					'assets' => $zip( 'https://github.com/JoranOut/wp-soli-facebook-import-plugin-evil/releases/download/v9.7.0/wp-soli-facebook-import-plugin.zip' ) );
				break;

			case 'nested-link':
				// Older than v9.0.0, so the offered update stays the same.
				$body[] = array( 'tag_name' => 'v8.8.0', 'draft' => false, 'prerelease' => false, 'published_at' => '2026-08-01T10:00:00Z', 'assets' => $asset( 'v8.8.0' ),
					'body' => '- Nested [t](http://a/http://b/onmouseover=alert&#40;1&#41;//) payload' );
				break;
		}
	} else {
		$body = array( 'description' => 'Mocked repository description', 'updated_at' => '2026-09-20T00:00:00Z' );
	}

	return array(
		'headers'  => array(),
		'body'     => wp_json_encode( $body ),
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
		'filename' => null,
	);
}, 10, 3 );
