import assert from 'node:assert/strict';
import { afterEach, test } from 'node:test';
import { ADMIN_KEY, jpeg, siteId, startApp, suggestBody } from './helpers.ts';
import type { TestApp } from './helpers.ts';
import { FakeProvider } from '../src/providers/fake.ts';

let app: TestApp;
afterEach( async () => {
	await app?.close();
} );

async function json( response: Response ): Promise<any> {
	return response.json();
}

test( 'activation returns a token and the plan details; the licence key is not needed afterwards', async () => {
	app = await startApp();
	const response = await app.activate();
	const body = await json( response );

	assert.equal( response.status, 200 );
	assert.match( body.token, /^[\w-]+\.[\w-]+$/ );
	assert.equal( body.plan, 'solo' );
	assert.equal( body.monthly_allowance, 5 );
	assert.ok( new Date( body.expires_at ).getTime() > app.clock.now );

	const credits = await json( await app.credits( body.token ) );
	assert.equal( credits.balance, 5 );
} );

test( 'activation rejects unknown licences, bad input, and sites beyond the plan limit', async () => {
	app = await startApp();

	const unknown = await app.activate( 'NOT-A-LICENSE-KEY' );
	assert.equal( unknown.status, 403 );
	assert.equal( ( await json( unknown ) ).error.code, 'invalid_license' );

	const badSite = await fetch( `${ app.url }/v1/auth/activate`, { method: 'POST', headers: { 'content-type': 'application/json' }, body: JSON.stringify( { license_key: 'LICENSE-SOLO-0001', site_id: 'https://my-site.example' } ) } );
	assert.equal( badSite.status, 400, 'The plugin sends a fingerprint, never an address.' );

	assert.equal( ( await app.activate( 'LICENSE-SOLO-0001', 'https://first.example' ) ).status, 200 );
	assert.equal( ( await app.activate( 'LICENSE-SOLO-0001', 'https://first.example' ) ).status, 200, 'The same site can re-activate.' );
	const second = await app.activate( 'LICENSE-SOLO-0001', 'https://second.example' );
	assert.equal( second.status, 403 );
	assert.equal( ( await json( second ) ).error.code, 'site_limit' );

	assert.equal( ( await app.activate( 'LICENSE-PLUS-0001', 'https://a.example' ) ).status, 200 );
	assert.equal( ( await app.activate( 'LICENSE-PLUS-0001', 'https://b.example' ) ).status, 200, 'Plus allows five sites.' );
} );

test( 'a suggestion returns three clean names and short alt text, and costs one credit', async () => {
	app = await startApp();
	const token = await app.token();

	const response = await app.suggest( token, suggestBody( 1 ) );
	const body = await json( response );

	assert.equal( response.status, 200 );
	assert.equal( body.request_id, 'req-000001' );
	assert.equal( body.candidates.length, 3 );
	assert.ok( body.candidates.every( ( n: string ) => /^[a-z0-9-]{3,60}$/.test( n ) ) );
	assert.ok( body.alt.length > 0 && body.alt.length <= 125 );
	assert.equal( body.credits_remaining, 4 );
	assert.equal( body.cached, false );
	assert.deepEqual( Object.keys( body ).sort(), [ 'alt', 'cached', 'candidates', 'credits_remaining', 'request_id' ] );
} );

test( 'the mode decides what comes back', async () => {
	app = await startApp();
	const token = await app.token();

	const alt = await json( await app.suggest( token, suggestBody( 1, { mode: 'alt' } ) ) );
	assert.deepEqual( alt.candidates, [] );
	assert.ok( alt.alt.length > 0 );

	const names = await json( await app.suggest( token, suggestBody( 2, { mode: 'filename' } ) ) );
	assert.equal( names.candidates.length, 3 );
	assert.equal( names.alt, '' );
} );

