import { randomBytes } from 'node:crypto';
import { createApp } from './app.ts';
import { StaticLicenseVerifier } from './auth.ts';
import { loadConfig } from './config.ts';
import { Ledger } from './ledger.ts';
import { AnthropicProvider } from './providers/anthropic.ts';
import { FakeProvider } from './providers/fake.ts';
import type { VisionProvider } from './providers/types.ts';

const config = loadConfig();

if ( config.tokenSecret.length < 32 ) {
	if ( process.env.REELAS_IMAGE_RENAMER_DEV === '1' ) {
		config.tokenSecret = randomBytes( 32 ).toString( 'hex' );
		console.warn( 'REELAS_IMAGE_RENAMER_DEV=1: using a random token secret. Tokens stop working when the server restarts.' );
	} else {
		console.error( 'Set REELAS_IMAGE_RENAMER_TOKEN_SECRET to a random string of at least 32 characters (or REELAS_IMAGE_RENAMER_DEV=1 for local use).' );
		process.exit( 1 );
	}
}

let provider: VisionProvider;
if ( config.provider === 'anthropic' ) {
	if ( config.anthropicApiKey === '' ) {
		console.error( 'REELAS_IMAGE_RENAMER_PROVIDER=anthropic needs ANTHROPIC_API_KEY.' );
		process.exit( 1 );
	}
	provider = new AnthropicProvider( {
		apiKey: config.anthropicApiKey,
		model: config.anthropicModel,
		inputUsdPerMTok: config.anthropicInputUsdPerMTok,
		outputUsdPerMTok: config.anthropicOutputUsdPerMTok,
	} );
} else {
	provider = new FakeProvider();
	console.warn( 'Using the fake provider: suggestions are deterministic placeholders, not real image descriptions.' );
}

const ledger = new Ledger( config.dbPath );
const { server } = createApp( { config, ledger, verifier: StaticLicenseVerifier.fromFile( config.licensesFile ), provider } );

server.listen( config.port, () => {
	console.log( `Reelas Image Renamer companion API listening on port ${ config.port } (provider: ${ provider.name }).` );
} );

for ( const signal of [ 'SIGINT', 'SIGTERM' ] as const ) {
	process.on( signal, () => {
		server.close( () => {
			ledger.close();
			process.exit( 0 );
		} );
	} );
}
