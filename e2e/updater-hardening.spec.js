/**
 * What the GitHub updater refuses to do: install from an untrusted release,
 * build broken markup from a release body, or act on other packages.
 *
 * GitHub is mocked by e2e/fixtures/mu-plugins/mock-github-releases.php, whose
 * scenarios add hostile releases. e2e/fixtures/mu-plugins/updater-probe.php
 * runs the updater's hooks in an admin request and returns the result.
 */

const { test, expect } = require( '@playwright/test' );
const { expectNoPhpDiagnostics } = require( './helpers' );

const REPO = 'https://github.com/JoranOut/wp-soli-facebook-import-plugin';
const SLUG = 'wp-soli-facebook-import-plugin/wp-soli-facebook-import-plugin.php';
const NESTED_LINK = '[t](http://a/http://b/onmouseover=alert&#40;1&#41;//)';

/**
 * Logs in over HTTP. Under heavy load the form-filling helper sometimes never
 * submits, and this spec logs in once per test.
 */
async function loginAsAdmin( page ) {
	await page.request.get( '/wp-login.php' );
	const response = await page.request.post( '/wp-login.php', {
		form: { log: 'admin', pwd: 'password', testcookie: '1' },
		maxRedirects: 0,
	} );
	expect( response.status() ).toBe( 302 );
}

async function resetUpdates( page, scenario = '' ) {
	await page.goto( `/wp-admin/index.php?soli_reset_updates=1&soli_mock_scenario=${ scenario }` );
}

async function probe( page, name, params = {} ) {
	const query = new URLSearchParams( { soli_updater_probe: name, ...params } );
	const response = await page.request.get( `/wp-admin/index.php?${ query }` );
	expect( response.status(), await response.text() ).toBe( 200 );
	return response.json();
}

/** Every anchor in an HTML fragment, as the browser parses it. */
function parseAnchors( page, html ) {
	return page.evaluate( ( fragment ) => {
		const doc = new DOMParser().parseFromString( fragment, 'text/html' );
		return [ ...doc.querySelectorAll( 'a' ) ].map( ( a ) => ( {
			attributes: a.getAttributeNames(),
			href: a.getAttribute( 'href' ),
			text: a.textContent,
			nested: a.querySelectorAll( 'a' ).length,
		} ) );
	}, html );
}

test.describe( 'Updater hardening', () => {
	test.beforeEach( async ( { page } ) => {
		await loginAsAdmin( page );
		await resetUpdates( page );
	} );

	test.afterEach( async ( { page } ) => {
		await resetUpdates( page );
	} );

	test( 'offers the newest valid release from this repository', async ( { page } ) => {
		const { update } = await probe( page, 'check' );

		expect( update.new_version ).toBe( '9.0.0' );
		expect( update.package ).toBe(
			`${ REPO }/releases/download/v9.0.0/wp-soli-facebook-import-plugin.zip`
		);
		expect( update.url ).toBe( REPO );
	} );

	test( 'skips a release whose tag is not a version', async ( { page } ) => {
		await resetUpdates( page, 'malformed-tag' );
		const { update } = await probe( page, 'check' );

		expect( update.new_version ).toBe( '9.0.0' );

		await page.goto( '/wp-admin/plugins.php' );
		const notice = page.locator( `tr.plugin-update-tr[data-plugin="${ SLUG }"]` );
		await expect( notice ).toContainText( '9.0.0' );
		await expect( notice ).not.toContainText( '10.0.0' );
		await expect( notice ).not.toContainText( '11.0.0' );
		await expectNoPhpDiagnostics( page );
	} );

	test( 'does not offer a zip from another host or repository', async ( { page } ) => {
		await resetUpdates( page, 'foreign-asset' );
		const { update } = await probe( page, 'check' );

		expect( update.new_version ).toBe( '9.0.0' );
		expect( update.package ).toBe(
			`${ REPO }/releases/download/v9.0.0/wp-soli-facebook-import-plugin.zip`
		);
	} );

	test( 'renders a nested-link payload as one clean link', async ( { page } ) => {
		const { html } = await probe( page, 'markdown', {
			markdown: `- ${ NESTED_LINK } and https://example.org/?a=1&b=2 plain`,
		} );
		const anchors = await parseAnchors( page, html );

		expect( html.match( /<a /g ) ).toHaveLength( 2 );
		expect( anchors ).toHaveLength( 2 );
		for ( const anchor of anchors ) {
			expect( anchor.attributes ).toEqual( [ 'href' ] );
			expect( anchor.nested ).toBe( 0 );
		}
		expect( anchors[ 0 ].text ).toBe( 't' );
		expect( anchors[ 0 ].href ).toMatch( /^http:\/\/a\/http:\/\/b\/onmouseover=alert/ );
		expect( anchors[ 1 ].href ).toBe( 'https://example.org/?a=1&b=2' );
		expect( anchors[ 1 ].text ).toBe( 'https://example.org/?a=1&b=2' );

		// A scheme other than http(s) never becomes a link.
		const unsafe = await probe( page, 'markdown', { markdown: '[x](javascript:alert(1))' } );
		expect( unsafe.html ).not.toContain( '<a ' );
	} );

	test( 'shows the nested-link payload as one link in the details modal', async ( { page } ) => {
		await resetUpdates( page, 'nested-link' );
		await page.goto( '/wp-admin/update-core.php?force-check=1' );
		await page.goto(
			'/wp-admin/plugin-install.php?tab=plugin-information&plugin=wp-soli-facebook-import-plugin&section=changelog'
		);

		const item = page.locator( '#section-changelog li', { hasText: 'Nested' } );
		await expect( item ).toHaveText( 'Nested t payload' );
		await expect( item.locator( 'a' ) ).toHaveCount( 1 );
		// Core adds target="_blank" to every link in a details section.
		expect(
			await item.locator( 'a' ).evaluate( ( a ) => a.getAttributeNames().sort() )
		).toEqual( [ 'href', 'target' ] );
		await expectNoPhpDiagnostics( page );
	} );

	test( 'leaves other plugins, themes and translations alone after install', async ( { page } ) => {
		for ( const pkg of [ 'other-plugin', 'theme', 'translation' ] ) {
			const result = await probe( page, 'post_install', { package: pkg } );

			expect( result.returned, pkg ).toBe( true );
			expect( result.output, pkg ).toBe( '' );
			expect( result.package_left_alone, pkg ).toBe( true );
		}

		const own = await probe( page, 'post_install', { package: 'own' } );
		expect( own.output ).toContain( 'reactivated' );
		expect( own.returned.destination ).toMatch( /\/plugins\/wp-soli-facebook-import-plugin$/ );
	} );

	test( 'shortens the HTTP timeout for its own GitHub requests only', async ( { page } ) => {
		const timeouts = await probe( page, 'timeout' );

		expect( timeouts.github ).toBe( 2 );
		expect( timeouts.other ).toBe( 5 );
	} );

	test( 'serves a second update check from the cached release list', async ( { page } ) => {
		const first = await probe( page, 'check' );
		expect( first.update.new_version ).toBe( '9.0.0' );
		expect( first.github_hits ).toBeGreaterThan( 0 );

		const second = await probe( page, 'check' );
		expect( second.update.new_version ).toBe( '9.0.0' );
		expect( second.github_hits ).toBe( first.github_hits );
	} );
} );
