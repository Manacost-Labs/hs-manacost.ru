<?php
/**
 * Advertising slots: the click redirect and the public showcase route.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** First-party routes that do not need WordPress pages or rewrite rules. */
final class HS_Ad_Slots_Route {

	public const CLICK_BASE    = 'ad-go';
	public const SHOWCASE_PATH = '/reklama-na-sajte/mesta/';

	/** Hook registration; the click route is never stored in page caches. */
	public static function register(): void {
		if ( null !== self::click_id( self::request_path() ) && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		add_action( 'template_redirect', array( self::class, 'dispatch' ), -1000 );
		add_filter( 'robots_txt', array( self::class, 'robots' ), 20, 2 );
	}

	/**
	 * Keeps crawlers away from the click counter inside the common group.
	 *
	 * @param mixed $output Robots text.
	 * @param mixed $is_public Whether the site is public.
	 */
	public static function robots( $output, $is_public ): string {
		$output = is_string( $output ) ? $output : '';
		if ( ! $is_public || false !== strpos( $output, '/' . self::CLICK_BASE . '/' ) ) {
			return $output;
		}
		return (string) preg_replace( '/^User-agent: \*[ \t]*$/mi', "$0\nDisallow: /" . self::CLICK_BASE . '/', $output, 1 );
	}

	/** Serves the click redirect or the showcase. */
	public static function dispatch(): void {
		$path = self::request_path();
		$id   = self::click_id( $path );
		if ( null !== $id ) {
			self::click( $id );
		}
		if ( self::is_showcase( $path ) ) {
			self::showcase();
		}
	}

	/**
	 * Creative id from /ad-go/{id}/ or null.
	 *
	 * @param string $path Request path.
	 */
	public static function click_id( string $path ): ?int {
		if ( 1 !== preg_match( '#^/' . self::CLICK_BASE . '/([1-9][0-9]{0,8})/?$#', $path, $match ) ) {
			return null;
		}
		return (int) $match[1];
	}

	/**
	 * Whether the path is the showcase page.
	 *
	 * @param string $path Request path.
	 */
	public static function is_showcase( string $path ): bool {
		return untrailingslashit( self::SHOWCASE_PATH ) === untrailingslashit( $path );
	}

	/** Public showcase URL. */
	public static function showcase_url(): string {
		return home_url( self::SHOWCASE_PATH );
	}

	/**
	 * Counts a click on a live creative and redirects to the advertiser.
	 * A link from an outdated cached page still reaches the advertiser.
	 *
	 * @param int $id Creative id.
	 */
	private static function click( int $id ): never {
		$creative = HS_Ad_Slots_Model::find( $id );
		self::no_store();
		if ( null === $creative || '' === $creative['link'] ) {
			wp_safe_redirect( home_url( '/' ), 302, 'Manacost' );
			exit;
		}
		if ( 'live' === HS_Ad_Slots_Model::state( $creative ) ) {
			HS_Ad_Slots_Stats::record( $id, 'click' );
		}
		wp_redirect( $creative['link'], 302, 'Manacost' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Owner-configured advertiser URL, never taken from the request.
		exit;
	}

	/** Prints the standalone showcase page. */
	private static function showcase(): never {
		status_header( 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		header( 'X-Robots-Tag: noindex, nofollow', true );
		echo HS_Ad_Slots_Showcase::document(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		exit;
	}

	/** Headers that keep redirects out of browser, proxy and edge caches. */
	private static function no_store(): void {
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private', true );
		header( 'Surrogate-Control: no-store', true );
		header( 'cf-edge-cache: no-cache', true );
		header( 'X-Robots-Tag: noindex, nofollow', true );
	}

	/** Normalized request path without the query string. */
	private static function request_path(): string {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		return is_string( $path ) && '' !== $path ? $path : '/';
	}
}
