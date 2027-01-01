<?php
/**
 * Page-level deck feed heading and banner.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** One heading per public feed and a full-width banner. */
final class HS_Manacost_SEO_Feed {

	/**
	 * Route already rendered this request.
	 *
	 * @var string|null
	 */
	private static ?string $shown = null;

	/**
	 * The rendered banner, independent of the route after a class reset.
	 *
	 * @var bool
	 */
	private static bool $banner = false;

	/**
	 * Default Newspaper prints a page H1 before the shortcode. Composer may omit it.
	 *
	 * @var bool
	 */
	private static bool $theme_title = false;

	/** Register the masthead on a deck route before Newspaper loads page assets. */
	public static function header(): void {
		// AJAX puts search text in the URL. Keep it out of same-origin request headers too.
		if ( is_page( 'hearthstone-top-decks' ) && ! is_preview() ) {
			add_action(
				'wp_head',
				static function (): void {
					echo '<meta name="referrer" content="strict-origin">';
				},
				0
			);
		}
		if ( ! self::enabled() ) {
			self::deck_section();
			return;
		}
		add_action( 'wp_head', array( self::class, 'style' ) );
		ob_start( array( self::class, 'lift' ) );
		add_filter( 'body_class', array( self::class, 'body_class' ) );
		add_filter( 'the_title', array( self::class, 'page_title' ), 20, 2 );
		if ( ! has_action( 'tdc_header' ) ) {
			return;
		}
		add_action(
			'tdc_header',
			static function (): void {
				ob_start( array( self::class, 'logo' ) );
			},
			9
		);
		add_action(
			'tdc_header',
			static function (): void {
				ob_end_flush();
			},
			11
		);
	}

	/** Retain the single-deck sidebar, metadata and Arena shortcode on the regular theme template. */
	private static function deck_section(): void {
		$arena = is_page( 'arena-decks' );
		if ( ! $arena && ! is_singular( 'hs_deck' ) ) {
			return;
		}
		$post = HS_Manacost_SEO_Archives::article( $arena ? 'page' : 'hs_deck' );
		if ( ! $post || ! defined( HS_Archetypes_Render_Parts::class . '::SECTION_HEAD_HOOK' ) || ! class_exists( HS_Category_Archive::class )
			|| ( $arena && ! has_shortcode( $post->post_content, 'manacost_arena_decks' ) && ! has_shortcode( $post->post_content, 'hs_arena_decks' ) ) ) {
			return;
		}
		$title = wp_strip_all_tags( get_the_title( $post ) );
		if ( '' === $title ) {
			return;
		}
		add_action( 'wp_enqueue_scripts', array( HS_Category_Archive::class, 'enqueue_style' ) );
		add_action( 'wp_head', array( self::class, 'style' ) );
		$trail = array( array( 'Главная', home_url( '/' ) ) );
		if ( $arena ) {
			$trail[] = array( 'Арена', home_url( '/arena/' ) );
			$trail[] = array( 'Колоды на 12 побед', '' );
		} else {
			$trail[] = array( 'Колоды', home_url( '/hearthstone-top-decks/' ) );
			$terms   = get_the_terms( $post, 'deck_class' );
			$terms   = is_array( $terms ) ? $terms : array();
			$class   = array() !== $terms ? HS_Manacost_SEO_Decks_Routes::class_info( $terms[0]->slug ?? '' ) : null;
			$trail[] = array( $class['name'] ?? $title, '' );
		}
		$head = HS_Archetypes_Render_Parts::section_head( $title, $arena ? 'arena-decks' : self::art_key( $terms[0]->slug ?? '' ), $trail );
		ob_start( static fn( string $html ): string => self::move_heading( $html, $head, $arena ) );
	}

