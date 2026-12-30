// FR-6 scale acceptance on the running wp-env site.
//
// Creates 2,000 images with content that uses them, previews and starts a bulk rename, then runs
// it with PHP limited to 128 MB. The run is killed with SIGKILL partway through, twice, and resumed.
// Finally it checks: every image renamed exactly once, zero broken references, no duplicate names,
// every old URL has a redirect. Writes build/scale-report.json. Exits non-zero on any failure.
//
// Usage: npm run env:start && npm run scale [-- --count=2000]
import { spawn, spawnSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );
const script = 'wp-content/plugins/reelas-image-renamer/tests/e2e/scale.php';
const count = Number( ( process.argv.find( ( a ) => a.startsWith( '--count=' ) ) || '--count=2000' ).split( '=' )[ 1 ] );
const MEMORY = '128M';
const checks = [];

function record( name, ok, detail = '' ) {
	checks.push( { name, ok, detail } );
	console.log( `${ ok ? 'PASS' : 'FAIL' }  ${ name }${ detail ? '  - ' + detail : '' }` );
}

function quote( arg ) {
	return /^[A-Za-z0-9_\-./:=,]+$/.test( arg ) ? arg : `"${ String( arg ).replace( /"/g, '\\"' ) }"`;
}

// Runs a command in the wp-env CLI container with a PHP memory limit.
function cli( args ) {
	const inner = [ 'env', `WP_CLI_PHP_ARGS=-d memory_limit=${ MEMORY }`, 'wp', ...args ];
	const command = [ 'npx', 'wp-env', 'run', 'cli', ...inner.map( quote ) ].join( ' ' );
	const res = spawnSync( command, { cwd: root, shell: true, encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 } );
	const out = `${ res.stdout || '' }${ res.stderr || '' }`;
	const line = out.split( '\n' ).reverse().find( ( l ) => l.startsWith( '{' ) );
	let data = null;
	try {
		data = line ? JSON.parse( line ) : null;
	} catch ( e ) {
		data = null;
	}
	return { status: res.status, out, data };
}

const php = ( ...rest ) => cli( [ 'eval-file', script, ...rest, '--user=admin' ] );

function cliContainer() {
	const names = spawnSync( 'docker', [ 'ps', '--format', '{{.Names}}' ], { encoding: 'utf8' } ).stdout.split( /\r?\n/ );
	return names.find( ( n ) => /-cli-1$/.test( n ) && ! n.includes( 'tests-cli' ) );
}

// Starts the worker, waits until it reports it is working, lets it run for a while, then kills it with
// SIGKILL so it gets no chance to clean up. Resolves with the exit code and whether the kill happened.
function runAndKill( jobId, workSeconds ) {
	const container = cliContainer();
	const inner = [ 'env', `WP_CLI_PHP_ARGS=-d memory_limit=${ MEMORY }`, 'wp', 'eval-file', script, 'run', '3600', String( jobId ), '--user=admin' ];
	const command = [ 'npx', 'wp-env', 'run', 'cli', ...inner.map( quote ) ].join( ' ' );

	return new Promise( ( resolve ) => {
		const child = spawn( command, { cwd: root, shell: true } );
		let killed = false;
		let seen = '';
		child.stdout.on( 'data', ( chunk ) => {
			seen += chunk;
			if ( ! killed && seen.includes( '"working":true' ) ) {
				killed = true;
				setTimeout( () => {
					spawnSync( 'docker', [ 'exec', container, 'pkill', '-9', '-f', 'scale.php run' ] );
				}, workSeconds * 1000 );
			}
		} );
		child.on( 'close', ( code ) => resolve( { code, killed } ) );
	} );
}

let job = 0;
let exitCode = 0;

