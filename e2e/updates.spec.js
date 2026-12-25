const { test, expect } = require( '@playwright/test' );
const {
	loginAndGetNonce,
	authenticatedRest,
	resetImport,
	importState,
	saveSettings,
	runImport,
} = require( './helpers' );

/**
 * Attachment ids in the carousel block of the post content, or null when the
 * content has no carousel.
 */
function carouselIds( content ) {
	const match = content.match( /<!-- wp:soli\/image-carousel (\{.*?\}) \/-->/ );
	return match ? JSON.parse( match[ 1 ] ).images.map( ( image ) => image.id ) : null;
}

const byFbId = ( posts, n ) => posts.find( ( post ) => post.fb_id === `1011_${ n }` );

test.describe( 'Updating posts that changed on Facebook', () => {
	let nonce;

	test.beforeEach( async ( { page } ) => {
		nonce = await loginAndGetNonce( page );
		await resetImport( page, nonce );
		await saveSettings( page, { pageId: '1011', token: 'good-token' } );
		await expect( await runImport( page ) ).toContainText( '3 new post(s)' );
	} );

	async function editOnFacebook( page, version ) {
		const res = await authenticatedRest( page, nonce, { route: '/soli-fb-e2e/v1/edit', method: 'POST', body: { version } } );
		expect( res.status ).toBe( 200 );
	}

	async function editHere( page, id, body ) {
		const res = await authenticatedRest( page, nonce, { route: `/wp/v2/posts/${ id }`, method: 'POST', body } );
		expect( res.status ).toBe( 200 );
	}

	test( 'a changed post is updated, every time it changes', async ( { page } ) => {
		const before = ( await importState( page, nonce ) ).posts;
		const title = byFbId( before, 1 ).title;

		await editOnFacebook( page, 1 );
		const first = await runImport( page );
		await expect( first ).toHaveClass( /notice-success/ );
		await expect( first ).toContainText( '0 new post(s), 2 already imported. 2 post(s) updated' );

		let { posts } = await importState( page, nonce );
		let post = byFbId( posts, 1 );
		expect( post.title ).toBe( title );
		expect( post.template ).toBe( 'single-aankondiging' );
		expect( post.content ).toContain( 'Tweede versie, nu met twee foto' );
		expect( post.content ).not.toContain( 'Eerste versie' );
		const [ a, b ] = carouselIds( post.content );
		expect( post.featured ).toBe( a );
		expect( post.attached ).toEqual( [ a, b ] );
		expect( byFbId( posts, 2 ).content ).toContain( 'Tekst op Facebook aangepast' );
		// 40 days old: outside the update window.
		expect( byFbId( posts, 3 ).content ).not.toContain( 'aangepast' );

		await editOnFacebook( page, 2 );
		await expect( await runImport( page ) ).toContainText( '1 post(s) updated' );

		( { posts } = await importState( page, nonce ) );
		post = byFbId( posts, 1 );
		expect( post.content ).toContain( 'Derde versie, alleen foto B' );
		expect( carouselIds( post.content ) ).toBeNull();
		expect( post.featured ).toBe( b );
		expect( ( await importState( page, nonce ) ).media_count ).toBe( 2 );

		const idle = await runImport( page );
		await expect( idle ).toContainText( '0 new post(s), 2 already imported.' );
		await expect( idle ).not.toContainText( 'updated' );
	} );

	test( 'a post edited here is left alone, a new title is not an edit', async ( { page } ) => {
		const { posts } = await importState( page, nonce );
		const one = byFbId( posts, 1 );
		const two = byFbId( posts, 2 );
		await editHere( page, one.id, { content: '<!-- wp:paragraph --><p>Hier herschreven</p><!-- /wp:paragraph -->' } );
		await editHere( page, two.id, { title: 'Eigen titel' } );

		await editOnFacebook( page, 1 );
		const result = await runImport( page );
		await expect( result ).toContainText( '1 post(s) updated' );
		await expect( result.locator( '.soli-fb-kept a' ) ).toHaveText( [ one.title ] );

		const after = ( await importState( page, nonce ) ).posts;
		expect( byFbId( after, 1 ).content ).toContain( 'Hier herschreven' );
		expect( byFbId( after, 2 ).content ).toContain( 'Tekst op Facebook aangepast' );
		expect( byFbId( after, 2 ).title ).toBe( 'Eigen titel' );

		// Reported once per Facebook change, not on every run.
		await expect( ( await runImport( page ) ).locator( '.soli-fb-kept' ) ).toHaveCount( 0 );
	} );

	test( 'publishing the draft in the editor does not count as an edit', async ( { page } ) => {
		const one = byFbId( ( await importState( page, nonce ) ).posts, 1 );

		await page.goto( `/wp-admin/post.php?post=${ one.id }&action=edit` );
		await page.waitForFunction( () => window.wp?.data?.select( 'core/editor' )?.getCurrentPostId() );
		await page.evaluate( async () => {
			const { dispatch, select } = window.wp.data;
			dispatch( 'core/editor' ).editPost( { status: 'publish' } );
			await dispatch( 'core/editor' ).savePost();
			if ( select( 'core/editor' ).didPostSaveRequestFail() ) {
				throw new Error( 'Saving failed' );
			}
		} );

		await editOnFacebook( page, 1 );
		await expect( await runImport( page ) ).toContainText( '2 post(s) updated' );

		const post = byFbId( ( await importState( page, nonce ) ).posts, 1 );
		expect( post.status ).toBe( 'publish' );
		expect( post.content ).toContain( 'Tweede versie' );
	} );

	test( 'without the Aankondiging template in the theme, posts import without it and get it on their next update', async ( { page } ) => {
		await resetImport( page, nonce );
		const offer = async ( offered ) => {
			const res = await authenticatedRest( page, nonce, { route: '/soli-fb-e2e/v1/template', method: 'POST', body: { offered } } );
			expect( res.status ).toBe( 200 );
		};
		await offer( false );
		await saveSettings( page, { pageId: '1011', token: 'good-token' } );
		await expect( await runImport( page ) ).toContainText( '3 new post(s)' );
		let { posts } = await importState( page, nonce );
		expect( posts.map( ( post ) => post.template ) ).toEqual( [ '', '', '' ] );

		await offer( true );
		await editOnFacebook( page, 1 );
		await expect( await runImport( page ) ).toContainText( '2 post(s) updated' );
		( { posts } = await importState( page, nonce ) );
		expect( byFbId( posts, 1 ).template ).toBe( 'single-aankondiging' );
		expect( byFbId( posts, 3 ).template ).toBe( '' );
	} );

	test( 'a post deleted here is not imported again', async ( { page } ) => {
		const one = byFbId( ( await importState( page, nonce ) ).posts, 1 );
		const res = await authenticatedRest( page, nonce, { route: `/wp/v2/posts/${ one.id }`, method: 'DELETE', body: { force: true } } );
		expect( res.status ).toBe( 200 );

		await editOnFacebook( page, 1 );
		await expect( await runImport( page ) ).toContainText( '0 new post(s), 1 already imported. 1 post(s) updated' );
		const { posts } = await importState( page, nonce );
		expect( posts.map( ( post ) => post.fb_id ).sort() ).toEqual( [ '1011_2', '1011_3' ] );
	} );
} );
