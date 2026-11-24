// Licence checking and site tokens.
//
// The plugin sends its licence key once to /v1/auth/activate, with a one-way fingerprint of the site address
// (never the address itself). The API checks the licence, enforces the plan's site limit, and returns a short-lived
// signed token. Every other request carries only that token, so the licence key is not repeated on each request.

import { createHmac, timingSafeEqual } from 'node:crypto';
import { readFileSync } from 'node:fs';

export type Account = {
	accountId: string;
	plan: string;
	monthlyAllowance: number;
	maxSites: number;
};

/**
 * Checks a licence key. The Freemius implementation will call Freemius; until then StaticLicenseVerifier reads a file.
 * Returns null for an unknown, expired or revoked licence.
 */
export interface LicenseVerifier {
	verify( licenseKey: string ): Promise<Account | null>;
}

/** Plans from the PRD: Solo 1 site / 100 credits, Plus 5 sites / 500, Agency 25 sites / 2,500 per month. */
export const PLANS: Record<string, { maxSites: number; monthlyAllowance: number }> = {
	solo: { maxSites: 1, monthlyAllowance: 100 },
	plus: { maxSites: 5, monthlyAllowance: 500 },
	agency: { maxSites: 25, monthlyAllowance: 2500 },
};

export class StaticLicenseVerifier implements LicenseVerifier {
	licenses: Map<string, Account>;

	constructor( licenses: Record<string, { accountId: string; plan: string; monthlyAllowance?: number; maxSites?: number }> ) {
		this.licenses = new Map();
		for ( const [ key, value ] of Object.entries( licenses ) ) {
			const plan = PLANS[ value.plan ] ?? { maxSites: 1, monthlyAllowance: 0 };
			this.licenses.set( key, {
				accountId: value.accountId,
				plan: value.plan,
				monthlyAllowance: value.monthlyAllowance ?? plan.monthlyAllowance,
				maxSites: value.maxSites ?? plan.maxSites,
			} );
		}
	}

	static fromFile( path: string ): StaticLicenseVerifier {
		try {
			return new StaticLicenseVerifier( JSON.parse( readFileSync( path, 'utf8' ) ) );
		} catch {
			return new StaticLicenseVerifier( {} );
		}
	}

	async verify( licenseKey: string ): Promise<Account | null> {
		return this.licenses.get( licenseKey ) ?? null;
	}
}

export type TokenPayload = {
	/** Account ID. */
	acc: string;
	/** Site fingerprint. */
	site: string;
	/** Expiry, seconds since the epoch. */
	exp: number;
};

function b64url( input: Buffer | string ): string {
	return Buffer.from( input ).toString( 'base64url' );
}

export function signToken( payload: TokenPayload, secret: string ): string {
	const body = b64url( JSON.stringify( payload ) );
	const signature = createHmac( 'sha256', secret ).update( body ).digest( 'base64url' );
	return `${ body }.${ signature }`;
}

export function verifyToken( token: string, secret: string, nowSeconds: number ): TokenPayload | null {
	const [ body, signature, extra ] = token.split( '.' );
	if ( ! body || ! signature || extra !== undefined ) {
		return null;
	}

	const expected = createHmac( 'sha256', secret ).update( body ).digest();
	const given = Buffer.from( signature, 'base64url' );
	if ( given.length !== expected.length || ! timingSafeEqual( given, expected ) ) {
		return null;
	}

	try {
		const payload = JSON.parse( Buffer.from( body, 'base64url' ).toString( 'utf8' ) ) as TokenPayload;
		if ( typeof payload.acc !== 'string' || typeof payload.site !== 'string' || typeof payload.exp !== 'number' || payload.exp <= nowSeconds ) {
			return null;
		}
		return payload;
	} catch {
		return null;
	}
}
