const { test, expect } = require( '@playwright/test' );
const {
	SETTINGS_PAGE,
	loginAndGetNonce,
	resetImport,
	importState,
	saveSettings,
	expectNoPhpDiagnostics,
} = require( './helpers' );

test.describe( 'Settings → Facebook import', () => {
	let nonce;

	test.beforeEach( async ( { page } ) => {
		nonce = await loginAndGetNonce( page );
		await resetImport( page, nonce );
	} );

	test( 'renders without PHP diagnostics and cannot run unconfigured', async ( { page } ) => {
		await page.goto( SETTINGS_PAGE );
		await expect( page.getByRole( 'heading', { name: 'Facebook import', level: 1 } ) ).toBeVisible();
		await expect( page.locator( '#soli-fb-import-run #run' ) ).toBeDisabled();
		await expect( page.locator( '[data-field="next_run"]' ) ).toContainText( 'not scheduled' );
		await expect( page.locator( '#soli-fb-api-version' ) ).toHaveAttribute( 'placeholder', /^v\d+\.0$/ );
		await expectNoPhpDiagnostics( page );
	} );

	test( 'never sends the saved token back to the browser', async ( { page } ) => {
		const token = 'EAAsecretTokenValue0000abcd1234';
		await saveSettings( page, { pageId: '1001', token } );

		await expect( page.locator( '#soli-fb-token' ) ).toHaveValue( '' );
		await expect( page.locator( '#soli-fb-token-state' ) ).toContainText( 'ending in 1234' );
		expect( await page.content() ).not.toContain( token );

		// Saving again with an empty token field keeps the token.
		await saveSettings( page, { pageId: '1001' } );
		const state = await importState( page, nonce );
		expect( state.settings.access_token ).toBe( token );
	} );

	test( 'rejects invalid input and keeps the previous values', async ( { page } ) => {
		await saveSettings( page, { pageId: '1001', token: 'good-token' } );
		await saveSettings( page, { pageId: 'soli-driehuis', apiVersion: '27' } );

		const notice = page.locator( '.notice-error' );
		await expect( notice ).toContainText( 'digits only' );
		await expect( notice ).toContainText( 'Graph API version' );
		const state = await importState( page, nonce );
		expect( state.settings.page_id ).toBe( '1001' );
		expect( state.settings.api_version ).toBe( '' );
	} );

	test( 'schedules the cron event at the chosen interval', async ( { page } ) => {
		await saveSettings( page, { pageId: '1001', token: 'good-token', interval: 'twicedaily' } );
		expect( ( await importState( page, nonce ) ).schedule ).toBe( 'twicedaily' );

		await saveSettings( page, { interval: 'soli_fb_import_15min' } );
		expect( ( await importState( page, nonce ) ).schedule ).toBe( 'soli_fb_import_15min' );
		await expect( page.locator( '[data-field="next_run"]' ) ).not.toContainText( 'not scheduled' );
	} );
} );
