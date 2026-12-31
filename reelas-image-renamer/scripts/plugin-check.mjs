// Runs WordPress Plugin Check against the built release folder (not the dev tree).
// Requires: wp-env running, and `npm run build` done first. Exits non-zero on any error.
import { spawnSync } from 'node:child_process';
import { existsSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';
import { findCliContainer } from './lib/wp-env.mjs';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );
const built = join( root, 'build', 'reelas-image-renamer' );
if ( ! existsSync( built ) ) {
	console.error( 'Run "npm run build" first.' );
	process.exit( 2 );
}

const cli = findCliContainer();
if ( ! cli ) {
	console.error( 'wp-env cli container not found. Run "npm run env:start".' );
	process.exit( 2 );
}

const slug = 'reelas-image-renamer-release';
const target = `/var/www/html/wp-content/plugins/${ slug }`;
const run = ( args ) => spawnSync( 'docker', args, { stdio: 'inherit' } );
run( [ 'exec', '-u', 'root', cli, 'sh', '-c', `rm -rf ${ target }` ] );
run( [ 'cp', built, `${ cli }:${ target }` ] );
run( [ 'exec', '-u', 'root', cli, 'chown', '-R', 'www-data:www-data', target ] );

// The dev copy of the plugin must be inactive so the two copies do not clash at runtime.
run( [ 'exec', cli, 'wp', 'plugin', 'deactivate', 'reelas-image-renamer' ] );
const res = spawnSync(
	'docker',
	[ 'exec', cli, 'wp', 'plugin', 'check', slug, '--slug=reelas-image-renamer', '--format=csv' ],
	{ encoding: 'utf8' }
);
run( [ 'exec', '-u', 'root', cli, 'sh', '-c', `rm -rf ${ target }` ] );
run( [ 'exec', cli, 'wp', 'plugin', 'activate', 'reelas-image-renamer' ] );

const output = `${ res.stdout || '' }${ res.stderr || '' }`;
console.log( output.trim() || 'Plugin Check reported nothing.' );
// CSV rows look like: line,column,ERROR,code,"message",docs
const errors = output.split( /\r?\n/ ).filter( ( l ) => /^\d+,\d+,ERROR,/.test( l ) );
const warnings = output.split( /\r?\n/ ).filter( ( l ) => /^\d+,\d+,WARNING,/.test( l ) );
if ( res.status !== 0 && errors.length === 0 ) {
	// A missing Plugin Check plugin or a crash also exits non-zero with no CSV rows: say so instead of printing "0 errors".
	console.log( '\nPlugin Check did not complete (see the output above). This is not a pass.' );
} else {
	console.log( `\nPlugin Check: ${ errors.length } error(s), ${ warnings.length } warning(s).` );
}
process.exit( res.status !== 0 || errors.length > 0 ? 1 : 0 );
