// The HTTP application. No framework: a handful of routes on node:http.
//
// Privacy rules enforced here: image bytes are used only to answer the request and are never written to disk
// or to a log; only the suggestion that was returned is stored (so a retried request is answered without charging
// again); the request body is never logged.

import { createServer } from 'node:http';
import type { IncomingMessage, Server, ServerResponse } from 'node:http';
import { timingSafeEqual } from 'node:crypto';
import type { Config } from './config.ts';
import { signToken, verifyToken } from './auth.ts';
import type { LicenseVerifier, TokenPayload } from './auth.ts';
import { InsufficientCredits } from './ledger.ts';
import type { Ledger } from './ledger.ts';
import type { VisionProvider } from './providers/types.ts';
import { RateLimiter } from './ratelimit.ts';
import { cleanAlt, cleanCandidates } from './sanitize.ts';
import { validateSuggest } from './validate.ts';

export type Deps = {
	config: Config;
	ledger: Ledger;
	verifier: LicenseVerifier;
	provider: VisionProvider;
	/** Milliseconds since the epoch. Replaceable for tests. */
	now?: () => number;
};

class HttpError extends Error {
	status: number;
	code: string;

	constructor( status: number, code: string, message: string ) {
		super( message );
		this.status = status;
		this.code = code;
	}
}

function send( res: ServerResponse, status: number, body: unknown, headers: Record<string, string> = {} ): void {
	const json = JSON.stringify( body );
	res.writeHead( status, { 'content-type': 'application/json; charset=utf-8', 'cache-control': 'no-store', 'content-length': Buffer.byteLength( json ), ...headers } );
	res.end( json );
}

async function readJson( req: IncomingMessage, limitBytes: number ): Promise<unknown> {
	const chunks: Buffer[] = [];
	let size = 0;

	for await ( const chunk of req ) {
		size += ( chunk as Buffer ).length;
		if ( size > limitBytes ) {
			throw new HttpError( 413, 'body_too_large', 'The request is too large.' );
		}
		chunks.push( chunk as Buffer );
	}

	if ( size === 0 ) {
		throw new HttpError( 400, 'empty_body', 'Send a JSON body.' );
	}
	try {
		return JSON.parse( Buffer.concat( chunks ).toString( 'utf8' ) );
	} catch {
		throw new HttpError( 400, 'bad_json', 'The body is not valid JSON.' );
	}
}

function safeEqual( a: string, b: string ): boolean {
	const x = Buffer.from( a );
	const y = Buffer.from( b );
	return x.length === y.length && timingSafeEqual( x, y );
}

