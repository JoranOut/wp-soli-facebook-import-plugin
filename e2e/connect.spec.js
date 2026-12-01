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

const APP_ID = '123456';
const APP_SECRET = '0123456789abcdef0123456789abcdef';

/**
 * Stands in for facebook.com. Playwright does not route redirects, so this
 * catches the plugin's redirect to the login dialog, records the dialog URL and
 * answers the way Facebook does after a login: back to the redirect URI. Any
 * other request to facebook.com is blocked, so a test never reaches the real site.
 */
async function fakeFacebookDialog( page, answer ) {
	const dialogs = [];
	await page.route( /^https:\/\/([a-z0-9-]+\.)*facebook\.com\//, ( route ) => route.abort() );
	await page.route( /\/wp-admin\/admin-post\.php$/, async ( route ) => {
		const request = route.request();
		if ( request.method() !== 'POST' || ! ( request.postData() || '' ).includes( 'action=soli_fb_import_connect' ) ) {
			return route.continue();
		}
		const response = await route.fetch( { maxRedirects: 0 } );
		const dialog = new URL( response.headers().location );
		dialogs.push( dialog );
		const back = new URL( dialog.searchParams.get( 'redirect_uri' ) );
		back.searchParams.set( 'state', answer.state ?? dialog.searchParams.get( 'state' ) );
		for ( const [ key, value ] of Object.entries( answer.params ) ) {
			back.searchParams.set( key, value );
		}
		await route.fulfill( { status: 302, headers: { location: back.toString() } } );
	} );
	return dialogs;
}

async function connect( page ) {
	await page.goto( SETTINGS_PAGE );
	await page.click( '#soli-fb-connect #connect' );
	// PHP output during the callback breaks the redirect and leaves the browser on
	// admin-post.php; that has to fail as a diagnostic, not as a timeout.
	await page.waitForURL( /admin-post\.php\?action=soli_fb_import_oauth|notice=connect/ );
	await page.waitForLoadState();
	await expectNoPhpDiagnostics( page );
	await expect( page ).toHaveURL( /notice=connect/ );
	return page.locator( '#soli-fb-connect-result' );
}

test.describe( 'Connect with Facebook', () => {
	let nonce;

	test.beforeEach( async ( { page } ) => {
		nonce = await loginAndGetNonce( page );
		await resetImport( page, nonce );
	} );

	test( 'needs the app credentials and never sends the app secret back', async ( { page } ) => {
		await saveSettings( page, { pageId: '1001' } );
		await expect( page.locator( '#soli-fb-connect #connect' ) ).toBeDisabled();

		await saveSettings( page, { appId: APP_ID, appSecret: APP_SECRET } );
		await expect( page.locator( '#soli-fb-connect #connect' ) ).toBeEnabled();
		await expect( page.locator( '#soli-fb-app-secret' ) ).toHaveValue( '' );
		await expect( page.locator( '#soli-fb-app-secret-state' ) ).toContainText( 'ending in cdef' );
		expect( await page.content() ).not.toContain( APP_SECRET );
		await expect( page.locator( '#soli-fb-redirect-uri' ) ).toHaveValue( /\/wp-admin\/admin-post\.php\?action=soli_fb_import_oauth$/ );

		await saveSettings( page, { appSecret: 'not-a-secret' } );
		await expect( page.locator( '.notice-error' ) ).toContainText( 'App secret must be 32 characters' );
		expect( ( await importState( page, nonce ) ).settings.app_secret ).toBe( APP_SECRET );
	} );

	test( 'stores a Page token and the data access date, and the import then uses it', async ( { page } ) => {
		await saveSettings( page, { pageId: '1001', appId: APP_ID, appSecret: APP_SECRET } );
		const dialogs = await fakeFacebookDialog( page, { params: { code: 'good-code' } } );

		const result = await connect( page );
		await expect( result ).toHaveClass( /notice-success/ );

		expect( dialogs ).toHaveLength( 1 );
		const dialog = dialogs[ 0 ];
		expect( dialog.pathname ).toBe( '/v27.0/dialog/oauth' );
		expect( dialog.searchParams.get( 'client_id' ) ).toBe( APP_ID );
		expect( dialog.searchParams.get( 'scope' ) ).toBe( 'pages_show_list,pages_read_engagement,pages_read_user_content' );
		expect( dialog.searchParams.get( 'auth_type' ) ).toBe( 'reauthorize' );
		expect( dialog.searchParams.get( 'response_type' ) ).toBe( 'code' );
		expect( dialog.searchParams.get( 'state' ) ).toMatch( /^[A-Za-z0-9]{32}$/ );
		expect( dialog.searchParams.has( 'config_id' ) ).toBe( false );

		const { settings, status, requests, calls } = await importState( page, nonce );
		expect( settings.access_token ).toBe( 'page-token-1001' );
		expect( status.connected_at ).toBeGreaterThan( 0 );
		const days = ( status.data_access_expires - Date.now() / 1000 ) / 86400;
		expect( days ).toBeGreaterThan( 89 );
		expect( days ).toBeLessThan( 91 );
		expect( requests.filter( ( url ) => url.includes( '/oauth/access_token' ) ) ).toHaveLength( 2 );
		expect( requests.some( ( url ) => url.includes( '/debug_token' ) ) ).toBe( true );

		// The app secret and the tokens never travel in a URL.
		expect( requests.some( ( url ) => url.includes( APP_SECRET ) || url.includes( 'access_token=' ) ) ).toBe( false );
		const exchanges = calls.filter( ( call ) => call.url.includes( '/oauth/access_token' ) );
		expect( exchanges.map( ( call ) => call.method ) ).toEqual( [ 'POST', 'POST' ] );
		expect( exchanges[ 0 ].form ).toEqual( expect.arrayContaining( [ 'client_secret', 'code' ] ) );
		expect( exchanges[ 1 ].form ).toEqual( expect.arrayContaining( [ 'client_secret', 'fb_exchange_token' ] ) );
		expect( calls.find( ( call ) => call.url.includes( '/debug_token' ) ).auth ).toBe( `Bearer ${ APP_ID }|${ APP_SECRET }` );

		await expect( page.locator( '[data-field="data_access"]' ) ).toContainText( 'Connected on' );
		await expect( page.locator( '[data-field="data_access"]' ) ).not.toContainText( 'Connect with Facebook again before then' );
		await expect( page.locator( '#soli-fb-connect #connect' ) ).toHaveValue( 'Connect with Facebook again' );

		const run = await runImport( page );
		await expect( run ).toHaveClass( /notice-success/ );
		await expect( run ).toContainText( '1 new post(s)' );
	} );

	test( 'a login configuration ID replaces the scope, and a refused login keeps the token', async ( { page } ) => {
		await saveSettings( page, { pageId: '1001', token: 'good-token', appId: APP_ID, appSecret: APP_SECRET, configId: '987654' } );
		const dialogs = await fakeFacebookDialog( page, { params: { error: 'access_denied', error_reason: 'user_denied', error_description: 'Permissions error' } } );

		const result = await connect( page );
		await expect( result ).toHaveClass( /notice-error/ );
		await expect( result ).toContainText( 'Facebook did not grant access: Permissions error' );

		expect( dialogs[ 0 ].searchParams.get( 'config_id' ) ).toBe( '987654' );
		expect( dialogs[ 0 ].searchParams.has( 'scope' ) ).toBe( false );
		expect( ( await importState( page, nonce ) ).settings.access_token ).toBe( 'good-token' );
	} );

	test( 'rejects a login that does not carry the state this user started with', async ( { page } ) => {
		await saveSettings( page, { pageId: '1001', appId: APP_ID, appSecret: APP_SECRET } );
		await fakeFacebookDialog( page, { state: 'forged-state', params: { code: 'good-code' } } );

		const result = await connect( page );
		await expect( result ).toHaveClass( /notice-error/ );
		await expect( result ).toContainText( 'could not be verified' );

		const { settings, requests } = await importState( page, nonce );
		expect( settings.access_token ).toBe( '' );
		expect( requests.some( ( url ) => url.includes( '/oauth/access_token' ) ) ).toBe( false );
	} );

	test( 'says so when the Facebook account cannot reach the Page', async ( { page } ) => {
		await saveSettings( page, { pageId: '1001', appId: APP_ID, appSecret: APP_SECRET } );
		await fakeFacebookDialog( page, { params: { code: 'no-page-code' } } );

		const result = await connect( page );
		await expect( result ).toHaveClass( /notice-error/ );
		await expect( result ).toContainText( 'cannot reach Page 1001' );
		await expect( result ).not.toContainText( 'long-nopage-token' );
		await expect( result ).not.toContainText( APP_SECRET );
		expect( ( await importState( page, nonce ) ).settings.access_token ).toBe( '' );
	} );

	test( 'warns two weeks before data access ends and mails once', async ( { page } ) => {
		await saveSettings( page, { pageId: '1001', appId: APP_ID, appSecret: APP_SECRET } );
		await fakeFacebookDialog( page, { params: { code: 'good-code' } } );
		await connect( page );

		const soon = Math.floor( Date.now() / 1000 ) + 5 * 86400;
		expect( ( await authenticatedRest( page, nonce, { route: '/soli-fb-e2e/v1/data-access', method: 'POST', body: { expires: soon } } ) ).status ).toBe( 200 );

		await runImport( page );
		await runImport( page );

		const { mails, status } = await importState( page, nonce );
		expect( status.data_access_expires ).toBe( soon );
		const reminders = mails.filter( ( mail ) => mail.subject.includes( 'Reconnect the Facebook import' ) );
		expect( reminders ).toHaveLength( 1 );
		expect( reminders[ 0 ].message ).toContain( 'Connect with Facebook' );

		await page.goto( SETTINGS_PAGE );
		await expect( page.locator( '[data-field="data_access"]' ) ).toContainText( 'Connect with Facebook again before then' );
		await page.goto( '/wp-admin/' );
		await expect( page.locator( '#soli-fb-import-reconnect-notice' ) ).toContainText( 'Connect with Facebook again' );
		await expectNoPhpDiagnostics( page );

		// Connecting again renews the date and clears the warning.
		expect( ( await authenticatedRest( page, nonce, { route: '/soli-fb-e2e/v1/data-access', method: 'POST', body: { expires: soon + 85 * 86400 } } ) ).status ).toBe( 200 );
		await connect( page );
		await page.goto( '/wp-admin/' );
		await expect( page.locator( '#soli-fb-import-reconnect-notice' ) ).toHaveCount( 0 );
	} );
} );
