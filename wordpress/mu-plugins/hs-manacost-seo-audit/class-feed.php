<?php
/**
 * Page-level deck feed heading, banner and method block.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** One heading per public feed, full-width banner, and method note. */
final class HS_Manacost_SEO_Feed {

	private const MODES = array(
		'standart' => 'Стандарт',
		'volnyj'   => 'Вольный',
	);

	/**
	 * Route already rendered this request.
	 *
	 * @var string|null
	 */
	private static ?string $shown = null;

	/**
	 * The next feed footer belongs to the primary shortcode.
	 *
	 * @var bool
	 */
	private static bool $primary = false;

	/**
	 * Default Newspaper prints a page H1 before the shortcode. Composer may omit it.
	 *
	 * @var bool
	 */
	private static bool $theme_title = false;

	/** Only the tagDiv header, never the full response or shortcode HTML. */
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
			return;
		}
		add_action( 'wp_head', array( self::class, 'style' ) );
		if ( '' === HS_Manacost_SEO_Decks_Routes::current_class_slug() ) {
			ob_start( array( self::class, 'lift' ) );
			add_filter( 'body_class', array( self::class, 'body_class' ) );
		}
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
	private static function heading( string $genitive ): string {
		return 'Топ колоды ' . ( '' === $genitive ? '' : $genitive . ' ' ) . 'Hearthstone';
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
		self::$shown   = $route;
		self::$primary = true;
		return true;
	}

	/**
	 * Full-width banner like the category pages (art, breadcrumbs, title, counters).
	 * lift() moves the banner above the partner ad; `.hs-decks-class-header` stays next to the grid
	 * as the hook for the deck feed script.
	 *
	 * @param array<string, mixed> $filters Normalized feed filters.
	 */
	public static function intro( array $filters ): void {
		$first = '' === self::$shown && 1 === ( $filters['page'] ?? 1 );
		echo '<section class="hs-decks-top td-container-wrap"><div class="hs-decks-head__banner">';
		self::art();
		echo '<div class="td-container hs-decks-head__in"><div class="hs-decks-head__text"><nav class="hs-decks-head__crumbs" aria-label="Вы здесь"><a href="' . esc_url( home_url( '/' ) ) . '">Главная</a>'
			. '<span class="hs-decks-head__sep" aria-hidden="true">›</span><span aria-current="page">Колоды</span></nav>';
		self::render_heading();
		echo '<p class="hs-decks-head__desc">Колоды игроков и стримеров, в том числе из турниров. Новые списки идут первыми, фильтры по режиму, классу, стилю и пыли.</p>';
		if ( $first ) {
			self::context( $filters );
		}
		echo '</div></div></div></section><div class="hs-decks-class-header hs-decks-head">';
		if ( $first && empty( $filters['mode'] ) && empty( $filters['dust_max'] ) ) {
			self::leaders();
		}
		echo '</div>';
		if ( '' === self::$shown ) {
			echo '<h2 class="hs-decks-feed-heading">Свежие колоды игроков и стримеров</h2>';
		}
	}

	/** Rank archetypes separately from the chronological list of individual deck builds. */
	private static function leaders(): void {
		echo '<div class="hs-decks-leaders hs-decks-context"><nav aria-label="Подборки колод"><a href="' . esc_url( home_url( '/hearthstone-top-decks/?hs_dust_max=4000' ) ) . '">Бюджетные колоды до 4 000 пыли</a>'
			. '<a href="' . esc_url( home_url( '/lenta-sajta-hearthstone/#hs-patches' ) ) . '">Последний патч</a></nav>';
		if ( class_exists( HS_Archetypes_Data::class ) ) {
			$leaders = HS_Archetypes_Data::leaders();
			if ( $leaders['top'] ) {
				echo '<details><summary>Лидеры Стандарта по винрейту и лучшие архетипы классов</summary>'
					. '<p>Текущий патч, все ранги, от 1 000 партий. В рейтинге учитываем все колоды архетипа. Рядом показываем результат самой популярной сборки.</p>'
					. '<ol>';
				foreach ( $leaders['top'] as $row ) {
					echo '<li><a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['name'] ) . '</a> · '
						. esc_html( number_format( $row['wr'], 1, ',', ' ' ) . '% · игр — ' . number_format( $row['games'], 0, ',', ' ' ) );
					self::build( $row );
					echo '</li>';
				}
				echo '</ol><dl>';
				foreach ( $leaders['by_class'] as $key => $row ) {
					echo '<div><dt>' . esc_html( HS_Archetypes_Data::CLASSES[ $key ] ?? $key ) . '</dt><dd><a href="' . esc_url( $row['url'] ) . '">' . esc_html( $row['name'] ) . '</a></dd></div>';
				}
				echo '</dl><a href="' . esc_url( home_url( '/archetypes/' ) ) . '">Как меняется популярность архетипов</a></details>';
			}
		}
		echo '</div>';
	}

	/**
	 * Show the same first build as the archetype page, using only local import data.
	 *
	 * @param array<string, mixed> $row Ranked archetype.
	 */
	private static function build( array $row ): void {
		$deck = HS_Archetypes_Data::extra( 'standard', $row['slug'] )['decks'][0] ?? null;
		if ( ! isset( $deck['wr'], $deck['games'] ) || $deck['games'] < 1 ) {
			return;
		}
		$url = empty( $deck['url'] ) ? $row['url'] . '#hs-arch-decks' : home_url( (string) $deck['url'] );
		echo '<br><a href="' . esc_url( $url ) . '">Популярная сборка</a> · '
			. esc_html( number_format( (float) $deck['wr'], 1, ',', ' ' ) . '% · игр — ' . number_format( (int) $deck['games'], 0, ',', ' ' ) );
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
	 * Wide art of the «Подборки колод» category, faded into the banner; nothing when the category plugin is absent.
	 */
	private static function art(): void {
		$dir = dirname( __DIR__ ) . '/hs-manacost-category-archive/';
		if ( ! is_readable( $dir . 'art/ragnaros-700.webp' ) ) {
			return;
		}
		$base = plugin_dir_url( $dir . 'archive.php' ) . 'art/ragnaros-';
		echo '<img class="hs-decks-head__art" src="' . esc_url( $base . '700.webp' ) . '" srcset="' . esc_attr( $base . '700.webp 700w, ' . $base . '1400.webp 1400w' ) . '"'
			. ' sizes="(max-width: 640px) 100vw, 78vw" width="1400" height="467" alt="" fetchpriority="high" decoding="async" data-no-lazy="1">';
	}

	/**
	 * Banner counters: mode and the newest result's publication date, never the page render time.
	 *
	 * @param array<string, mixed> $filters Feed filters.
	 */
	private static function context( array $filters ): void {
		$updated = (int) ( $filters['updated'] ?? 0 );
		$mode    = (string) ( $filters['mode'] ?? '' );
		echo '<ul class="hs-decks-context hs-decks-head__stats">';
		echo '<li>' . esc_html( self::MODES[ $mode ] ?? ( '' === $mode ? 'Все режимы' : 'Выбранный режим' ) ) . '</li>';
		if ( $updated > 0 ) {
			HS_Manacost_SEO_Feed_Sitemap::deck( $updated );
			echo '<li>Последняя колода <b><time data-feed-updated="' . (int) $updated . '" datetime="' . esc_attr( gmdate( 'c', $updated ) ) . '">' . esc_html( (string) wp_date( 'd.m.Y H:i T', $updated ) ) . '</time></b></li>';
		}
		echo '</ul>';
	}

	/**
	 * End the primary feed before the existing class navigation.
	 *
	 * @param array<string, mixed> $filters Feed filters.
	 */
	public static function finish( array $filters ): void {
		$show          = self::$primary && '' === self::$shown && empty( $filters['class'] ) && 1 === ( $filters['page'] ?? 1 );
		self::$primary = false;
		if ( $show ) {
			echo '<section class="hs-decks-method"><h2>Как мы выбираем колоды</h2>'
				. '<p>В ленте собраны колоды игроков и стримеров, в том числе из турнирных партий. По умолчанию новые списки идут первыми. В фильтрах можно выбрать период, режим и источник.</p>'
				. '<p>Винрейт относится к указанным играм. На малой выборке результат сильнее зависит от соперников и опыта игрока. Сравните <a href="' . esc_url( home_url( '/archetypes/' ) ) . '">винрейт и популярность архетипов</a> или почитайте <a href="' . esc_url( home_url( '/category/meta-game/' ) ) . '">разборы меты</a>. Изменения баланса ищите в <a href="' . esc_url( home_url( '/lenta-sajta-hearthstone/' ) ) . '">новостях и обновлениях Hearthstone</a>.</p></section>';
		}
	}
}
