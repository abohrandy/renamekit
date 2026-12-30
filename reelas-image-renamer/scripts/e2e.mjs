// End-to-end check on the running wp-env site (independent verification).
//
// Builds the fixture, then over real HTTP: fetches the rendered pages, HEADs every uploads URL
// (all must be 200), renames the hero image with the WP-CLI command, checks again, undoes, and checks
// the URL set is identical to the start. Writes build/e2e-report.json. Exits non-zero on any failure.
//
// Usage: npm run env:start && npm run e2e
import { spawnSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );
const plugin = 'wp-content/plugins/reelas-image-renamer';
const checks = [];

function record( name, ok, detail = '' ) {
	checks.push( { name, ok, detail } );
	console.log( `${ ok ? 'PASS' : 'FAIL' }  ${ name }${ detail ? '  - ' + detail : '' }` );
}

function quote( arg ) {
	return /^[A-Za-z0-9_\-./:=,]+$/.test( arg ) ? arg : `"${ String( arg ).replace( /"/g, '\\"' ) }"`;
}

// Runs a WP-CLI command inside the wp-env development container.
function wp( ...args ) {
	const command = [ 'npx', 'wp-env', 'run', 'cli', 'wp', ...args.map( quote ) ].join( ' ' );
	const res = spawnSync( command, { cwd: root, shell: true, encoding: 'utf8' } );
	return { status: res.status, out: `${ res.stdout || '' }${ res.stderr || '' }` };
}