test( 'the locale is passed to the provider and the image is not kept anywhere', async () => {
	app = await startApp();
	const token = await app.token();

	await app.suggest( token, suggestBody( 1, { locale: 'de-DE' } ) );

	assert.deepEqual( app.provider.calls, [ { locale: 'de-DE', mode: 'both', bytes: jpeg( 1 ).length } ] );
	const stored = app.ledger.db.prepare( 'SELECT response FROM events WHERE request_id = ?' ).get( 'req-000001' ) as { response: string };
	assert.ok( ! stored.response.includes( jpeg( 1 ).toString( 'base64' ) ), 'Only the suggestion is stored, not the image.' );
	const tables = app.ledger.db.prepare( `SELECT name FROM sqlite_master WHERE type = 'table'` ).all() as Array<{ name: string }>;
	assert.deepEqual( tables.map( ( t ) => t.name ).filter( ( n ) => ! n.startsWith( 'sqlite_' ) ).sort(), [ 'accounts', 'events', 'sites' ], 'No table holds images.' );
} );

test( 'a missing, forged or expired token is refused', async () => {
	app = await startApp();
	const good = await app.token();

	assert.equal( ( await fetch( `${ app.url }/v1/credits` ) ).status, 401 );
	assert.equal( ( await app.credits( 'abc.def' ) ).status, 401 );
	assert.equal( ( await app.suggest( `${ good.slice( 0, -3 ) }AAA`, suggestBody( 1 ) ) ).status, 401 );

	app.clock.now += 25 * 3600 * 1000;
	const expired = await app.credits( good );
	assert.equal( expired.status, 401 );
	assert.equal( ( await json( expired ) ).error.code, 'invalid_token' );
} );

test( 'bad images and bad fields are refused without charging', async () => {
	app = await startApp();
	const token = await app.token();

	const wrongType = await app.suggest( token, suggestBody( 1, { image: Buffer.from( 'GIF89a not a jpeg' ).toString( 'base64' ) } ) );
	assert.equal( wrongType.status, 415 );
	assert.equal( ( await app.suggest( token, suggestBody( 2, { mime: 'image/gif' } ) ) ).status, 415 );
	assert.equal( ( await app.suggest( token, suggestBody( 3, { request_id: 'x' } ) ) ).status, 400 );
	assert.equal( ( await app.suggest( token, suggestBody( 4, { image: Buffer.alloc( app.config.maxImageBytes + 10, 0xff ).toString( 'base64' ) } ) ) ).status, 413 );

	const raw = await fetch( `${ app.url }/v1/suggest`, { method: 'POST', headers: { authorization: `Bearer ${ token }`, 'content-type': 'application/json' }, body: '{ not json' } );
	assert.equal( raw.status, 400 );

	assert.equal( app.provider.calls.length, 0, 'The provider is never called for a bad request.' );
	assert.equal( ( await json( await app.credits( token ) ) ).balance, 5 );
} );

test( 'a retried request returns the same answer, once, without a second charge', async () => {
	app = await startApp();
	const token = await app.token();

	const first = await json( await app.suggest( token, suggestBody( 1 ) ) );
	const retry = await json( await app.suggest( token, suggestBody( 1 ) ) );

	assert.equal( retry.cached, true );
	assert.deepEqual( retry.candidates, first.candidates );
	assert.equal( retry.alt, first.alt );
	assert.equal( retry.credits_remaining, 4 );
	assert.equal( app.provider.calls.length, 1, 'The provider is not asked twice.' );
	assert.equal( app.ledger.spendCount( 'acct_solo' ), 1 );
} );

test( 'five simultaneous copies of one request cost exactly one credit', async () => {
	app = await startApp( { provider: new FakeProvider( { delayMs: 25 } ) } );
	const token = await app.token();

	const responses = await Promise.all( Array.from( { length: 5 }, () => app.suggest( token, suggestBody( 1 ) ) ) );
	const bodies = await Promise.all( responses.map( json ) );

	assert.ok( responses.every( ( r ) => r.status === 200 ) );
	assert.equal( new Set( bodies.map( ( b ) => JSON.stringify( b.candidates ) ) ).size, 1 );
	assert.equal( app.ledger.spendCount( 'acct_solo' ), 1 );
	assert.equal( ( await json( await app.credits( token ) ) ).balance, 4 );
} );

