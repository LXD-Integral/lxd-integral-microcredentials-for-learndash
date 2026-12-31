<?php
/**
 * WpHttpTransport tests.
 *
 * @package OBLD\Tests
 */

declare( strict_types=1 );

namespace OBLD\Tests;

use OBLD\Api\WpHttpTransport;
use PHPUnit\Framework\TestCase;

/**
 * The production transport's limits.
 */
final class WpHttpTransportTest extends TestCase {

	private const LIMIT = 10 * 1024 * 1024;

	protected function setUp(): void {
		obld_test_reset();
	}

	private function request( int $bytes ): array|\WP_Error {
		$GLOBALS['obld_test_http']['response'] = array(
			'code' => 200,
			'body' => str_repeat( 'x', $bytes ),
		);

		return ( new WpHttpTransport() )->request( 'GET', 'https://example.test/' );
	}

	public function test_a_response_at_the_limit_is_accepted(): void {
		$result = $this->request( self::LIMIT );

		$this->assertIsArray( $result );
		$this->assertSame( 200, $result['code'] );
	}

	public function test_a_response_over_the_limit_is_an_error_not_a_truncated_body(): void {
		$result = $this->request( self::LIMIT + 1 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'obld_response_too_large', $result->get_error_code() );
	}

	public function test_wordpress_is_told_to_stop_reading_and_never_to_redirect(): void {
		$this->request( 1 );

		$this->assertSame( self::LIMIT + 1, $GLOBALS['obld_test_http']['args']['limit_response_size'] );
		$this->assertSame( 0, $GLOBALS['obld_test_http']['args']['redirection'] );
	}
}
