// Configuration, read from environment variables so no secret is ever written to a file in the repository.

export type ProviderName = 'fake' | 'anthropic';

export type Config = {
	port: number;
	dbPath: string;
	/** Secret used to sign site tokens. Must be long and random in production. */
	tokenSecret: string;
	/** Key for the admin endpoints (top-ups). Empty disables them. */
	adminKey: string;
	tokenTtlSeconds: number;
	/** Largest accepted image, in bytes after base64 decoding. The plugin sends at most a 1024 px JPEG. */
	maxImageBytes: number;
	/** Requests allowed per site per minute. */
	rateLimitPerMinute: number;
	provider: ProviderName;
	anthropicApiKey: string;
	anthropicModel: string;
	/** Dollar rates per million tokens, used only to estimate the cost of a suggestion. */
	anthropicInputUsdPerMTok: number;
	anthropicOutputUsdPerMTok: number;
	/** JSON file of licences for the static verifier (development and tests). */
	licensesFile: string;
};

function num( value: string | undefined, fallback: number ): number {
	const parsed = Number( value );
	return value !== undefined && value !== '' && Number.isFinite( parsed ) ? parsed : fallback;
}

export function loadConfig( env: Record<string, string | undefined> = process.env ): Config {
	const provider = env.REELAS_IMAGE_RENAMER_PROVIDER === 'anthropic' ? 'anthropic' : 'fake';

	return {
		port: num( env.PORT, 8787 ),
		dbPath: env.REELAS_IMAGE_RENAMER_DB ?? 'reelas-image-renamer-ledger.sqlite',
		tokenSecret: env.REELAS_IMAGE_RENAMER_TOKEN_SECRET ?? '',
		adminKey: env.REELAS_IMAGE_RENAMER_ADMIN_KEY ?? '',
		tokenTtlSeconds: num( env.REELAS_IMAGE_RENAMER_TOKEN_TTL, 24 * 3600 ),
		maxImageBytes: num( env.REELAS_IMAGE_RENAMER_MAX_IMAGE_BYTES, 1.5 * 1024 * 1024 ),
		rateLimitPerMinute: num( env.REELAS_IMAGE_RENAMER_RATE_LIMIT, 60 ),
		provider,
		anthropicApiKey: env.ANTHROPIC_API_KEY ?? '',
		anthropicModel: env.REELAS_IMAGE_RENAMER_ANTHROPIC_MODEL ?? 'claude-haiku-5-5',
		anthropicInputUsdPerMTok: num( env.ANTHROPIC_INPUT_USD_PER_MTOK, 0 ),
		anthropicOutputUsdPerMTok: num( env.ANTHROPIC_OUTPUT_USD_PER_MTOK, 0 ),
		licensesFile: env.REELAS_IMAGE_RENAMER_LICENSES_FILE ?? 'licenses.dev.json',
	};
}