	/**
	 * Move only the known Newspaper title. Keep unknown layouts as received.
	 *
	 * @param string $html Theme response.
	 * @param string $head Escaped section heading.
	 * @param bool   $arena Whether the page is the Arena list.
	 */
	private static function move_heading( string $html, string $head, bool $arena ): string {
		$pattern = $arena
			? '~<div class="td-page-header">\s*<h1 class="entry-title td-page-title">\s*<span>[^<]+</span>\s*</h1>\s*</div>~'
			: '~<header class="td-post-title">\s*\K<h1 class="entry-title">[^<]+</h1>~';
		if ( ! preg_match( $pattern, $html, $title, PREG_OFFSET_CAPTURE ) ||
			! preg_match( '~<aside\b[^>]*\bclass="[^"]*\bsite-partnership\b|<div\b[^>]*\bclass="[^"]*\btd-main-content-wrap\b~', $html, $anchor, PREG_OFFSET_CAPTURE )
			|| $anchor[0][1] > $title[0][1] ) {
			return $html;
		}
		$html = substr_replace( $html, '', $title[0][1], strlen( $title[0][0] ) );
		return substr_replace( $html, $head, $anchor[0][1], 0 );
	}

	/** Compact copy and keyboard focus for both theme palettes. */
	public static function style(): void {
		$css = (string) file_get_contents( __DIR__ . '/feed-head.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- local plugin file.
		echo '<style id="hs-decks-head-style">' . wp_strip_all_tags( $css ) . '</style>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the plugin's own stylesheet, tags stripped.
	}

	/**
	 * Keep tagDiv's desktop and mobile links, accessible name and CSS class.
	 *
	 * @param string $html Header markup.
	 */
	public static function logo( string $html ): string {
		return preg_replace( '~<h1 class="td-logo">((?:(?!<h1\b).)*?)</h1>~s', '<div class="td-logo">$1</div>', $html ) ?? $html;
	}

	/**
	 * Reuse the title printed by the regular Newspaper page template.
	 *
	 * @param string $title Title from the template.
	 * @param int    $id Post ID.
	 */
	public static function page_title( string $title, int $id = 0 ): string {
		if ( get_queried_object_id() !== $id || ! is_main_query() || ! in_the_loop()
			|| null !== self::$shown || doing_filter( 'the_content' ) || doing_filter( 'get_the_excerpt' ) ) {
			return $title;
		}
		// Newspaper's default Composer layout looks up the title but prints only the content.
		$is_builder = 'td_global::is_page_builder_content';
		if ( is_callable( $is_builder ) && is_page_template( 'default' ) && $is_builder() ) {
			return $title;
		}
		self::$theme_title = true;
		// A GET submission can explicitly clear the route class with an empty value.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public, read-only deck filter.
		$slug = is_string( $_GET['hs_class'] ?? null ) ? sanitize_title( wp_unslash( $_GET['hs_class'] ) ) : HS_Manacost_SEO_Decks_Routes::current_class_slug();
		return self::heading( HS_Manacost_SEO_Decks_Routes::class_info( $slug )['genitive'] ?? '' );
	}

	/**
	 * Build the heading for the full feed or the selected class.
	 *
	 * @param string $genitive Class label from the routing table.
	 */
	public static function heading( string $genitive ): string {
		return 'Топ колоды ' . ( '' === $genitive ? 'игроков Легенды' : $genitive . ' в Легенде' );
	}

	/**
	 * Print a heading only when the template has not already supplied one.
	 *
	 * @param string $genitive Class label from the routing table.
	 */
	public static function render_heading( string $genitive = '' ): void {
		if ( ! self::$theme_title ) {
			echo '<h1 class="hs-decks-class-heading">' . esc_html( self::heading( $genitive ) ) . '</h1>';
		}
	}

	/** Exclude previews, data responses and unrelated pages. */
	private static function enabled(): bool {
		return is_page( 'hearthstone-top-decks' ) && ! is_admin() && ! is_preview() && ! wp_doing_ajax()
			&& ! is_feed() && ! wp_is_json_request() && ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& ( '' !== HS_Manacost_SEO_Decks_Routes::current_class_slug() || (bool) apply_filters( 'hs_decks_intro_enabled', true ) );
	}

	/**
	 * A second shortcode (or a widget) must never add another H1.
	 *
	 * @param array<string, mixed> $atts Shortcode attributes.
	 */
	public static function begin( array $atts ): bool {
		if ( ! empty( $atts['class'] ) || ! self::enabled() || ! is_main_query() || ! in_the_loop()
			|| get_the_ID() !== get_queried_object_id() || doing_filter( 'get_the_excerpt' ) ) {
			return false;
		}
		$route = HS_Manacost_SEO_Decks_Routes::current_class_slug();
		if ( self::$shown === $route ) {
			return false;
		}
		self::$shown = $route;
		return true;
	}

	/**
	 * Full-width banner like the category pages (art, breadcrumbs, title, counters).
	 * lift() moves the banner above the partner ad; `.hs-decks-class-header` stays next to the grid
	 * as the hook for the deck feed script.
	 *
	 * @param array<string, mixed> $filters Normalized feed filters.
	 * @param string               $genitive Class name, when the class header supplies the AJAX hook.
	 */
	public static function intro( array $filters, string $genitive = '' ): void {
		self::$banner = '' === $genitive;
		$first        = '' === self::$shown && 1 === ( $filters['page'] ?? 1 );
		echo '<section class="hs-decks-top td-container-wrap"><div class="hs-decks-head__banner">';
		self::art();
		echo '<div class="td-container hs-decks-head__in"><div class="hs-decks-head__text"><nav class="hs-decks-head__crumbs" aria-label="Вы здесь"><a href="' . esc_url( home_url( '/' ) ) . '">Главная</a>'
			. '<span class="hs-decks-head__sep" aria-hidden="true">›</span><span aria-current="page">Колоды</span></nav>';
		self::render_heading( $genitive );
		echo '<p class="hs-decks-head__desc">Чем играют лучшие игроки ладдера Hearthstone: место в Легенде, винрейт и готовый код колоды.</p>';
		if ( $first && '' === $genitive ) {
			self::context( $filters );
		}
		echo '</div></div></div></section>';
	}

	/**
	 * Marks the main feed, whose full-width banner replaces the theme's band above the content.
	 *
	 * @param string[] $classes Body classes.
	 * @return string[]
	 */
	public static function body_class( array $classes ): array {
		$classes[] = 'hs-decks-feed';
		return $classes;
	}

	/**
	 * Output buffer of the feed page: the banner goes right under the site header, above the partner ad (or above
	 * the content when there is no ad), so it spans the site width like the category pages. On the theme's own page
	 * layout the page title moves into the banner with it. Anything unexpected leaves the page as it was.
	 *
	 * @param string $html Page markup.
	 */
	public static function lift( string $html ): string {
		if ( ! preg_match( '~<section class="hs-decks-top\b[^"]*">.*?</section>~s', $html, $banner, PREG_OFFSET_CAPTURE ) ) {
			return $html;
		}
		$top  = $banner[0][0];
		$rest = substr_replace( $html, '', $banner[0][1], strlen( $top ) );
		if ( ! preg_match( '~<aside\b[^>]*\bclass="[^"]*\bsite-partnership\b|<div\b[^>]*\bclass="[^"]*\btd-main-content-wrap\b~', $rest, $anchor, PREG_OFFSET_CAPTURE )
			|| $anchor[0][1] > $banner[0][1] ) {
			return $html;
		}
		$crumbs = strpos( $top, '</nav>' );
		if ( false !== $crumbs && ! str_contains( $top, '<h1' )
			&& preg_match( '~<div class="td-page-header">\s*<h1\b[^>]*>(.*?)</h1>\s*</div>~s', $rest, $title, PREG_OFFSET_CAPTURE, $anchor[0][1] )
			&& $title[0][1] < $banner[0][1] ) {
			$rest = substr_replace( $rest, '', $title[0][1], strlen( $title[0][0] ) );
			$top  = substr_replace( $top, '<h1 class="hs-decks-class-heading">' . $title[1][0] . '</h1>', $crumbs + 6, 0 );
		}
		return substr_replace( $rest, $top, $anchor[0][1], 0 );
	}

	/**
	 * Head picture of the feed or of one class.
	 *
	 * @param string $slug Public class slug, '' for the whole feed.
	 */
	private static function art_key( string $slug ): string {
		$class = HS_Manacost_SEO_Decks_Routes::class_info( $slug );
		$key   = null === $class || ! class_exists( HS_Category_Archive_Data::class ) ? '' : ( HS_Category_Archive_Data::CLASSES[ $class['guide_rubric'] ] ?? '' );
		return '' === $key ? 'top-decks' : 'decks-' . $key;
	}

	/** The picture of the banner: every class page has its own hero; nothing when the shared masthead is absent. */
	private static function art(): void {
		$art = class_exists( HS_Section_Masthead::class ) ? HS_Section_Masthead::head_art( self::art_key( HS_Manacost_SEO_Decks_Routes::current_class_slug() ) ) : null;
		if ( null === $art ) {
			return;
		}
		// The narrow banner uses a faded backdrop. Avoid the double-width download on high-DPR phones.
		echo '<picture><source media="(max-width: 480px)" srcset="' . esc_url( $art['src'] ) . '">';
		echo '<img class="hs-decks-head__art" src="' . esc_url( $art['src'] ) . '" srcset="' . esc_attr( $art['srcset'] ) . '"'
			. ' sizes="' . esc_attr( $art['sizes'] ) . '" width="960" height="260" alt="" fetchpriority="high" decoding="async" data-no-lazy="1"></picture>';
	}

	/**
	 * Banner facts: the size of the feed, the newest result's publication date (never the page render time), the leaderboards.
	 *
	 * @param array<string, mixed> $filters Feed filters.
	 */
	private static function context( array $filters ): void {
		$updated = (int) ( $filters['updated'] ?? 0 );
		$found   = (string) ( $filters['found'] ?? '' );
		echo '<ul class="hs-decks-context hs-decks-head__stats">';
		echo '' === $found ? '' : '<li>' . esc_html( $found ) . '</li>';
		if ( $updated > 0 ) {
			HS_Manacost_SEO_Feed_Sitemap::deck( $updated );
			echo '<li>';
			self::latest( $updated );
			echo '</li>';
		}
		if ( class_exists( 'HS_Leaderboards_Page' ) && ! HS_Leaderboards_Page::disabled() ) {
			echo '<li><a href="' . esc_url( home_url( HS_Leaderboards_Page::PATH ) ) . '">Таблицы лидеров</a></li>';
		}
		self::meta_link( (string) ( $filters['mode'] ?? '' ), true );
		echo '</ul>';
	}

	/**
	 * Print the time supplied by the date-sorted feed.
	 *
	 * @param int $updated Publication timestamp of the first visible deck.
	 */
	public static function latest( int $updated ): void {
		echo 'Обновлено <b><time data-feed-updated="' . (int) $updated . '" datetime="' . esc_attr( gmdate( 'c', $updated ) ) . '">' . esc_html( (string) wp_date( 'j F, H:i', $updated ) ) . '</time></b>';
	}

	/**
	 * Link to the corresponding ranked table alongside the feed's own filters.
	 *
	 * @param string $mode Feed mode.
	 * @param bool   $item Wrap in a banner list item.
	 */
	public static function meta_link( string $mode, bool $item = false ): void {
		if ( ! in_array( $mode, array( '', 'standart', 'volnyj' ), true ) || ! class_exists( 'HS_Meta_Page' ) || HS_Meta_Page::disabled() ) {
			return;
		}
		$path = HS_Meta_Page::PATHS[ 'volnyj' === $mode ? 'wild' : 'standard' ];
		echo $item ? '<li><a' : '<a class="hs-decks-context"';
		echo ' href="' . esc_url( home_url( $path ) ) . '">Мета по рангам</a>';
		echo $item ? '</li>' : '';
	}

	/**
	 * End the primary feed with the banner hook carrying class H1 titles for AJAX filters.
	 *
	 * @param array<string, mixed> $filters Feed filters.
	 */
	public static function finish( array $filters = array() ): void {
		unset( $filters );
		if ( self::$banner ) {
			// The feed script finds the banner and class headings via this sibling, including on filtered pages.
			$headings_json = class_exists( 'HS_Manacost_SEO_Decks_Routes' )
				? (string) wp_json_encode( HS_Manacost_SEO_Decks_Routes::class_headings(), JSON_UNESCAPED_UNICODE )
				: '{}';
			echo '<div class="hs-decks-class-header hs-decks-head" data-class-headings="' . esc_attr( $headings_json ) . '"></div>';
			self::$banner = false;
		}
	}
}