test( 'a provider outage charges nothing and says so', async () => {
	app = await startApp();
	const token = await app.token();
	app.provider.failNext = true;

	const failed = await app.suggest( token, suggestBody( 1 ) );
	const body = await json( failed );

	assert.equal( failed.status, 502 );
	assert.equal( body.error.code, 'provider_error' );
	assert.match( body.error.message, /not charged/i );
	assert.equal( ( await json( await app.credits( token ) ) ).balance, 5 );

	const retry = await app.suggest( token, suggestBody( 1 ) );
	assert.equal( retry.status, 200, 'The same request id works once the provider is back.' );
	assert.equal( ( await json( await app.credits( token ) ) ).balance, 4 );
} );

test( 'with no credits left the answer is 402 and the provider is not called', async () => {
	app = await startApp();
	const token = await app.token();
	for ( let n = 1; n <= 5; n++ ) {
		assert.equal( ( await app.suggest( token, suggestBody( n ) ) ).status, 200 );
	}
	const calls = app.provider.calls.length;

	const refused = await app.suggest( token, suggestBody( 6 ) );
	const body = await json( refused );

	assert.equal( refused.status, 402 );
	assert.equal( body.error.code, 'insufficient_credits' );
	assert.equal( body.credits_remaining, 0 );
	assert.ok( body.resets_at.startsWith( '2026-12-01' ) );
	assert.equal( app.provider.calls.length, calls, 'No provider cost is incurred for a refused request.' );
} );

test( 'a top-up from the admin endpoint adds credits that are spent after the allowance', async () => {
	app = await startApp();
	const token = await app.token();
	const topup = ( body: unknown, key = ADMIN_KEY ) => fetch( `${ app.url }/v1/admin/topup`, { method: 'POST', headers: { 'content-type': 'application/json', 'x-admin-key': key }, body: JSON.stringify( body ) } );

	assert.equal( ( await topup( { account_id: 'acct_solo', amount: 500 }, 'wrong-key' ) ).status, 403 );
	assert.equal( ( await topup( { account_id: 'acct_nobody', amount: 5 } ) ).status, 404 );
	assert.equal( ( await topup( { account_id: 'acct_solo', amount: 0 } ) ).status, 400 );
	assert.equal( ( await topup( { account_id: 'acct_solo', amount: 500 } ) ).status, 200 );

	const credits = await json( await app.credits( token ) );
	assert.equal( credits.balance, 505 );
	assert.equal( credits.allowance_remaining, 5 );
	assert.equal( credits.topup_balance, 500 );

	for ( let n = 1; n <= 6; n++ ) {
		await app.suggest( token, suggestBody( n ) );
	}
	const after = await json( await app.credits( token ) );
	assert.equal( after.allowance_remaining, 0 );
	assert.equal( after.topup_balance, 499, 'The sixth suggestion used a bought credit.' );
} );

test( 'the admin endpoint is closed when no admin key is configured', async () => {
	app = await startApp( { config: { adminKey: '' } } );
	await app.token();

	const response = await fetch( `${ app.url }/v1/admin/topup`, { method: 'POST', headers: { 'content-type': 'application/json', 'x-admin-key': '' }, body: JSON.stringify( { account_id: 'acct_solo', amount: 5 } ) } );
	assert.equal( response.status, 403 );
} );

test( 'a new month renews the allowance but not unused credits, and top-ups stay', async () => {
	app = await startApp();
	const token = await app.token();
	app.ledger.topup( 'acct_solo', 50, 'bought' );
	await app.suggest( token, suggestBody( 1 ) );

	app.clock.now = Date.UTC( 2026, 11, 2, 9, 0, 0 );
	const fresh = await app.token();
	const credits = await json( await app.credits( fresh ) );

	assert.equal( credits.period, '2026-12' );
	assert.equal( credits.allowance_remaining, 5, 'Four unused November credits do not roll over.' );
	assert.equal( credits.topup_balance, 50 );
	assert.equal( credits.balance, 55 );
} );

