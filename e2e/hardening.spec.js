const { test, expect } = require( '@playwright/test' );
const {
	SETTINGS_PAGE,
	loginAndGetNonce,
	authenticatedRest,
	resetImport,
	importState,
	saveSettings,
	runImport,
	expectNoPhpDiagnostics,
} = require( './helpers' );

const GEMINI_KEY = 'gemini-key-good-from-wp-config-0123';
const APP_SECRET = '0123456789abcdef0123456789abcdef';

test.describe( 'Hardening', () => {
	let nonce;

	test.beforeEach( async ( { page } ) => {
		nonce = await loginAndGetNonce( page );
		await resetImport( page, nonce );
	} );

	test( 'markup in the first line never reaches the title', async ( { page } ) => {
		await saveSettings( page, { pageId: '1010', token: 'good-token' } );
		const result = await runImport( page );
		await expect( result ).toHaveClass( /notice-success/ );

		const { posts } = await importState( page, nonce );
		expect( posts ).toHaveLength( 1 );
		expect( posts[ 0 ].title_source ).toBe( 'rules' );
		expect( posts[ 0 ].title ).toBe( 'Open repetitie vrijdag in de Dorpskerk' );
	} );

	test( 'downloads images only over https from Facebook hosts, and not above the size limit', async ( { page } ) => {
		await saveSettings( page, { pageId: '1009', token: 'good-token' } );
		const result = await runImport( page );
		await expect( result ).toContainText( 'attempt 1 of 3' );
		await expect( result ).toContainText( 'not an https address on a Facebook host' );
		await expect( result ).toContainText( 'larger than 25 MB' );

		const { posts, downloads, media_count: mediaCount } = await importState( page, nonce );
		expect( posts ).toHaveLength( 0 );
		expect( mediaCount ).toBe( 1 );
		expect( downloads.some( ( url ) => url.includes( 'images.example.org' ) ) ).toBe( false );
		expect( downloads.some( ( url ) => url.startsWith( 'http:' ) ) ).toBe( false );
	} );

	test( 'secrets set in wp-config.php stay out of the database and the form', async ( { page } ) => {
		const res = await authenticatedRest( page, nonce, {
			route: '/soli-fb-e2e/v1/constants',
			method: 'POST',
			body: {
				constants: {
					SOLI_FB_IMPORT_ACCESS_TOKEN: 'good-token',
					SOLI_FB_IMPORT_APP_SECRET: APP_SECRET,
					SOLI_FB_IMPORT_GEMINI_API_KEY: GEMINI_KEY,
				},
			},
		} );
		expect( res.status ).toBe( 200 );

		await page.goto( SETTINGS_PAGE );
		await expectNoPhpDiagnostics( page );
		for ( const [ field, constant ] of [
			[ 'soli-fb-token', 'SOLI_FB_IMPORT_ACCESS_TOKEN' ],
			[ 'soli-fb-app-secret', 'SOLI_FB_IMPORT_APP_SECRET' ],
			[ 'soli-fb-gemini-key', 'SOLI_FB_IMPORT_GEMINI_API_KEY' ],
		] ) {
			await expect( page.locator( `#${ field }` ) ).toHaveCount( 0 );
			await expect( page.locator( `#${ field }-state` ) ).toContainText( `Set in wp-config.php with ${ constant }` );
		}
		const html = await page.content();
		for ( const secret of [ 'good-token', APP_SECRET, GEMINI_KEY ] ) {
			expect( html ).not.toContain( secret );
		}

		await saveSettings( page, { pageId: '1001', appId: '123456' } );
		const { settings } = await importState( page, nonce );
		expect( settings.page_id ).toBe( '1001' );
		expect( settings.access_token ).toBe( '' );
		expect( settings.app_secret ).toBe( '' );
		expect( settings.gemini_api_key ).toBe( '' );

		// The constants are what the import uses.
		const result = await runImport( page );
		await expect( result ).toHaveClass( /notice-success/ );
		const { posts, gemini, status } = await importState( page, nonce );
		expect( posts ).toHaveLength( 1 );
		expect( posts[ 0 ].title_source ).toBe( 'gemini-3.8-flash' );
		expect( gemini[ 0 ].key ).toBe( GEMINI_KEY );
		expect( status.data_access_expires ).toBeGreaterThan( 0 );
	} );
} );
