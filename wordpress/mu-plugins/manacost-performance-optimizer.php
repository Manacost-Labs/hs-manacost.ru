<?php
/**
 * Plugin Name: Manacost Performance Optimizer
 * Description: Public-page performance hardening for hs-manacost.ru without delaying partner advertising.
 * Version: 1.2.4
 * Author: Manacost
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/manacost-performance-optimizer/thumbnail-loading.php';
require_once __DIR__ . '/manacost-performance-optimizer/listing-images.php';

/** Optimizes listing images and guest-only page assets without changing private pages. */
final class Manacost_Performance_Optimizer {
	private const GRID_MOBILE_MEDIA = '(max-width: 767px)';
	private const PRIMARY_HOST      = 'hs-manacost.ru';
	private const MIRROR_HOST       = 'hs-manacost.com';

	/** Public source files that must survive both minifiers' cache purges. */
	private const STABLE_SCRIPTS = array(
		'/wp-content/mu-plugins/manacost-site-navigation.js',
		'/wp-content/plugins/td-composer/legacy/Newspaper/js/tdPostImages.js',
		'/wp-content/plugins/td-composer/legacy/Newspaper/js/tdLogin.js',
		'/wp-content/plugins/wp-manacost-decks_old/assets/js/hs-deck-picture.js',
		'/wp-content/plugins/wp-manacost-decks_old/assets/js/hs-decks-front.js',
		'/wp-content/mu-plugins/hs-card-library/library.js',
		'/wp-content/mu-plugins/hs-card-library/versions.js',
	);

	/**
	 * Temporary, request-local output from the Newspaper head hook.
	 *
	 * @var string
	 */
	private static string $home_preload_anchor = '';

	/** 48px blur of temnaya-versiya-v2.png (2400x1500), shown until the real backdrop decodes. */
	private const BACKGROUND_PLACEHOLDER = 'data:image/webp;base64,UklGRoQAAABXRUJQVlA4IHgAAACQBQCdASowAB4APuFYpE2opSOiOrZoARAcCUAZiwJr39O4eApc9EOSAGmvkn6ZFcL8Z/KpgAD+9Xvg6R1tVChfs4fKwM3mFt9uIfm+8Jj0VgDCeKljK2oiHdhL547r23128PJQEmvP7vKi6oYecncQAVXCQwKAAAA=';

