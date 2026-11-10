// Builds a clean release folder and zip: build/renamekit and build/renamekit-<version>.zip
// Usage: node scripts/build.mjs
import { cpSync, mkdirSync, rmSync, readFileSync, existsSync } from 'node:fs';
import { execFileSync } from 'node:child_process';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );
const build = join( root, 'build' );
const out = join( build, 'renamekit' );

// Only runtime files ship. No vendor, tests, dev config or hidden files.
const include = [ 'renamekit.php', 'uninstall.php', 'readme.txt', 'src', 'assets', 'languages', 'LICENSE' ];

const main = readFileSync( join( root, 'renamekit.php' ), 'utf8' );
const version = ( main.match( /^\s*\*\s*Version:\s*(\S+)/m ) || [] )[ 1 ];
if ( ! version ) {
	throw new Error( 'Could not read Version from renamekit.php' );
}
const readme = readFileSync( join( root, 'readme.txt' ), 'utf8' );
const stable = ( readme.match( /^Stable tag:\s*(\S+)/m ) || [] )[ 1 ];
if ( stable !== version ) {
	throw new Error( `Version mismatch: plugin header ${ version } vs readme Stable tag ${ stable }` );
}

rmSync( build, { recursive: true, force: true } );
mkdirSync( out, { recursive: true } );
for ( const item of include ) {
	const from = join( root, item );
	if ( existsSync( from ) ) {
		cpSync( from, join( out, item ), { recursive: true } );
	}
}

const zip = join( build, `renamekit-${ version }.zip` );
// bsdtar (Windows 10+, macOS) and GNU tar variants differ; use the portable zip-capable form.
execFileSync( 'tar', [ '-a', '-c', '-f', zip, '-C', build, 'renamekit' ], { stdio: 'inherit' } );
console.log( `Built ${ zip }` );
