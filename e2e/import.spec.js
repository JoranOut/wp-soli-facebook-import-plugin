const { spawnSync } = require( 'child_process' );
const { test, expect } = require( '@playwright/test' );
const {
	loginAndGetNonce,
	authenticatedRest,
	resetImport,
	importState,
	saveSettings,
	runImport,
	expectNoPhpDiagnostics,
} = require( './helpers' );

/**
 * Attachment ids in the carousel block of the post content, or null when the
 * content has no carousel.
 */
function carouselIds( content ) {
	const match = content.match( /<!-- wp:soli\/image-carousel (\{.*?\}) \/-->/ );
	return match ? JSON.parse( match[ 1 ] ).images.map( ( image ) => image.id ) : null;
}

/**
 * The Authorization header of the first logged Graph call whose URL contains $fragment.
 */
function bearer( calls, fragment ) {
	return calls.find( ( call ) => decodeURIComponent( call.url ).includes( fragment ) )?.auth;
}

/**
 * Names of the top-level blocks in the post content, in order.
 */
function blockNames( content ) {
	return [ ...content.matchAll( /<!-- wp:([a-z0-9/-]+)/g ) ].map( ( match ) => ( match[ 1 ].includes( '/' ) ? match[ 1 ] : `core/${ match[ 1 ] }` ) );
}

const FEATURED_IMAGE_BLOCK = '<!-- wp:soli/featured-image {"lock":{"move":true,"remove":true}} /-->';