	/** Registers the frontend output-buffer hook. */
	public static function boot(): void {
		add_action( 'template_redirect', array( __CLASS__, 'start' ), -200 );
		add_filter( 'perfmatters_minify_js_exclusions', array( __CLASS__, 'exclude_cover_script' ) );
		add_filter( 'rocket_exclude_js', array( __CLASS__, 'stable_script_urls' ) );
		add_filter( 'rocket_buffer', array( __CLASS__, 'filter_rocket_images' ), 99 );
		add_filter( 'rocket_buffer', array( __CLASS__, 'filter_font_delivery' ), PHP_INT_MAX );
		add_filter( 'perfmatters_output_buffer', array( __CLASS__, 'filter_font_delivery' ), PHP_INT_MAX );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'move_jquery_to_footer' ), PHP_INT_MAX );
		add_filter( 'option_td_011', array( __CLASS__, 'version_background_setting' ) );
	}

	/**
	 * Perfmatters matches literal substrings after Rocket leaves the script intact.
	 *
	 * @param string[] $paths Existing exclusions.
	 * @return string[]
	 */
	public static function exclude_cover_script( array $paths ): array {
		return array_merge( $paths, self::STABLE_SCRIPTS );
	}

	/**
	 * Keep these scripts reachable while an edge still serves pre-purge HTML.
	 *
	 * @param string[] $patterns Existing WP Rocket pathname patterns.
	 * @return string[]
	 */
	public static function stable_script_urls( array $patterns ): array {
		$patterns[] = '^/mca/script\.js$';
		foreach ( self::STABLE_SCRIPTS as $path ) {
			$patterns[] = '^' . preg_quote( $path, '#' ) . '$';
		}
		$patterns[] = '^/wp-content/plugins/manacost-shortcodes/includes/js/shortcodes/index\.js$';
		return $patterns;
	}

	/**
	 * Refreshes delivery of the opaque background after its bounded sidecar rebuild.
	 *
	 * @param mixed $settings Stored Newspaper options; never persisted here.
	 * @return mixed Options with a delivery version on the selected public image.
	 */
	public static function version_background_setting( $settings ) {
		if ( ! is_array( $settings ) || is_admin() || 'Newspaper_new' !== get_template() ) {
			return $settings;
		}

		$image = $settings['tds_site_background_image'] ?? '';
		if (
			! is_string( $image )
			|| '/wp-content/uploads/2026/09/temnaya-versiya-v2.png' !== wp_parse_url( $image, PHP_URL_PATH )
			|| ! in_array( wp_parse_url( $image, PHP_URL_HOST ), array( self::PRIMARY_HOST, self::MIRROR_HOST, 'test.hs-manacost.ru' ), true )
		) {
			return $settings;
		}

		$settings['tds_site_background_image'] = add_query_arg( 'mc_background', 'opaque-20261012', $image );
		return $settings;
	}

	/**
	 * Prints jQuery with the footer scripts that use it instead of blocking first paint.
	 *
	 * Public templates only call jQuery from footer scripts or after DOMContentLoaded.
	 * WordPress keeps it in the head on its own when a head script depends on it.
	 */
	public static function move_jquery_to_footer(): void {
		if ( ! self::feature_enabled( 'MANACOST_FOOTER_JQUERY_ENABLED', true ) || ! self::should_optimize() ) {
			return;
		}

		self::configure_guest_scripts();
	}

	/** Applies the public loading strategy to the registered script dependency graph. */
	private static function configure_guest_scripts(): void {
		// Newspaper's sidebar reads tdUtil immediately but declares only jQuery as a dependency.
		// A blocking controller would make WordPress remove defer from tdSmartSidebar alone.
		if ( function_exists( 'wp_script_add_data' ) && self::feature_enabled( 'MANACOST_FAST_VIEW_ENABLED', true ) ) {
			foreach ( array( 'td-site-min', 'tdSmartSidebar', 'manacost-smart-sidebar', 'tdMenu' ) as $handle ) {
				wp_script_add_data( $handle, 'strategy', 'defer' );
			}
		}

		$scripts = wp_scripts();
		foreach ( array( 'jquery', 'jquery-core', 'jquery-migrate' ) as $handle ) {
			if ( isset( $scripts->registered[ $handle ] ) ) {
				$scripts->add_data( $handle, 'group', 1 );
			}
		}
	}

	/** Starts the guest pipeline or the signed-in listing-image buffer. */
	public static function start(): void {
		if ( self::should_optimize() ) {
			Manacost_Listing_Images::register_deck_feed();

			if (
				ob_start( array( __CLASS__, 'optimize_html' ) )
				&& self::feature_enabled( 'MANACOST_MOBILE_LITE_ENABLED', true )
				&& is_front_page()
				&& ! is_paged()
				&& 'Newspaper_new' === get_template()
			) {
				// Both Newspaper headers call wp_head after declaring the mobile viewport.
				add_action(
					'wp_head',
					static function (): void {
						if ( '' !== self::$home_preload_anchor ) {
							return;
						}
						self::$home_preload_anchor = '<meta name="manacost-home-preload-anchor" content="' . esc_attr( wp_generate_uuid4() ) . '">';
						echo self::$home_preload_anchor; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- The only dynamic value is already escaped.
					},
					-PHP_INT_MAX
				);
			}
		} elseif ( is_user_logged_in() && self::should_optimize( true ) && self::is_listing_request() ) {
			// Editors need discoverable covers too, without guest-only rewrites.
			ob_start( array( __CLASS__, 'optimize_listing_images' ) );
		}
	}

	/**
	 * Optimizes the rendered page while retaining theme-owned font assets.
	 *
	 * @param string $html Rendered page HTML.
	 * @return string
	 */
	public static function optimize_html( string $html ): string {
		if ( stripos( $html, '<html' ) === false || stripos( $html, '</head>' ) === false ) {
			return self::remove_home_preload_anchor( $html );
		}

		if ( self::feature_enabled( 'MANACOST_MOBILE_LITE_ENABLED', true ) ) {
			$html = self::remove_legacy_first_view_assets( $html );
			$html = self::optimize_listing_images( $html );
			// Promote the two critical pictures before reusing smaller background crops.
			if ( str_contains( $html, 'td-thumb-css rocket-lazyload' ) && str_contains( $html, '-1068x542.' ) && is_front_page() && ! is_paged() ) {
				$html = self::reuse_grid_images( $html );
			}
			$html = self::add_mobile_critical_assets( $html );
		}

		if ( self::feature_enabled( 'MANACOST_FAST_VIEW_ENABLED', true ) ) {
			$html = self::first_screen_assets( $html );
		}

		if ( self::feature_enabled( 'MANACOST_DEFER_THIRD_PARTY_ENABLED', true ) ) {
			$html = self::remove_third_party_hints( $html );
			$html = self::defer_third_party_scripts( $html );
			$html = self::delay_yandex_metrica_inline( $html );
			$html = self::delay_liveinternet_counter( $html );
		}

		if ( self::feature_enabled( 'MANACOST_NATIVE_THUMBNAILS_ENABLED', true ) ) {
			$html = Manacost_Thumbnail_Loading::optimize_html( $html );
		}

		if ( self::feature_enabled( 'MANACOST_BACKGROUND_PLACEHOLDER_ENABLED', true ) ) {
			$html = self::add_background_placeholder( $html );
		}

		if ( strpos( $html, 'manacost-perf-active' ) === false ) {
			$html = self::inject_into_head( $html, '<meta name="manacost-perf-active" content="1">' . "\n" );
		}

		return self::lead_with_viewport( self::remove_home_preload_anchor( $html ) );
	}

	/**
	 * Put the charset and the viewport of the theme header first in the head.
	 *
	 * WP Rocket adds its picture preload right after the title, which both theme headers print above the
	 * viewport. A phone that has not read the viewport yet chooses the preloaded file for a 980 px page,
	 * then another one for the real screen, and the reader downloads the article cover twice.
	 *
	 * @param string $html Rendered page HTML.
	 */
	private static function lead_with_viewport( string $html ): string {
		$head_end = (int) stripos( $html, '</head>' );
		$head     = substr( $html, 0, $head_end );
		$first    = '';
		foreach ( array( '~<meta charset="[^"]*" />\s*~', '~<meta name="viewport" content="width=device-width, initial-scale=1\.0">\s*~' ) as $tag ) {
			if ( 1 !== preg_match_all( $tag, $head, $found ) ) {
				return $html;
			}
			$first .= $found[0][0];
			$head   = str_replace( $found[0][0], '', $head );
		}

		return self::inject_into_head( $head . substr( $html, $head_end ), $first );
	}

	/**
	 * Drops the temporary markup when there was no responsive pair to put there.
	 *
	 * @param string $html Rendered page HTML.
	 */
	private static function remove_home_preload_anchor( string $html ): string {
		return '' === self::$home_preload_anchor ? $html : str_replace( self::$home_preload_anchor, '', $html );
	}

	/**
	 * Limit Rocket corrections to the same guest requests as the main buffer.
	 *
	 * @param string $html Buffered Rocket output.
	 */
	public static function filter_rocket_images( string $html ): string {
		return self::should_optimize() ? self::restore_image_sizes( $html, is_page( 'hearthstone-top-decks' ) ) : $html;
	}

	/**
	 * Restore native loading after Rocket processes listing images.
	 *
	 * @param string $html      Public page after Rocket LazyLoad.
	 * @param bool   $deck_feed Whether the page contains the public deck feed.
	 */
	public static function restore_image_sizes( string $html, bool $deck_feed = false ): string {
		// Rocket can append .webp between grid generation and cache storage.
		if ( str_contains( $html, '.webp?mc-cover=1' ) && class_exists( 'Manacost_Article_Cover' ) ) {
			$html = preg_replace_callback(
				'~(\s(?:href|src|srcset)=")(https://[^"\s]+\.webp\?mc-cover=1)(?=")~',
				static fn( array $candidate ): string => $candidate[1] . Manacost_Article_Cover::negotiated_cover_url( $candidate[2] ),
				$html
			) ?? $html;
		}
		return Manacost_Listing_Images::restore_image_sizes( $html, $deck_feed );
	}

	/**
	 * Reuse a 696px crop already requested by another homepage card at 1x.
	 * Rocket's HiDPI branch retains the larger crop. Never guess a file exists.
	 *
	 * @param string $html Homepage after Rocket LazyLoad.
	 */
	private static function reuse_grid_images( string $html ): string {
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag(
			array(
				'tag_name'   => 'SPAN',
				'class_name' => 'entry-thumb',
			)
		) ) {
			$url = $tags->get_attribute( 'data-bg' );
			if ( ! is_string( $url ) || ! str_contains( $url, '-1068x542.' ) || ! $tags->has_class( 'td-thumb-css' ) || ! $tags->has_class( 'rocket-lazyload' ) || null !== $tags->get_attribute( 'data-bg-hidpi' ) ) {
				continue;
			}

			$small = self::mobile_size_url( $url );
			if ( $small !== $url && str_contains( $html, 'data-bg="' . esc_attr( $small ) . '"' ) ) {
				$tags->set_attribute( 'data-bg-hidpi', $url );
				$tags->set_attribute( 'data-bg', $small );
			}
		}

		return $tags->get_updated_html();
	}

	/**
	 * Optimizes hosted fonts on public pages without changing the configured typography.
	 *
	 * @param string $html Final optimizer HTML.
	 */
	public static function filter_font_delivery( string $html ): string {
		if ( ! self::should_optimize() ) {
			return $html;
		}

		if ( wp_is_mobile() ) {
			$html = self::prioritize_mobile_fonts( $html );
		}

		if ( is_front_page() && ! is_paged() && self::feature_enabled( 'MANACOST_HOME_COMPACT_FONTS_ENABLED', true ) ) {
			$html = self::compact_homepage_fonts( $html );
		}

		return $html;
	}

	/**
	 * Match the original Google stylesheet or Rocket's locally hosted equivalent.
	 *
	 * @param WP_HTML_Tag_Processor $link Active link in the document head.
	 */
	private static function matches_homepage_fonts( WP_HTML_Tag_Processor $link ): bool {
		$href = $link->get_attribute( 'href' );
		if ( ! is_string( $href ) || 'stylesheet' !== $link->get_attribute( 'rel' ) ) {
			return false;
		}
		if ( str_starts_with( $href, 'https://fonts.googleapis.com/css?' ) ) {
			$params = wp_parse_url( $href, PHP_URL_QUERY );
		} elseif ( str_contains( $href, '/cache/fonts/' ) || str_contains( $href, '/cache/perfmatters/' ) ) {
			$params = $link->get_attribute( 'data-wpr-hosted-gf-parameters' );
		} else {
			return false;
		}
		if ( ! is_string( $params ) ) {
			return false;
		}
		parse_str( $params, $query );
		if ( 'swap' !== ( $query['display'] ?? '' ) || ! is_string( $query['family'] ?? null ) ) {
			return false;
		}
		$families = explode( '|', $query['family'] );
		return in_array( 'Merriweather:300,400', $families, true ) && in_array( 'Open Sans:400,600,700', $families, true );
	}

	/**
	 * Prefers smaller upstream faces for the two weights actually used on the homepage.
	 *
	 * Other faces and character ranges remain in the original stylesheet, which is
	 * also the fallback if a compact asset cannot load. Keep the override after it.
	 *
	 * @param string $html Final optimizer HTML.
	 */
	public static function compact_homepage_fonts( string $html ): string {
		if ( str_contains( $html, 'id="manacost-home-fonts"' ) ) {
			return $html;
		}

		$head_end = stripos( $html, '</head>' );
		if ( false === $head_end ) {
			return $html;
		}

		$links = new WP_HTML_Tag_Processor( substr( $html, 0, $head_end ) );
		$inert = 0;
		while ( $links->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $links->get_tag();
			if ( in_array( $tag, array( 'NOSCRIPT', 'TEMPLATE' ), true ) ) {
				$inert = $links->is_tag_closer() ? max( 0, $inert - 1 ) : $inert + 1;
				continue;
			}
			if ( $inert || 'LINK' !== $tag || $links->is_tag_closer() || ! self::matches_homepage_fonts( $links ) ) {
				continue;
			}

			$asset_path = 'mu-plugins/manacost-performance-optimizer/fonts/';
			$css_file   = __DIR__ . '/manacost-performance-optimizer/fonts/home.css';
			$asset_url  = wp_parse_url( content_url( $asset_path ), PHP_URL_PATH );
			if ( ! is_string( $asset_url ) || ! is_readable( $css_file ) ) {
				return $html;
			}

			$css = file_get_contents( $css_file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Fixed local stylesheet.
			if ( false === $css ) {
				return $html;
			}

			$style = '<style id="manacost-home-fonts">' . str_replace( '__FONT_BASE__', esc_url( $asset_url ), $css ) . '</style>';
			return substr_replace( $html, $style, $head_end, 0 );
		}

		return $html;
	}

	/**
	 * Deprioritizes hosted font CSS and suppresses a preload superseded by minification.
	 *
	 * Neither the actual stylesheet nor the no-JavaScript fallback is removed.
	 *
	 * @param string $html Final WP Rocket HTML.
	 */
	public static function prioritize_mobile_fonts( string $html ): string {
		if ( ! str_contains( $html, 'data-wpr-hosted-gf-parameters' ) ) {
			return $html;
		}

		$head_end = stripos( $html, '</head>' );
		if ( false === $head_end ) {
			return $html;
		}

		$links  = new WP_HTML_Tag_Processor( substr( $html, 0, $head_end ) );
		$active = array();
		while ( $links->next_tag( array( 'tag_name' => 'LINK' ) ) ) {
			$params = $links->get_attribute( 'data-wpr-hosted-gf-parameters' );
			$href   = $links->get_attribute( 'href' );
			if ( ! is_string( $params ) || ! is_string( $href ) || 'stylesheet' !== $links->get_attribute( 'rel' )
				|| 'print' !== $links->get_attribute( 'media' ) || "this.media='all'" !== $links->get_attribute( 'onload' ) ) {
				continue;
			}

			$links->set_attribute( 'fetchpriority', 'low' );
			$active[ $params ][] = $href;
		}

		$links = new WP_HTML_Tag_Processor( $links->get_updated_html() );
		while ( $links->next_tag( array( 'tag_name' => 'LINK' ) ) ) {
			$params = $links->get_attribute( 'data-wpr-hosted-gf-parameters' );
			$href   = $links->get_attribute( 'href' );
			if ( ! is_string( $params ) || ! is_string( $href ) || 'preload' !== $links->get_attribute( 'rel' )
				|| 'style' !== $links->get_attribute( 'as' ) || null === $links->get_attribute( 'data-rocket-preload' )
				|| ( ! str_contains( $href, '/google-fonts/' ) && ! str_contains( $href, '/cache/fonts/' ) ) ) {
				continue;
			}

			$replacement = $active[ $params ] ?? array();
			if ( 1 === count( $replacement ) && $href !== $replacement[0] && str_contains( $replacement[0], '/cache/perfmatters/' ) ) {
				$links->set_attribute( 'media', 'not all' );
			}
		}
		return $links->get_updated_html() . substr( $html, $head_end );
	}

	/**
	 * Layers a tiny blurred copy under the site backdrop.
	 *
	 * Until the 2400px backdrop decodes, a new page would paint its sides flat
	 * black; the placeholder keeps the same picture on screen instead.
	 *
	 * @param string $html Rendered page HTML.
	 * @return string
	 */
	private static function add_background_placeholder( string $html ): string {
		return preg_replace(
			'#(body\s*\{[^}]*?background-image:\s*url\("[^"]*/wp-content/uploads/2026/09/temnaya-versiya-v2\.png(?:\?[^"]*)?"\))(\s*;)#',
			'$1,url(' . self::BACKGROUND_PLACEHOLDER . ');background-size:auto,2400px 1500px$2',
			$html,
			1
		) ?? $html;
	}

	/**
	 * Checks the host and public request context.
	 *
	 * @param bool $allow_authenticated Allow only the separate listing-image path for signed-in users.
	 * @return bool
	 */
	private static function should_optimize( bool $allow_authenticated = false ): bool {
		if ( ! self::feature_enabled( 'MANACOST_PERF_ENABLED', true ) ) {
			return false;
		}

		if (
			is_admin()
			|| ( is_user_logged_in() && ! $allow_authenticated )
			|| wp_doing_ajax()
			|| is_feed()
			|| is_preview()
			|| is_robots()
			|| is_trackback()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		) {
			return false;
		}

		$host = (string) wp_parse_url( home_url(), PHP_URL_HOST );
		if ( ! in_array( strtolower( $host ), array( self::PRIMARY_HOST, self::MIRROR_HOST, 'test.hs-manacost.ru' ), true ) ) {
			return false;
		}

		$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '/';
		$path        = (string) wp_parse_url( $request_uri, PHP_URL_PATH );

		foreach ( array( '/wp-admin', '/wp-login.php', '/wp-json', '/reader-api', '/account' ) as $excluded_path ) {
			if ( str_starts_with( $path, $excluded_path ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Reads an optional boolean feature constant.
	 *
	 * @param string $constant     Constant name.
	 * @param bool   $default_on   Fallback when the constant is undefined.
	 * @return bool
	 */
	private static function feature_enabled( string $constant, bool $default_on ): bool {
		if ( ! defined( $constant ) ) {
			return $default_on;
		}

		$value = constant( $constant );

		if ( is_bool( $value ) ) {
			return $value;
		}

		return ! in_array( strtolower( trim( (string) $value ) ), array( '0', 'false', 'off', 'no' ), true );
	}

	/**
	 * Makes listing covers visible without waiting for the theme's image loader.
	 *
	 * @param string $html Rendered listing HTML, including authenticated pages.
	 * @return string
	 */
	public static function optimize_listing_images( string $html ): string {
		if ( ! self::feature_enabled( 'MANACOST_MOBILE_LITE_ENABLED', true ) || ! self::is_listing_request() || false === stripos( $html, '</head>' ) ) {
			return $html;
		}

		$html = self::optimize_first_view( $html );
		if ( false === strpos( $html, 'manacost-lcp-picture' ) || false !== strpos( $html, 'id="manacost-grid-critical"' ) ) {
			return $html;
		}

		$css = '<style id="manacost-grid-critical">'
			. 'body .manacost-lcp-thumb{background-image:none!important;overflow:hidden;opacity:1!important;transform:none!important;transition:none!important;}'
			. '.manacost-lcp-picture,.manacost-lcp-picture img{display:block;width:100%;height:100%;}'
			. '.manacost-lcp-picture img{object-fit:cover;}'
			. '</style>' . "\n";
		return self::inject_into_head( $html, $css );
	}

	/**
	 * Optimizes the first meaningful image on listing pages.
	 *
	 * @param string $html Rendered page HTML.
	 * @return string
	 */
	private static function optimize_first_view( string $html ): string {
		if ( ! self::is_listing_request() ) {
			return $html;
		}

		$lcp_url    = '';
		$mobile_url = '';
		$html       = self::promote_home_grid_cards( $html, $lcp_url, $mobile_url );

		if ( '' === $lcp_url ) {
			$html = self::promote_first_listing_thumbnail( $html, $lcp_url );
		}

		if ( '' === $lcp_url ) {
			return $html;
		}

		$html = preg_replace(
			'#<link\b(?![^>]*\bdata-mc-wallpaper-preload\b)(?=[^>]*\brel=["\']preload["\'])(?=[^>]*\bas=["\']image["\'])[^>]*>\s*#i',
			'',
			$html
		) ?? $html;

		$preload       = '';
		$desktop_media = '';
		if ( '' !== $mobile_url && $mobile_url !== $lcp_url ) {
			$preload       = '<link id="manacost-lcp-preload-mobile" rel="preload" as="image" media="' . self::GRID_MOBILE_MEDIA . '" href="' . esc_url( $mobile_url ) . '" fetchpriority="high">' . "\n";
			$desktop_media = ' media="not all and ' . self::GRID_MOBILE_MEDIA . '"';
		}
		$preload .= '<link id="manacost-lcp-preload" rel="preload" as="image"' . $desktop_media . ' href="' . esc_url( $lcp_url ) . '" fetchpriority="high">' . "\n";

		// Before the viewport is known, mobile Chromium can start the desktop image.
		if ( '' !== $desktop_media && '' !== self::$home_preload_anchor && 1 === substr_count( $html, self::$home_preload_anchor ) ) {
			return str_replace( self::$home_preload_anchor, $preload, $html );
		}

		return self::inject_into_head( $html, $preload );
	}

	/**
	 * Converts the first two homepage grid backgrounds into discoverable images.
	 *
	 * @param string $html       Rendered page HTML.
	 * @param string $lcp_url    First desktop source, also used for preload.
	 * @param string $mobile_lcp First mobile source, also used for preload.
	 * @return string
	 */
	private static function promote_home_grid_cards( string $html, string &$lcp_url, string &$mobile_lcp ): string {
		$grid_offset = stripos( $html, 'td-big-grid-flex' );
		if ( false === $grid_offset ) {
			return $html;
		}

		$before      = substr( $html, 0, $grid_offset );
		$grid        = substr( $html, $grid_offset );
		$seen        = 0;
		$use_compact = class_exists( Manacost_Article_Cover::class ) && ! is_user_logged_in() && is_front_page() && ! is_paged();

		$grid = preg_replace_callback(
			'#(<a\b(?=[^>]*\bclass=["\'][^"\']*\btd-image-wrap\b)[^>]*>)(\s*)(<span\b(?=[^>]*\bclass=["\'][^"\']*\bentry-thumb\b)[^>]*>)(\s*</span>)(\s*</a>)#i',
			static function ( array $matches ) use ( &$seen, &$lcp_url, &$mobile_lcp, $use_compact ): string {
				$desktop_url = self::image_url_from_tag( $matches[3] );
				if ( '' === $desktop_url ) {
					return $matches[0];
				}

				$mobile_url = self::mobile_size_url( $desktop_url );
				if ( $use_compact && $mobile_url !== $desktop_url ) {
					$compact = Manacost_Article_Cover::compact_cover_url( $mobile_url );
					if ( '' !== $compact ) {
						$mobile_url = $compact;
					}
				}

				if ( $use_compact ) {
					$mobile_url  = Manacost_Article_Cover::negotiated_cover_url( $mobile_url );
					$desktop_url = Manacost_Article_Cover::negotiated_cover_url( $desktop_url );
				}

				$alt      = self::extract_attr( $matches[1], 'title' );
				$is_first = 0 === $seen;
				$seen++;

				if ( $is_first ) {
					$lcp_url    = $desktop_url;
					$mobile_lcp = $mobile_url;
				}

				$thumb = '<span class="entry-thumb td-thumb-css manacost-lcp-thumb">'
					. '<picture class="manacost-lcp-picture">'
					. '<source media="' . self::GRID_MOBILE_MEDIA . '" srcset="' . esc_url( $mobile_url ) . '">'
					. '<img src="' . esc_url( $desktop_url ) . '" alt="' . esc_attr( $alt ) . '" width="1068" height="542" decoding="async" loading="eager"'
					. ' fetchpriority="high"'
					. ' sizes="(max-width: 767px) 100vw, 50vw">'
					. '</picture></span>';

				return $matches[1] . $matches[2] . $thumb . $matches[5];
			},
			$grid,
			2
		) ?? $grid;

		return $before . $grid;
	}

	/**
	 * Promotes the first real Newspaper listing thumbnail out of Rocket lazyload.
	 *
	 * @param string $html    Rendered page HTML.
	 * @param string $lcp_url Selected LCP URL, populated by reference.
	 * @return string
	 */
	private static function promote_first_listing_thumbnail( string $html, string &$lcp_url ): string {
		$result = preg_replace_callback(
			'#(<div\b(?=[^>]*\bclass=["\'][^"\']*\btd-module-thumb\b)[^>]*>[\s\S]*?<img\b(?=[^>]*\bclass=["\'][^"\']*\bentry-thumb\b)(?=[^>]*\bdata-lazy-src=)[^>]*>)#i',
			static function ( array $matches ) use ( &$lcp_url ): string {
				$tag     = $matches[1];
				$img_pos = strripos( $tag, '<img' );
				if ( false === $img_pos ) {
					return $tag;
				}

				$prefix  = substr( $tag, 0, $img_pos );
				$img_tag = substr( $tag, $img_pos );
				$lcp_url = self::extract_attr( $img_tag, 'data-lazy-src' );
				if ( '' === $lcp_url ) {
					return $tag;
				}

				$srcset  = self::extract_attr( $img_tag, 'data-lazy-srcset' );
				$sizes   = self::extract_attr( $img_tag, 'data-lazy-sizes' );
				$img_tag = preg_replace( '/\s(?:src|data-lazy-src|data-lazy-srcset|data-lazy-sizes|loading|fetchpriority)=(?:["\']).*?["\']/i', '', $img_tag ) ?? $img_tag;
				$attrs   = ' src="' . esc_url( $lcp_url ) . '" loading="eager" fetchpriority="high" decoding="async"';
				$attrs  .= '' !== $srcset ? ' srcset="' . esc_attr( $srcset ) . '"' : '';
				$attrs  .= '' !== $sizes ? ' sizes="' . esc_attr( $sizes ) . '"' : '';
				$img_tag = preg_replace( '/\s*\/?\>$/', $attrs . '>', $img_tag, 1 ) ?? $img_tag;

				return $prefix . $img_tag;
			},
			$html,
			1
		);

		return $result ?? $html;
	}

	/**
	 * Adds only viewport-based first-paint safeguards.
	 *
	 * @param string $html Rendered page HTML.
	 * @return string
	 */
	private static function add_mobile_critical_assets( string $html ): string {
		$critical = '<style id="manacost-mobile-lite-critical">@media(max-width:767px){'
			// The page is paper from its first frame; the navy canvas shows only past the header and the footer.
			. 'html,body{background:#002844!important;background-image:none!important;}body{min-height:100vh;background-color:#fff!important;}'
			. 'html[data-hs-theme="dark"] body{background-color:var(--hs-dark-surface,#1b1f22)!important;}'
			. '.td-header-wrap,.td-mobile-header-wrap,.td-header-menu-wrap-full{background:#002844;}'
			. '.td-a-rec img{max-width:100%;height:auto;}'
			. '}</style>' . "\n";
		return self::inject_into_head( $html, $critical );
	}

	/**
	 * Removes stale first-view assets emitted by the older overlapping optimizers.
	 *
	 * @param string $html Rendered page HTML.
	 * @return string
	 */
	private static function remove_legacy_first_view_assets( string $html ): string {
		return preg_replace(
			'#<style\b[^>]*id=["\'](?:manacost-mobile-lite-critical|hs-mobile-first-view-assets)["\'][^>]*>[\s\S]*?</style>\s*#i',
			'',
			$html
		) ?? $html;
	}

	/**
	 * Returns the first background URL stored on a Newspaper thumbnail span.
	 *
	 * @param string $tag Thumbnail tag.
	 * @return string
	 */
	private static function image_url_from_tag( string $tag ): string {
		$url = self::extract_attr( $tag, 'data-bg' );
		if ( '' !== $url ) {
			return $url;
		}

		$style = self::extract_attr( $tag, 'style' );
		if ( preg_match( '#\bbackground-image\s*:\s*url\(\s*(["\']?)(https?://[^)"\']+?)\1\s*\)#i', $style, $match ) ) {
			return $match[2];
		}

		return '';
	}

	/**
	 * Derives the registered Newspaper mobile crop from its large-grid crop.
	 *
	 * @param string $url Large-grid image URL.
	 * @return string
	 */
	private static function mobile_size_url( string $url ): string {
		// Request the native small image so Nginx can negotiate an available format for this size.
		$result = preg_replace( '/^([^?#]*)-1068x542\.(jpe?g|png|webp)(?:\.(?:webp|avif))?(?=[?#]|$)/i', '$1-696x353.$2', $url, 1 );
		return $result && $result !== $url ? $result : $url;
	}

	/** Returns whether the current request is a public content listing. */
	private static function is_listing_request(): bool {
		if ( is_front_page() || is_home() ) {
			return true;
		}

		foreach ( array( 'is_category', 'is_tag', 'is_archive', 'is_search' ) as $conditional ) {
			if ( function_exists( $conditional ) && $conditional() ) {
				return true;
			}
		}

		$request_uri = '/';
		if ( isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ) {
			$request_uri = sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
		}
		$path = (string) wp_parse_url( $request_uri, PHP_URL_PATH );

		return (bool) preg_match( '#^/(?:category|tag|author|search)/#', $path );
	}

	/**
	 * Connect only on pages that reference card renders. Defer CSS for overlays and
	 * noncritical widgets, retaining the original stylesheet when scripts are off.
	 *
	 * @param string $html Guest document.
	 */
	public static function first_screen_assets( string $html ): string {
		$split = stripos( $html, '</head>' );
		if ( false === $split ) {
			return $html;
		}
		$head = substr( $html, 0, $split );
		if ( str_contains( $html, 'https://api.hs-manacost.ru/v1/renders/' )
			&& ! preg_match( '#<link\b(?=[^>]*\brel=["\']preconnect["\'])(?=[^>]*\bhref=["\']https://api\.hs-manacost\.ru/?["\'])#i', $head ) ) {
			$head = self::inject_into_head( $head, '<link rel="preconnect" href="https://api.hs-manacost.ru">' . "\n" );
		}
		$ids = 'hs-smart-tooltip-css|hs-manacost-lightbox-css|spqi-lightbox-tools-css|thickbox-css';
		// Both plugins enqueue site-wide. Keep their styles synchronous when the widget is present.
		$body = substr( $html, $split );
		if ( ! preg_match( '/\sclass\s*=\s*["\'][^"\']*\bkhs-poll-/i', $body ) ) {
			$ids .= '|khs-poll-style-css';
		}
		if ( ! preg_match( '/\sclass\s*=\s*["\'][^"\']*\b(?:dlm-|download\b)/i', $body ) ) {
			$ids .= '|dlm-frontend-css';
		}
		if ( ! preg_match( '/\sclass=["\'][^"\']*\btdm-/i', $html ) ) {
			$ids .= '|td-plugin-multi-purpose-css';
		}
		$head = preg_replace_callback(
			'#<link\b(?=[^>]*\sid=["\'](?:' . $ids . ')["\'])(?=[^>]*\srel=["\']stylesheet["\'])(?![^>]*\s(?:onload|disabled|data-manacost-async)\b)[^>]*>#i',
			static function ( array $asset ): string {
				$tag = $asset[0];
				if ( preg_match( '/\smedia\s*=/i', $tag ) && ! preg_match( '/\smedia=["\']all["\']/i', $tag ) ) {
					return $tag;
				}
				$base  = preg_replace( '/\smedia=["\']all["\']/i', '', $tag ) ?? $tag;
				$defer = ' media="print" data-manacost-async="1" onload="this.media=\'all\'"';
				return ( preg_replace( '/\s*\/?>$/', $defer . '$0', $base ) ?? $tag ) . '<noscript>' . str_replace( ' id=', ' data-id=', $tag ) . '</noscript>';
			},
			$head
		) ?? $head;
		return $head . $body;
	}

	/**
	 * Removes early connection hints for deferred third-party services only.
	 *
	 * @param string $html Rendered page HTML.
	 * @return string
	 */
	private static function remove_third_party_hints( string $html ): string {
		$domains = '(?:www\.googletagmanager\.com|www\.google-analytics\.com|mc\.yandex\.ru|counter\.yadro\.ru)';

		$result = preg_replace(
			'#<link\b(?=[^>]*rel=["\'](?:preconnect|dns-prefetch)["\'])(?=[^>]*href=["\'](?:https?:)?//' . $domains . '[^"\']*["\'])[^>]*>\s*#i',
			'',
			$html
		);
		return $result ? $result : $html;
	}

	/**
	 * Defers selected rendered scripts and adds their existing interaction gate.
	 *
	 * @param string $html Rendered page HTML.
	 * @return string
	 */
	private static function defer_third_party_scripts( string $html ): string {
		if ( strpos( $html, 'data-manacost-delayed-src' ) === false ) {
			$result = preg_replace_callback(
				'#<script\b(?=[^>]*\bsrc=["\']([^"\']+)["\'])[^>]*>\s*</script>#is',
				array( __CLASS__, 'delay_external_script_tag' ),
				$html
			);
			$html   = $result ? $result : $html;
		}

		if ( strpos( $html, 'id="manacost-third-party-gate"' ) !== false ) {
			return $html;
		}

		$loader = <<<'HTML'
<script id="manacost-third-party-gate">!function(){var d=document,w=window,done=!1;function run(){if(done)return;done=!0;w.setTimeout(function(){d.querySelectorAll("script[data-manacost-delayed-src]").forEach(function(n){var s=d.createElement("script");s.src=n.getAttribute("data-manacost-delayed-src");s.async=!0;["id","crossorigin","referrerpolicy"].forEach(function(a){var v=n.getAttribute("data-"+a);v&&s.setAttribute(a,v)});d.body.appendChild(s)})},1200)}["pointerdown","keydown","touchstart","scroll"].forEach(function(e){w.addEventListener(e,run,{once:!0,passive:!0})});w.addEventListener("load",function(){w.setTimeout(run,12000)},{once:!0})}();</script>
HTML;

		return str_replace( '</body>', $loader . "\n</body>", $html );
	}

	/**
	 * Starts the legacy inline Yandex Metrica loader after page load, in the first idle moment (at most 2 s later),
	 * so it never competes with the first screen yet counts short visits.
	 *
	 * @param string $html Rendered page HTML.
	 * @return string
	 */
	private static function delay_yandex_metrica_inline( string $html ): string {
		if ( false === strpos( $html, 'yandex-metrica-watch/watch.js' ) ) {
			return $html;
		}

		$replacement = <<<'JS'
var started = false,
            start = function () { if (!started) { started = true; f(); } },
            idle = function () { if (w.requestIdleCallback) { w.requestIdleCallback(start, { timeout: 2000 }); } else { w.setTimeout(start, 1); } };
        if (d.readyState === "complete") {
            idle();
        } else {
            w.addEventListener("load", idle, false);
        }
JS;

		$result = preg_replace(
			'#if\s*\(\s*w\.opera\s*==\s*"\[object Opera\]"\s*\)\s*\{\s*d\.addEventListener\("DOMContentLoaded",\s*f,\s*false\);\s*\}\s*else\s*\{\s*f\(\);\s*\}#',
			$replacement,
			$html,
			1
		);

		return $result ?? $html;
	}

	/**
	 * Rewrites one existing script as inert markup for the delay gate.
	 *
	 * @param array<int, string> $matches Full regex match and captured script URL.
	 * @return string
	 */
	public static function delay_external_script_tag( array $matches ): string {
		$tag = $matches[0];
		$src = html_entity_decode( $matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		if ( ! preg_match( '#(?:googletagmanager\.com|google-analytics\.com|mc\.yandex\.ru)#i', $src ) ) {
			return $tag;
		}

		$attrs = array(
			'id'             => self::extract_attr( $tag, 'id' ),
			'crossorigin'    => self::extract_attr( $tag, 'crossorigin' ),
			'referrerpolicy' => self::extract_attr( $tag, 'referrerpolicy' ),
		);

		// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Optimizer owns this inert rewrite of an already-rendered script; remove only when the output-buffer gate is retired.
		$out = '<script type="text/plain" data-manacost-delayed-src="' . esc_url( $src ) . '"';

		foreach ( $attrs as $name => $value ) {
			if ( '' !== $value ) {
				$out .= ' data-' . esc_attr( $name ) . '="' . esc_attr( $value ) . '"';
			}
		}

		return $out . '></script>';
	}

	/**
	 * Replaces the legacy counter in place without adding a second counter.
	 *
	 * @param string $html Rendered page HTML.
	 * @return string
	 */
	private static function delay_liveinternet_counter( string $html ): string {
		if ( strpos( $html, 'id="manacost-liveinternet-delay"' ) !== false ) {
			return $html;
		}

		$result = preg_replace(
			'#<!--LiveInternet counter--><script\b[\s\S]*?</script><!--/LiveInternet-->#i',
			// A prerendered page is counted only once it is shown, still four seconds after load. So is one opened in place.
			'<script id="manacost-liveinternet-delay">(function(){var timer;function hit(url,from){var i=new Image;i.width=1;i.height=1;i.alt="";i.src="//counter.yadro.ru/hit?t50.6;r"+encodeURIComponent(from)+";u"+encodeURIComponent(url)+";"+Math.random()}function later(url,from){clearTimeout(timer);timer=setTimeout(hit,4000,url,from)}function arm(){later(location.href,document.referrer)}function start(){if(document.readyState==="complete"){arm();}else{window.addEventListener("load",arm,{once:true});}}if(document.prerendering){document.addEventListener("prerenderingchange",start,{once:true});}else{start();}document.addEventListener("hs:pageview",function(event){later(event.detail.url,event.detail.referrer)})}());</script>',
			$html,
			1
		);
		return $result ? $result : $html;
	}

	/**
	 * Reads and decodes one quoted attribute before context-specific escaping.
	 *
	 * @param string $tag  Existing HTML tag.
	 * @param string $name Attribute name.
	 * @return string
	 */
	public static function extract_attr( string $tag, string $name ): string {
		if ( preg_match( '/\s' . preg_quote( $name, '/' ) . '=(["\'])(.*?)\1/i', $tag, $match ) ) {
			return html_entity_decode( $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		return '';
	}

	/**
	 * Inserts generated assets after the first opening head tag.
	 *
	 * @param string $html    Rendered page HTML.
	 * @param string $content Generated markup to insert.
	 * @return string
	 */
	private static function inject_into_head( string $html, string $content ): string {
		$result = preg_replace( '/<head([^>]*)>/i', '<head$1>' . "\n" . $content, $html, 1 );
		return $result ? $result : $html;
	}
}

Manacost_Performance_Optimizer::boot();
