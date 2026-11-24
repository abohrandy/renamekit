// Credit ledger on SQLite (node:sqlite). Every credit movement is a row in `events`, so a balance can always
// be recomputed and audited. Two buckets: "allowance" (the monthly allowance; does not roll over) and "topup"
// (bought credits; never expire while the licence is active). A suggestion spends the allowance first.

import { DatabaseSync } from 'node:sqlite';

export type Clock = () => Date;

export type AccountRecord = {
	accountId: string;
	plan: string;
	monthlyAllowance: number;
	maxSites: number;
};

export type Balance = {
	period: string;
	resetsAt: string;
	monthlyAllowance: number;
	allowanceRemaining: number;
	topup: number;
	total: number;
};

export type SpendResult = {
	duplicate: boolean;
	response: string;
	siteId: string | null;
	accountId: string;
};

export class InsufficientCredits extends Error {
	constructor() {
		super( 'insufficient_credits' );
		this.name = 'InsufficientCredits';
	}
}

export function periodOf( date: Date ): string {
	return `${ date.getUTCFullYear() }-${ String( date.getUTCMonth() + 1 ).padStart( 2, '0' ) }`;
}

export function nextPeriodStart( date: Date ): string {
	return new Date( Date.UTC( date.getUTCFullYear(), date.getUTCMonth() + 1, 1 ) ).toISOString();
}

export class Ledger {
	db: DatabaseSync;
	clock: Clock;

	constructor( path: string, clock: Clock = () => new Date() ) {
		this.db = new DatabaseSync( path );
		this.clock = clock;
		this.db.exec( `
			PRAGMA journal_mode = WAL;
			CREATE TABLE IF NOT EXISTS accounts (
				account_id TEXT PRIMARY KEY,
				plan TEXT NOT NULL,
				monthly_allowance INTEGER NOT NULL,
				max_sites INTEGER NOT NULL,
				created_at TEXT NOT NULL
			);
			CREATE TABLE IF NOT EXISTS sites (
				account_id TEXT NOT NULL,
				site_id TEXT NOT NULL,
				created_at TEXT NOT NULL,
				PRIMARY KEY (account_id, site_id)
			);
			CREATE TABLE IF NOT EXISTS events (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				account_id TEXT NOT NULL,
				site_id TEXT,
				kind TEXT NOT NULL,
				bucket TEXT NOT NULL,
				period TEXT,
				delta INTEGER NOT NULL,
				request_id TEXT,
				response TEXT,
				cost_usd REAL NOT NULL DEFAULT 0,
				created_at TEXT NOT NULL
			);
			CREATE UNIQUE INDEX IF NOT EXISTS events_request ON events (request_id) WHERE request_id IS NOT NULL;
			CREATE UNIQUE INDEX IF NOT EXISTS events_grant ON events (account_id, period) WHERE kind = 'grant';
			CREATE INDEX IF NOT EXISTS events_account ON events (account_id, bucket, period);
		` );
	}

	close(): void {
		this.db.close();
	}

	upsertAccount( account: AccountRecord ): void {
		this.db
			.prepare(
				`INSERT INTO accounts (account_id, plan, monthly_allowance, max_sites, created_at) VALUES (?, ?, ?, ?, ?)
				 ON CONFLICT(account_id) DO UPDATE SET plan = excluded.plan, monthly_allowance = excluded.monthly_allowance, max_sites = excluded.max_sites`
			)
			.run( account.accountId, account.plan, account.monthlyAllowance, account.maxSites, this.clock().toISOString() );
	}

	getAccount( accountId: string ): AccountRecord | undefined {
		const row = this.db.prepare( 'SELECT account_id, plan, monthly_allowance, max_sites FROM accounts WHERE account_id = ?' ).get( accountId ) as { account_id: string; plan: string; monthly_allowance: number; max_sites: number } | undefined;
		return row ? { accountId: row.account_id, plan: row.plan, monthlyAllowance: Number( row.monthly_allowance ), maxSites: Number( row.max_sites ) } : undefined;
	}

	/** Register a site against the licence. False when the plan's site limit is already used by other sites. */
	registerSite( accountId: string, siteId: string, maxSites: number ): boolean {
		const exists = this.db.prepare( 'SELECT 1 AS x FROM sites WHERE account_id = ? AND site_id = ?' ).get( accountId, siteId );
		if ( exists ) {
			return true;
		}

		const count = Number( ( this.db.prepare( 'SELECT COUNT(*) AS n FROM sites WHERE account_id = ?' ).get( accountId ) as { n: number } ).n );
		if ( count >= maxSites ) {
			return false;
		}

		this.db.prepare( 'INSERT INTO sites (account_id, site_id, created_at) VALUES (?, ?, ?)' ).run( accountId, siteId, this.clock().toISOString() );
		return true;
	}

	/** Give the account its monthly allowance once per month. Safe to call on every request. */
	ensureGrant( accountId: string, allowance: number ): void {
		const now = this.clock();
		this.db
			.prepare( `INSERT OR IGNORE INTO events (account_id, kind, bucket, period, delta, created_at) VALUES (?, 'grant', 'allowance', ?, ?, ?)` )
			.run( accountId, periodOf( now ), allowance, now.toISOString() );
	}

