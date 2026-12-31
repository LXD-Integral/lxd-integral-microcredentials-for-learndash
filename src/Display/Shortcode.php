<?php
/**
 * [user_badges] shortcode.
 *
 * @package OBLD
 */

declare( strict_types=1 );

namespace OBLD\Display;

use OBLD\PageCache;

defined( 'ABSPATH' ) || exit;

/**
 * The `[user_badges]` shortcode.
 *
 * Attributes (all optional):
 *   user      — user ID; defaults to the logged-in visitor. Naming another
 *               learner works only on content whose author may list users
 *   columns   — 1–6, default 3
 *   size      — badge image size in px, 32–256, default 96
 *   show_name — "1"/"0", default on
 *   link      — "1"/"0", link the badge image, default off
 *   export    — "1"/"0", "Save & share" link to the provider's badge page,
 *               shown only to the badge's owner, default on
 *   verify    — "1"/"0", "Verify" link to the hosted Open Badges assertion,
 *               shown to everyone, default on
 */
final class Shortcode {

	public const TAG = 'user_badges';

	/**
	 * Constructor.
	 *
	 * @param BadgeList $badge_list Renderer.
	 */
	public function __construct( private readonly BadgeList $badge_list ) {
	}

	/**
	 * Hook registration.
	 */
	public function register(): void {
		add_shortcode( self::TAG, array( $this, 'render' ) );
	}

	/**
	 * Render the shortcode.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 */
	public function render( $atts = array() ): string {
		$atts = shortcode_atts(
			array(
				'user'      => 0,
				'columns'   => BadgeList::DEFAULT_COLUMNS,
				'size'      => BadgeList::DEFAULT_SIZE,
				'show_name' => '1',
				'link'      => '0',
				'export'    => '1',
				'verify'    => '1',
			),
			is_array( $atts ) ? $atts : array(),
			self::TAG
		);

		$user_id = (int) $atts['user'];

		if ( $user_id > 0 && get_current_user_id() !== $user_id && ! $this->may_show( $user_id ) ) {
			return $this->refusal();
		}

		return $this->badge_list->render( $atts );
	}

	/**
	 * Whether the content being rendered may show another learner's badges.
	 *
	 * Anyone who can write a draft can type a user ID, so the right to look a
	 * learner up belongs to the content's author, not to whoever is reading:
	 * the author must be able to list users (administrators, by default). The
	 * answer is the same for every visitor, which keeps showcase pages cacheable.
	 *
	 * @param int $user_id Learner named in the shortcode.
	 */
	private function may_show( int $user_id ): bool {
		$post    = get_post();
		$allowed = $post instanceof \WP_Post && user_can( (int) $post->post_author, 'list_users' );

		/**
		 * Filters whether the shortcode may show a named learner's badges.
		 *
		 * @param bool          $allowed Whether the content's author may list users.
		 * @param int           $user_id Learner named in the shortcode.
		 * @param \WP_Post|null $post    Content being rendered, if any.
		 */
		return (bool) apply_filters( 'obld_shortcode_may_show_user', $allowed, $user_id, $post );
	}

	/**
	 * What a refused shortcode renders: nothing for visitors, the reason for
	 * someone who can edit the content. Neither says whether the learner exists
	 * or has badges.
	 */
	private function refusal(): string {
		$post = get_post();

		if ( ! $post instanceof \WP_Post || ! current_user_can( 'edit_post', $post->ID ) ) {
			return '';
		}

		PageCache::nocache( 'lxd-integral-microcredentials-for-learndash: editor-only shortcode notice' );

		return '<p class="obld-earned-badges obld-earned-badges--notice">'
			. esc_html__( 'Another learner’s badges can be shown only on a page whose author is allowed to list users, such as an administrator. Visitors do not see this message.', 'lxd-integral-microcredentials-for-learndash' )
			. '</p>';
	}
}