test.describe( 'Importing Facebook posts', () => {
	let nonce;

	test.beforeEach( async ( { page } ) => {
		nonce = await loginAndGetNonce( page );
		await resetImport( page, nonce );
	} );

	async function importPage( page, pageId, extra = {} ) {
		await saveSettings( page, { pageId, token: 'good-token', ...extra } );
		return runImport( page );
	}

	test( 'text-only post becomes a draft with paragraphs and clickable links', async ( { page } ) => {
		const result = await importPage( page, '1001' );
		await expect( result ).toHaveClass( /notice-success/ );
		await expect( result ).toContainText( '1 new post(s)' );

		const { posts, requests, calls } = await importState( page, nonce );
		expect( posts ).toHaveLength( 1 );
		const [ post ] = posts;
		expect( post.status ).toBe( 'draft' );
		expect( post.social_share ).toBe( false );
		expect( post.title ).toBe( 'Zaterdag 12 oktober speelt het Harmonie orkest in de Dorpskerk.' );
		expect( post.date_gmt ).toBe( '2026-10-05 18:30:00' );
		expect( post.fb_id ).toBe( '1001_1' );
		expect( post.permalink ).toBe( 'https://www.facebook.com/1001/posts/1' );
		expect( post.created_time ).toBe( '2026-10-05T18:30:00+0000' );
		expect( post.featured ).toBe( 0 );
		expect( post.template ).toBe( 'single-aankondiging' );
		expect( post.content.startsWith( FEATURED_IMAGE_BLOCK ) ).toBe( true );
		expect( blockNames( post.content ) ).toEqual( [ 'soli/featured-image', 'core/paragraph', 'core/paragraph' ] );
		expect( post.content ).toContain( '<a href="https://soli.nl/concert?id=12&#038;ref=fb" rel="nofollow">' );
		expect( post.content ).toContain( 'Tot dan!' );
		expect( carouselIds( post.content ) ).toBeNull();

		// The documented fields, through the Page token from /me/accounts.
		const postsRequest = decodeURIComponent( requests.find( ( url ) => url.includes( '/1001/posts' ) ) );
		expect( postsRequest ).toContain( 'fields=message,created_time,permalink_url,attachments{type,media,subattachments,description,target}' );
		expect( postsRequest ).not.toContain( 'access_token' );
		expect( bearer( calls, '/1001/posts' ) ).toBe( 'Bearer page-token-1001' );
		expect( requests[ 0 ] ).toContain( '/me/accounts' );
		expect( bearer( calls, '/me/accounts' ) ).toBe( 'Bearer good-token' );
	} );

	test( 'a user token with Page access through a Business portfolio gets the Page token from the Page node', async ( { page } ) => {
		const result = await importPage( page, '1001', { token: 'business-token' } );
		await expect( result ).toHaveClass( /notice-success/ );
		await expect( result ).toContainText( '1 new post(s)' );

		const { requests, calls } = await importState( page, nonce );
		expect( requests[ 0 ] ).toContain( '/me/accounts' );
		expect( decodeURIComponent( requests[ 1 ] ) ).toContain( '/1001?fields=access_token' );
		expect( bearer( calls, '/1001/posts' ) ).toBe( 'Bearer page-token-1001' );
	} );

	test( 'a Page token pasted directly (Graph API Explorer route) also imports', async ( { page } ) => {
		const result = await importPage( page, '1001', { token: 'page-token-1001' } );
		await expect( result ).toHaveClass( /notice-success/ );
		await expect( result ).toContainText( '1 new post(s)' );

		const { posts, requests, calls, status } = await importState( page, nonce );
		expect( posts ).toHaveLength( 1 );
		expect( requests[ 0 ] ).toContain( '/me/accounts' );
		expect( bearer( calls, '/1001/posts' ) ).toBe( 'Bearer page-token-1001' );
		expect( status.last_error ).toBeFalsy();
	} );

	test( 'single image becomes the featured image, in its largest size, without a carousel', async ( { page } ) => {
		await importPage( page, '1002' );
		const { posts } = await importState( page, nonce );
		expect( posts ).toHaveLength( 1 );
		const [ post ] = posts;
		expect( post.title ).toBe( 'Nieuwe poster voor het najaarsconcert!' );
		expect( post.featured ).toBeGreaterThan( 0 );
		expect( post.attached ).toEqual( [ post.featured ] );
		expect( post.featured_width ).toBe( 1600 );
		expect( carouselIds( post.content ) ).toBeNull();
		expect( blockNames( post.content )[ 0 ] ).toBe( 'soli/featured-image' );
	} );

	test( 'album of five images gets a featured image and a carousel that renders', async ( { page } ) => {
		await importPage( page, '1003' );
		const { posts } = await importState( page, nonce );
		expect( posts ).toHaveLength( 1 );
		const [ post ] = posts;

		expect( post.attached ).toHaveLength( 5 );
		expect( post.featured ).toBe( post.attached[ 0 ] );
		expect( carouselIds( post.content ) ).toEqual( post.attached );
		const names = blockNames( post.content );
		expect( names[ 0 ] ).toBe( 'soli/featured-image' );
		expect( names.at( -1 ) ).toBe( 'soli/image-carousel' );
		expect( names.slice( 1, -1 ).every( ( name ) => name === 'core/paragraph' ) ).toBe( true );

		// The editor parses the generated block as the carousel, not as invalid content.
		await page.goto( `/wp-admin/post.php?post=${ post.id }&action=edit` );
		await page.waitForFunction( () => window.wp?.data?.select( 'core/block-editor' )?.getBlocks().length > 0 );
		const parsed = await page.evaluate( () =>
			window.wp.data.select( 'core/block-editor' ).getBlocks().map( ( block ) => ( { name: block.name, valid: block.isValid, images: block.attributes.images?.length } ) )
		);
		expect( parsed ).toContainEqual( { name: 'soli/image-carousel', valid: true, images: 5 } );

		await page.goto( post.preview );
		const carousel = page.locator( '.soli-carousel' );
		await expect( carousel ).toHaveCount( 1 );
		await expect( carousel.locator( '.soli-carousel__slide' ) ).toHaveCount( 5 );
		await expect( carousel.locator( '.soli-carousel__slide.is-active img' ) ).toBeVisible();
		await expect( carousel.locator( '.soli-carousel__caption' ).first() ).toContainText( 'Foto 1 van het concert' );
		await expectNoPhpDiagnostics( page );
	} );

	test( 'running the import twice creates no duplicates', async ( { page } ) => {
		await importPage( page, '1003' );
		const second = await runImport( page );
		await expect( second ).toContainText( '0 new post(s), 1 already imported' );

		const { posts } = await importState( page, nonce );
		expect( posts ).toHaveLength( 1 );
		expect( posts[ 0 ].attached ).toHaveLength( 5 );
		expect( ( await importState( page, nonce ) ).media_count ).toBe( 5 );
	} );

	test( 'follows paging until the last page', async ( { page } ) => {
		const result = await importPage( page, '1004' );
		await expect( result ).toContainText( '5 new post(s)' );

		const { posts, requests } = await importState( page, nonce );
		expect( posts.map( ( post ) => post.title ) ).toEqual( [ 'Paging een', 'Paging twee', 'Paging drie', 'Paging vier', 'Paging vijf' ] );
		const pageRequests = requests.filter( ( url ) => url.includes( '/1004/posts' ) );
		expect( pageRequests ).toHaveLength( 3 );
		expect( pageRequests[ 1 ] ).toContain( 'after=cursor1' );
		expect( pageRequests[ 2 ] ).toContain( 'after=cursor2' );
		// paging.next carries the token; the plugin moves it into the header.
		expect( pageRequests.some( ( url ) => url.includes( 'access_token' ) ) ).toBe( false );
	} );

	test( 'skips posts older than the "import posts newer than" date', async ( { page } ) => {
		await importPage( page, '1004', { sinceDate: '2026-10-13' } );
		const { posts } = await importState( page, nonce );
		expect( posts.map( ( post ) => post.title ) ).toEqual( [ 'Paging drie', 'Paging vier', 'Paging vijf' ] );
	} );

	test( 'publishes right away when set to, after the images are in, and Jetpack Social does not share it', async ( { page } ) => {
		const result = await importPage( page, '1003', { postStatus: 'publish' } );
		await expect( result ).toContainText( '1 new post(s)' );
		await expect( result.locator( 'a' ) ).toHaveAttribute( 'href', /post_status=publish/ );

		const { posts } = await importState( page, nonce );
		expect( posts ).toHaveLength( 1 );
		const [ post ] = posts;
		expect( post.status ).toBe( 'publish' );
		expect( post.date_gmt ).toBe( '2026-10-07 20:00:00' );
		expect( post.thumb_at_publish ).toBe( 'yes' );
		expect( post.social_share ).toBe( false );

		// Logged out, so this proves the post is public.
		const visitor = await page.context().browser().newContext();
		const front = await visitor.newPage();
		const response = await front.goto( post.link );
		expect( response.status() ).toBe( 200 );
		await expectNoPhpDiagnostics( front );
		await expect( front.locator( '.soli-carousel__slide' ) ).toHaveCount( 5 );
		await visitor.close();
	} );

	test( 'moving the date back imports the older posts too, without duplicates', async ( { page } ) => {
		await importPage( page, '1004', { sinceDate: '2026-10-14' } );
		expect( ( await importState( page, nonce ) ).posts.map( ( post ) => post.title ) ).toEqual( [ 'Paging vier', 'Paging vijf' ] );

		await saveSettings( page, { sinceDate: '2026-10-12' } );
		const result = await runImport( page );
		await expect( result ).toContainText( '2 new post(s), 2 already imported' );

		const { posts } = await importState( page, nonce );
		expect( posts.map( ( post ) => post.title ) ).toEqual( [ 'Paging twee', 'Paging drie', 'Paging vier', 'Paging vijf' ] );
	} );

	test( 'only takes posts newer than the last imported one', async ( { page } ) => {
		await importPage( page, '1005' );
		await authenticatedRest( page, nonce, { route: '/soli-fb-e2e/v1/second-run', method: 'POST' } );
		await runImport( page );

		const { posts, requests } = await importState( page, nonce );
		// Cursor A is older than the newest imported post and never imported.
		expect( posts.map( ( post ) => post.title ) ).toEqual( [ 'Cursor B', 'Cursor C' ] );
		const last = requests.filter( ( url ) => url.includes( '/1005/posts' ) ).pop();
		expect( last ).toContain( `since=${ Date.parse( '2026-10-10T10:00:00Z' ) / 1000 }` );
	} );

	test( 'video post keeps a link to Facebook and imports no image', async ( { page } ) => {
		await importPage( page, '1006' );
		const { posts } = await importState( page, nonce );
		expect( posts ).toHaveLength( 1 );
		expect( posts[ 0 ].featured ).toBe( 0 );
		expect( posts[ 0 ].attached ).toEqual( [] );
		expect( posts[ 0 ].content ).toContain( '<a href="https://www.facebook.com/1006/posts/1">Watch it on Facebook</a>' );
		expect( blockNames( posts[ 0 ].content )[ 0 ] ).toBe( 'soli/featured-image' );
	} );

	test( 'the WP-Cron event imports without a logged-in user', async ( { page } ) => {
		await saveSettings( page, { pageId: '1003', token: 'good-token' } );

		// wp-cli runs the hook the way WP-Cron does: no current user.
		// wp-cli prints PHP diagnostics to stderr, so both streams are checked.
		const run = spawnSync( 'npx', [ '@wordpress/env', 'run', 'tests-cli', 'wp', 'cron', 'event', 'run', 'soli_fb_import_run' ], { cwd: `${ __dirname }/..`, encoding: 'utf8' } );
		expect( run.status, run.stderr ).toBe( 0 );
		expect( run.stdout + run.stderr, 'PHP diagnostics during the cron run' ).not.toMatch( /(Fatal error|Parse error|Warning|Notice|Deprecated):/ );

		const { posts, status } = await importState( page, nonce );
		expect( posts ).toHaveLength( 1 );
		expect( posts[ 0 ].author ).toBe( 1 );
		expect( carouselIds( posts[ 0 ].content ) ).toEqual( posts[ 0 ].attached );
		expect( status.consecutive_failures ).toBe( 0 );
		expect( status.last_success ).toBeGreaterThan( 0 );
	} );
} );
