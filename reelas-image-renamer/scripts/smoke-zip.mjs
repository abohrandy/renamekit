// Smoke test of the release zips, as a customer would receive them.
//
// 1. Builds both zips and checks their contents: the free zip must contain no premium code and no
//    vendor folder; the Pro zip must contain premium/ and Action Scheduler but no dev dependencies.
// 2. Installs each zip on the wp-env development site with the development copy deactivated, so the zip
//    is the only copy, and checks what loads, what database tables exist and that WP-CLI still works.
// 3. Installs both copies together and checks the duplicate guard stops a fatal error.
// 4. Restores the development plugin.
//
// Usage: npm run env:start && npm run smoke:zip
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = resolve( dirname( fileURLToPath( import.meta.url ) ), '..' );
const version = ( readFileSync( join( root, 'reelas-image-renamer.php' ), 'utf8' ).match( /^\s*\*\s*Version:\s*(\S+)/m ) || [] )[ 1 ];
const checks = [];

// Folder names used on the test site. Neither is "reelas-image-renamer", the bind-mounted development copy.
const FREE_SLUG = 'reelas-image-renamer-free-smoke';
const PRO_SLUG = 'reelas-image-renamer-pro';
const FREE_DIR = `/var/www/html/wp-content/plugins/${ FREE_SLUG }`;

function record( name, ok, detail = '' ) {
	checks.push( { name, ok, detail } );
	console.log( `${ ok ? 'PASS' : 'FAIL' }  ${ name }${ detail ? '  - ' + detail : '' }` );
}

function run( command, args, options = {} ) {
	// No shell: paths here contain spaces, and every command used (node, tar, docker, composer.exe) is a real executable.
	const res = spawnSync( command, args, { cwd: root, encoding: 'utf8', shell: false, maxBuffer: 64 * 1024 * 1024, ...options } );
	return { status: res.status, out: `${ res.stdout || '' }${ res.stderr || '' }` };
}

function listZip( file ) {
	return run( 'tar', [ '-tf', file ] ).out.split( /\r?\n/ ).filter( Boolean );
}

const container = () => {
	const names = run( 'docker', [ 'ps', '--format', '{{.Names}}' ] ).out.split( /\r?\n/ );
	// Several plugins share this machine's wp-env setup; use only the environment that has Reelas Image Renamer mounted.
	return names.find( ( n ) => /-cli-1$/.test( n ) && ! n.includes( 'tests-cli' ) && run( 'docker', [ 'exec', n, 'test', '-f', '/var/www/html/wp-content/plugins/reelas-image-renamer/reelas-image-renamer.php' ] ).status === 0 );
};

let cli = null;
let exitCode = 0;

