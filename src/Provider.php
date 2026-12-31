<?php
/**
 * Badge provider identity.
 *
 * @package OBLD
 */

declare( strict_types=1 );

namespace OBLD;

defined( 'ABSPATH' ) || exit;

/**
 * The two supported badge providers. Same API, different host — the host is
 * the ONLY thing allowed to vary by provider, so it lives here and nowhere else.
 */
enum Provider: string {

	case OBF     = 'obf';
	case CanCred = 'cancred';

	/**
	 * Human-readable provider name.
	 */
	public function label(): string {
		return match ( $this ) {
			self::OBF     => 'Open Badge Factory',
			self::CanCred => 'CanCred Factory',
		};
	}

	/**
	 * API base URL (no trailing slash). Filterable so a staging or test host
	 * can be substituted without code edits — a documented gap in the old plugin.
	 */
	public function base_url(): string {
		$url = $this->default_url();

		/**
		 * Filters a provider's API base URL.
		 *
		 * Credentials and bearer tokens travel on every request, so a filtered
		 * value is honoured only when it is an https URL; anything else falls
		 * back to the provider's real host.
		 *
		 * @param string   $url      Base URL, no trailing slash.
		 * @param Provider $provider The provider.
		 */
		$filtered = (string) apply_filters( 'obld_provider_base_url', $url, $this );

		return 'https' === wp_parse_url( $filtered, PHP_URL_SCHEME ) ? untrailingslashit( $filtered ) : $url;
	}

	/**
	 * The provider's real address (no trailing slash).
	 */
	private function default_url(): string {
		return match ( $this ) {
			self::OBF     => 'https://openbadgefactory.com',
			self::CanCred => 'https://factory.cancred.ca',
		};
	}

	/**
	 * A link or image address from the provider, or '' when it may not be used.
	 *
	 * Badge images and share links come from the provider's answers. Only HTTPS
	 * addresses on the provider's own host (or the host substituted for it with
	 * obld_provider_base_url) are shown, so an answer that was
	 * tampered with cannot send learners to another website.
	 *
	 * @param string $url Address received from the provider.
	 */
	public function own_url( string $url ): string {
		if ( '' === $url ) {
			return '';
		}

		$origin  = self::origin( $url );
		$allowed = '' !== $origin && in_array( $origin, array( self::origin( $this->base_url() ), self::origin( $this->default_url() ) ), true );

		/**
		 * Filters whether a provider's link or image address may be shown.
		 *
		 * @param bool     $allowed  Whether it is an HTTPS address on the provider's own host.
		 * @param string   $url      The address.
		 * @param Provider $provider The provider.
		 */
		return apply_filters( 'obld_provider_url_allowed', $allowed, $url, $this ) ? $url : '';
	}

	/**
	 * Host and port of an HTTPS URL, or '' for anything else.
	 *
	 * Deliberately stricter than wp_parse_url(): a user name or a backslash
	 * before the host is read differently by PHP and by browsers, so URLs with
	 * either are not recognised at all.
	 *
	 * @param string $url URL.
	 */
	private static function origin( string $url ): string {
		if ( 1 !== preg_match( '~^https://([a-z0-9.-]+)(?::(\d+))?(?:[/?#]|\z)~i', $url, $match ) ) {
			return '';
		}

		$port = (int) ( $match[2] ?? 0 );

		return strtolower( $match[1] ) . ':' . ( 0 === $port ? 443 : $port );
	}
}
