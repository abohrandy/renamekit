import type { Mode } from './providers/types.ts';

export type Failure = { ok: false; status: number; code: string; message: string };

const MODES: Mode[] = [ 'alt', 'filename', 'both' ];

function startsWith( bytes: Buffer, signature: number[], offset = 0 ): boolean {
	return signature.every( ( value, index ) => bytes[ offset + index ] === value );
}

/** The file really is what its mime type says (the first bytes, not just the label). */
export function matchesMime( bytes: Buffer, mime: string ): boolean {
	if ( mime === 'image/jpeg' ) {
		return startsWith( bytes, [ 0xff, 0xd8, 0xff ] );
	}
	if ( mime === 'image/png' ) {
		return startsWith( bytes, [ 0x89, 0x50, 0x4e, 0x47 ] );
	}
	if ( mime === 'image/webp' ) {
		return startsWith( bytes, [ 0x52, 0x49, 0x46, 0x46 ] ) && startsWith( bytes, [ 0x57, 0x45, 0x42, 0x50 ], 8 );
	}
	return false;
}

export type SuggestRequest = {
	requestId: string;
	locale: string;
	mode: Mode;
	mime: string;
	image: Buffer;
};

export function validateSuggest( body: unknown, maxImageBytes: number ): { ok: true; value: SuggestRequest } | Failure {
	const fail = ( status: number, code: string, message: string ): Failure => ( { ok: false, status, code, message } );

	if ( typeof body !== 'object' || body === null ) {
		return fail( 400, 'bad_request', 'Send a JSON object.' );
	}
	const b = body as Record<string, unknown>;

	if ( typeof b.request_id !== 'string' || ! /^[A-Za-z0-9_-]{8,64}$/.test( b.request_id ) ) {
		return fail( 400, 'bad_request_id', 'request_id must be 8 to 64 letters, digits, hyphens or underscores.' );
	}
	if ( typeof b.locale !== 'string' || ! /^[a-z]{2,3}(?:[-_][A-Za-z0-9]{2,8})?$/.test( b.locale ) ) {
		return fail( 400, 'bad_locale', 'locale must look like "en" or "de-DE".' );
	}
	if ( typeof b.mode !== 'string' || ! MODES.includes( b.mode as Mode ) ) {
		return fail( 400, 'bad_mode', 'mode must be alt, filename or both.' );
	}
	if ( typeof b.mime !== 'string' || ! [ 'image/jpeg', 'image/png', 'image/webp' ].includes( b.mime ) ) {
		return fail( 415, 'unsupported_media', 'Only JPEG, PNG and WebP images are accepted.' );
	}
	if ( typeof b.image !== 'string' || b.image === '' ) {
		return fail( 400, 'missing_image', 'image must be the image bytes, base64 encoded.' );
	}
	if ( b.image.length > Math.ceil( ( maxImageBytes * 4 ) / 3 ) + 8 ) {
		return fail( 413, 'image_too_large', 'The image is larger than allowed. Send a version no longer than 1024 pixels on the long edge.' );
	}
	if ( ! /^[A-Za-z0-9+/=\s]+$/.test( b.image ) ) {
		return fail( 400, 'bad_image', 'image is not valid base64.' );
	}

	const bytes = Buffer.from( b.image, 'base64' );
	if ( bytes.length === 0 || bytes.length > maxImageBytes ) {
		return fail( 413, 'image_too_large', 'The image is larger than allowed.' );
	}
	if ( ! matchesMime( bytes, b.mime ) ) {
		return fail( 415, 'unsupported_media', 'The file is not the image type it claims to be.' );
	}

	return { ok: true, value: { requestId: b.request_id, locale: b.locale.replace( '_', '-' ), mode: b.mode as Mode, mime: b.mime, image: bytes } };
}