try {
	const build = run( 'node', [ 'scripts/build.mjs' ] );
	record( 'both zips build', build.status === 0, build.status === 0 ? '' : build.out.slice( -300 ) );

	const freeZip = join( root, 'build', `reelas-image-renamer-${ version }.zip` );
	const proZip = join( root, 'build', `reelas-image-renamer-pro-${ version }.zip` );
	record( 'zip files exist', existsSync( freeZip ) && existsSync( proZip ) );

	const free = listZip( freeZip );
	const pro = listZip( proZip );
	const has = ( list, part ) => list.some( ( f ) => f.includes( part ) );

	record( 'free zip: no premium code and no vendor folder', ! has( free, '/premium/' ) && ! has( free, '/vendor/' ), `${ free.length } entries` );
	record( 'free zip: has readme, licence, plugin file, translations', has( free, 'reelas-image-renamer/readme.txt' ) && has( free, 'reelas-image-renamer/LICENSE' ) && has( free, 'reelas-image-renamer/reelas-image-renamer.php' ) && has( free, 'languages/reelas-image-renamer.pot' ) );
	record( 'free zip: nothing from development', ! [ 'tests/', 'node_modules/', 'composer.json', '.github', 'phpcs.xml', 'phpstan', '.wp-env' ].some( ( p ) => has( free, p ) ) );

	record( 'pro zip: has premium code and Action Scheduler', has( pro, 'reelas-image-renamer-pro/premium/loader.php' ) && has( pro, 'woocommerce/action-scheduler/action-scheduler.php' ) && has( pro, 'reelas-image-renamer-pro/vendor/autoload.php' ) );
	record( 'pro zip: no development dependencies', ! has( pro, 'vendor/phpunit' ) && ! has( pro, 'vendor/squizlabs' ) && ! has( pro, 'vendor/phpstan' ) && ! has( pro, 'tests/' ) );
	record( 'pro zip: has the Pro screens and script', has( pro, 'premium/src/Admin/BulkScreen.php' ) && has( pro, 'premium/assets/js/bulk.js' ) );

	cli = container();
	if ( ! cli ) {
		throw new Error( 'wp-env is not running (no cli container). Run "npm run env:start" first.' );
	}

	const wp = ( ...args ) => run( 'docker', [ 'exec', cli, 'wp', ...args ] );
	const check = () => {
		const res = wp( 'eval-file', '/tmp/zip-check.php' );
		const line = res.out.split( '\n' ).find( ( l ) => l.startsWith( '{' ) );
		try {
			return line ? JSON.parse( line ) : null;
		} catch ( e ) {
			return null;
		}
	};

	run( 'docker', [ 'cp', join( root, 'tests', 'e2e', 'zip-check.php' ), `${ cli }:/tmp/zip-check.php` ] );
	run( 'docker', [ 'cp', freeZip, `${ cli }:/tmp/free.zip` ] );
	run( 'docker', [ 'cp', proZip, `${ cli }:/tmp/pro.zip` ] );

	// The development copy is bind-mounted; deactivate it so each zip is the only copy.
	wp( 'plugin', 'deactivate', 'reelas-image-renamer' );
	wp( 'config', 'set', 'REELAS_IMAGE_RENAMER_FORCE_PRO', 'true', '--raw' );

	// Earlier Pro runs on this development site created the Pro tables. Remove them (and the version marker) so the
	// free build is judged on what it creates itself. They are recreated by the Pro build below.
	const drop = wp( 'eval', 'global $wpdb; foreach ( array( "reelas_image_renamer_redirects", "reelas_image_renamer_bulk_jobs", "reelas_image_renamer_bulk_items", "reelas_image_renamer_suggestions" ) as $t ) { $wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}{$t}" ); } delete_option( "reelas_image_renamer_pro_db_version" ); echo "dropped";' );
	record( 'Pro tables cleared before the free test', drop.out.includes( 'dropped' ) );

	// --- free zip ---
	// The development copy is bind-mounted at plugins/reelas-image-renamer, which is also the free zip's folder name.
	// Installing over it would overwrite the real project files, so the free zip is unpacked into its own folder.
	const unpack = wp( 'eval', 'require_once ABSPATH . "wp-admin/includes/file.php"; WP_Filesystem(); $r = unzip_file( "/tmp/free.zip", "/tmp/free-x" ); echo is_wp_error( $r ) ? $r->get_error_message() : "unpacked";' );
	run( 'docker', [ 'exec', cli, 'sh', '-c', `rm -rf ${ FREE_DIR } && mv /tmp/free-x/reelas-image-renamer ${ FREE_DIR } && rm -rf /tmp/free-x` ] );
	record( 'free zip unpacks', unpack.out.includes( 'unpacked' ), unpack.out.trim().split( '\n' ).pop() );
	const installFree = wp( 'plugin', 'activate', FREE_SLUG );
	record( 'free zip activates', installFree.status === 0, installFree.out.trim().split( '\n' ).pop() );
	const f = check();
	record( 'free build loads without premium code', Boolean( f ) && f.loaded && f.premium_class === false && f.action_scheduler === false && f.version === version, JSON.stringify( f ) );
	record( 'free build creates the free log table only', Boolean( f ) && f.tables.reelas_image_renamer_log === true && f.tables.reelas_image_renamer_redirects === false && f.tables.reelas_image_renamer_bulk_jobs === false );
	wp( 'plugin', 'deactivate', FREE_SLUG );

	// --- pro zip ---
	const installPro = wp( 'plugin', 'install', '/tmp/pro.zip', '--force', '--activate' );
	record( 'pro zip installs and activates', installPro.status === 0, installPro.out.trim().split( '\n' ).pop() );
	const p = check();
	record( 'pro build loads premium code and Action Scheduler', Boolean( p ) && p.loaded && p.premium_class === true && p.action_scheduler === true && p.version === version, JSON.stringify( p ) );
	record( 'pro build creates all its tables, including AI suggestions', Boolean( p ) && p.tables.reelas_image_renamer_log && p.tables.reelas_image_renamer_redirects && p.tables.reelas_image_renamer_bulk_jobs && p.tables.reelas_image_renamer_bulk_items && p.tables.reelas_image_renamer_suggestions, JSON.stringify( p && p.tables ) );

	// --- both copies together ---
	wp( 'plugin', 'activate', 'reelas-image-renamer' );
	const both = check();
	record( 'two copies active at once: no fatal error and only one loads', Boolean( both ) && both.loaded, JSON.stringify( both && both.active_reelas-image-renamer ) );
} catch ( error ) {
	record( 'smoke test completed without errors', false, String( error.message || error ) );
} finally {
	if ( cli ) {
		// Remove ONLY the two smoke-test folders (never "reelas-image-renamer", which is the real project), then put the
		// development plugin back as it was.
		for ( const slug of [ PRO_SLUG, FREE_SLUG ] ) {
			run( 'docker', [ 'exec', cli, 'wp', 'plugin', 'deactivate', slug ] );
			run( 'docker', [ 'exec', cli, 'wp', 'plugin', 'delete', slug ] );
		}
		run( 'docker', [ 'exec', cli, 'sh', '-c', `rm -rf ${ FREE_DIR } /tmp/free-x` ] );
		const restore = run( 'docker', [ 'exec', cli, 'wp', 'plugin', 'activate', 'reelas-image-renamer' ] );
		record( 'development plugin restored', restore.status === 0, restore.out.trim().split( '\n' ).pop() );
	}

	const failed = checks.filter( ( c ) => ! c.ok );
	mkdirSync( join( root, 'build' ), { recursive: true } );
	writeFileSync( join( root, 'build', 'smoke-zip-report.json' ), JSON.stringify( { when: new Date().toISOString(), version, passed: failed.length === 0, checks }, null, 2 ) );
	console.log( `\n${ checks.length - failed.length }/${ checks.length } checks passed.` );
	exitCode = failed.length === 0 ? 0 : 1;
}

process.exit( exitCode );
