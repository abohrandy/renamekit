import assert from 'node:assert/strict';
import { test } from 'node:test';
import { signToken, StaticLicenseVerifier, verifyToken } from '../src/auth.ts';
import { AnthropicProvider } from '../src/providers/anthropic.ts';
import { FakeProvider } from '../src/providers/fake.ts';
import { RateLimiter } from '../src/ratelimit.ts';
import { cleanAlt, cleanCandidates, cleanName } from '../src/sanitize.ts';
import { matchesMime, validateSuggest } from '../src/validate.ts';
import { jpeg } from './helpers.ts';

const SECRET = 'a-long-test-secret-a-long-test-secret';

test( 'a signed token verifies until it expires', () => {
	const token = signToken( { acc: 'a1', site: 's1', exp: 2000 }, SECRET );

	assert.deepEqual( verifyToken( token, SECRET, 1000 ), { acc: 'a1', site: 's1', exp: 2000 } );
	assert.equal( verifyToken( token, SECRET, 2000 ), null, 'Expired at the expiry second.' );
} );

test( 'a tampered, truncated or wrongly signed token is rejected', () => {
	const token = signToken( { acc: 'a1', site: 's1', exp: 5000 }, SECRET );
	const [ body, signature ] = token.split( '.' );
	const forged = Buffer.from( JSON.stringify( { acc: 'a2', site: 's1', exp: 5000 } ) ).toString( 'base64url' );

	assert.equal( verifyToken( `${ forged }.${ signature }`, SECRET, 1 ), null, 'Changed payload, old signature.' );
	assert.equal( verifyToken( `${ body }.${ signature.slice( 0, -2 ) }AA`, SECRET, 1 ), null );
	assert.equal( verifyToken( token, 'another-secret-another-secret-12345', 1 ), null );
	assert.equal( verifyToken( 'nonsense', SECRET, 1 ), null );
	assert.equal( verifyToken( `${ body }.${ signature }.extra`, SECRET, 1 ), null );
} );

test( 'the static verifier applies the plan defaults from the PRD', async () => {
	const verifier = new StaticLicenseVerifier( { KEY1: { accountId: 'a', plan: 'agency' }, KEY2: { accountId: 'b', plan: 'solo' } } );

	assert.deepEqual( await verifier.verify( 'KEY1' ), { accountId: 'a', plan: 'agency', monthlyAllowance: 2500, maxSites: 25 } );
	assert.deepEqual( await verifier.verify( 'KEY2' ), { accountId: 'b', plan: 'solo', monthlyAllowance: 100, maxSites: 1 } );
	assert.equal( await verifier.verify( 'unknown' ), null );
} );

test( 'file names are cleaned to lowercase ASCII words with hyphens', () => {
	assert.equal( cleanName( 'Golden Sunset Over Café.JPG' ), 'golden-sunset-over-cafe' );
	assert.equal( cleanName( '  ##Hello__World!! ' ), 'hello-world' );
	assert.equal( cleanName( 'a'.repeat( 100 ) ).length, 60 );
	assert.equal( cleanName( 42 ), '' );
	assert.deepEqual( cleanCandidates( [ 'Red Door', 'red-door', 'Blue Door', '!!', 'Green Door', 'Extra One' ] ), [ 'red-door', 'blue-door', 'green-door' ], 'Duplicates and junk are dropped, at most three kept.' );
	assert.deepEqual( cleanCandidates( 'not a list' ), [] );
} );

test( 'alt text is capped at 125 characters at a word boundary and loses its lead-in', () => {
	assert.equal( cleanAlt( 'An image of a red bicycle leaning on a brick wall' ), 'A red bicycle leaning on a brick wall' );
	assert.equal( cleanAlt( 'Photo of   two\n people  walking' ), 'Two people walking' );

	const long = cleanAlt( 'word '.repeat( 60 ) );
	assert.ok( long.length <= 125, `length ${ long.length }` );
	assert.ok( ! long.endsWith( ' ' ) );
	assert.equal( cleanAlt( 'x'.repeat( 300 ) ).length, 125, 'A single huge word is still cut.' );
	assert.equal( cleanAlt( undefined ), '' );
} );

test( 'images must match their mime type, and the request fields are checked', () => {
	assert.equal( matchesMime( jpeg(), 'image/jpeg' ), true );
	assert.equal( matchesMime( jpeg(), 'image/png' ), false );
	assert.equal( matchesMime( Buffer.from( 'GIF89a....' ), 'image/jpeg' ), false );

	const ok = { request_id: 'req-abcdefgh', locale: 'de_DE', mode: 'both', mime: 'image/jpeg', image: jpeg().toString( 'base64' ) };
	const good = validateSuggest( ok, 1024 );
	assert.equal( good.ok, true );
	assert.equal( good.ok && good.value.locale, 'de-DE' );

	const cases: Array<[ string, Record<string, unknown>, number ]> = [
		[ 'short request id', { ...ok, request_id: 'abc' }, 400 ],
		[ 'bad locale', { ...ok, locale: 'English' }, 400 ],
		[ 'bad mode', { ...ok, mode: 'all' }, 400 ],
		[ 'gif', { ...ok, mime: 'image/gif' }, 415 ],
		[ 'not base64', { ...ok, image: '***not base64***' }, 400 ],
		[ 'wrong magic bytes', { ...ok, image: Buffer.from( 'not really a jpeg at all' ).toString( 'base64' ) }, 415 ],
		[ 'too large', { ...ok, image: Buffer.alloc( 2000, 0xff ).toString( 'base64' ) }, 413 ],
		[ 'missing image', { ...ok, image: '' }, 400 ],
	];
	for ( const [ name, body, status ] of cases ) {
		const result = validateSuggest( body, 1024 );
		assert.equal( result.ok, false, name );
		assert.equal( ! result.ok && result.status, status, name );
	}
	assert.equal( validateSuggest( null, 1024 ).ok, false );
} );

