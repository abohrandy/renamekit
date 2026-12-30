<?php
/**
 * Asks for suggestions, keeps them pending, and applies them only when a human approves (FR-8).
 *
 * @package ReelasImageRenamer
 */

namespace ReelasImageRenamer\Premium\Ai;

use ReelasImageRenamer\Rename\RenameService;
use WP_Error;

/**
 * A pending suggestion never changes a file or its alt text. The one exception is the owner's explicit
 * "apply automatically" switch, which is off by default.
 */
class SuggestionService {

	/**
	 * Errors that mean the whole run should stop and wait for the owner, not just fail one image.
	 */
	const STOP_CODES = array( 'insufficient_credits', 'no_consent', 'no_licence', 'not_configured', 'no_license_key', 'invalid_license', 'site_limit' );

	/**
	 * Service client.
	 *
	 * @var ApiClient
	 */
	private $client;

	/**
	 * Suggestion storage.
	 *
	 * @var SuggestionRepository
	 */
	private $repository;

	/**
	 * Image preparer.
	 *
	 * @var ImagePreparer
	 */
	private $preparer;

	/**
	 * Create the service.
	 *
	 * @param ApiClient|null            $client     Service client.
	 * @param SuggestionRepository|null $repository Suggestion storage.
	 * @param ImagePreparer|null        $preparer   Image preparer.
	 */
	public function __construct( ?ApiClient $client = null, ?SuggestionRepository $repository = null, ?ImagePreparer $preparer = null ) {
		$this->client     = $client ?? new ApiClient();
		$this->repository = $repository ?? new SuggestionRepository();
		$this->preparer   = $preparer ?? new ImagePreparer();
	}

	/**
	 * Request a suggestion for one image.
	 *
	 * @param int    $attachment_id Attachment ID.
	 * @param string $mode          alt, filename or both.
	 * @return array<string,mixed>|WP_Error id, status, candidates, alt, credits_remaining, existing.
	 */
	public function request( int $attachment_id, string $mode = 'both' ) {
		$not_ready = $this->client->not_ready();
		if ( null !== $not_ready ) {
			return $not_ready;
		}

		$open = $this->repository->find_open_for( $attachment_id );
		if ( null !== $open && 'pending' === $open->status ) {
			return $this->describe( $open, true );
		}

		$image = $this->preparer->prepare( $attachment_id );
		if ( $image instanceof WP_Error ) {
			return $image;
		}

		// Write the request down first. If the answer is lost, the retry reuses this id and is not charged again.
		if ( null !== $open ) {
			$id         = (int) $open->id;
			$request_id = (string) $open->request_id;
		} else {
			$request_id = wp_generate_uuid4();
			$id         = $this->repository->insert_requesting( $attachment_id, $request_id, $mode );
			if ( 0 === $id ) {
				return new WP_Error( 'storage_failed', __( 'The request could not be recorded.', 'reelas-image-renamer' ) );
			}
		}

		$answer = $this->client->suggest( $request_id, $image['bytes'], $image['mime'], $mode );
		if ( $answer instanceof WP_Error ) {
			// A busy or unreachable service may succeed next time with the same id; anything else is final.
			if ( ! in_array( $answer->get_error_code(), array( 'service_unreachable', 'service_error', 'provider_error', 'rate_limited' ), true ) ) {
				$this->repository->set_failed( $id, $answer->get_error_message() );
			}
			return $answer;
		}

		$this->repository->set_result( $id, array_map( 'strval', (array) ( $answer['candidates'] ?? array() ) ), (string) ( $answer['alt'] ?? '' ) );

		$row    = $this->repository->get( $id );
		$result = null === $row ? array() : $this->describe( $row, false );
		if ( isset( $answer['credits_remaining'] ) ) {
			$result['credits_remaining'] = (int) $answer['credits_remaining'];
		}

		if ( null !== $row && ! empty( Settings::get()['auto_apply'] ) ) {
			$candidates = (array) json_decode( (string) $row->candidates, true );
			$applied    = $this->approve(
				$id,
				array(
					'filename' => array() === $candidates ? null : 0,
					'alt'      => '' === (string) $row->alt ? null : (string) $row->alt,
				)
			);
			if ( $applied instanceof WP_Error ) {
				return array_merge( $result, array( 'auto_apply_error' => $applied->get_error_message() ) );
			}
			$result['status']  = 'approved';
			$result['applied'] = true;
		}

		return $result;
	}