test( 'too many requests from one site are slowed down with a retry time', async () => {
	app = await startApp( { config: { rateLimitPerMinute: 3 } } );
	const token = await app.token();

	for ( let i = 0; i < 3; i++ ) {
		assert.equal( ( await app.credits( token ) ).status, 200 );
	}
	const limited = await app.credits( token );

	assert.equal( limited.status, 429 );
	assert.ok( Number( limited.headers.get( 'retry-after' ) ) >= 1 );
	assert.equal( ( await json( limited ) ).error.code, 'rate_limited' );
} );

test( 'one account cannot read another account\'s answer by guessing a request id', async () => {
	app = await startApp();
	const solo = await app.token( 'LICENSE-SOLO-0001' );
	const plus = await app.token( 'LICENSE-PLUS-0001', 'https://plus.example' );
	await app.suggest( solo, suggestBody( 1 ) );

	const stolen = await app.suggest( plus, suggestBody( 1 ) );
	assert.equal( stolen.status, 409 );
	assert.equal( ( await json( stolen ) ).error.code, 'request_conflict' );
} );

test( 'unknown routes and oversized bodies get tidy errors, never a stack trace', async () => {
	app = await startApp();
	const token = await app.token();

	const missing = await fetch( `${ app.url }/v1/nothing` );
	assert.equal( missing.status, 404 );
	assert.equal( ( await json( missing ) ).error.code, 'not_found' );

	const huge = await fetch( `${ app.url }/v1/suggest`, { method: 'POST', headers: { authorization: `Bearer ${ token }`, 'content-type': 'application/json' }, body: 'x'.repeat( 3 * 1024 * 1024 ) } );
	assert.equal( huge.status, 413 );
	assert.equal( ( await json( await fetch( `${ app.url }/health` ) ) ).ok, true );
} );

test( 'FR-9: after 100 suggestions the balance matches the ledger exactly', async () => {
	app = await startApp( { licenses: { 'LICENSE-BIG-00001': { accountId: 'acct_big', plan: 'plus', monthlyAllowance: 150 } } } );
	const token = await app.token( 'LICENSE-BIG-00001' );
	assert.equal( ( await json( await app.credits( token ) ) ).balance, 150 );

	let lastReported = 150;
	for ( let n = 1; n <= 100; n++ ) {
		const response = await app.suggest( token, suggestBody( n ) );
		assert.equal( response.status, 200, `suggestion ${ n }` );
		lastReported = ( await json( response ) ).credits_remaining;
	}
	// Ten of them are retried (a network hiccup): they must not be charged again.
	for ( let n = 1; n <= 10; n++ ) {
		assert.equal( ( await json( await app.suggest( token, suggestBody( n ) ) ) ).cached, true );
	}

	const credits = await json( await app.credits( token ) );
	assert.equal( credits.balance, 50, '150 - 100' );
	assert.equal( lastReported, 50, 'The balance the plugin was told after suggestion 100.' );
	assert.equal( credits.suggestions_total, 100 );

	const events = app.ledger.db.prepare( `SELECT COUNT(*) AS n, COUNT(DISTINCT request_id) AS d, SUM(delta) AS delta FROM events WHERE account_id = ? AND kind = 'spend'` ).get( 'acct_big' ) as { n: number; d: number; delta: number };
	assert.deepEqual( { rows: Number( events.n ), distinct: Number( events.d ), delta: Number( events.delta ) }, { rows: 100, distinct: 100, delta: -100 } );
	assert.equal( app.provider.calls.length, 100, 'The provider was called once per unique request.' );
	assert.ok( Math.abs( app.ledger.totalCostUsd( 'acct_big' ) - 100 * 0.0004 ) < 1e-9, 'The cost report adds up.' );
	assert.equal( siteId( 'https://example.test' ).length, 64 );
} );
