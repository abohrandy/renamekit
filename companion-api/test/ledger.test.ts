import assert from 'node:assert/strict';
import { test } from 'node:test';
import { InsufficientCredits, Ledger, periodOf } from '../src/ledger.ts';

function ledgerAt( start: Date ): { ledger: Ledger; clock: { now: Date } } {
	const clock = { now: start };
	const ledger = new Ledger( ':memory:', () => clock.now );
	ledger.upsertAccount( { accountId: 'a1', plan: 'solo', monthlyAllowance: 3, maxSites: 1 } );
	return { ledger, clock };
}

test( 'the monthly allowance is granted once per month, however often it is requested', () => {
	const { ledger } = ledgerAt( new Date( '2026-11-10T10:00:00Z' ) );
	ledger.ensureGrant( 'a1', 3 );
	ledger.ensureGrant( 'a1', 3 );
	ledger.ensureGrant( 'a1', 3 );

	assert.equal( ledger.balance( 'a1' ).total, 3 );
	assert.equal( ledger.balance( 'a1' ).period, '2026-11' );
} );

test( 'a spend uses the allowance first and then bought credits', () => {
	const { ledger } = ledgerAt( new Date( '2026-11-10T10:00:00Z' ) );
	ledger.ensureGrant( 'a1', 3 );
	ledger.topup( 'a1', 2, 'test' );

	for ( let i = 1; i <= 4; i++ ) {
		ledger.spend( 'a1', 's1', `r${ i }`, '{}', 0.001 );
	}

	const balance = ledger.balance( 'a1' );
	assert.equal( balance.allowanceRemaining, 0 );
	assert.equal( balance.topup, 1, 'Three from the allowance, then one top-up credit.' );
	assert.equal( balance.total, 1 );
} );

test( 'spending with nothing left throws and records nothing', () => {
	const { ledger } = ledgerAt( new Date( '2026-11-10T10:00:00Z' ) );
	ledger.ensureGrant( 'a1', 1 );
	ledger.spend( 'a1', 's1', 'r1', '{}', 0 );

	assert.throws( () => ledger.spend( 'a1', 's1', 'r2', '{}', 0 ), InsufficientCredits );
	assert.equal( ledger.spendCount( 'a1' ), 1 );
	assert.equal( ledger.findRequest( 'r2' ), undefined );
} );

test( 'a repeated request id returns the stored answer and spends nothing', () => {
	const { ledger } = ledgerAt( new Date( '2026-11-10T10:00:00Z' ) );
	ledger.ensureGrant( 'a1', 3 );

	const first = ledger.spend( 'a1', 's1', 'same', '{"a":1}', 0.001 );
	const again = ledger.spend( 'a1', 's1', 'same', '{"a":2}', 0.001 );

	assert.equal( first.duplicate, false );
	assert.equal( again.duplicate, true );
	assert.equal( again.response, '{"a":1}', 'The first answer is the one that is kept.' );
	assert.equal( ledger.balance( 'a1' ).total, 2 );
	assert.equal( ledger.spendCount( 'a1' ), 1 );
} );

test( 'a new month gives a fresh allowance, does not carry unused credits, and keeps bought credits', () => {
	const { ledger, clock } = ledgerAt( new Date( '2026-11-30T23:00:00Z' ) );
	ledger.ensureGrant( 'a1', 3 );
	ledger.topup( 'a1', 10, 'bought' );
	ledger.spend( 'a1', 's1', 'r1', '{}', 0 );
	assert.equal( ledger.balance( 'a1' ).allowanceRemaining, 2 );

	clock.now = new Date( '2026-12-01T00:00:01Z' );
	ledger.ensureGrant( 'a1', 3 );

	const balance = ledger.balance( 'a1' );
	assert.equal( balance.period, '2026-12' );
	assert.equal( balance.allowanceRemaining, 3, 'The 2 unused November credits are gone, not added to 3.' );
	assert.equal( balance.topup, 10, 'Bought credits never expire.' );
	assert.equal( balance.total, 13 );
} );

test( 'the reset date is the first of next month, UTC', () => {
	const { ledger } = ledgerAt( new Date( '2026-12-31T23:59:00Z' ) );
	assert.equal( ledger.balance( 'a1' ).resetsAt, '2027-01-01T00:00:00.000Z' );
	assert.equal( periodOf( new Date( '2027-01-01T00:00:00Z' ) ), '2027-01' );
} );

test( 'sites are limited by the plan, and a known site is always allowed back', () => {
	const { ledger } = ledgerAt( new Date( '2026-11-10T10:00:00Z' ) );

	assert.equal( ledger.registerSite( 'a1', 'site-one', 1 ), true );
	assert.equal( ledger.registerSite( 'a1', 'site-one', 1 ), true );
	assert.equal( ledger.registerSite( 'a1', 'site-two', 1 ), false );
	assert.equal( ledger.registerSite( 'a1', 'site-two', 2 ), true, 'A bigger plan makes room.' );
} );

test( 'accounts do not share credits', () => {
	const { ledger } = ledgerAt( new Date( '2026-11-10T10:00:00Z' ) );
	ledger.upsertAccount( { accountId: 'a2', plan: 'solo', monthlyAllowance: 3, maxSites: 1 } );
	ledger.ensureGrant( 'a1', 3 );
	ledger.ensureGrant( 'a2', 3 );

	ledger.spend( 'a1', 's1', 'r1', '{}', 0 );

	assert.equal( ledger.balance( 'a1' ).total, 2 );
	assert.equal( ledger.balance( 'a2' ).total, 3 );
} );

test( 'the total cost recorded matches the sum of the suggestions', () => {
	const { ledger } = ledgerAt( new Date( '2026-11-10T10:00:00Z' ) );
	ledger.ensureGrant( 'a1', 3 );
	ledger.spend( 'a1', 's1', 'r1', '{}', 0.0004 );
	ledger.spend( 'a1', 's1', 'r2', '{}', 0.0006 );

	assert.ok( Math.abs( ledger.totalCostUsd( 'a1' ) - 0.001 ) < 1e-9 );
	assert.equal( ledger.recentSpends( 'a1' ).length, 2 );
} );
