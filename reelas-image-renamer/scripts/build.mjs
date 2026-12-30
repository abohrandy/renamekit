// Builds the release folders and zips:
//   build/reelas-image-renamer/            + build/reelas-image-renamer-<version>.zip      free build (wordpress.org), no premium code
//   build/reelas-image-renamer-pro/        + build/reelas-image-renamer-pro-<version>.zip  Pro build: free code + premium/ + Action Scheduler
// Usage: node scripts/build.mjs [--free-only]
import { cpSync, existsSync, mkdirSync, readFileSync, rmSync } from 'node:fs';
import { execFileSync, spawnSync } from 'node:child_process';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );
const build = join( root, 'build' );
const freeOnly = process.argv.includes( '--free-only' );

// Only runtime files ship. No vendor (free), tests, dev config or hidden files.
const freeFiles = [ 'reelas-image-renamer.php', 'uninstall.php', 'readme.txt', 'src', 'assets', 'languages', 'LICENSE' ];
const proExtra = [ 'premium' ];

const main = readFileSync( join( root, 'reelas-image-renamer.php' ), 'utf8' );
const version = ( main.match( /^\s*\*\s*Version:\s*(\S+)/m ) || [] )[ 1 ];
if ( ! version ) {
	throw new Error( 'Could not read Version from reelas-image-renamer.php' );
}
const constant = ( main.match( /define\(\s*'REELAS_IMAGE_RENAMER_VERSION',\s*'([^']+)'/ ) || [] )[ 1 ];
const readme = readFileSync( join( root, 'readme.txt' ), 'utf8' );
const stable = ( readme.match( /^Stable tag:\s*(\S+)/m ) || [] )[ 1 ];
if ( stable !== version || constant !== version ) {
	throw new Error( `Version mismatch: plugin header ${ version }, REELAS_IMAGE_RENAMER_VERSION ${ constant }, readme Stable tag ${ stable }` );
}

function copyFiles( out, items ) {
	mkdirSync( out, { recursive: true } );
	for ( const item of items ) {
		const from = join( root, item );
		if ( existsSync( from ) ) {
			cpSync( from, join( out, item ), { recursive: true } );
		}
	}
}

function zip( folderName ) {
	const file = join( build, `${ folderName }-${ version }.zip` );
	// bsdtar (Windows 10+, macOS) and GNU tar variants differ; use the portable zip-capable form.
	execFileSync( 'tar', [ '-a', '-c', '-f', file, '-C', build, folderName ], { stdio: 'inherit' } );
	console.log( `Built ${ file }` );
}

rmSync( build, { recursive: true, force: true } );
mkdirSync( build, { recursive: true } );

// Free build.
copyFiles( join( build, 'reelas-image-renamer' ), freeFiles );
zip( 'reelas-image-renamer' );

if ( ! freeOnly ) {
	// Pro build: free files, the premium folder and production dependencies (Action Scheduler).
	const pro = join( build, 'reelas-image-renamer-pro' );
	copyFiles( pro, [ ...freeFiles, ...proExtra ] );

	const deps = join( build, '.pro-deps' );
	mkdirSync( deps, { recursive: true } );
	for ( const file of [ 'composer.json', 'composer.lock' ] ) {
		cpSync( join( root, file ), join( deps, file ) );
	}
	const install = spawnSync( 'composer', [ 'install', '--no-dev', '--no-interaction', '--no-progress', '--optimize-autoloader' ], { cwd: deps, shell: true, stdio: 'inherit' } );
	if ( install.status !== 0 ) {
		throw new Error( 'composer install --no-dev failed for the Pro build.' );
	}
	cpSync( join( deps, 'vendor' ), join( pro, 'vendor' ), { recursive: true } );
	rmSync( deps, { recursive: true, force: true } );

	zip( 'reelas-image-renamer-pro' );
}
