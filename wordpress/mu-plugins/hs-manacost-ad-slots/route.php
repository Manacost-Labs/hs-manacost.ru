<?php
/**
 * Advertising slots: the click redirect, partner pictures, the showcase and the trial page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** First-party routes that do not need WordPress pages or rewrite rules. */
final class HS_Ad_Slots_Route {

	public const CLICK_BASE    = 'ad-go';
	public const SHOWCASE_PATH = '/reklama-na-sajte/mesta/';
	public const TRIAL_PATH    = '/reklama-na-sajte/primer/';

	/** Allowed picture types of the first-party media route. */
	private const IMAGE_TYPES = array( 'image/webp', 'image/png', 'image/jpeg', 'image/gif' );

	/** Hook registration; click, picture and trial routes are never stored in page caches. */
	public static function register(): void {
		$path = self::request_path();
		$own  = null !== self::click_id( $path ) || null !== self::media_id( $path ) || self::is_trial( $path ) || null !== HS_Ad_Slots_Report::token_from_path( $path );
		if ( $own && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		add_action( 'template_redirect', array( self::class, 'dispatch' ), -1000 );
		// After the wallpaper output buffer (priority 0), so the trial page gets the demo wallpaper.
		add_action( 'template_redirect', array( self::class, 'trial' ), 5 );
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

	/** Serves the click redirect, partner pictures, the showcase or an advertiser report. */
	public static function dispatch(): void {
		$path = self::request_path();
		$id   = self::click_id( $path );
		if ( null !== $id ) {
			self::click( $id );
		}
		$media = self::media_id( $path );
		if ( null !== $media ) {
			self::media( $media, str_ends_with( rtrim( $path, '/' ), '/webp' ) );
		}
		if ( self::is_showcase( $path ) ) {
			self::showcase();
		}
		$token = HS_Ad_Slots_Report::token_from_path( $path );
		if ( null !== $token ) {
			self::no_store();
			HS_Ad_Slots_Report::serve( $token );
		}
	}

	/** Serves the trial page with demo creatives inside the site theme. */
	public static function trial(): void {
		if ( self::is_trial( self::request_path() ) ) {
			self::no_store();
			HS_Ad_Slots_Preview::page();
		}
	}

	/**
	 * Creative id from the original or mobile picture route, or null.
	 *
	 * @param string $path Request path.
	 */
	public static function media_id( string $path ): ?int {
		if ( 1 !== preg_match( '#^/' . HS_Ad_Slots_Partners::MEDIA_BASE . '/([1-9][0-9]{0,8})(?:/webp)?/?$#', $path, $match ) ) {
			return null;
		}
		return (int) $match[1];
	}

	/**
	 * Whether the path is the trial page.
	 *
	 * @param string $path Request path.
	 */
	public static function is_trial( string $path ): bool {
		return untrailingslashit( self::TRIAL_PATH ) === untrailingslashit( $path );
	}

	/** Public trial page URL. */
	public static function trial_url(): string {
		return home_url( self::TRIAL_PATH );
	}

	/**
	 * Creative id from /ad-go/{id}/ or null.
	 *
	 * @param string $path Request path.
	 */
	public static function click_id( string $path ): ?int {
		if ( 1 !== preg_match( '#^/' . self::CLICK_BASE . '/([1-9][0-9]{0,9})/?$#', $path, $match ) ) {
			return null;
		}
		$id = (int) $match[1];
		return strlen( $match[1] ) < 10 || in_array( $id, HS_Ad_Slots_Partners::BUILTIN_IDS, true ) ? $id : null;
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
		self::no_store();
		$slot = array_search( $id, HS_Ad_Slots_Partners::BUILTIN_IDS, true );
		if ( false !== $slot ) {
			$link = HS_Ad_Slots_Partners::builtin_link( $slot );
			if ( '' !== $link ) {
				if ( HS_Ad_Slots_Partners::builtin_counter( $slot ) === $id && self::is_click_navigation() ) {
					HS_Ad_Slots_Stats::record( $id, 'click' );
				}
				wp_redirect( $link, 302, 'Manacost' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- The destination is a built-in partner URL.
				exit;
			}
		}
		$creative = HS_Ad_Slots_Model::find( $id );
		if ( null === $creative || '' === $creative['link'] ) {
			wp_safe_redirect( home_url( '/' ), 302, 'Manacost' );
			exit;
		}
		if ( ( HS_Ad_Slots_Model::live( $creative['slot'] )['id'] ?? 0 ) === $id && self::is_click_navigation() ) {
			HS_Ad_Slots_Stats::record( $id, 'click' );
		}
		wp_redirect( $creative['link'], 302, 'Manacost' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Owner-configured advertiser URL, never taken from the request.
		exit;
	}

	/** Speculative navigations and non-GET requests redirect without counting. */
	private static function is_click_navigation(): bool {
		$method  = sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) );
		$purpose = sanitize_text_field( wp_unslash( $_SERVER['HTTP_SEC_PURPOSE'] ?? '' ) ) . ' ' . sanitize_text_field( wp_unslash( $_SERVER['HTTP_PURPOSE'] ?? '' ) );
		return 'get' === $method && false === stripos( $purpose, 'prefetch' ) && false === stripos( $purpose, 'prerender' );
	}

	/**
	 * Sends the picture of a partner creative from the site's own address, the
	 * way the built-in partner pictures are served.
	 *
	 * @param int  $id Creative id.
	 * @param bool $mobile Prefer the smaller representation where still available.
	 */
	private static function media( int $id, bool $mobile ): never {
		$creative = HS_Ad_Slots_Model::find( $id );
		$file     = null === $creative || $creative['image_id'] < 1 ? false : get_attached_file( $creative['image_id'] );
		$type     = is_string( $file ) && is_readable( $file ) ? (string) wp_check_filetype( $file )['type'] : '';
		if ( null === $creative || ! is_string( $file ) || ! in_array( $type, self::IMAGE_TYPES, true ) ) {
			// Offloaded media has no local file: send the reader to the attachment itself.
			$url = null === $creative ? false : wp_get_attachment_url( $creative['image_id'] );
			if ( false === $url ) {
				status_header( 404 );
				header( 'Cache-Control: no-store' );
				exit;
			}
			header( 'Cache-Control: public, max-age=86400' );
			wp_safe_redirect( $url, 302, 'Manacost' );
			exit;
		}
		$webp = $mobile ? HS_Ad_Slots_Partners::webp( $creative ) : '';
		if ( '' !== $webp ) {
			$file = $webp;
			$type = 'image/webp';
		}
		status_header( 200 );
		header( 'Content-Type: ' . $type );
		header( 'Content-Length: ' . (string) filesize( $file ) );
		header( $mobile && '' === $webp ? 'Cache-Control: no-store' : 'Cache-Control: public, max-age=86400' );
		header( 'X-Content-Type-Options: nosniff' );
		readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Local attachment chosen by the owner.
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
