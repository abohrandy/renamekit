import { createHash } from 'node:crypto';
import type { SuggestInput, Suggestion, VisionProvider } from './types.ts';

const WORDS = [
	'sunny', 'quiet', 'golden', 'rustic', 'modern', 'bright', 'cozy', 'misty', 'urban', 'coastal',
	'garden', 'harbor', 'meadow', 'studio', 'market', 'bridge', 'forest', 'street', 'summit', 'kitchen',
	'portrait', 'workshop', 'terrace', 'skyline', 'lantern', 'orchard', 'canyon', 'village', 'workspace', 'sunrise',
];

/** Deterministic stand-in for a vision model: the same image always gets the same suggestion. Costs a fixed amount. */
export class FakeProvider implements VisionProvider {
	readonly name = 'fake';
	calls: Array<{ locale: string; mode: string; bytes: number }>;
	failNext: boolean;
	delayMs: number;

	constructor( options: { delayMs?: number } = {} ) {
		this.calls = [];
		this.failNext = false;
		this.delayMs = options.delayMs ?? 0;
	}

	async suggest( input: SuggestInput ): Promise<Suggestion> {
		this.calls.push( { locale: input.locale, mode: input.mode, bytes: input.image.length } );

		if ( this.delayMs > 0 ) {
			await new Promise( ( resolve ) => setTimeout( resolve, this.delayMs ) );
		}
		if ( this.failNext ) {
			this.failNext = false;
			throw new Error( 'simulated provider outage' );
		}

		const hash = createHash( 'sha256' ).update( input.image ).digest();
		const word = ( offset: number ) => WORDS[ hash[ offset ] % WORDS.length ];

		const names = [ 0, 3, 6 ].map( ( o ) => `${ word( o ) }-${ word( o + 1 ) }-${ word( o + 2 ) }` );
		return {
			candidates: input.mode === 'alt' ? [] : names,
			alt: input.mode === 'filename' ? '' : `A ${ word( 9 ) } ${ word( 10 ) } scene with a ${ word( 11 ) } in the foreground`,
			costUsd: 0.0004,
		};
	}
}
