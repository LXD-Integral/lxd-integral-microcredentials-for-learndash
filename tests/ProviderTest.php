<?php
/**
 * Provider tests.
 *
 * @package OBLD\Tests
 */

declare( strict_types=1 );

namespace OBLD\Tests;

use OBLD\Provider;
use PHPUnit\Framework\TestCase;

/**
 * Base URL filtering.
 */
final class ProviderTest extends TestCase {

	protected function setUp(): void {
		obld_test_reset();
	}

	public function test_default_base_urls_are_https(): void {
		self::assertSame( 'https://openbadgefactory.com', Provider::OBF->base_url() );
		self::assertSame( 'https://factory.cancred.ca', Provider::CanCred->base_url() );
	}

	public function test_filter_may_substitute_an_https_host(): void {
		add_filter( 'obld_provider_base_url', static fn() => 'https://staging.example.test/' );

		self::assertSame( 'https://staging.example.test', Provider::OBF->base_url() );
	}

	/**
	 * @dataProvider unsafe_urls
	 *
	 * @param mixed $url Filtered value.
	 */
	public function test_filter_cannot_downgrade_to_a_non_https_url( mixed $url ): void {
		add_filter( 'obld_provider_base_url', static fn() => $url );

		self::assertSame( 'https://factory.cancred.ca', Provider::CanCred->base_url() );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public function unsafe_urls(): array {
		return array(
			'http'       => array( 'http://evil.example' ),
			'scheme-less' => array( '//evil.example' ),
			'empty'      => array( '' ),
			'garbage'    => array( 'not a url' ),
		);
	}

	public function test_only_the_providers_own_https_addresses_are_used(): void {
		foreach ( array( 'https://openbadgefactory.com', 'https://openbadgefactory.com/a?b#c', 'HTTPS://OpenBadgeFactory.com:443/a' ) as $url ) {
			self::assertSame( $url, Provider::OBF->own_url( $url ) );
		}

		foreach (
			array(
				'',
				'http://openbadgefactory.com/a',
				'//openbadgefactory.com/a',
				'javascript:alert(1)',
				'data:image/png;base64,AAAA',
				'https://factory.cancred.ca/a',
				'https://evil.example/openbadgefactory.com',
				'https://openbadgefactory.com.evil.example/a',
				'https://sub.openbadgefactory.com/a',
				'https://openbadgefactory.com@evil.example/a',
				'https://user@openbadgefactory.com/a',
				'https://evil.example\\@openbadgefactory.com/a',
				'https://openbadgefactory.com:8443/a',
				"https://openbadgefactory.com\n.evil.example/a",
				' https://openbadgefactory.com/a',
			) as $url
		) {
			self::assertSame( '', Provider::OBF->own_url( $url ), $url );
		}
	}

	public function test_addresses_follow_a_substituted_host(): void {
		add_filter( 'obld_provider_base_url', static fn() => 'https://staging.example.test:8443/api' );

		self::assertSame( 'https://staging.example.test:8443/a', Provider::OBF->own_url( 'https://staging.example.test:8443/a' ) );
		self::assertSame( 'https://openbadgefactory.com/a', Provider::OBF->own_url( 'https://openbadgefactory.com/a' ), 'A proxy passes the real addresses through.' );
		self::assertSame( '', Provider::OBF->own_url( 'https://factory.cancred.ca/a' ) );
	}

	public function test_a_site_can_allow_another_address(): void {
		add_filter( 'obld_provider_url_allowed', static fn( bool $ok, string $url ): bool => $ok || str_starts_with( $url, 'https://cdn.example.test/' ) );

		self::assertSame( 'https://cdn.example.test/a.png', Provider::OBF->own_url( 'https://cdn.example.test/a.png' ) );
		self::assertSame( '', Provider::OBF->own_url( 'https://evil.example/a.png' ) );
	}
}
