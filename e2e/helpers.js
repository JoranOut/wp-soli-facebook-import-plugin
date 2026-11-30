/**
 * Shared helpers for the Soli Facebook Import e2e tests.
 *
 * REST requests go through `?rest_route=` so they work with any permalink
 * structure (see the root CLAUDE.md).
 */

const { expect } = require( '@playwright/test' );

const ADMIN_USER = 'admin';
const ADMIN_PASSWORD = 'password';

/**
 * Path fragment that identifies this plugin's own PHP files, used to scope the
 * softer PHP diagnostics so unrelated core or theme noise cannot turn CI red.
 */
const PLUGIN_PHP_FILES = 'wp-soli-facebook-import-plugin/';

/** Diagnostics that are never acceptable, wherever they come from. */
const FATAL_ERROR_PATTERN = /Fatal error|Parse error/i;

/** Softer diagnostics, but only when they point at this plugin's files. */
const PLUGIN_DIAGNOSTIC_PATTERN = new RegExp(
	'(Warning|Notice|Deprecated):[^\\n]*(' + PLUGIN_PHP_FILES + ')',
	'i'
);

/**
 * Reads the body text of the current page twice, for the two assertions below.
 *
 * Both reads use `textContent`, NOT `innerText`. `innerText` reflects
 * *rendered* text, so it silently omits anything inside an element that is
 * hidden — a container that ships `display: none` until JavaScript reveals it,
 * a collapsed panel, an inactive tab. A PHP diagnostic emitted inside such a
 * container is then invisible to the assertion, which passes vacuously. That is
 * not hypothetical: measured in `wp-soli-ticket-scanner-plugin`, whose template
 * ships `#pin-screen` and `#scanner-screen` hidden, one injected error produced
 * 3 failures via `textContent` and only 2 via `innerText`. Do not "optimise"
 * this back to `innerText`.
 *
 * The two reads differ only in whether script/style sources are included, and
 * that difference is deliberate in both directions:
 *
 * - `markup` (a body clone with `script, style, template, noscript` removed)
 *   feeds `PLUGIN_DIAGNOSTIC_PATTERN`. That pattern matches *within a line*
 *   (`[^\n]*`), and wp-admin prints large single-line JSON blobs into inline
 *   scripts, so a string containing `Warning:` near a plugin path could match
 *   script text and turn CI red for nothing. The path-scoped pattern must NOT
 *   see script text. Scoping the read is the right fix; loosening the pattern
 *   to tolerate script noise would blunt the diagnostic itself.
 *
 * - `full` (the live body, scripts included) feeds `FATAL_ERROR_PATTERN`. That
 *   pattern must see script text: a fatal thrown while an inline script is
 *   being printed lands inside that `<script>` node, and a stripped clone would
 *   lose it. `Fatal error` / `Parse error` are also far less likely than
 *   `Warning:` to appear in legitimate script source.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<{full: string, markup: string}>} Full body text, and body
 *                                                   text with script/style
 *                                                   sources removed.
 */
function readBodyText( page ) {
	return page.evaluate( () => {
		const clone = document.body.cloneNode( true );
		clone
			.querySelectorAll( 'script, style, template, noscript' )
			.forEach( ( node ) => node.remove() );

		return {
			full: document.body.textContent || '',
			markup: clone.textContent || '',
		};
	} );
}

/**
 * Asserts that the currently loaded page contains no PHP diagnostics.
 *
 * `WP_DEBUG` and `WP_DEBUG_DISPLAY` are enabled for the wp-env `tests`
 * environment (see `.wp-env.json`), so PHP diagnostics are printed into the
 * rendered document. Anything PHP emits before `<html>` or inside `<head>` is
 * relocated into the body by the HTML parser, so reading the body text catches
 * diagnostics from any point in the request.
 *
 * See `readBodyText()` for why this reads `textContent` and not `innerText`,
 * and why the two assertions read different bodies.
 *
 * @param {import('@playwright/test').Page} page
 */
async function expectNoPhpDiagnostics( page ) {
	const url = page.url();
	const { full, markup } = await readBodyText( page );

	expect( full, `PHP fatal/parse error rendered by ${ url }` ).not.toMatch(
		FATAL_ERROR_PATTERN
	);
	expect(
		markup,
		`PHP warning/notice/deprecation from this plugin rendered by ${ url }`
	).not.toMatch( PLUGIN_DIAGNOSTIC_PATTERN );
}

/**
 * Builds a REST URL that works with plain permalinks.
 *
 * @param {string} route REST route, e.g. `/soli_featured_image/v1/options`.
 * @return {string} Relative URL.
 */
function restUrl( route ) {
	return '/?rest_route=' + encodeURIComponent( route );
}

/**
 * Logs in as the wp-env administrator.
 *
 * @param {import('@playwright/test').Page} page
 */
async function loginAsAdmin( page ) {
	await loginAs( page, ADMIN_USER, ADMIN_PASSWORD );
}

async function loginAs( page, user, password ) {
	await page.goto( '/wp-login.php' );
	await page.fill( '#user_login', user );
	await page.fill( '#user_pass', password );
	await page.click( '#wp-submit' );
	await page.waitForURL( /wp-admin/ );
}

/**
 * Logs in and returns a REST nonce for cookie authenticated requests.
 *
 * WordPress only accepts cookie authentication for the REST API when a valid
 * `wp_rest` nonce is supplied, so the nonce is read from the admin page that
 * WordPress prints it on.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<string>} The `wp_rest` nonce.
 */
