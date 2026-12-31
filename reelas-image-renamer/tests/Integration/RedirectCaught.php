<?php
namespace ReelasImageRenamer\Tests\Integration;

/**
 * Thrown by the wp_redirect filter so a test can inspect the redirect without the request exiting.
 */
final class RedirectCaught extends \Exception {

	/** @var string */
	public $location;

	/** @var int */
	public $status;

	public function __construct( string $location, int $status ) {
		parent::__construct( 'redirect' );
		$this->location = $location;
		$this->status   = $status;
	}
}
