const { test, expect } = require( '@playwright/test' );
const {
	SETTINGS_PAGE,
	loginAndGetNonce,
	resetImport,
	importState,
	saveSettings,
	runImport,
	expectNoPhpDiagnostics,
} = require( './helpers' );

test.describe( 'Import failures are visible', () => {
	let nonce;

	test.beforeEach( async ( { page } ) => {
		nonce = await loginAndGetNonce( page );
		await resetImport( page, nonce );
	} );

	test( 'an invalid token shows in admin, mails once after three failures and clears on success', async ( { page } ) => {
		await saveSettings( page, { pageId: '1001', token: 'invalid-token' } );

		const result = await runImport( page );
		await expect( result ).toHaveClass( /notice-error/ );
		await expect( result ).toContainText( 'access token is invalid or has expired' );
		await expect( result ).not.toContainText( 'invalid-token' );
		await expect( page.locator( '[data-field="last_error"]' ) ).toContainText( 'Graph API error 190' );
		await expect( page.locator( '[data-field="last_success"]' ) ).toHaveText( 'never' );

		await page.goto( '/wp-admin/' );
		await expect( page.locator( '#soli-fb-import-error-notice' ) ).toContainText( 'The Facebook import is failing.' );
		await expectNoPhpDiagnostics( page );

		await runImport( page );
		expect( ( await importState( page, nonce ) ).mails ).toHaveLength( 0 );
		await runImport( page );
		await runImport( page );
		const { mails, posts } = await importState( page, nonce );
		expect( posts ).toHaveLength( 0 );
		expect( mails ).toHaveLength( 1 );
		expect( mails[ 0 ].subject ).toContain( 'Facebook import failed 3 times in a row' );
		expect( mails[ 0 ].message ).toContain( 'access token is invalid or has expired' );
		await page.goto( SETTINGS_PAGE );
		await expect( page.locator( '[data-field="last_error"]' ) ).toContainText( '4 failed runs in a row' );

		await saveSettings( page, { token: 'good-token' } );
		await expect( await runImport( page ) ).toHaveClass( /notice-success/ );
		await expect( page.locator( '[data-field="last_error"]' ) ).toHaveText( 'none' );
		await page.goto( '/wp-admin/' );
		await expect( page.locator( '#soli-fb-import-error-notice' ) ).toHaveCount( 0 );
	} );

	test( 'an image that cannot be downloaded is retried, then imported without', async ( { page } ) => {
		await saveSettings( page, { pageId: '1007', token: 'good-token' } );

		for ( const attempt of [ 1, 2 ] ) {
			const result = await runImport( page );
			await expect( result ).toContainText( 'could not be downloaded' );
			await expect( result ).toContainText( `attempt ${ attempt } of 3` );
			expect( ( await importState( page, nonce ) ).posts ).toHaveLength( 0 );
		}

		const result = await runImport( page );
		await expect( result ).toContainText( 'imported without 1 image(s) after 3 attempts' );
		const { posts } = await importState( page, nonce );
		expect( posts ).toHaveLength( 1 );
		expect( posts[ 0 ].featured ).toBe( 0 );
		expect( posts[ 0 ].missing_images ).toBe( 1 );
	} );

	test( 'a wrong Page ID is reported', async ( { page } ) => {
		await saveSettings( page, { pageId: '9999', token: 'good-token' } );
		const result = await runImport( page );
		await expect( result ).toContainText( 'Check the Page ID' );
	} );
} );
