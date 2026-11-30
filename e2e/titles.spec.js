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

const FLASH = 'gemini-3.8-flash';
const LITE = 'gemini-3.5-flash-lite';

// Page 1008 in the mock, oldest first: titles from the rules alone.
const RULE_TITLES = [
	'Vandaag liet de Pietenband, aangevuld met twirlpietjes…',
	'Zondag 15 november: Bigband Festival in De Volharding',
	'Trots op ons twirlteam!',
	'Muziek op schoot',
];

const key = ( kind ) => `gemini-key-${ kind }-0123456789abcdef`;

test.describe( 'Post titles', () => {
	let nonce;

	test.beforeEach( async ( { page } ) => {
		nonce = await loginAndGetNonce( page );
		await resetImport( page, nonce );
	} );

	async function importPage( page, pageId, geminiKey ) {
		await saveSettings( page, { pageId, token: 'good-token', ...( geminiKey ? { geminiKey } : {} ) } );
		const result = await runImport( page );
		await expect( result ).toHaveClass( /notice-success/ );
		return importState( page, nonce );
	}

	test( 'without a Gemini key, the first line becomes the title, cleaned up', async ( { page } ) => {
		const { posts, gemini } = await importPage( page, '1008' );
		expect( posts.map( ( post ) => post.title ) ).toEqual( RULE_TITLES );
		expect( posts.every( ( post ) => post.title_source === 'rules' ) ).toBe( true );
		expect( gemini ).toHaveLength( 0 );

		await page.goto( SETTINGS_PAGE );
		await expect( page.locator( '[data-field="titles"]' ) ).toContainText( 'off (no API key' );
	} );

	test( 'Gemini Flash writes the title, and the key never leaves the server', async ( { page } ) => {
		const secret = key( 'good' );
		const { posts, gemini } = await importPage( page, '1001', secret );

		expect( posts[ 0 ].title ).toBe( 'Flash: Zaterdag 12 oktober' );
		expect( posts[ 0 ].title_source ).toBe( FLASH );

		expect( gemini ).toHaveLength( 1 );
		const [ call ] = gemini;
		expect( call.model ).toBe( FLASH );
		expect( call.method ).toBe( 'POST' );
		expect( call.key ).toBe( secret );
		expect( call.url ).toBe( `https://generativelanguage.googleapis.com/v1beta/models/${ FLASH }:generateContent` );
		expect( call.text ).toContain( 'Harmonie orkest in de Dorpskerk' );
		expect( call.prompt ).toContain( 'Muziekvereniging Soli' );
		expect( call.prompt ).toContain( 'the way a marketer would' );
		expect( call.config ).toEqual( {
			responseMimeType: 'application/json',
			responseJsonSchema: {
				type: 'object',
				properties: { title: { type: 'string', description: 'The title, at most 70 characters.' } },
				required: [ 'title' ],
				additionalProperties: false,
			},
			maxOutputTokens: 1024,
		} );

		await page.goto( SETTINGS_PAGE );
		await expectNoPhpDiagnostics( page );
		await expect( page.locator( '#soli-fb-gemini-key' ) ).toHaveValue( '' );
		await expect( page.locator( '#soli-fb-gemini-key-state' ) ).toContainText( 'ending in cdef' );
		expect( await page.content() ).not.toContain( secret );
		await expect( page.locator( '[data-field="titles"]' ) ).toContainText( FLASH );
		await expect( page.locator( '[data-field="titles"]' ) ).not.toContainText( 'Failed' );
	} );

	test( 'Flash-Lite takes over when Flash is out of quota, and Flash is not asked again that run', async ( { page } ) => {
		const { posts, gemini } = await importPage( page, '1004', key( 'flashquota' ) );

		expect( posts.map( ( post ) => post.title ) ).toEqual( [ 'Lite: Paging een', 'Lite: Paging twee', 'Lite: Paging drie', 'Lite: Paging vier', 'Lite: Paging vijf' ] );
		expect( posts.every( ( post ) => post.title_source === LITE ) ).toBe( true );
		expect( gemini.filter( ( call ) => call.model === FLASH ) ).toHaveLength( 1 );
		expect( gemini.filter( ( call ) => call.model === LITE ) ).toHaveLength( 5 );

		await page.goto( SETTINGS_PAGE );
		await expect( page.locator( '[data-field="titles"]' ) ).toContainText( LITE );
	} );

	test( 'a per-minute limit is waited out, and Flash still writes every title', async ( { page } ) => {
		const started = Date.now();
		const { posts, gemini } = await importPage( page, '1004', key( 'perminute' ) );

		expect( posts.map( ( post ) => post.title ) ).toEqual( [ 'Flash: Paging een', 'Flash: Paging twee', 'Flash: Paging drie', 'Flash: Paging vier', 'Flash: Paging vijf' ] );
		expect( posts.every( ( post ) => post.title_source === FLASH ) ).toBe( true );
		expect( gemini.filter( ( call ) => call.model === FLASH ) ).toHaveLength( 6 );
		expect( gemini.filter( ( call ) => call.model === LITE ) ).toHaveLength( 0 );
		// 1.2s rounds up to 2, plus a second of margin.
		expect( Date.now() - started ).toBeGreaterThan( 3000 );
	} );

	test( 'Gemini gets only the text of a post, never its photos', async ( { page } ) => {
		const { posts, gemini } = await importPage( page, '1003', key( 'good' ) );
		expect( posts[ 0 ].title_source ).toBe( FLASH );

		expect( gemini ).toHaveLength( 1 );
		const body = JSON.parse( gemini[ 0 ].body );
		expect( body.contents ).toEqual( [ { role: 'user', parts: [ { text: "Wat een avond! Foto's van het concert." } ] } ] );
		expect( gemini[ 0 ].body ).not.toMatch( /inlineData|fileData|fbcdn|ph1003/i );
	} );

	test( 'an answer that is not the requested JSON goes to Flash-Lite', async ( { page } ) => {
		const { posts } = await importPage( page, '1001', key( 'rambling' ) );
		expect( posts[ 0 ].title ).toBe( 'Lite: Zaterdag 12 oktober' );
		expect( posts[ 0 ].title_source ).toBe( LITE );
	} );

	test( 'when Gemini fails, the rules write the title and the import still succeeds', async ( { page } ) => {
		const { posts, gemini, status, mails } = await importPage( page, '1008', key( 'down' ) );

		expect( posts.map( ( post ) => post.title ) ).toEqual( RULE_TITLES );
		expect( posts.every( ( post ) => post.title_source === 'rules' ) ).toBe( true );
		// An overloaded Flash is asked once, not once per post.
		expect( gemini.filter( ( call ) => call.model === FLASH ) ).toHaveLength( 1 );
		expect( gemini.filter( ( call ) => call.model === LITE ) ).toHaveLength( 1 );
		expect( status.consecutive_failures ).toBe( 0 );
		expect( status.last_error ).toBe( '' );
		expect( mails ).toHaveLength( 0 );

		await page.goto( SETTINGS_PAGE );
		const titles = page.locator( '[data-field="titles"]' );
		await expect( titles ).toContainText( 'Failed on' );
		await expect( titles ).toContainText( `${ LITE }: HTTP 429: Quota exceeded` );
		expect( await page.content() ).not.toContain( key( 'down' ) );
	} );

	test( 'rejects a malformed key and can remove the saved one', async ( { page } ) => {
		await saveSettings( page, { geminiKey: 'not a key!' } );
		await expect( page.locator( '.notice-error' ) ).toContainText( 'The Gemini API key contains characters' );
		expect( ( await importState( page, nonce ) ).settings.gemini_api_key ).toBe( '' );

		// Newer AI Studio keys contain a dot.
		const dotted = 'gemini-key-good.AQ-0123456789abcdef';
		await saveSettings( page, { geminiKey: dotted } );
		await expect( page.locator( '.notice-error' ) ).toHaveCount( 0 );
		expect( ( await importState( page, nonce ) ).settings.gemini_api_key ).toBe( dotted );

		await saveSettings( page, { clearGeminiKey: true } );
		expect( ( await importState( page, nonce ) ).settings.gemini_api_key ).toBe( '' );
		await expect( page.locator( '#soli-fb-gemini-key-state' ) ).toContainText( 'Optional.' );
	} );
} );
