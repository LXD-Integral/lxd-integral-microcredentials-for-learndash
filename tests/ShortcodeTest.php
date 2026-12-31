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
use OBLD\Display\ShowcaseApproval;
use OBLD\Log\Logger;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/BadgeListTest.php'; // FakeEarnedAwardRepository.

/**
 * Who may show whose badges.
 */
final class ShortcodeTest extends TestCase {

	private const LEARNER = 7;
	private const OTHER   = 8;
	private const ADMIN   = 1;
	private const EDITOR  = 5;
	private const PAGE    = 20;

	private FakeEarnedAwardRepository $awards;
	private ShowcaseApproval $approval;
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
		$this->approval     = new ShowcaseApproval( new Logger() );
		$this->shortcode    = new Shortcode( new BadgeList( $this->awards ), $this->approval );
	}

	private function page( string $content, int $author = self::ADMIN, int $id = self::PAGE, string $type = 'page', string $status = 'publish' ): \WP_Post {
		$post                              = new \WP_Post( $id, $type, 'Showcase', $status, (string) $author, $content );
		$GLOBALS['obld_test_posts'][ $id ] = $post;

		return $post;
	}

	/** Save in the block editor as someone who may (administrator) or may not (Editor) list users. */
	private function save( \WP_Post $post, bool $as_admin, array $sent = array( 'content' => 'x' ), bool $creating = false ): void {
		$GLOBALS['obld_test_can'] = $as_admin;
		$this->approval->on_block_editor_save( $post, new \WP_REST_Request( $sent ), $creating );
		$GLOBALS['obld_test_can'] = false;
	}

	/** Submit the classic editor's form as an administrator, with some fields changed. */
	private function classic_save( \WP_Post $post, array $changes = array() ): void {
		$_POST                    = array_filter(
			$changes + array(
				'action'   => 'editpost',
				'post_ID'  => (string) $post->ID,
				'content'  => $post->post_content,
				'_wpnonce' => 'nonce-update-post_' . $post->ID,
			),
			static fn ( ?string $value ): bool => null !== $value
		);
		$GLOBALS['obld_test_can'] = true;
		$this->approval->on_classic_save( (string) $post->ID );
		$GLOBALS['obld_test_can'] = false;
		$_POST                    = array();
	}

	private function visit( \WP_Post $post, int $learner = self::LEARNER ): string {
		$GLOBALS['obld_test_current_post'] = $post;

		return $this->shortcode->render( array( 'user' => (string) $learner ) );
	}

	public function test_a_page_an_administrator_saved_shows_the_named_learner_to_everyone(): void {
		$page = $this->page( '[user_badges user="7"]' );
		$this->save( $page, true );

		$this->assertStringContainsString( 'Private Badge', $this->visit( $page ) );
		$this->assertSame( 0, obld_test_fired_count( 'litespeed_control_set_nocache' ), 'A showcase stays cacheable.' );
	}

	public function test_an_administrators_save_approves_whoever_the_author_is(): void {
		$page = $this->page( '[user_badges user="7"]', self::EDITOR );
		$this->save( $page, true );

		$this->assertStringContainsString( 'Private Badge', $this->visit( $page ) );
	}

	public function test_an_editor_cannot_add_a_learner_to_an_administrators_page(): void {
		$this->save( $this->page( '[user_badges user="7"]' ), true );
		$edited = $this->page( '[user_badges user="7"][user_badges user="8"]' );
		$this->save( $edited, false );

		$this->assertSame( '', $this->visit( $edited, self::OTHER ) );
		$this->assertSame( array(), $this->awards->queried, 'The learner is never looked up.' );
		$this->assertStringContainsString( 'Private Badge', $this->visit( $edited ), 'The approved learner stays.' );
	}

	public function test_naming_an_administrator_as_author_approves_nothing(): void {
		$page = $this->page( '[user_badges user="7"]', self::ADMIN );
		$this->save( $page, false );

		$this->assertSame( '', $this->visit( $page ) );
	}

	public function test_a_learner_an_administrator_removed_cannot_be_put_back(): void {
		$this->save( $this->page( '[user_badges user="7"]' ), true );
		$this->save( $this->page( 'nothing here' ), true );
		$page = $this->page( '[user_badges user="7"]' );
		$this->save( $page, false );

		$this->assertSame( '', $this->visit( $page ) );
	}

	public function test_an_approval_copied_to_another_page_is_worthless(): void {
		$page = $this->page( '[user_badges user="7"]' );
		$this->save( $page, true );
		$copy                                          = $this->page( $page->post_content, self::ADMIN, 21 );
		$GLOBALS['obld_test_post_meta'][ $copy->ID ] = $GLOBALS['obld_test_post_meta'][ $page->ID ];

		$this->assertSame( '', $this->visit( $copy ) );
	}

	public function test_a_classic_editor_save_approves(): void {
		$page = $this->page( '[user_badges user="7"]', self::EDITOR );
		$this->classic_save( $page );

		$this->assertStringContainsString( 'Private Badge', $this->visit( $page ) );
	}

	public function test_a_save_without_the_content_approves_nothing(): void {
		$page = $this->page( '[user_badges user="7"]' );

		// Renamed, reordered or restored; then duplicated, in the Site Editor.
		$this->save( $page, true, array( 'title' => 'New' ) );
		$this->save( $page, true, array( 'content' => 'x' ), true );
		// Quick edit, a course builder, another page's form, a forged form.
		$this->classic_save( $page, array( 'action' => 'inline-save' ) );
		$this->classic_save( $page, array( 'content' => null ) );
		$this->classic_save( $page, array( 'post_ID' => '21' ) );
		$this->classic_save( $page, array( '_wpnonce' => 'nonce-update-post_21' ) );
		$this->classic_save( $page, array( '_wpnonce' => null ) );
		// Anything that saves a post in code: no request at all.
		$GLOBALS['obld_test_can'] = true;
		$this->approval->on_classic_save( $page->ID );
		$GLOBALS['obld_test_can'] = false;

		$this->assertSame( array(), $GLOBALS['obld_test_post_meta'] );
		$this->assertSame( '', $this->visit( $page ) );
	}

	public function test_a_shortcode_the_editor_does_not_show_is_not_approved(): void {
		foreach ( array( '<!-- [user_badges user="7"] -->', '<!-- wp:paragraph {"x":"[user_badges user=7]"} --><p>Hi</p><!-- /wp:paragraph -->', '<![CDATA[[user_badges user="7"]]]>', '<!-- open [user_badges user="7"]', '<a href="#" title="[user_badges user=7]">Hi</a>', '<img alt=\'> [user_badges user=7]\'>', '<style>[user_badges user="7"]</style>', '<!-- wp:group {"metadata":{"blockVisibility":false}} --><div><!-- wp:shortcode -->[user_badges user="7"]<!-- /wp:shortcode --></div><!-- /wp:group -->', '<!-- wp:group --><div title="<!-- wp:shortcode -->[user_badges user=7]<!-- /wp:shortcode -->"></div><!-- /wp:group -->' ) as $hidden ) {
			$page = $this->page( $hidden );
			$this->save( $page, true );
			$this->assertSame( '', $this->visit( $page ), $hidden );
		}

		$page = $this->page( "<!-- wp:shortcode -->\n[user_badges user=\"7\"]\n<!-- /wp:shortcode -->" );
		$this->save( $page, true );
		$this->assertStringContainsString( 'Private Badge', $this->visit( $page ) );
	}

	public function test_each_new_approval_is_logged_once(): void {
		$this->save( $this->page( '[user_badges user="7"]' ), true );
		$this->save( $this->page( '[user_badges user="7"][user_badges user="8"]' ), true );

		$this->assertSame( array( self::LEARNER, self::OTHER ), array_map( static fn ( array $insert ): ?int => $insert[1]['user_id'], $GLOBALS['wpdb']->inserts ) );
		$this->assertStringContainsString( 'approved by admin', $GLOBALS['wpdb']->inserts[0][1]['message'] );
	}

	public function test_a_synced_patterns_learners_count_once_the_pattern_is_approved(): void {
		$pattern = $this->page( '[user_badges user="7"]', self::ADMIN, 30, 'wp_block' );
		$page    = $this->page( '<!-- wp:block {"metadata":{"ref":31},"ref":30} /-->' );
		$this->page( '[user_badges user="8"]', self::ADMIN, 31, 'wp_block' );

		$this->save( $page, true );
		$this->assertSame( '', $this->visit( $page ), 'The page does not vouch for the pattern.' );

		$this->save( $pattern, true );
		$this->save( $page, true );
		$this->assertStringContainsString( 'Private Badge', $this->visit( $page ) );

		// Someone adds a learner to the pattern while an administrator edits the page.
		$this->save( $this->page( '[user_badges user="7"][user_badges user="8"]', self::ADMIN, 30, 'wp_block' ), false );
		$this->save( $page, true );
		$this->assertSame( '', $this->visit( $page, self::OTHER ) );
		$this->assertStringContainsString( 'Private Badge', $this->visit( $page ) );
	}

	public function test_only_real_shortcodes_count(): void {
		$this->save( $this->page( '[[user_badges user="7"]] [user_badges] [user_badges user="abc"] [other user="8"]' ), true );

		$this->assertSame( array(), $GLOBALS['obld_test_post_meta'][ self::PAGE ] ?? array() );
	}

	public function test_showcases_from_before_the_rule_are_approved_once(): void {
		$kept    = $this->page( '[user_badges user="7"]' );
		$editors = $this->page( '[user_badges user="7"]', self::EDITOR, 21 );
		$this->page( '[user_badges user="8"]', self::ADMIN, 30, 'wp_block' );
		$pattern = $this->page( '<!-- wp:block {"ref":30} /-->', self::ADMIN, 22 );

		$this->approval->approve_existing();

		$this->assertStringContainsString( 'Private Badge', $this->visit( $kept ) );
		$this->assertStringContainsString( 'Private Badge', $this->visit( $pattern, self::OTHER ) );
		$this->assertSame( '', $this->visit( $editors ), 'It was not shown before either.' );
		$this->assertCount( 1, $GLOBALS['wpdb']->inserts );
		$this->assertStringContainsString( 'Showcase (#20)', $GLOBALS['wpdb']->inserts[0][1]['message'] );

		$late = $this->page( '[user_badges user="7"]', self::ADMIN, 23 );
		$this->approval->approve_existing();
		$this->assertSame( '', $this->visit( $late ), 'The upgrade approval runs once.' );
	}

	public function test_an_administrator_viewing_the_page_does_not_change_the_answer(): void {
		$GLOBALS['obld_test_current_user'] = self::ADMIN;

		$this->assertSame( '', $this->visit( $this->page( '[user_badges user="7"]' ) ) );
	}

	public function test_someone_who_can_edit_the_page_is_told_why(): void {
		$page                     = $this->page( '[user_badges user="7"]' );
		$GLOBALS['obld_test_can'] = true;

		$html = $this->visit( $page );

		$this->assertStringContainsString( 'once an administrator opens this page in the WordPress editor', $html );
		$this->assertStringNotContainsString( 'Private Badge', $html );
		$this->assertSame( array(), $this->awards->queried );
		$this->assertSame( 1, obld_test_fired_count( 'litespeed_control_set_nocache' ), 'An editor-only notice must not be cached for visitors.' );
	}

	public function test_outside_any_post_a_named_learner_is_refused(): void {
		$this->assertSame( '', $this->shortcode->render( array( 'user' => self::LEARNER ) ) );
	}

	public function test_learners_always_see_their_own_badges(): void {
		$GLOBALS['obld_test_current_user'] = self::LEARNER;

		$this->assertStringContainsString( 'Private Badge', $this->visit( $this->page( '', self::EDITOR ) ) );
		$this->assertStringContainsString( 'Private Badge', $this->shortcode->render( '' ) );
	}

	public function test_a_site_can_widen_the_rule(): void {
		add_filter( 'obld_shortcode_may_show_user', static fn ( bool $allowed, int $user_id ): bool => self::LEARNER === $user_id );

		$this->assertStringContainsString( 'Private Badge', $this->visit( $this->page( '', self::EDITOR ) ) );
	}
}
