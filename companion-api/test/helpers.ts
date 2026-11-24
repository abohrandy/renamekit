import { createHash } from 'node:crypto';
import type { AddressInfo } from 'node:net';
import { createApp } from '../src/app.ts';
import { StaticLicenseVerifier } from '../src/auth.ts';
import { loadConfig } from '../src/config.ts';
import type { Config } from '../src/config.ts';
import { Ledger } from '../src/ledger.ts';
import { FakeProvider } from '../src/providers/fake.ts';
import type { VisionProvider } from '../src/providers/types.ts';

export const SECRET = 'test-secret-test-secret-test-secret-1234';
export const ADMIN_KEY = 'test-admin-key';

export function siteId( url: string ): string {
	return createHash( 'sha256' ).update( url ).digest( 'hex' );
}

/** A tiny buffer that starts like a JPEG, which is all the API checks. Different seeds give different images. */
export function jpeg( seed = 1, size = 64 ): Buffer {
	const bytes = Buffer.alloc( size, seed % 251 );
	bytes[ 0 ] = 0xff;
	bytes[ 1 ] = 0xd8;
	bytes[ 2 ] = 0xff;
	bytes.writeUInt32BE( seed, 4 );
	return bytes;
}

export type TestApp = {
	url: string;
	ledger: Ledger;
	provider: FakeProvider;
	clock: { now: number };
	config: Config;
	close: () => Promise<void>;
	activate: ( licenseKey?: string, site?: string ) => Promise<Response>;
	token: ( licenseKey?: string, site?: string ) => Promise<string>;
	suggest: ( token: string, body: Record<string, unknown> ) => Promise<Response>;
	credits: ( token: string ) => Promise<Response>;
};

export async function startApp( options: { config?: Partial<Config>; provider?: VisionProvider; licenses?: Record<string, { accountId: string; plan: string; monthlyAllowance?: number; maxSites?: number }> } = {} ): Promise<TestApp> {
	const clock = { now: Date.UTC( 2026, 10, 15, 12, 0, 0 ) };
	const config: Config = { ...loadConfig( {} ), tokenSecret: SECRET, adminKey: ADMIN_KEY, dbPath: ':memory:', rateLimitPerMinute: 10_000, ...options.config };
	const ledger = new Ledger( ':memory:', () => new Date( clock.now ) );
	const provider = ( options.provider as FakeProvider | undefined ) ?? new FakeProvider();
	const verifier = new StaticLicenseVerifier( options.licenses ?? { 'LICENSE-SOLO-0001': { accountId: 'acct_solo', plan: 'solo', monthlyAllowance: 5 }, 'LICENSE-PLUS-0001': { accountId: 'acct_plus', plan: 'plus' } } );

	const { server } = createApp( { config, ledger, verifier, provider: provider as VisionProvider, now: () => clock.now } );
	await new Promise<void>( ( resolve ) => server.listen( 0, '127.0.0.1', resolve ) );
	const url = `http://127.0.0.1:${ ( server.address() as AddressInfo ).port }`;

	const api: TestApp = {
		url,
		ledger,
		provider: provider as FakeProvider,
		clock,
		config,
		close: () => new Promise<void>( ( resolve ) => server.close( () => { ledger.close(); resolve(); } ) ),
		activate: ( licenseKey = 'LICENSE-SOLO-0001', site = 'https://example.test' ) =>
			fetch( `${ url }/v1/auth/activate`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify( { license_key: licenseKey, site_id: siteId( site ) } ) } ),
		token: async ( licenseKey = 'LICENSE-SOLO-0001', site = 'https://example.test' ) => ( ( await ( await api.activate( licenseKey, site ) ).json() ) as { token: string } ).token,
		suggest: ( token, body ) =>
			fetch( `${ url }/v1/suggest`, { method: 'POST', headers: { 'content-type': 'application/json', authorization: `Bearer ${ token }` }, body: JSON.stringify( body ) } ),
		credits: ( token ) => fetch( `${ url }/v1/credits`, { headers: { authorization: `Bearer ${ token }` } } ),
	};
	return api;
}

export function suggestBody( n: number, extra: Record<string, unknown> = {} ): Record<string, unknown> {
	return { request_id: `req-${ String( n ).padStart( 6, '0' ) }`, locale: 'en', mode: 'both', mime: 'image/jpeg', image: jpeg( n ).toString( 'base64' ), ...extra };
}
