<?php
/**
 * Privacy exporter/eraser tests.
 *
 * @package OBLD\Tests
 */

declare( strict_types=1 );

namespace OBLD\Tests;

use OBLD\Privacy;
use PHPUnit\Framework\TestCase;

/**
 * Personal-data tools integration.
 */
final class PrivacyTest extends TestCase {

	protected function setUp(): void {
		obld_test_reset();
	}

	public function test_registers_an_exporter_and_an_eraser(): void {
		$privacy = new Privacy();

		$exporters = $privacy->register_exporter( array() );
		$erasers   = $privacy->register_eraser( array() );

		self::assertArrayHasKey( 'lxd-integral-microcredentials-for-learndash', $exporters );
		self::assertIsCallable( $exporters['lxd-integral-microcredentials-for-learndash']['callback'] );
		self::assertArrayHasKey( 'lxd-integral-microcredentials-for-learndash', $erasers );
		self::assertIsCallable( $erasers['lxd-integral-microcredentials-for-learndash']['callback'] );
	}

	public function test_export_queries_awards_by_account_and_by_a_deleted_accounts_address(): void {
		obld_test_add_user( 7, 'learner@example.test' );

		$result = ( new Privacy() )->export( 'learner@example.test' );

		self::assertTrue( $result['done'] );
		self::assertSame( array(), $result['data'] );
		$sql = $GLOBALS['wpdb']->queries[0];
		self::assertStringContainsString( 'FROM wp_obld_awards a', $sql );
		self::assertStringContainsString( 'WHERE a.user_id = 7', $sql );
		self::assert_address_matches_deleted_accounts_only( 'learner@example.test', $sql );
	}

	public function test_erase_blanks_award_emails_and_deletes_the_users_log_rows(): void {
		obld_test_add_user( 7, 'learner@example.test' );

		$result = ( new Privacy() )->erase( 'learner@example.test' );

		self::assertTrue( $result['done'] );
		$queries = $GLOBALS['wpdb']->queries;
		self::assertCount( 2, $queries );
		self::assertStringContainsString( "UPDATE wp_obld_awards a SET a.recipient_email = ''", $queries[0] );
		self::assertStringContainsString( 'a.user_id = 7', $queries[0] );
		self::assert_address_matches_deleted_accounts_only( 'learner@example.test', $queries[0] );
		self::assertSame( 'DELETE FROM wp_obld_logs WHERE user_id = 7', $queries[1] );
	}

	public function test_erase_for_an_unknown_email_touches_awards_only(): void {
		$result = ( new Privacy() )->erase( 'nobody@example.test' );

		self::assertTrue( $result['done'] );
		self::assertCount( 1, $GLOBALS['wpdb']->queries );
		self::assertStringContainsString( 'a.user_id = 0', $GLOBALS['wpdb']->queries[0] );
		self::assert_address_matches_deleted_accounts_only( 'nobody@example.test', $GLOBALS['wpdb']->queries[0] );
	}

	/**
	 * An address can pass to another person, so on its own it may only match an
	 * award whose account is gone.
	 *
	 * @param string $email Address in the request.
	 * @param string $sql   Query issued.
	 */
	private static function assert_address_matches_deleted_accounts_only( string $email, string $sql ): void {
		self::assertStringContainsString(
			"OR ( a.recipient_email = '{$email}' AND NOT EXISTS ( SELECT 1 FROM wp_users u WHERE u.ID = a.user_id ) )",
			$sql
		);
	}
}
