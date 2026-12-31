// Finds this project's wp-env CLI container.
//
// Several wp-env projects can run on one machine (other plugins, or a clean test site). Picking "the first
// container whose name ends in -cli-1" can pick another project and then deactivate or delete plugins on it.
// This project's development container is the one that bind-mounts this plugin folder, so look for that.
import { spawnSync } from 'node:child_process';

const PLUGIN_MOUNT = '/var/www/html/wp-content/plugins/reelas-image-renamer';

function mountsThisPlugin( name ) {
	const res = spawnSync( 'docker', [ 'inspect', name, '--format', '{{range .Mounts}}{{.Type}} {{.Destination}}{{"\\n"}}{{end}}' ], { encoding: 'utf8' } );
	return String( res.stdout || '' ).split( /\r?\n/ ).some( ( line ) => line.trim() === `bind ${ PLUGIN_MOUNT }` );
}

/**
 * @return {string|undefined} Container name, or undefined when wp-env is not running for this plugin.
 */
export function findCliContainer() {
	const res = spawnSync( 'docker', [ 'ps', '--format', '{{.Names}}' ], { encoding: 'utf8' } );
	const names = String( res.stdout || '' ).split( /\r?\n/ ).filter( Boolean );
	return names.find( ( name ) => /-cli-1$/.test( name ) && ! name.includes( 'tests-cli' ) && mountsThisPlugin( name ) );
}
