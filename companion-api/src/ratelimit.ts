/** A simple fixed-window limiter, per key. In memory: it limits bursts, while the ledger limits total spending. */
export class RateLimiter {
	limit: number;
	windowMs: number;
	now: () => number;
	hits: Map<string, { start: number; count: number }>;

	constructor( limit: number, windowMs = 60_000, now: () => number = () => Date.now() ) {
		this.limit = limit;
		this.windowMs = windowMs;
		this.now = now;
		this.hits = new Map();
	}

	hit( key: string ): { ok: boolean; retryAfterSeconds: number } {
		const time = this.now();
		const entry = this.hits.get( key );

		if ( ! entry || time - entry.start >= this.windowMs ) {
			this.hits.set( key, { start: time, count: 1 } );
			this.prune( time );
			return { ok: true, retryAfterSeconds: 0 };
		}

		entry.count += 1;
		if ( entry.count > this.limit ) {
			return { ok: false, retryAfterSeconds: Math.max( 1, Math.ceil( ( entry.start + this.windowMs - time ) / 1000 ) ) };
		}
		return { ok: true, retryAfterSeconds: 0 };
	}

	/** Forget old windows so the map cannot grow without bound. */
	prune( time: number ): void {
		if ( this.hits.size < 5000 ) {
			return;
		}
		for ( const [ key, entry ] of this.hits ) {
			if ( time - entry.start >= this.windowMs ) {
				this.hits.delete( key );
			}
		}
	}
}
