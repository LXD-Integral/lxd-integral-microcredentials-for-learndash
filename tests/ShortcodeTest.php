<?php
/**
 * Shortcode tests.
 *
 * @package OBLD\Tests
 */

declare( strict_types=1 );

namespace OBLD\Tests;

use OBLD\Display\BadgeList;
use OBLD\Display\Shortcode;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/BadgeListTest.php'; // FakeEarnedAwardRepository.

/**
 * Who may show whose badges.
 */
final class ShortcodeTest extends TestCase {

	private const LEARNER     = 7;
	private const ADMIN       = 1;
	private const CONTRIBUTOR = 5;

	private FakeEarnedAwardRepository $awards;
	private Shortcode $shortcode;

	protected function setUp(): void {
		obld_test_reset();
		$GLOBALS['obld_test_can']                      = false;
		$GLOBALS['obld_test_user_caps'][ self::ADMIN ] = array( 'list_users' );

		$this->awards       = new FakeEarnedAwardRepository();
		$this->awards->rows = array(
			(object) array(
				'badge_name'      => 'Private Badge',
				'badge_image_url' => '',
				'issued_at'       => '',
			),
		);
		$this->shortcode    = new Shortcode( new BadgeList( $this->awards ) );
	}

	private function render_on_page_by( int $author ): string {
		$GLOBALS['obld_test_current_post'] = new \WP_Post( 20, 'page', 'Showcase', 'publish', (string) $author );

		return $this->shortcode->render( array( 'user' => (string) self::LEARNER ) );
	}

	public function test_an_administrators_page_shows_a_named_learner_to_everyone(): void {
		$this->assertStringContainsString( 'Private Badge', $this->render_on_page_by( self::ADMIN ) );
		$this->assertSame( 0, obld_test_fired_count( 'litespeed_control_set_nocache' ), 'A showcase stays cacheable.' );
	}

	public function test_a_contributors_page_never_looks_the_learner_up(): void {
		$this->assertSame( '', $this->render_on_page_by( self::CONTRIBUTOR ) );
		$this->assertSame( array(), $this->awards->queried );
	}

	public function test_an_administrator_viewing_that_page_does_not_change_the_answer(): void {
		$GLOBALS['obld_test_current_user'] = self::ADMIN;

		$this->assertSame( '', $this->render_on_page_by( self::CONTRIBUTOR ) );
	}

	public function test_someone_who_can_edit_the_page_is_told_why(): void {
		$GLOBALS['obld_test_can'] = true;

		$html = $this->render_on_page_by( self::CONTRIBUTOR );

		$this->assertStringContainsString( 'allowed to list users', $html );
		$this->assertStringNotContainsString( 'Private Badge', $html );
		$this->assertSame( array(), $this->awards->queried );
		$this->assertSame( 1, obld_test_fired_count( 'litespeed_control_set_nocache' ), 'An editor-only notice must not be cached for visitors.' );
	}

	public function test_outside_any_post_a_named_learner_is_refused(): void {
		$this->assertSame( '', $this->shortcode->render( array( 'user' => self::LEARNER ) ) );
	}

	public function test_learners_always_see_their_own_badges(): void {
		$GLOBALS['obld_test_current_user'] = self::LEARNER;

		$this->assertStringContainsString( 'Private Badge', $this->render_on_page_by( self::CONTRIBUTOR ) );
		$this->assertStringContainsString( 'Private Badge', $this->shortcode->render( '' ) );
	}

	public function test_a_site_can_widen_the_rule(): void {
		add_filter( 'obld_shortcode_may_show_user', static fn ( bool $allowed, int $user_id ): bool => self::LEARNER === $user_id );

		$this->assertStringContainsString( 'Private Badge', $this->render_on_page_by( self::CONTRIBUTOR ) );
	}
}