try {
	console.log( `Scale run: ${ count } images, PHP memory limit ${ MEMORY }.\n` );

	// Pro is unlocked on the development site only; the licence check is a stub until Freemius is connected.
	const forcePro = cli( [ 'config', 'set', 'REELAS_IMAGE_RENAMER_FORCE_PRO', 'true', '--raw' ] );
	record( 'Pro unlocked on the development site', forcePro.status === 0, forcePro.out.trim().split( '\n' ).pop() );

	const setup = php( 'setup', String( count ) );
	record( 'fixture created', Boolean( setup.data && setup.data.images === count ), setup.data ? `${ setup.data.images } images, ${ setup.data.posts } posts in ${ setup.data.seconds }s` : setup.out.slice( -300 ) );
	if ( ! setup.data ) {
		throw new Error( 'Setup failed.' );
	}

	const start = php( 'start' );
	job = start.data ? start.data.job : 0;
	record( 'dry-run preview built and job started', job > 0 && start.data.rows === count, start.data ? `${ start.data.rows } rows, preview ${ start.data.preview_seconds }s, peak ${ start.data.peak_mb } MB` : start.out.slice( -300 ) );
	if ( ! job ) {
		throw new Error( 'Could not start the job.' );
	}

	// Kill the worker twice while it is working. SIGKILL gives it no chance to clean up. The second kill must
	// land after more work than the first, so the run really progresses between kills.
	let lastDone = 0;
	for ( const workSeconds of [ 9, 14 ] ) {
		const killed = await runAndKill( job, workSeconds );
		const state = php( 'status', String( job ) );
		const c = state.data ? state.data.counts : null;
		const progressed = Boolean( c ) && c.done > lastDone && c.done < count;
		record( `worker killed ${ workSeconds }s after it started (exit ${ killed.code })`, killed.killed && killed.code !== 0 && progressed, c ? `done ${ c.done }, waiting ${ c.pending }, stuck ${ c.processing }, failed ${ c.failed }` : 'no status' );
		lastDone = c ? c.done : lastDone;
	}

	const resumed = php( 'run', '3600', String( job ) );
	record( 'resumed run completes', Boolean( resumed.data ) && resumed.data.status === 'done', resumed.data ? `${ resumed.data.seconds }s, peak ${ resumed.data.peak_mb } MB` : resumed.out.slice( -400 ) );
	record( `peak memory stays under ${ MEMORY }`, Boolean( resumed.data ) && resumed.data.peak_mb < 128, resumed.data ? `${ resumed.data.peak_mb } MB` : '' );

	const verify = php( 'verify', String( job ) );
	const v = verify.data || {};
	record( 'every image renamed exactly once', v.images === count && v.wrong_names === 0 && v.duplicate_names === 0 && v.log_rows === count && v.counts && v.counts.done === count, JSON.stringify( { wrong_names: v.wrong_names, duplicate_names: v.duplicate_names, log_rows: v.log_rows, done: v.counts && v.counts.done } ) );
	record( 'zero failed or stuck items', Boolean( v.counts ) && v.counts.failed === 0 && v.counts.pending === 0 && v.counts.processing === 0, JSON.stringify( v.counts || {} ) );
	record( 'zero broken references', v.broken_refs === 0, `${ v.broken_refs } broken` );
	record( 'every file is on disk under its new name', v.files_present === count, `${ v.files_present }/${ count }` );
	record( 'every old URL has a redirect', v.redirects === count, `${ v.redirects } redirects` );
} catch ( error ) {
	record( 'run completed without errors', false, String( error.message || error ) );
} finally {
	const cleanup = php( 'cleanup' );
	record( 'fixture removed', Boolean( cleanup.data && cleanup.data.cleaned ) );

	const failed = checks.filter( ( c ) => ! c.ok );
	mkdirSync( join( root, 'build' ), { recursive: true } );
	writeFileSync( join( root, 'build', 'scale-report.json' ), JSON.stringify( { when: new Date().toISOString(), images: count, memory_limit: MEMORY, passed: failed.length === 0, checks }, null, 2 ) );
	console.log( `\n${ checks.length - failed.length }/${ checks.length } checks passed.` );
	exitCode = failed.length === 0 ? 0 : 1;
}

process.exit( exitCode );
