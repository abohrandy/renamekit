// End-to-end test of AI suggestions: the real WordPress plugin talks over HTTP to the real companion API
// (with the fake vision provider, so no key or cost is involved).
//
// Starts the API on the host, runs tests/e2e/ai-flow.php inside the wp-env CLI container (which reaches the host as
// host.docker.internal), and checks what happened on both sides.
//
// Usage: npm run env:start && npm run e2e:ai
import { spawn, spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );
const api = resolve( root, '..', 'companion-api' );
const PORT = 8799;
const LICENSE = 'E2E-LICENSE-SOLO';
const ADMIN_KEY = 'e2e-admin-key-' + 'x'.repeat( 20 );
const checks = [];

function record( name, ok, detail = '' ) {
	checks.push( { name, ok } );
	console.log( `${ ok ? 'PASS' : 'FAIL' }  ${ name }${ detail ? '  - ' + detail : '' }` );
}

function run( command, args ) {
	const res = spawnSync( command, args, { cwd: root, encoding: 'utf8', shell: false, maxBuffer: 16 * 1024 * 1024 } );
	return { status: res.status, out: `${ res.stdout || '' }${ res.stderr || '' }` };
}

const temp = mkdtempSync( join( tmpdir(), 'reelas-image-renamer-e2e-ai-' ) );
let server = null;
let exitCode = 0;

try {
	const names = run( 'docker', [ 'ps', '--format', '{{.Names}}' ] ).out.split( /\r?\n/ );
	// Several plugins share this machine's wp-env setup; use only the environment that has Reelas Image Renamer mounted.
	const cli = names.find( ( n ) => /-cli-1$/.test( n ) && ! n.includes( 'tests-cli' ) && run( 'docker', [ 'exec', n, 'test', '-f', '/var/www/html/wp-content/plugins/reelas-image-renamer/reelas-image-renamer.php' ] ).status === 0 );
	if ( ! cli ) {
		throw new Error( 'wp-env is not running for Reelas Image Renamer). Run "npm run env:start" in the reelas-image-renamer folder first.' );
	}

	const licenses = join( temp, 'licenses.json' );
	writeFileSync( licenses, JSON.stringify( { [ LICENSE ]: { accountId: 'acct_e2e', plan: 'solo' } } ) );

	server = spawn( 'node', [ '--no-warnings', 'src/server.ts' ], {
		cwd: api,
		shell: false,
		env: {
			...process.env,
			PORT: String( PORT ),
			REELAS_IMAGE_RENAMER_DB: join( temp, 'ledger.sqlite' ),
			REELAS_IMAGE_RENAMER_TOKEN_SECRET: 'e2e-secret-' + 'y'.repeat( 40 ),
			REELAS_IMAGE_RENAMER_ADMIN_KEY: ADMIN_KEY,
			REELAS_IMAGE_RENAMER_LICENSES_FILE: licenses,
			REELAS_IMAGE_RENAMER_PROVIDER: 'fake',
		},
		stdio: 'ignore',
	} );

	// Wait until it answers.
	let up = false;
	for ( let i = 0; i < 40 && ! up; i++ ) {
		try {
			const res = await fetch( `http://127.0.0.1:${ PORT }/v1/credits` );
			up = res.status > 0;
		} catch ( e ) {
			await new Promise( ( r ) => setTimeout( r, 250 ) );
		}
	}
	record( 'companion API starts', up );
	if ( ! up ) {
		throw new Error( 'The API did not start.' );
	}

	run( 'docker', [ 'cp', join( root, 'tests', 'e2e', 'ai-flow.php' ), `${ cli }:/tmp/ai-flow.php` ] );
	const res = run( 'docker', [
		'exec',
		'-e',
		`REELAS_IMAGE_RENAMER_E2E_API=http://host.docker.internal:${ PORT }`,
		'-e',
		`REELAS_IMAGE_RENAMER_E2E_LICENSE=${ LICENSE }`,
		cli,
		'wp',
		'eval-file',
		'/tmp/ai-flow.php',
	] );
	const line = res.out.split( '\n' ).find( ( l ) => l.startsWith( '{' ) );
	let r = null;
	try {
		r = line ? JSON.parse( line ) : null;
	} catch ( e ) {
		r = null;
	}
	record( 'plugin flow ran', Boolean( r ), r ? '' : res.out.slice( -500 ) );

	if ( r ) {
		const start = Number( r.balance_before );
		record( 'nothing sent before the owner agrees', r.refused === 'no_consent', String( r.refused ) );
		record( 'plugin can read the balance over HTTP', Number.isFinite( start ) && start > 0, `${ start } credits` );
		record( 'three suggestions made, each with 3 names and alt text', Array.isArray( r.made ) && r.made.length === 3 && r.made.every( ( m ) => m.status === 'pending' && m.candidates === 3 && m.alt === true ), JSON.stringify( r.made ) );
		record( 'three suggestions cost exactly three credits', r.balance_after === start - 3, `${ start } -> ${ r.balance_after }` );
		record( 'asking again for a waiting suggestion is free', r.again_existing === true && r.balance_again === r.balance_after );
		record( 'nothing changed before approval', r.unchanged_before_approval === true );
		record( 'approval renames the file and sets the alt text', r.approved === true && r.file_exists === true && r.alt_set === true && r.new_stem && r.new_stem !== 'E2E_AI_1', String( r.new_stem ) );
		record( 'withdrawing consent stops requests again', r.stopped === 'no_consent', String( r.stopped ) );
	}
} catch ( error ) {
	record( 'e2e ran to the end', false, error.message );
} finally {
	if ( server ) {
		server.kill();
		await new Promise( ( r ) => setTimeout( r, 500 ) );
	}
	try {
		rmSync( temp, { recursive: true, force: true } );
	} catch ( e ) {
		// A temp folder left behind is harmless.
	}
	const failed = checks.filter( ( c ) => ! c.ok ).length;
	console.log( `\n${ checks.length - failed }/${ checks.length } checks passed.` );
	exitCode = failed === 0 ? 0 : 1;
}

process.exit( exitCode );
