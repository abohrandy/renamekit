<?php
/**
 * WP-CLI commands for AI suggestions (FR-10, Pro).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Cli;

use ReelasImageRenamer\Premium\Ai\ApiClient;
use ReelasImageRenamer\Premium\Ai\Settings;
use ReelasImageRenamer\Premium\Ai\SuggestionRepository;
use ReelasImageRenamer\Premium\Ai\SuggestionService;
use WP_CLI;

/**
 * Ask for AI suggestions and review them from the command line.
 */
final class AiCommands {

	/**
	 * Turn AI suggestions on or off. Turning them on is the owner's agreement that images are sent to the
	 * Reelas Image Renamer suggestion service when suggestions are requested.
	 *
	 * ## OPTIONS
	 *
	 * <on|off>
	 * : Whether to allow AI suggestions.
	 *
	 * [--yes]
	 * : Required to turn them on. Confirms you have read what is sent (see the AI suggestions screen).
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function consent( $args, $assoc_args ): void {
		if ( 'off' === ( $args[0] ?? '' ) ) {
			Settings::revoke_consent();
			WP_CLI::success( 'AI suggestions are off. Nothing will be sent.' );
			return;
		}

		if ( 'on' !== ( $args[0] ?? '' ) ) {
			WP_CLI::error( 'Use "on" or "off".' );
		}
		if ( ! isset( $assoc_args['yes'] ) ) {
			WP_CLI::error( 'Turning this on means images are sent to the Reelas Image Renamer suggestion service. Add --yes to confirm you agree.' );
		}

		Settings::grant_consent( 0 );
		WP_CLI::success( 'AI suggestions are on.' );
	}

	/**
	 * Show the credit balance from the suggestion service.
	 */
	public function credits(): void {
		$result = ( new ApiClient() )->credits();
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::log( sprintf( 'Balance: %d (monthly allowance left %d, bought credits %d). Renews %s.', $result['balance'], $result['allowance_remaining'], $result['topup_balance'], $result['resets_at'] ) );
		WP_CLI::success( 'Balance updated.' );
	}

	/**
	 * Ask for suggestions for some images. They wait for review; nothing is changed.
	 *
	 * ## OPTIONS
	 *
	 * <id>...
	 * : One or more attachment IDs.
	 *
	 * @param string[] $args Attachment IDs.
	 */
	public function suggest( $args ): void {
		$service = new SuggestionService();
		$ok      = 0;
		$failed  = 0;

		foreach ( $args as $id ) {
			$result = $service->request( (int) $id );
			if ( is_wp_error( $result ) ) {
				++$failed;
				WP_CLI::warning( sprintf( '#%d: %s', (int) $id, $result->get_error_message() ) );
				if ( in_array( $result->get_error_code(), SuggestionService::STOP_CODES, true ) ) {
					break;
				}
				continue;
			}
			++$ok;
			WP_CLI::log( sprintf( '#%d: suggestion %d is waiting for review.', (int) $id, $result['id'] ) );
		}

		if ( $failed > 0 && 0 === $ok ) {
			WP_CLI::error( 'No suggestions were made.' );
		}
		WP_CLI::success( sprintf( '%d suggestion(s) ready, %d problem(s).', $ok, $failed ) );
	}

	/**
	 * List suggestions waiting for review.
	 */
	public function pending(): void {
		$rows = array();
		foreach ( ( new SuggestionRepository() )->pending( 100 ) as $row ) {
			$rows[] = array(
				'id'            => (int) $row->id,
				'attachment_id' => (int) $row->attachment_id,
				'candidates'    => implode( ', ', (array) json_decode( (string) $row->candidates, true ) ),
				'alt'           => $row->alt,
			);
		}

		WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'attachment_id', 'candidates', 'alt' ) );
	}

	/**
	 * Approve a suggestion: rename the file and/or set the alt text.
	 *
	 * ## OPTIONS
	 *
	 * <suggestion-id>
	 * : Suggestion ID (see `wp reelas-image-renamer ai pending`).
	 *
	 * [--name=<choice>]
	 * : 0, 1 or 2 to use that candidate, or a name of your own. Leave out to keep the file name.
	 *
	 * [--alt=<text>]
	 * : Alt text to set. Leave out to keep the existing alt text.
	 *
	 * @param string[]             $args       Positional arguments.
	 * @param array<string,string> $assoc_args Flags.
	 */
	public function approve( $args, $assoc_args ): void {
		$result = ( new SuggestionService() )->approve(
			(int) $args[0],
			array(
				'filename' => $assoc_args['name'] ?? null,
				'alt'      => $assoc_args['alt'] ?? null,
			)
		);
		if ( is_wp_error( $result ) ) {
			WP_CLI::error( $result->get_error_message() );
		}

		WP_CLI::success( sprintf( 'Approved. Renamed to: %s. Alt text: %s.', '' === $result['renamed'] ? '(unchanged)' : $result['renamed'], '' === $result['alt'] ? '(unchanged)' : $result['alt'] ) );
	}
}