	/**
	 * Apply a suggestion after a human chose what to keep.
	 *
	 * @param int                 $id     Suggestion ID.
	 * @param array<string,mixed> $choice filename: candidate number (0 to 2), a custom name, or null to keep the file name; alt: alt text or null to leave it.
	 * @return array<string,mixed>|WP_Error
	 */
	public function approve( int $id, array $choice ) {
		$row = $this->repository->get( $id );
		if ( null === $row || 'pending' !== $row->status ) {
			return new WP_Error( 'not_pending', __( 'That suggestion is not waiting for review.', 'reelas-image-renamer' ) );
		}

		$attachment_id = (int) $row->attachment_id;
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return new WP_Error( 'attachment_gone', __( 'The media item no longer exists.', 'reelas-image-renamer' ) );
		}

		$candidates = (array) json_decode( (string) $row->candidates, true );
		$name       = $choice['filename'] ?? null;
		if ( is_int( $name ) || ( is_string( $name ) && ctype_digit( $name ) && strlen( $name ) < 3 && isset( $candidates[ (int) $name ] ) ) ) {
			$name = $candidates[ (int) $name ] ?? null;
		}
		$name = is_string( $name ) && '' !== trim( $name ) ? trim( $name ) : null;

		$alt = $choice['alt'] ?? null;
		$alt = is_string( $alt ) ? trim( sanitize_text_field( $alt ) ) : '';
		$alt = function_exists( 'mb_substr' ) ? mb_substr( $alt, 0, 500 ) : substr( $alt, 0, 500 );

		// Rename first: if it cannot be done, nothing else is changed.
		$renamed = '';
		if ( null !== $name ) {
			$result = ( new RenameService() )->rename( $attachment_id, $name );
			if ( $result instanceof WP_Error ) {
				return $result;
			}
			$renamed = (string) $result['new_stem'];
		}

		if ( '' !== $alt ) {
			update_post_meta( $attachment_id, '_wp_attachment_image_alt', wp_slash( $alt ) );
			delete_post_meta( $attachment_id, '_reelas_image_renamer_decorative' );
		}

		$this->repository->decide( $id, 'approved', $renamed );

		/**
		 * Fires after a human approved a suggestion.
		 *
		 * @param int    $id            Suggestion ID.
		 * @param int    $attachment_id Attachment ID.
		 * @param string $renamed       New file stem, or '' if the name was kept.
		 * @param string $alt           Alt text written, or '' if unchanged.
		 */
		do_action( 'reelas_image_renamer_ai_approved', $id, $attachment_id, $renamed, $alt );

		return array(
			'renamed' => $renamed,
			'alt'     => $alt,
		);
	}

	/**
	 * Discard a suggestion without changing anything.
	 *
	 * @param int $id Suggestion ID.
	 * @return bool
	 */
	public function reject( int $id ): bool {
		return $this->repository->decide( $id, 'rejected' );
	}

	/**
	 * Array form of a row.
	 *
	 * @param object $row      Row.
	 * @param bool   $existing Whether the suggestion already existed.
	 * @return array<string,mixed>
	 */
	private function describe( object $row, bool $existing ): array {
		return array(
			'id'         => (int) $row->id,
			'status'     => (string) $row->status,
			'candidates' => (array) json_decode( (string) $row->candidates, true ),
			'alt'        => (string) $row->alt,
			'existing'   => $existing,
		);
	}
}
