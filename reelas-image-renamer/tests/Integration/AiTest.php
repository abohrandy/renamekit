<?php
namespace ReelasImageRenamer\Tests\Integration;

use ReelasImageRenamer\Log\Installer as LogInstaller;
use ReelasImageRenamer\Premium\Ai\Settings as AiSettings;
use ReelasImageRenamer\Premium\Ai\SuggestionRepository;
use ReelasImageRenamer\Premium\Ai\SuggestionService;
use ReelasImageRenamer\Premium\Bulk\BulkService;
use ReelasImageRenamer\Premium\Bulk\JobRepository;
use ReelasImageRenamer\Premium\Bulk\Runner;
use ReelasImageRenamer\Premium\Db\Installer;
use ReelasImageRenamer\Rename\RenameService;
use ReelasImageRenamer\Settings\Settings;
use ReelasImageRenamer\Tests\Fixture\BulkFixture;
use WP_UnitTestCase;

/**
 * FR-8 / FR-9, plugin side: nothing leaves the site before consent, suggestions change nothing until approved,
 * a lost answer is retried with the same request id, and running out of credits pauses the job.
 */
final class AiTest extends WP_UnitTestCase {

	/** @var BulkFixture */
	private $fx;

	/** @var array<int,array<string,mixed>> Requests the fake service received. */
	private $calls = array();

	/** @var int Credits left in the fake service. */
	private $credits = 1000;

	/** @var string|null Force every suggest call to fail with this HTTP status. */
	private $fail_status = null;

	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		LogInstaller::install();
		Installer::install();
		add_filter( 'reelas_image_renamer_pro_active', '__return_true' );
		add_filter(
			'reelas_image_renamer_api_url',
			static function () {
				return 'https://api.reelas-image-renamer.test';
			}
		);
		add_filter(
			'reelas_image_renamer_license_key',
			static function () {
				return 'TEST-KEY';
			}
		);
		add_filter( 'pre_http_request', array( $this, 'fake_service' ), 10, 3 );

		delete_option( Settings::OPTION );
		delete_option( AiSettings::OPTION );

		$this->calls       = array();
		$this->credits     = 1000;
		$this->fail_status = null;

