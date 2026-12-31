<?php
/**
 * Approval of pages that show a named learner's badges.
 *
 * @package OBLD
 */

declare( strict_types=1 );

namespace OBLD\Display;

use OBLD\Log\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Records which learners an administrator has approved for which page.
 *
 * Anyone who can edit a page can type a user ID into the shortcode, whoever
 * the page's author is. So the right to show a named learner comes from the
 * person who saved the page: when someone who may list users saves it in an
 * editor, the learners it names at that moment are approved. Nothing else
 * changes the approvals, so a learner anyone else adds stays hidden until an
 * administrator saves the page.
 *
 * Only the two WordPress editors count, because only they send the page's text
 * with the save. Plenty of other things save a page in an administrator's name
 * without showing it to them: quick and bulk edit, renaming, restoring,
 * duplicating, course builders, scheduled publishing. None of those can vouch
 * for what the page says.
 *
 * The answer never depends on who is reading, which keeps showcases cacheable.
 */
final class ShowcaseApproval {

	/**
	 * Protected post meta: array{post: int, learners: int[]}. The post ID is
	 * stored too, so a copy of the meta on a duplicated page approves nothing.
	 */
	public const META_KEY = '_obld_approved_learners';

	/**
	 * Set once the showcases that predate this rule have been approved.
	 */
	public const MIGRATED_OPTION = 'obld_showcases_approved';

	/**
	 * Longest list of page names written to the activity log.
	 */
	private const MAX_LOGGED = 20;

	/**
	 * Constructor.
	 *
	 * @param Logger $logger Activity log.
	 */
	public function __construct( private readonly Logger $logger ) {
	}

	/**
	 * Hook registration.
	 */
	public function register(): void {
		add_action( 'save_post', array( $this, 'on_classic_save' ) );
		add_action( 'rest_api_init', array( $this, 'watch_block_editor' ) );
		// On init, not admin_init: after an automatic update the first request
		// is usually a visitor's, and a showcase must not go blank for them.
		add_action( 'init', array( $this, 'approve_existing' ), 20 );
	}

	/**
	 * Whether a learner is approved for a page.
	 *
	 * @param \WP_Post $post    Page being rendered.
	 * @param int      $user_id Learner named in the shortcode.
	 */
	public function is_approved( \WP_Post $post, int $user_id ): bool {
		return in_array( $user_id, $this->approved_learners( $post ), true );
	}

	/**
	 * Learners approved for a page.
	 *
	 * @param \WP_Post $post Page.
	 *
	 * @return array<int, int>
	 */
	private function approved_learners( \WP_Post $post ): array {
		$stored = get_post_meta( $post->ID, self::META_KEY, true );

		return is_array( $stored ) && (int) ( $stored['post'] ?? 0 ) === $post->ID
			? array_map( 'intval', (array) ( $stored['learners'] ?? array() ) )
			: array();
	}

