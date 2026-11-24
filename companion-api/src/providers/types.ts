export type Mode = 'alt' | 'filename' | 'both';

export type SuggestInput = {
	image: Buffer;
	mime: string;
	/** Language for the alt text, for example "en" or "de-DE". */
	locale: string;
	mode: Mode;
};

export type Suggestion = {
	/** Up to three file-name candidates (empty when mode is "alt"). */
	candidates: string[];
	/** Alt text of at most 125 characters (empty when mode is "filename"). */
	alt: string;
	/** Estimated provider cost of this call in US dollars. */
	costUsd: number;
};

/** A vision model behind the API. The provider is chosen after measuring cost on real images (PRD milestone M3). */
export interface VisionProvider {
	readonly name: string;
	suggest( input: SuggestInput ): Promise<Suggestion>;
}
