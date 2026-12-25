const { test, expect } = require( '@playwright/test' );
const {
	loginAndGetNonce,
	authenticatedRest,
	resetImport,
	importState,
	saveSettings,
	runImport,
} = require( './helpers' );

const NAMES = [ 'Bigband', 'Harmonie', 'Pietenband', 'TwirlTeam' ];
const FLASH = 'gemini-3.8-flash';

const sorted = ( list ) => [ ...list ].sort();
const byTitle = ( posts, start ) => posts.find( ( post ) => post.title.includes( start ) );

test.describe( 'Orchestras of imported posts', () => {
	let nonce;

	test.beforeEach( async ( { page } ) => {
		nonce = await loginAndGetNonce( page );
		await resetImport( page, nonce );
	} );

	async function createOrchestras( page, images = NAMES ) {
		const res = await authenticatedRest( page, nonce, { route: '/soli-fb-e2e/v1/orchestras', method: 'POST', body: { names: NAMES, images } } );
		expect( res.status ).toBe( 200 );
		return res.body;
	}

	async function importPage( page, pageId, geminiKey ) {
		await saveSettings( page, { pageId, token: 'good-token', ...( geminiKey ? { geminiKey } : {} ) } );
		await expect( await runImport( page ) ).toHaveClass( /notice-success/ );
		return importState( page, nonce );
	}

	test( 'without Gemini, an orchestra named in the text is chosen, otherwise all, and its image becomes the featured image', async ( { page } ) => {
		const orchestras = await createOrchestras( page );
		const { posts } = await importPage( page, '1008' );

		const pieten = byTitle( posts, 'Pietenband' );
		expect( pieten.category_names ).toEqual( [ 'Pietenband' ] );
		expect( pieten.featured ).toBe( orchestras.Pietenband.image );

		expect( byTitle( posts, 'Bigband Festival' ).category_names ).toEqual( [ 'Bigband' ] );
		expect( byTitle( posts, 'twirlteam' ).category_names ).toEqual( [ 'TwirlTeam' ] );

		const all = byTitle( posts, 'Muziek op schoot' );
		expect( sorted( all.category_names ) ).toEqual( NAMES );
		expect( NAMES.map( ( name ) => orchestras[ name ].image ) ).toContain( all.featured );
	} );

	test( 'Gemini picks the orchestras in the same call as the title, from the known names only', async ( { page } ) => {
		await createOrchestras( page );
		const { posts, gemini } = await importPage( page, '1008', 'gemini-key-good-0123456789abcdef' );

		expect( gemini ).toHaveLength( 4 );
		const schema = gemini[ 0 ].config.responseJsonSchema;
		expect( schema.required ).toEqual( [ 'title', 'orchestras' ] );
		expect( schema.properties.orchestras.items.enum ).toEqual( [ ...NAMES, 'all', 'none' ] );
		expect( gemini[ 0 ].prompt ).toContain( 'choosing only from this list: Bigband, Harmonie, Pietenband, TwirlTeam.' );
		expect( posts.every( ( post ) => post.title_source === FLASH ) ).toBe( true );

		// The mock adds Pietenband for Sinterklaas, which the text rules would miss.
		expect( sorted( byTitle( posts, 'Trots op' ).category_names ) ).toEqual( [ 'Pietenband', 'TwirlTeam' ] );
		// "none" selects every orchestra.
		expect( sorted( byTitle( posts, 'MUZIEK OP SCHOOT' ).category_names ) ).toEqual( NAMES );
	} );

	test( 'a Facebook photo stays the featured image, and an orchestra without a fallback image leaves none', async ( { page } ) => {
		const orchestras = await createOrchestras( page, [ 'Harmonie' ] );

		let { posts } = await importPage( page, '1008' );
		expect( byTitle( posts, 'Bigband Festival' ).featured ).toBe( 0 );
		expect( byTitle( posts, 'Muziek op schoot' ).featured ).toBe( orchestras.Harmonie.image );

		( { posts } = await importPage( page, '1002' ) );
		const poster = byTitle( posts, 'Nieuwe poster' );
		expect( sorted( poster.category_names ) ).toEqual( NAMES );
		expect( poster.featured ).toBeGreaterThan( 0 );
		expect( poster.featured ).not.toBe( orchestras.Harmonie.image );
		expect( poster.attached ).toContain( poster.featured );
	} );

	test( 'an update that drops the photo gets a fallback image and keeps it on the next update', async ( { page } ) => {
		const orchestras = await createOrchestras( page );
		const images = NAMES.map( ( name ) => orchestras[ name ].image );
		await importPage( page, '1011' );

		const edit = async ( version ) => {
			const res = await authenticatedRest( page, nonce, { route: '/soli-fb-e2e/v1/edit', method: 'POST', body: { version } } );
			expect( res.status ).toBe( 200 );
			await expect( await runImport( page ) ).toContainText( 'updated' );
			return ( await importState( page, nonce ) ).posts.find( ( post ) => post.fb_id === '1011_1' );
		};

		const photoless = await edit( 3 );
		expect( photoless.content ).toContain( 'Vierde versie' );
		expect( images ).toContain( photoless.featured );

		const again = await edit( 4 );
		expect( again.content ).toContain( 'Vijfde versie' );
		expect( again.featured ).toBe( photoless.featured );
	} );
} );