	/**
	 * Listen for block-editor saves of every post type the REST API serves.
	 */
	public function watch_block_editor(): void {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $post_type ) {
			add_action( "rest_after_insert_{$post_type}", array( $this, 'on_block_editor_save' ), 10, 3 );
		}
	}

	/**
	 * A save through the REST API. The block editor always sends the content;
	 * renaming, reordering and restoring do not. Creating a post does not count
	 * either: that is how the Site Editor duplicates a page nobody has opened,
	 * while the editor itself only ever updates a draft that already exists.
	 *
	 * @param mixed $post     Saved post, with its new content.
	 * @param mixed $request  REST request.
	 * @param mixed $creating Whether the post was created by this request.
	 */
	public function on_block_editor_save( $post, $request = null, $creating = true ): void {
		if ( $creating || ! $post instanceof \WP_Post || ! $request instanceof \WP_REST_Request || ! $request->has_param( 'content' ) ) {
			return;
		}

		$this->approve_as_current_user( $post );
	}

	/**
	 * A save in the classic editor, recognised by its own form and nonce.
	 *
	 * @param mixed $post_id Saved post.
	 */
	public function on_classic_save( $post_id ): void {
		$post_id = (int) $post_id;
		$nonce   = isset( $_POST['_wpnonce'] ) && is_string( $_POST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_wpnonce'] ) ) : '';

		if ( ! isset( $_POST['action'], $_POST['post_ID'], $_POST['content'] )
			|| 'editpost' !== $_POST['action']
			|| (int) $_POST['post_ID'] !== $post_id
			|| ! wp_verify_nonce( $nonce, 'update-post_' . $post_id )
		) {
			return;
		}

		$post = get_post( $post_id );

		if ( $post instanceof \WP_Post ) {
			$this->approve_as_current_user( $post );
		}
	}

	/**
	 * Take the current user's save as approval, if they may list users. The
	 * activity log says who was newly approved, and by whom.
	 *
	 * @param \WP_Post $post Saved post.
	 */
	private function approve_as_current_user( \WP_Post $post ): void {
		if ( ! current_user_can( 'list_users' ) ) {
			return;
		}

		$before = $this->approved_learners( $post );
		$this->approve( $post );

		foreach ( array_diff( $this->approved_learners( $post ), $before ) as $learner ) {
			$this->logger->success(
				sprintf(
					/* translators: 1: page title with its ID, 2: login name of the administrator. */
					__( 'This learner’s badges may now be shown on “%1$s”, approved by %2$s saving the page.', 'lxd-integral-microcredentials-for-learndash' ),
					$this->page_name( $post ),
					wp_get_current_user()->user_login
				),
				array( 'user_id' => $learner )
			);
		}
	}

	/**
	 * Approve the showcases made before this rule existed, once.
	 *
	 * Up to 1.0.2 a named learner was shown on any page whose author may list
	 * users. Those pages keep working, and the activity log lists them so an
	 * administrator can check who they show.
	 */
	public function approve_existing(): void {
		if ( false !== get_option( self::MIGRATED_OPTION ) ) {
			return;
		}

		$approved = array();

		foreach ( $this->posts_with_shortcode() as $post_id ) {
			$post = get_post( $post_id );

			if ( $post instanceof \WP_Post && user_can( (int) $post->post_author, 'list_users' ) && $this->approve( $post, true ) ) {
				$approved[] = $this->page_name( $post );
			}
		}

		update_option( self::MIGRATED_OPTION, '1' );

		if ( array() === $approved ) {
			return;
		}

		$list = implode( ', ', array_slice( $approved, 0, self::MAX_LOGGED ) );
		$this->logger->success(
			sprintf(
				/* translators: 1: number of pages, 2: page titles with their IDs. */
				__( 'Showcase pages now need an administrator’s approval. %1$d existing page(s) that name a learner were approved automatically; check that they show only the learners you intend: %2$s', 'lxd-integral-microcredentials-for-learndash' ),
				count( $approved ),
				count( $approved ) > self::MAX_LOGGED ? $list . ', …' : $list
			)
		);
	}

	/**
	 * Record the learners a page names. Returns whether it names any.
	 *
	 * @param \WP_Post $post           Page to approve.
	 * @param bool     $trust_patterns See named_learners().
	 */
	private function approve( \WP_Post $post, bool $trust_patterns = false ): bool {
		$learners = $this->named_learners( $post, $trust_patterns );

		if ( array() === $learners ) {
			delete_post_meta( $post->ID, self::META_KEY );
			return false;
		}

		update_post_meta(
			$post->ID,
			self::META_KEY,
			array(
				'post'     => $post->ID,
				'learners' => $learners,
			)
		);

		return true;
	}

	/**
	 * A page's title and ID, for the activity log.
	 *
	 * @param \WP_Post $post Page.
	 */
	private function page_name( \WP_Post $post ): string {
		return sprintf( '%s (#%d)', '' === $post->post_title ? '—' : $post->post_title, $post->ID );
	}

	/**
	 * User IDs named by the page's visible shortcodes, including those in the
	 * synced patterns it uses (a pattern renders as part of the page).
	 *
	 * Neither editor shows whoever saves the page what a pattern has come to
	 * say: the classic editor shows only a reference, and someone else can change
	 * the pattern while the page is open. So a pattern's learners count only if
	 * an administrator approved them by saving the pattern itself.
	 *
	 * @param \WP_Post $post           Page.
	 * @param bool     $trust_patterns Count unapproved pattern learners too (upgrade only).
	 *
	 * @return array<int, int>
	 */
	private function named_learners( \WP_Post $post, bool $trust_patterns ): array {
		$learners = array();
		$seen     = array();
		$queue    = array( $post );

		while ( array() !== $queue ) {
			$source              = array_shift( $queue );
			$seen[ $source->ID ] = true;
			$refs                = array();
			$users               = $this->shortcode_users( $this->visible_html( parse_blocks( $source->post_content ), $refs ) );

			if ( $source !== $post && ! $trust_patterns ) {
				$users = array_intersect( $users, $this->approved_learners( $source ) );
			}

			foreach ( $users as $user_id ) {
				$learners[ $user_id ] = $user_id;
			}

			foreach ( $refs as $ref ) {
				$pattern = isset( $seen[ $ref ] ) ? null : get_post( $ref );

				if ( $pattern instanceof \WP_Post && 'wp_block' === $pattern->post_type ) {
					$queue[] = $pattern;
				}
			}
		}

		return array_values( $learners );
	}

	/**
	 * The HTML of a page's blocks without the ones hidden in the editor.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param array<int, int>                  $refs   Collects the IDs of the synced patterns used.
	 */
	private function visible_html( array $blocks, array &$refs ): string {
		$html = '';

		foreach ( $blocks as $block ) {
			if ( true !== ( $block['attrs']['metadata']['blockVisibility'] ?? true ) ) {
				continue;
			}

			if ( 'core/block' === $block['blockName'] ) {
				$refs[] = (int) ( $block['attrs']['ref'] ?? 0 );
				continue;
			}

			$inner = $block['innerBlocks'];

			foreach ( $block['innerContent'] as $chunk ) {
				$html .= is_string( $chunk ) ? $chunk : $this->visible_html( array( array_shift( $inner ) ), $refs );
			}
		}

		return $html;
	}

	/**
	 * User IDs in the `user` attributes of a text's `[user_badges]` shortcodes,
	 * read with WordPress's own shortcode parser.
	 *
	 * Tags and comments are removed first. A shortcode in a link's title or in a
	 * comment is not visible in the editor, so saving the page cannot approve it.
	 *
	 * @param string $html HTML without block markup.
	 *
	 * @return array<int, int>
	 */
	private function shortcode_users( string $html ): array {
		if ( ! str_contains( $html, '[' . Shortcode::TAG ) ) {
			return array();
		}

		preg_match_all( '/' . get_shortcode_regex( array( Shortcode::TAG ) ) . '/', wp_strip_all_tags( $html ), $matches, PREG_SET_ORDER );

		$users = array();

		foreach ( $matches as $match ) {
			// [[user_badges]] is an escaped example, not a shortcode.
			if ( '[' === $match[1] && ']' === ( $match[6] ?? '' ) ) {
				continue;
			}

			$atts    = shortcode_parse_atts( $match[3] );
			$user_id = is_array( $atts ) ? (int) ( $atts['user'] ?? 0 ) : 0;

			if ( $user_id > 0 ) {
				$users[] = $user_id;
			}
		}

		return $users;
	}

	/**
	 * Posts whose content holds the shortcode, directly or through a synced
	 * pattern.
	 *
	 * @return array<int, int>
	 */
	private function posts_with_shortcode(): array {
		$found = array();
		$queue = $this->posts_containing( '[' . Shortcode::TAG );

		while ( array() !== $queue ) {
			$post_id = array_shift( $queue );

			if ( isset( $found[ $post_id ] ) ) {
				continue;
			}

			$found[ $post_id ] = $post_id;

			if ( 'wp_block' === get_post_type( $post_id ) ) {
				array_push( $queue, ...$this->posts_containing( '"ref":' . $post_id ) );
			}
		}

		return array_values( $found );
	}

	/**
	 * IDs of the posts whose content contains a text. Revisions are left out.
	 *
	 * @param string $text Text to look for.
	 *
	 * @return array<int, int>
	 */
	private function posts_containing( string $text ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- runs once per site; no API searches raw content.
		$ids = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT ID FROM {$wpdb->posts} WHERE post_type <> 'revision' AND post_content LIKE %s",
				'%' . $wpdb->esc_like( $text ) . '%'
			)
		);

		return is_array( $ids ) ? array_map( 'intval', $ids ) : array();
	}
}