test( 'the rate limiter allows a burst up to the limit, then asks the caller to wait', () => {
	let now = 0;
	const limiter = new RateLimiter( 3, 60_000, () => now );

	assert.equal( limiter.hit( 'k' ).ok, true );
	assert.equal( limiter.hit( 'k' ).ok, true );
	assert.equal( limiter.hit( 'k' ).ok, true );
	const blocked = limiter.hit( 'k' );
	assert.equal( blocked.ok, false );
	assert.ok( blocked.retryAfterSeconds >= 1 && blocked.retryAfterSeconds <= 60 );
	assert.equal( limiter.hit( 'other' ).ok, true, 'Another site has its own allowance.' );

	now = 61_000;
	assert.equal( limiter.hit( 'k' ).ok, true, 'A new window starts.' );
} );

test( 'the fake provider is deterministic and honours the requested mode', async () => {
	const provider = new FakeProvider();
	const a = await provider.suggest( { image: jpeg( 7 ), mime: 'image/jpeg', locale: 'en', mode: 'both' } );
	const b = await provider.suggest( { image: jpeg( 7 ), mime: 'image/jpeg', locale: 'en', mode: 'both' } );
	const other = await provider.suggest( { image: jpeg( 8 ), mime: 'image/jpeg', locale: 'en', mode: 'both' } );

	assert.deepEqual( a, b );
	assert.notDeepEqual( a.candidates, other.candidates );
	assert.equal( a.candidates.length, 3 );
	assert.equal( ( await provider.suggest( { image: jpeg( 7 ), mime: 'image/jpeg', locale: 'en', mode: 'alt' } ) ).candidates.length, 0 );
	assert.equal( ( await provider.suggest( { image: jpeg( 7 ), mime: 'image/jpeg', locale: 'en', mode: 'filename' } ) ).alt, '' );
} );

test( 'the Anthropic adapter sends the image and parses the JSON answer (mocked server)', async () => {
	let seen: { url: string; headers: Record<string, string>; body: any } | null = null;
	const fetchImpl = ( async ( url: string, init: { headers: Record<string, string>; body: string } ) => {
		seen = { url, headers: init.headers, body: JSON.parse( init.body ) };
		return new Response( JSON.stringify( { content: [ { type: 'text', text: 'Here you go: {"filenames":["Red Door","Blue Door","Green Door"],"alt":"A red door"}' } ], usage: { input_tokens: 1500, output_tokens: 60 } } ), { status: 200 } );
	} ) as unknown as typeof fetch;

	const provider = new AnthropicProvider( { apiKey: 'sk-test', model: 'claude-haiku-5-5', inputUsdPerMTok: 1, outputUsdPerMTok: 5, fetchImpl } );
	const result = await provider.suggest( { image: jpeg( 3 ), mime: 'image/jpeg', locale: 'fr', mode: 'both' } );

	assert.deepEqual( result.candidates, [ 'Red Door', 'Blue Door', 'Green Door' ] );
	assert.equal( result.alt, 'A red door' );
	assert.ok( Math.abs( result.costUsd - ( 1500 * 1 + 60 * 5 ) / 1_000_000 ) < 1e-12 );
	assert.equal( seen!.url, 'https://api.anthropic.com/v1/messages' );
	assert.equal( seen!.headers[ 'x-api-key' ], 'sk-test' );
	assert.equal( seen!.headers[ 'anthropic-version' ], '2023-06-01' );
	assert.equal( seen!.body.model, 'claude-haiku-5-5' );
	assert.equal( seen!.body.messages[ 0 ].content[ 0 ].source.type, 'base64' );
	assert.equal( seen!.body.messages[ 0 ].content[ 0 ].source.media_type, 'image/jpeg' );
	assert.match( seen!.body.messages[ 0 ].content[ 1 ].text, /language with tag fr/ );
} );

test( 'the Anthropic adapter fails clearly on HTTP errors and unusable answers', async () => {
	const make = ( status: number, text: string ) =>
		new AnthropicProvider( {
			apiKey: 'k',
			model: 'm',
			inputUsdPerMTok: 0,
			outputUsdPerMTok: 0,
			fetchImpl: ( async () => new Response( JSON.stringify( { content: [ { type: 'text', text } ] } ), { status } ) ) as unknown as typeof fetch,
		} );
	const input = { image: jpeg(), mime: 'image/jpeg', locale: 'en', mode: 'both' as const };

	await assert.rejects( make( 529, '' ).suggest( input ), /HTTP 529/ );
	await assert.rejects( make( 200, 'no json here' ).suggest( input ), /did not return JSON/ );
	await assert.rejects( make( 200, '{ broken json }' ).suggest( input ), /invalid JSON/ );
} );