async function loginAndGetNonce( page ) {
	await loginAsAdmin( page );

	// post-new.php reliably enqueues wp-api-fetch / wp-api-request, which is
	// what prints `wpApiSettings` (including the nonce) into the page.
	await page.goto( '/wp-admin/post-new.php?post_type=page' );
	await page.waitForFunction(
		() => !! ( window.wpApiSettings && window.wpApiSettings.nonce )
	);

	return page.evaluate( () => window.wpApiSettings.nonce );
}

/**
 * Performs an authenticated REST request from inside the logged-in browser
 * context.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          nonce
 * @param {Object}                          options
 * @param {string}                          options.route  REST route.
 * @param {string}                          [options.method] HTTP method.
 * @param {*}                               [options.body]   JSON body.
 * @return {Promise<{status: number, body: *}>} Status code and parsed body.
 */
async function authenticatedRest( page, nonce, { route, method = 'GET', body } ) {
	return page.evaluate(
		async ( { url, method: httpMethod, nonce: restNonce, body: payload } ) => {
			const response = await fetch( url, {
				method: httpMethod,
				headers: {
					'Content-Type': 'application/json',
					'X-WP-Nonce': restNonce,
				},
				credentials: 'same-origin',
				body:
					payload === undefined
						? undefined
						: JSON.stringify( payload ),
			} );

			let parsed = null;
			try {
				parsed = await response.json();
			} catch {
				parsed = null;
			}

			return { status: response.status, body: parsed };
		},
		{ url: restUrl( route ), method, nonce, body }
	);
}


const SETTINGS_PAGE = '/wp-admin/options-general.php?page=soli-facebook-import';

/**
 * Deletes everything the importer made and resets its options, through the
 * test-only route in e2e/fixtures/mu-plugins/mock-facebook-graph.php.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          nonce
 */
async function resetImport( page, nonce ) {
	const res = await authenticatedRest( page, nonce, { route: '/soli-fb-e2e/v1/reset', method: 'POST' } );
	expect( res.status ).toBe( 200 );
}

/**
 * Imported posts, logged Graph requests, captured mail and the cron schedule.
 *
 * @param {import('@playwright/test').Page} page
 * @param {string}                          nonce
 */
async function importState( page, nonce ) {
	const res = await authenticatedRest( page, nonce, { route: '/soli-fb-e2e/v1/state' } );
	expect( res.status ).toBe( 200 );
	return res.body;
}

/**
 * Fills in the settings form and saves it.
 *
 * @param {import('@playwright/test').Page} page
 * @param {Object}                          settings
 */
async function saveSettings( page, { pageId, token, interval, sinceDate, apiVersion, appId, appSecret, configId, postStatus, geminiKey, clearGeminiKey } ) {
	await page.goto( SETTINGS_PAGE );
	if ( postStatus !== undefined ) {
		await page.selectOption( '#soli-fb-post-status', postStatus );
	}
	if ( geminiKey !== undefined ) {
		await page.fill( '#soli-fb-gemini-key', geminiKey );
	}
	if ( clearGeminiKey ) {
		await page.check( 'input[name="clear_gemini_api_key"]' );
	}
	if ( appId !== undefined ) {
		await page.fill( '#soli-fb-app-id', appId );
	}
	if ( appSecret !== undefined ) {
		await page.fill( '#soli-fb-app-secret', appSecret );
	}
	if ( configId !== undefined ) {
		await page.fill( '#soli-fb-config-id', configId );
	}
	if ( pageId !== undefined ) {
		await page.fill( '#soli-fb-page-id', pageId );
	}
	if ( token !== undefined ) {
		await page.fill( '#soli-fb-token', token );
	}
	if ( interval !== undefined ) {
		await page.selectOption( '#soli-fb-interval', interval );
	}
	if ( sinceDate !== undefined ) {
		await page.fill( '#soli-fb-since', sinceDate );
	}
	if ( apiVersion !== undefined ) {
		await page.fill( '#soli-fb-api-version', apiVersion );
	}
	await page.click( '#soli-fb-import-settings #submit' );
	await page.waitForURL( /notice=(saved|invalid)/ );
	await expectNoPhpDiagnostics( page );
}

/**
 * Clicks "Run import now" and returns the result notice.
 *
 * @param {import('@playwright/test').Page} page
 * @return {Promise<import('@playwright/test').Locator>} The result notice.
 */
async function runImport( page ) {
	await page.goto( SETTINGS_PAGE );
	await page.click( '#soli-fb-import-run #run' );
	// The import runs inside admin-post.php. Output from PHP breaks the redirect
	// and leaves the browser there, so read that page before expecting the redirect.
	await page.waitForURL( /admin-post\.php|notice=ran/ );
	await expectNoPhpDiagnostics( page );
	await expect( page ).toHaveURL( /notice=ran/ );
	return page.locator( '#soli-fb-run-result' );
}

module.exports = {
	ADMIN_USER,
	ADMIN_PASSWORD,
	PLUGIN_PHP_FILES,
	FATAL_ERROR_PATTERN,
	PLUGIN_DIAGNOSTIC_PATTERN,
	SETTINGS_PAGE,
	restUrl,
	loginAsAdmin,
	loginAs,
	loginAndGetNonce,
	authenticatedRest,
	expectNoPhpDiagnostics,
	resetImport,
	importState,
	saveSettings,
	runImport,
};