export function createApp( deps: Deps ): { server: Server; handler: ( req: IncomingMessage, res: ServerResponse ) => Promise<void> } {
	const { config, ledger, verifier, provider } = deps;
	const now = deps.now ?? ( () => Date.now() );
	const siteLimiter = new RateLimiter( config.rateLimitPerMinute, 60_000, now );
	const activationLimiter = new RateLimiter( 20, 60_000, now );
	// Room for the image (base64) plus the small JSON around it.
	const bodyLimit = Math.ceil( ( config.maxImageBytes * 4 ) / 3 ) + 4096;

	function authenticate( req: IncomingMessage ): TokenPayload {
		const header = req.headers.authorization ?? '';
		const match = /^Bearer\s+(\S+)$/.exec( header );
		const payload = match ? verifyToken( match[ 1 ], config.tokenSecret, Math.floor( now() / 1000 ) ) : null;
		if ( ! payload ) {
			throw new HttpError( 401, 'invalid_token', 'Missing, invalid or expired token. Activate the site again.' );
		}
		return payload;
	}

	function limit( limiter: RateLimiter, key: string, res: ServerResponse ): boolean {
		const result = limiter.hit( key );
		if ( ! result.ok ) {
			send( res, 429, { error: { code: 'rate_limited', message: 'Too many requests. Please slow down.' } }, { 'retry-after': String( result.retryAfterSeconds ) } );
		}
		return result.ok;
	}

	async function activate( req: IncomingMessage, res: ServerResponse ): Promise<void> {
		if ( ! limit( activationLimiter, `ip:${ req.socket.remoteAddress ?? 'unknown' }`, res ) ) {
			return;
		}

		const body = ( await readJson( req, 4096 ) ) as Record<string, unknown>;
		const licenseKey = typeof body?.license_key === 'string' ? body.license_key : '';
		const siteId = typeof body?.site_id === 'string' ? body.site_id : '';
		if ( licenseKey.length < 8 || licenseKey.length > 200 ) {
			throw new HttpError( 400, 'bad_license_key', 'license_key is missing or malformed.' );
		}
		if ( ! /^[a-f0-9]{64}$/.test( siteId ) ) {
			throw new HttpError( 400, 'bad_site_id', 'site_id must be a 64 character hexadecimal fingerprint.' );
		}

		const account = await verifier.verify( licenseKey );
		if ( ! account ) {
			throw new HttpError( 403, 'invalid_license', 'This licence is not valid or has expired.' );
		}

		ledger.upsertAccount( account );
		if ( ! ledger.registerSite( account.accountId, siteId, account.maxSites ) ) {
			throw new HttpError( 403, 'site_limit', `This licence is already used on ${ account.maxSites } site(s), which is its limit.` );
		}
		ledger.ensureGrant( account.accountId, account.monthlyAllowance );

		const expires = Math.floor( now() / 1000 ) + config.tokenTtlSeconds;
		send( res, 200, {
			token: signToken( { acc: account.accountId, site: siteId, exp: expires }, config.tokenSecret ),
			expires_at: new Date( expires * 1000 ).toISOString(),
			plan: account.plan,
			monthly_allowance: account.monthlyAllowance,
		} );
	}

	function accountFor( payload: TokenPayload ) {
		const account = ledger.getAccount( payload.acc );
		if ( ! account ) {
			throw new HttpError( 401, 'invalid_token', 'Unknown account. Activate the site again.' );
		}
		ledger.ensureGrant( account.accountId, account.monthlyAllowance );
		return account;
	}

	async function suggest( req: IncomingMessage, res: ServerResponse ): Promise<void> {
		const payload = authenticate( req );
		if ( ! limit( siteLimiter, `site:${ payload.site }`, res ) ) {
			return;
		}

		const parsed = validateSuggest( await readJson( req, bodyLimit ), config.maxImageBytes );
		if ( ! parsed.ok ) {
			throw new HttpError( parsed.status, parsed.code, parsed.message );
		}
		const request = parsed.value;
		const account = accountFor( payload );

		// A repeat of a request that was already paid for returns the same answer and charges nothing.
		const reply = ( stored: string, cached: boolean ) => {
			const balance = ledger.balance( account.accountId, account.monthlyAllowance );
			send( res, 200, { ...JSON.parse( stored ), credits_remaining: balance.total, cached } );
		};

		const existing = ledger.findRequest( request.requestId );
		if ( existing ) {
			if ( existing.accountId !== account.accountId ) {
				throw new HttpError( 409, 'request_conflict', 'That request id belongs to another account.' );
			}
			return reply( existing.response, true );
		}

		const before = ledger.balance( account.accountId, account.monthlyAllowance );
		if ( before.total < 1 ) {
			send( res, 402, { error: { code: 'insufficient_credits', message: 'No credits left. They renew on the first of the month, or you can buy a top-up.' }, credits_remaining: 0, resets_at: before.resetsAt } );
			return;
		}

		let suggestion;
		try {
			suggestion = await provider.suggest( { image: request.image, mime: request.mime, locale: request.locale, mode: request.mode } );
		} catch {
			// The provider failed, so nothing was delivered and nothing is charged.
			throw new HttpError( 502, 'provider_error', 'The suggestion service is unavailable right now. You were not charged. Please try again later.' );
		}

		const candidates = request.mode === 'alt' ? [] : cleanCandidates( suggestion.candidates, 3 );
		const alt = request.mode === 'filename' ? '' : cleanAlt( suggestion.alt, 125 );
		if ( ( request.mode !== 'alt' && candidates.length === 0 ) || ( request.mode !== 'filename' && alt === '' ) ) {
			throw new HttpError( 502, 'provider_error', 'The suggestion service returned nothing usable. You were not charged. Please try again.' );
		}

		const stored = JSON.stringify( { request_id: request.requestId, candidates, alt } );
		try {
			const result = ledger.spend( account.accountId, payload.site, request.requestId, stored, suggestion.costUsd );
			reply( result.response, result.duplicate );
		} catch ( error ) {
			if ( error instanceof InsufficientCredits ) {
				send( res, 402, { error: { code: 'insufficient_credits', message: 'No credits left.' }, credits_remaining: 0 } );
				return;
			}
			throw error;
		}
	}

	async function credits( req: IncomingMessage, res: ServerResponse ): Promise<void> {
		const payload = authenticate( req );
		if ( ! limit( siteLimiter, `site:${ payload.site }`, res ) ) {
			return;
		}

		const account = accountFor( payload );
		const balance = ledger.balance( account.accountId, account.monthlyAllowance );
		send( res, 200, {
			balance: balance.total,
			monthly_allowance: account.monthlyAllowance,
			allowance_remaining: balance.allowanceRemaining,
			topup_balance: balance.topup,
			period: balance.period,
			resets_at: balance.resetsAt,
			suggestions_total: ledger.spendCount( account.accountId ),
			plan: account.plan,
		} );
	}

	async function topup( req: IncomingMessage, res: ServerResponse ): Promise<void> {
		const given = String( req.headers[ 'x-admin-key' ] ?? '' );
		if ( config.adminKey === '' || ! safeEqual( given, config.adminKey ) ) {
			throw new HttpError( 403, 'forbidden', 'Admin key required.' );
		}

		const body = ( await readJson( req, 4096 ) ) as Record<string, unknown>;
		const accountId = typeof body?.account_id === 'string' ? body.account_id : '';
		const amount = Number( body?.amount );
		if ( ! ledger.getAccount( accountId ) ) {
			throw new HttpError( 404, 'unknown_account', 'No such account.' );
		}
		if ( ! Number.isInteger( amount ) || amount < 1 || amount > 1_000_000 ) {
			throw new HttpError( 400, 'bad_amount', 'amount must be a whole number from 1 to 1,000,000.' );
		}

		ledger.topup( accountId, amount, typeof body?.reason === 'string' ? body.reason.slice( 0, 200 ) : 'top-up' );
		send( res, 200, { balance: ledger.balance( accountId ).total } );
	}

	async function handler( req: IncomingMessage, res: ServerResponse ): Promise<void> {
		const path = new URL( req.url ?? '/', 'http://localhost' ).pathname;

		try {
			if ( req.method === 'GET' && path === '/health' ) {
				return send( res, 200, { ok: true } );
			}
			if ( req.method === 'POST' && path === '/v1/auth/activate' ) {
				return await activate( req, res );
			}
			if ( req.method === 'POST' && path === '/v1/suggest' ) {
				return await suggest( req, res );
			}
			if ( req.method === 'GET' && path === '/v1/credits' ) {
				return await credits( req, res );
			}
			if ( req.method === 'POST' && path === '/v1/admin/topup' ) {
				return await topup( req, res );
			}
			throw new HttpError( 404, 'not_found', 'No such route.' );
		} catch ( error ) {
			if ( error instanceof HttpError ) {
				return send( res, error.status, { error: { code: error.code, message: error.message } } );
			}
			// Never echo internals, and never log the request body.
			console.error( `unhandled error on ${ req.method } ${ path }: ${ error instanceof Error ? error.message : 'unknown' }` );
			send( res, 500, { error: { code: 'server_error', message: 'Something went wrong on our side.' } } );
		}
	}

	return { server: createServer( ( req, res ) => void handler( req, res ) ), handler };
}
