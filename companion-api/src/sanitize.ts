// Cleans what a vision model returns, so the plugin only ever receives safe, tidy suggestions.

/** A file name candidate: lowercase ASCII words joined by hyphens, at most 60 characters, no extension. */
export function cleanName( raw: unknown ): string {
	if ( typeof raw !== 'string' ) {
		return '';
	}

	const name = raw
		.normalize( 'NFKD' )
		.replace( /[̀-ͯ]/g, '' )
		.toLowerCase()
		.replace( /\.[a-z0-9]{2,4}$/, '' )
		.replace( /[^a-z0-9]+/g, '-' )
		.replace( /^-+|-+$/g, '' )
		.slice( 0, 60 )
		.replace( /-+$/g, '' );

	return name;
}

/** Up to `wanted` different, non-empty candidates, in the order given. */
export function cleanCandidates( list: unknown, wanted = 3 ): string[] {
	if ( ! Array.isArray( list ) ) {
		return [];
	}

	const seen = new Set<string>();
	for ( const item of list ) {
		const name = cleanName( item );
		if ( name !== '' && name.length >= 3 ) {
			seen.add( name );
		}
		if ( seen.size >= wanted ) {
			break;
		}
	}
	return [ ...seen ];
}

/** Alt text of at most `max` characters, cut at a word boundary, without a lead-in such as "Image of". */
export function cleanAlt( raw: unknown, max = 125 ): string {
	if ( typeof raw !== 'string' ) {
		return '';
	}

	let alt = raw
		.replace( /[\u0000-\u001f\u007f]/g, ' ' )
		.replace( /\s+/g, ' ' )
		.trim()
		.replace( /^(?:an?\s+)?(?:image|picture|photo|photograph)\s+(?:of|showing)\s+/i, '' );

	if ( alt.length > max ) {
		alt = alt.slice( 0, max );
		const lastSpace = alt.lastIndexOf( ' ' );
		if ( lastSpace > max * 0.6 ) {
			alt = alt.slice( 0, lastSpace );
		}
	}

	alt = alt.replace( /[\s,;:\-–—]+$/g, '' ).trim();
	return alt.charAt( 0 ).toUpperCase() + alt.slice( 1 );
}