		$this->fx = new BulkFixture();
		$this->fx->destroy();
		$this->fx->create( 4 );
	}

	public function tear_down(): void {
		$this->fx->destroy();
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'reelas_image_renamer_pro_active' );
		remove_all_filters( 'reelas_image_renamer_api_url' );
		remove_all_filters( 'reelas_image_renamer_license_key' );
		delete_option( AiSettings::OPTION );
		parent::tear_down();
	}

	/**
	 * Stand-in for the companion API.
	 *
	 * @param mixed  $pre  Preempted response.
	 * @param array  $args Request arguments.
	 * @param string $url  Address.
	 * @return mixed
	 */
	public function fake_service( $pre, $args, $url ) {
		if ( 0 !== strpos( (string) $url, 'https://api.reelas-image-renamer.test' ) ) {
			return $pre;
		}
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		$body = json_decode( (string) ( $args['body'] ?? '' ), true );

		$this->calls[] = array(
			'path' => $path,
			'body' => is_array( $body ) ? $body : array(),
		);

		$respond = static function ( int $status, array $data ) {
			return array(
				'headers'  => array(),
				'body'     => wp_json_encode( $data ),
				'response' => array(
					'code'    => $status,
					'message' => '',
				),
			);
		};

		if ( '/v1/auth/activate' === $path ) {
			return $respond(
				200,
				array(
					'token'      => 'tok',
					'expires_at' => gmdate( 'c', time() + 3600 ),
				)
			);
		}
		if ( '/v1/credits' === $path ) {
			return $respond(
				200,
				array(
					'balance'             => $this->credits,
					'allowance_remaining' => $this->credits,
					'topup_balance'       => 0,
					'resets_at'           => gmdate( 'c', time() + 86400 ),
				)
			);
		}
		if ( '/v1/suggest' === $path ) {
			if ( null !== $this->fail_status ) {
				return $respond(
					(int) $this->fail_status,
					array(
						'error' => array(
							'code'    => 'provider_error',
							'message' => 'Busy.',
						),
					)
				);
			}
			if ( $this->credits < 1 ) {
				return $respond(
					402,
					array(
						'error'             => array(
							'code'    => 'insufficient_credits',
							'message' => 'No credits.',
						),
						'credits_remaining' => 0,
					)
				);
			}
			--$this->credits;
			return $respond(
				200,
				array(
					'candidates'        => array( 'blue-square-' . count( $this->calls ), 'plain-blue-tile', 'small-blue-image' ),
					'alt'               => 'A plain blue square.',
					'credits_remaining' => $this->credits,
				)
			);
		}

		return $respond(
			404,
			array(
				'error' => array(
					'code'    => 'not_found',
					'message' => 'No.',
				),
			)
		);
	}

	private function consent(): void {
		AiSettings::grant_consent( get_current_user_id() );
	}

	private function suggest_calls(): array {
		return array_values(
			array_filter(
				$this->calls,
				static function ( $call ) {
					return '/v1/suggest' === $call['path'];
				}
			)
		);
	}

	public function test_nothing_is_sent_before_the_owner_agrees(): void {
		$result = ( new SuggestionService() )->request( $this->fx->attachments[0] );

		$this->assertWPError( $result );
		$this->assertSame( 'no_consent', $result->get_error_code() );
		$this->assertCount( 0, $this->calls, 'No request may be made before consent.' );

		$this->assertWPError( ( new BulkService() )->start_suggest( $this->fx->attachments, 10 ) );
	}

	public function test_nothing_is_sent_without_a_licence(): void {
		$this->consent();
		remove_all_filters( 'reelas_image_renamer_pro_active' );
		add_filter( 'reelas_image_renamer_pro_active', '__return_false' );

		$result = ( new SuggestionService() )->request( $this->fx->attachments[0] );

		$this->assertWPError( $result );
		$this->assertCount( 0, $this->calls );
	}

	public function test_withdrawing_consent_stops_requests_and_forgets_the_token(): void {
		$this->consent();
		( new SuggestionService() )->request( $this->fx->attachments[0] );
		$this->assertNotSame( '', AiSettings::get()['token'] );

		AiSettings::revoke_consent();
		$before = count( $this->calls );
		$result = ( new SuggestionService() )->request( $this->fx->attachments[1] );

		$this->assertWPError( $result );
		$this->assertSame( '', AiSettings::get()['token'] );
		$this->assertCount( $before, $this->calls );
	}

	public function test_the_request_carries_only_the_image_and_no_site_details(): void {
		$this->consent();
		$id = $this->fx->attachments[0];

		$result = ( new SuggestionService() )->request( $id );
		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );

		$activate = array_values(
			array_filter(
				$this->calls,
				static function ( $call ) {
					return '/v1/auth/activate' === $call['path'];
				}
			)
		);
		$this->assertSame( array( 'license_key', 'site_id' ), array_keys( $activate[0]['body'] ) );
		$this->assertSame( hash( 'sha256', home_url() ), $activate[0]['body']['site_id'] );

		$sent = $this->suggest_calls();
		$this->assertCount( 1, $sent );
		$this->assertEqualsCanonicalizing( array( 'request_id', 'locale', 'mode', 'mime', 'image' ), array_keys( $sent[0]['body'] ) );

		$json = (string) wp_json_encode( $this->calls );
		$this->assertStringNotContainsString( home_url(), $json );
		$this->assertStringNotContainsString( basename( (string) get_attached_file( $id ) ), $json );
		$this->assertStringNotContainsString( wp_get_current_user()->user_login, $json );

		$image = getimagesizefromstring( (string) base64_decode( $sent[0]['body']['image'], true ) );
		$this->assertNotFalse( $image );
		$this->assertLessThanOrEqual( 1024, max( $image[0], $image[1] ) );
	}

	public function test_a_pending_suggestion_changes_nothing(): void {
		$this->consent();
		$id     = $this->fx->attachments[0];
		$before = ( new RenameService() )->current_stem( $id );
		update_post_meta( $id, '_wp_attachment_image_alt', 'Original alt' );

		$result = ( new SuggestionService() )->request( $id );

		$this->assertSame( 'pending', $result['status'] );
		$this->assertCount( 3, $result['candidates'] );
		$this->assertSame( $before, ( new RenameService() )->current_stem( $id ) );
		$this->assertSame( 'Original alt', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	}

	public function test_asking_again_for_a_pending_image_does_not_charge_again(): void {
		$this->consent();
		$id = $this->fx->attachments[0];

		( new SuggestionService() )->request( $id );
		$again = ( new SuggestionService() )->request( $id );

		$this->assertTrue( $again['existing'] );
		$this->assertCount( 1, $this->suggest_calls() );
		$this->assertSame( 999, $this->credits );
	}

	public function test_a_failed_attempt_is_retried_with_the_same_request_id(): void {
		$this->consent();
		$id = $this->fx->attachments[0];

		$this->fail_status = 503;
		$first             = ( new SuggestionService() )->request( $id );
		$this->assertWPError( $first );

		$this->fail_status = null;
		$second            = ( new SuggestionService() )->request( $id );
		$this->assertIsArray( $second );

		$sent = $this->suggest_calls();
		$this->assertCount( 2, $sent );
		$this->assertSame( $sent[0]['body']['request_id'], $sent[1]['body']['request_id'] );
	}

	public function test_approving_renames_the_file_and_sets_the_alt_text(): void {
		$this->consent();
		$id      = $this->fx->attachments[0];
		$service = new SuggestionService();
		$made    = $service->request( $id );

		$result = $service->approve(
			(int) $made['id'],
			array(
				'filename' => 1,
				'alt'      => 'A plain blue square.',
			)
		);

		$this->assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		$this->assertSame( 'plain-blue-tile', ( new RenameService() )->current_stem( $id ) );
		$this->assertSame( 'A plain blue square.', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
		$this->assertSame( 'approved', ( new SuggestionRepository() )->get( (int) $made['id'] )->status );

		$this->assertWPError( $service->approve( (int) $made['id'], array( 'filename' => 0 ) ), 'A decided suggestion cannot be applied twice.' );
	}

	public function test_approving_with_a_custom_name_or_alt_only(): void {
		$this->consent();
		$service = new SuggestionService();

		$a = $service->request( $this->fx->attachments[0] );
		$service->approve( (int) $a['id'], array( 'filename' => 'my-own-name' ) );
		$this->assertSame( 'my-own-name', ( new RenameService() )->current_stem( $this->fx->attachments[0] ) );

		$b      = $service->request( $this->fx->attachments[1] );
		$before = ( new RenameService() )->current_stem( $this->fx->attachments[1] );
		$service->approve( (int) $b['id'], array( 'alt' => 'Only the alt' ) );
		$this->assertSame( $before, ( new RenameService() )->current_stem( $this->fx->attachments[1] ) );
		$this->assertSame( 'Only the alt', get_post_meta( $this->fx->attachments[1], '_wp_attachment_image_alt', true ) );
	}

	public function test_rejecting_changes_nothing(): void {
		$this->consent();
		$id      = $this->fx->attachments[0];
		$before  = ( new RenameService() )->current_stem( $id );
		$service = new SuggestionService();
		$made    = $service->request( $id );

		$this->assertTrue( $service->reject( (int) $made['id'] ) );
		$this->assertSame( $before, ( new RenameService() )->current_stem( $id ) );
		$this->assertSame( 'rejected', ( new SuggestionRepository() )->get( (int) $made['id'] )->status );
	}

	public function test_auto_apply_is_off_by_default_and_applies_when_the_owner_turns_it_on(): void {
		$this->consent();
		$this->assertFalse( AiSettings::get()['auto_apply'] );

		AiSettings::update( array( 'auto_apply' => true ) );
		$id     = $this->fx->attachments[0];
		$result = ( new SuggestionService() )->request( $id );

		$this->assertSame( 'approved', $result['status'] );
		$this->assertSame( $result['candidates'][0], ( new RenameService() )->current_stem( $id ) );
		$this->assertSame( 'A plain blue square.', get_post_meta( $id, '_wp_attachment_image_alt', true ) );
	}

	public function test_running_out_of_credits_pauses_the_job_without_losing_work(): void {
		$this->consent();
		$this->credits = 2;

		$job_id = ( new BulkService() )->start_suggest( $this->fx->attachments, 4 );
		$this->assertIsInt( $job_id );

		$runner = new Runner();
		$state  = array( 'status' => 'running' );
		for ( $i = 0; $i < 10 && 'running' === $state['status']; $i++ ) {
			$state = $runner->run_batch( $job_id, 25 );
		}

		$jobs = new JobRepository();
		$this->assertSame( 'paused', $jobs->get( $job_id )->status );
		$this->assertNotSame( '', (string) $jobs->note_of( $jobs->get( $job_id ) ) );
		$this->assertSame( 2, ( new SuggestionRepository() )->counts()['pending'] );
	}

	public function test_a_hundred_suggestions_use_exactly_a_hundred_credits(): void {
		$this->consent();
		$this->fx->create( 96, 'EXTRA_' );

		$service = new SuggestionService();
		foreach ( $this->fx->attachments as $id ) {
			$this->assertIsArray( $service->request( $id ) );
		}

		$this->assertCount( 100, $this->fx->attachments );
		$this->assertSame( 900, $this->credits );
		$this->assertSame( 100, ( new SuggestionRepository() )->counts()['pending'] );
	}

	public function test_the_credit_balance_is_remembered(): void {
		$this->consent();
		$this->credits = 42;

		$balance = ( new \ReelasImageRenamer\Premium\Ai\ApiClient() )->credits();

		$this->assertIsArray( $balance );
		$this->assertSame( 42, AiSettings::balance() );
	}
}