	balance( accountId: string, monthlyAllowance = 0 ): Balance {
		const now = this.clock();
		const period = periodOf( now );
		const allowance = this.db.prepare( `SELECT COALESCE(SUM(delta), 0) AS n FROM events WHERE account_id = ? AND bucket = 'allowance' AND period = ?` ).get( accountId, period ) as { n: number };
		const topup = this.db.prepare( `SELECT COALESCE(SUM(delta), 0) AS n FROM events WHERE account_id = ? AND bucket = 'topup'` ).get( accountId ) as { n: number };

		return {
			period,
			resetsAt: nextPeriodStart( now ),
			monthlyAllowance,
			allowanceRemaining: Number( allowance.n ),
			topup: Number( topup.n ),
			total: Number( allowance.n ) + Number( topup.n ),
		};
	}

	findRequest( requestId: string ): { accountId: string; siteId: string | null; response: string } | undefined {
		const row = this.db.prepare( 'SELECT account_id, site_id, response FROM events WHERE request_id = ?' ).get( requestId ) as { account_id: string; site_id: string | null; response: string } | undefined;
		return row ? { accountId: row.account_id, siteId: row.site_id, response: row.response } : undefined;
	}

	/**
	 * Spend one credit for a finished suggestion. Idempotent by request id: a repeat returns the stored response
	 * and spends nothing. Throws InsufficientCredits when both buckets are empty.
	 */
	spend( accountId: string, siteId: string, requestId: string, response: string, costUsd: number ): SpendResult {
		this.db.exec( 'BEGIN IMMEDIATE' );
		try {
			const existing = this.db.prepare( 'SELECT account_id, site_id, response FROM events WHERE request_id = ?' ).get( requestId ) as { account_id: string; site_id: string | null; response: string } | undefined;
			if ( existing ) {
				this.db.exec( 'COMMIT' );
				return { duplicate: true, response: existing.response, siteId: existing.site_id, accountId: existing.account_id };
			}

			const now = this.clock();
			const period = periodOf( now );
			const allowance = Number( ( this.db.prepare( `SELECT COALESCE(SUM(delta), 0) AS n FROM events WHERE account_id = ? AND bucket = 'allowance' AND period = ?` ).get( accountId, period ) as { n: number } ).n );
			const topup = Number( ( this.db.prepare( `SELECT COALESCE(SUM(delta), 0) AS n FROM events WHERE account_id = ? AND bucket = 'topup'` ).get( accountId ) as { n: number } ).n );

			let bucket: 'allowance' | 'topup';
			if ( allowance > 0 ) {
				bucket = 'allowance';
			} else if ( topup > 0 ) {
				bucket = 'topup';
			} else {
				throw new InsufficientCredits();
			}

			this.db
				.prepare( `INSERT INTO events (account_id, site_id, kind, bucket, period, delta, request_id, response, cost_usd, created_at) VALUES (?, ?, 'spend', ?, ?, -1, ?, ?, ?, ?)` )
				.run( accountId, siteId, bucket, bucket === 'allowance' ? period : null, requestId, response, costUsd, now.toISOString() );
			this.db.exec( 'COMMIT' );

			return { duplicate: false, response, siteId, accountId };
		} catch ( error ) {
			try {
				this.db.exec( 'ROLLBACK' );
			} catch {
				// Already rolled back or committed.
			}
			throw error;
		}
	}

	topup( accountId: string, amount: number, reason: string ): void {
		this.db
			.prepare( `INSERT INTO events (account_id, kind, bucket, period, delta, response, created_at) VALUES (?, 'topup', 'topup', NULL, ?, ?, ?)` )
			.run( accountId, amount, reason, this.clock().toISOString() );
	}

	/** Number of suggestions paid for in a period (default: now). */
	spendCount( accountId: string ): number {
		return Number( ( this.db.prepare( `SELECT COUNT(*) AS n FROM events WHERE account_id = ? AND kind = 'spend'` ).get( accountId ) as { n: number } ).n );
	}

	totalCostUsd( accountId: string ): number {
		return Number( ( this.db.prepare( `SELECT COALESCE(SUM(cost_usd), 0) AS n FROM events WHERE account_id = ? AND kind = 'spend'` ).get( accountId ) as { n: number } ).n );
	}

	recentSpends( accountId: string, limit = 20 ): Array<{ requestId: string; siteId: string | null; bucket: string; createdAt: string; costUsd: number }> {
		const rows = this.db
			.prepare( `SELECT request_id, site_id, bucket, created_at, cost_usd FROM events WHERE account_id = ? AND kind = 'spend' ORDER BY id DESC LIMIT ?` )
			.all( accountId, limit ) as Array<{ request_id: string; site_id: string | null; bucket: string; created_at: string; cost_usd: number }>;
		return rows.map( ( r ) => ( { requestId: r.request_id, siteId: r.site_id, bucket: r.bucket, createdAt: r.created_at, costUsd: r.cost_usd } ) );
	}
}
