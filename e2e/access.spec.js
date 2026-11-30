const { test, expect } = require( '@playwright/test' );
const {
	SETTINGS_PAGE,
	loginAndGetNonce,
	loginAs,
	authenticatedRest,
	resetImport,
	importState,
	saveSettings,
	runImport,
	expectNoPhpDiagnostics,
} = require( './helpers' );

const EDITOR = 'fb-editor';

async function failThreeTimes( page ) {
	await saveSettings( page, { pageId: '1001', token: 'invalid-token' } );
	for ( let i = 0; i < 3; i++ ) {
		await runImport( page );
	}
}

async function editorPage( browser ) {
	const context = await browser.newContext();
	const page = await context.newPage();
	await loginAs( page, EDITOR, 'password' );
	return page;
}

async function expectNoAccess( editor ) {
	const response = await editor.goto( SETTINGS_PAGE );
	expect( response.status() ).toBe( 403 );
	await editor.goto( '/wp-admin/' );
	await expectNoPhpDiagnostics( editor );
	await expect( editor.locator( 'a[href="options-general.php?page=soli-facebook-import"]' ) ).toHaveCount( 0 );
	await expect( editor.locator( '#soli-fb-import-error-notice' ) ).toHaveCount( 0 );
}

test.describe( 'Who may manage the import', () => {
	let nonce;
	let editor;

	test.beforeEach( async ( { page } ) => {
		nonce = await loginAndGetNonce( page );
		await resetImport( page, nonce );
		const res = await authenticatedRest( page, nonce, { route: '/soli-fb-e2e/v1/user', method: 'POST', body: { login: EDITOR, role: 'editor' } } );
		expect( res.status ).toBe( 200 );
		editor = res.body;
	} );

	test( 'an editor without the capability sees no page, no warning and gets no mail', async ( { page, browser } ) => {
		await failThreeTimes( page );

		const editorTab = await editorPage( browser );
		await expectNoAccess( editorTab );

		const run = await editorTab.request.post( '/wp-admin/admin-post.php', { form: { action: 'soli_fb_import_run' } } );
		expect( run.status() ).toBe( 403 );
		const connect = await editorTab.request.post( '/wp-admin/admin-post.php', { form: { action: 'soli_fb_import_connect' } } );
		expect( connect.status() ).toBe( 403 );
		const callback = await editorTab.request.get( '/wp-admin/admin-post.php?action=soli_fb_import_oauth&code=x&state=y' );
		expect( callback.status() ).toBe( 403 );

		const { mails } = await importState( page, nonce );
		expect( mails ).toHaveLength( 1 );
		expect( mails[ 0 ].to ).not.toContain( editor.email );
		expect( mails[ 0 ].to ).toContain( 'wordpress@example.com' );
		await editorTab.context().close();
	} );

	test( 'an editor who has the capability sees the page and the warning, and gets the mail', async ( { page, browser } ) => {
		const res = await authenticatedRest( page, nonce, { route: '/soli-fb-e2e/v1/user', method: 'POST', body: { login: EDITOR, role: 'editor', grant: true } } );
		expect( res.status ).toBe( 200 );

		await failThreeTimes( page );

		const editorTab = await editorPage( browser );
		const response = await editorTab.goto( SETTINGS_PAGE );
		expect( response.status() ).toBe( 200 );
		await expectNoPhpDiagnostics( editorTab );
		await expect( editorTab.locator( 'h1' ) ).toHaveText( 'Facebook import' );
		await editorTab.goto( '/wp-admin/' );
		await expect( editorTab.locator( '#soli-fb-import-error-notice' ) ).toContainText( 'The Facebook import is failing.' );

		const { mails } = await importState( page, nonce );
		expect( mails ).toHaveLength( 1 );
		expect( mails[ 0 ].to ).toContain( editor.email );
		expect( mails[ 0 ].to ).toContain( 'wordpress@example.com' );
		await editorTab.context().close();
	} );
} );