const UPLOAD_URL = /(?:https?:)?(?:\/\/[^\s"'<>,()&\\]*)?\/wp-content\/uploads\/[^\s"'<>,()&\\?]+/g;

async function collect( pages, origin ) {
	const urls = new Set();
	for ( const page of pages ) {
		const res = await fetch( page );
		const html = await res.text();
		if ( ! res.ok ) {
			throw new Error( `Page ${ page } returned ${ res.status }` );
		}
		for ( const raw of html.match( UPLOAD_URL ) || [] ) {
			// Only real image files: WordPress itself prints rules such as "/wp-content/uploads/*" in the page.
			if ( ! /\.(?:jpe?g|png|gif|webp|avif|svg)$/i.test( raw ) ) {
				continue;
			}
			let url = raw;
			if ( url.startsWith( '//' ) ) {
				url = 'http:' + url;
			} else if ( url.startsWith( '/' ) ) {
				url = origin + url;
			}
			urls.add( url );
		}
	}

	// The fixture deliberately includes https:// and protocol-relative forms, but the local site only
	// speaks http, so request every URL's path from the site's own origin.
	const paths = [ ...new Set( [ ...urls ].map( ( u ) => new URL( u ).pathname ) ) ].sort();

	const bad = [];
	for ( const path of paths ) {
		const res = await fetch( origin + path, { method: 'HEAD' } );
		if ( res.status !== 200 ) {
			bad.push( `${ res.status } ${ path }` );
		}
	}
	return { urls: paths, bad };
}

let fixture = null;
let exitCode = 0;

try {
	// Pro is unlocked on the development site only; the licence check is a stub until Freemius is connected.
	const forcePro = wp( 'config', 'set', 'REELAS_IMAGE_RENAMER_FORCE_PRO', 'true', '--raw' );
	record( 'Pro unlocked on the development site', forcePro.status === 0, forcePro.out.trim().split( '\n' ).pop() );

	const active = wp( 'plugin', 'activate', 'reelas-image-renamer' );
	record( 'plugin activates', active.status === 0, active.out.trim().split( '\n' ).pop() );

	// Pretty permalinks let WordPress answer for a missing file, which the redirect check needs.
	const permalinks = wp( 'rewrite', 'structure', '/%postname%/' );
	const htaccess = wp( 'eval-file', `${ plugin }/tests/e2e/htaccess.php`, 'on' );
	record( 'pretty permalinks enabled', permalinks.status === 0 && htaccess.status === 0, htaccess.out.trim().split( '\n' ).pop() );

	const setup = wp( 'eval-file', `${ plugin }/tests/e2e/setup.php`, '--user=admin' );
	const json = setup.out.split( '\n' ).find( ( l ) => l.startsWith( '{' ) );
	if ( setup.status !== 0 || ! json ) {
		throw new Error( `Fixture setup failed:\n${ setup.out }` );
	}
	fixture = JSON.parse( json );
	const origin = new URL( fixture.pages[ 0 ] ).origin;
	record( 'fixture built', true, `hero #${ fixture.hero }, ${ fixture.pages.length } pages` );

	const before = await collect( fixture.pages, origin );
	record( 'before: every image URL returns 200', before.bad.length === 0 && before.urls.length >= 6, `${ before.urls.length } URLs${ before.bad.length ? ', bad: ' + before.bad.join( '; ' ) : '' }` );

	const dry = wp( 'reelas-image-renamer', 'rename', String( fixture.hero ), 'Golden Sunset!', '--dry-run' );
	record( 'dry run succeeds and says nothing changed', dry.status === 0 && /Nothing was changed/.test( dry.out ), dry.out.trim().split( '\n' ).pop() );
	const afterDry = await collect( fixture.pages, origin );
	record( 'dry run changed no URLs', JSON.stringify( afterDry.urls ) === JSON.stringify( before.urls ) );

	const missing = wp( 'reelas-image-renamer', 'rename', '99999999', 'x' );
	record( 'renaming a missing item exits non-zero (FR-10)', missing.status !== 0, missing.out.trim().split( '\n' ).pop() );

	const rename = wp( 'reelas-image-renamer', 'rename', String( fixture.hero ), 'Golden Sunset!' );
	const logId = ( rename.out.match( /Log entry (\d+)/ ) || [] )[ 1 ];
	record( 'rename succeeds', rename.status === 0 && Boolean( logId ), rename.out.trim().split( '\n' ).pop() );

	const renamed = await collect( fixture.pages, origin );
	record( 'after rename: every image URL returns 200', renamed.bad.length === 0, `${ renamed.urls.length } URLs${ renamed.bad.length ? ', bad: ' + renamed.bad.join( '; ' ) : '' }` );
	record( 'after rename: pages use the new name', renamed.urls.some( ( u ) => u.includes( 'golden-sunset' ) ) );
	record( 'after rename: no page uses the old name', ! renamed.urls.some( ( u ) => /IMG_9402(?!-copy)/.test( u ) ) );

	// FR-7: every old URL of the renamed image answers 301 and the Location serves the image (200).
	const oldHeroPaths = before.urls.filter( ( p ) => /IMG_9402/.test( p ) && ! /IMG_9402-copy/.test( p ) );
	const redirectProblems = [];
	for ( const path of oldHeroPaths ) {
		const res = await fetch( origin + path, { method: 'HEAD', redirect: 'manual' } );
		const location = res.headers.get( 'location' ) || '';
		if ( res.status !== 301 || ! /golden-sunset/.test( decodeURIComponent( location ) ) ) {
			redirectProblems.push( `${ res.status } ${ path } -> ${ location || 'no Location' }` );
			continue;
		}
		const target = await fetch( new URL( location, origin ), { method: 'HEAD' } );
		if ( target.status !== 200 ) {
			redirectProblems.push( `redirect target returned ${ target.status }: ${ location }` );
		}
	}
	record( 'old image URLs return 301 to a working new URL (FR-7)', oldHeroPaths.length >= 3 && redirectProblems.length === 0, `${ oldHeroPaths.length } old URLs${ redirectProblems.length ? ', problems: ' + redirectProblems.join( '; ' ) : '' }` );

	if ( logId ) {
		const undo = wp( 'reelas-image-renamer', 'undo', logId );
		record( 'undo succeeds', undo.status === 0, undo.out.trim().split( '\n' ).pop() );
	}

	const restored = await collect( fixture.pages, origin );
	record( 'after undo: every image URL returns 200', restored.bad.length === 0, `${ restored.urls.length } URLs` );
	record( 'after undo: URL set identical to the start', JSON.stringify( restored.urls ) === JSON.stringify( before.urls ) );
} catch ( error ) {
	record( 'run completed without errors', false, String( error.message || error ) );
} finally {
	if ( fixture ) {
		const cleanup = wp( 'eval-file', `${ plugin }/tests/e2e/cleanup.php`, String( fixture.hero ), String( fixture.decoy ), fixture.post_ids.join( ',' ), '--user=admin' );
		record( 'fixture removed', cleanup.status === 0 );
	}
	wp( 'rewrite', 'structure', '' );
	wp( 'eval-file', `${ plugin }/tests/e2e/htaccess.php`, 'off' );

	const failed = checks.filter( ( c ) => ! c.ok );
	mkdirSync( join( root, 'build' ), { recursive: true } );
	writeFileSync( join( root, 'build', 'e2e-report.json' ), JSON.stringify( { when: new Date().toISOString(), passed: failed.length === 0, checks }, null, 2 ) );
	console.log( `\n${ checks.length - failed.length }/${ checks.length } checks passed.` );
	exitCode = failed.length === 0 ? 0 : 1;
}

process.exit( exitCode );
