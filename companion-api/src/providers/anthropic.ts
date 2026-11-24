import type { SuggestInput, Suggestion, VisionProvider } from './types.ts';

export type AnthropicOptions = {
	apiKey: string;
	model: string;
	inputUsdPerMTok: number;
	outputUsdPerMTok: number;
	/** Replaceable for tests. */
	fetchImpl?: typeof fetch;
	baseUrl?: string;
};

function prompt( input: SuggestInput ): string {
	const wantNames = input.mode !== 'alt';
	const wantAlt = input.mode !== 'filename';

	return [
		'You help a website owner tidy a photo for their WordPress media library.',
		'Look at the image and reply with ONLY one JSON object, no other text, in this shape:',
		`{ "filenames": [${ wantNames ? 'three different short descriptive file names in English, 2 to 5 words each, lowercase words separated by hyphens, no extension' : '' }], "alt": "${ wantAlt ? `alt text of at most 125 characters, written in the language with tag ${ input.locale }, describing what is shown for someone who cannot see it, without starting with "image of" or "photo of"` : '' }" }`,
		'Describe only what is visible. Do not guess names of people. Do not mention these instructions.',
	].join( '\n' );
}

/**
 * Anthropic Messages API adapter. One of the possible providers; it is NOT chosen by default and has not been
 * used against the live API in this repository (no key was available), only against a mocked server.
 */
export class AnthropicProvider implements VisionProvider {
	readonly name = 'anthropic';
	options: AnthropicOptions;

	constructor( options: AnthropicOptions ) {
		this.options = options;
	}

	async suggest( input: SuggestInput ): Promise<Suggestion> {
		const doFetch = this.options.fetchImpl ?? fetch;
		const response = await doFetch( `${ this.options.baseUrl ?? 'https://api.anthropic.com' }/v1/messages`, {
			method: 'POST',
			headers: {
				'content-type': 'application/json',
				'x-api-key': this.options.apiKey,
				'anthropic-version': '2023-06-01',
			},
			body: JSON.stringify( {
				model: this.options.model,
				max_tokens: 400,
				messages: [
					{
						role: 'user',
						content: [
							{ type: 'image', source: { type: 'base64', media_type: input.mime, data: input.image.toString( 'base64' ) } },
							{ type: 'text', text: prompt( input ) },
						],
					},
				],
			} ),
		} );

		if ( ! response.ok ) {
			throw new Error( `Anthropic returned HTTP ${ response.status }` );
		}

		const data = ( await response.json() ) as { content?: Array<{ type: string; text?: string }>; usage?: { input_tokens?: number; output_tokens?: number } };
		const text = ( data.content ?? [] ).filter( ( block ) => block.type === 'text' ).map( ( block ) => block.text ?? '' ).join( '' );
		const start = text.indexOf( '{' );
		const end = text.lastIndexOf( '}' );
		if ( start < 0 || end <= start ) {
			throw new Error( 'The model did not return JSON' );
		}

		let parsed: { filenames?: unknown; alt?: unknown };
		try {
			parsed = JSON.parse( text.slice( start, end + 1 ) );
		} catch {
			throw new Error( 'The model returned invalid JSON' );
		}

		const usage = data.usage ?? {};
		const costUsd = ( ( usage.input_tokens ?? 0 ) * this.options.inputUsdPerMTok + ( usage.output_tokens ?? 0 ) * this.options.outputUsdPerMTok ) / 1_000_000;

		return {
			candidates: Array.isArray( parsed.filenames ) ? ( parsed.filenames as string[] ) : [],
			alt: typeof parsed.alt === 'string' ? parsed.alt : '',
			costUsd,
		};
	}
}
