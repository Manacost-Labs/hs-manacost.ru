<?php
/**
 * Page-level deck feed content. The cached grid and AJAX responses stay independent of editorial picks.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** One heading per public feed, plus optional, explicitly reviewed recommendations. */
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
		if ( '' === HS_Manacost_SEO_Decks_Routes::current_class_slug() ) {
			HS_Manacost_SEO_Ladder::register();
		}
		// Once an editorial source is connected, only the grid may outlive a review or patch.
		if ( '' === HS_Manacost_SEO_Decks_Routes::current_class_slug()
			&& ( has_filter( 'hs_decks_current_patch' ) || has_filter( 'hs_decks_editorial_picks' ) ) ) {
			if ( ! defined( 'DONOTCACHEPAGE' ) ) {
				define( 'DONOTCACHEPAGE', true );
			}
			nocache_headers();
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
	 * Full-width banner like the category pages (art, breadcrumbs, title, counters), then the reviewed picks.
	 * lift() moves the banner above the partner ad; the picks stay in `.hs-decks-class-header` next to the grid.
	 * The deck feed script finds the h1 and `.hs-decks-context` in `.hs-decks-top`, the picks in the header.
	 *
	 * @param array<string, mixed> $filters Normalized feed filters.
	 */
	public static function intro( array $filters ): void {
		$first = '' === self::$shown && 1 === ( $filters['page'] ?? 1 );
		$patch = $first ? self::patch() : '';
		echo '<section class="hs-decks-top td-container-wrap"><div class="hs-decks-head__banner">';
		self::art();
		echo '<div class="td-container hs-decks-head__in"><div class="hs-decks-head__text"><nav class="hs-decks-head__crumbs" aria-label="Вы здесь"><a href="' . esc_url( home_url( '/' ) ) . '">Главная</a>'
			. '<span class="hs-decks-head__sep" aria-hidden="true">›</span><span aria-current="page">Колоды</span></nav>';
		self::render_heading();
		echo '<p class="hs-decks-head__desc">Колоды игроков и стримеров, в том числе из турниров. Новые списки идут первыми, фильтры по режиму, классу, стилю и пыли.</p>';
		if ( $first ) {
			self::context( $filters, $patch );
		}
		echo '</div></div></div></section><div class="hs-decks-class-header hs-decks-head">';
		if ( $first && '' !== $patch && self::unfiltered( $filters ) ) {
			self::selection( $patch );
		}
		echo '</div>';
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
	 * Current patch from the editorial source; empty when it is missing or malformed.
	 */
	private static function patch(): string {
		try {
			$patch = apply_filters( 'hs_decks_current_patch', '' );
		} catch ( Throwable $error ) {
			$patch = '';
			do_action( 'hs_decks_picks_unavailable', get_class( $error ) );
		}
		return is_string( $patch ) && preg_match( '/^\d+(?:\.\d+){1,3}$/D', $patch ) ? $patch : '';
	}

	/**
	 * Banner counters: patch, mode and the newest result's publication date, never the page render time.
	 *
	 * @param array<string, mixed> $filters Feed filters.
	 * @param string               $patch   Current patch or empty.
	 */
	private static function context( array $filters, string $patch ): void {
		$updated = (int) ( $filters['updated'] ?? 0 );
		$mode    = (string) ( $filters['mode'] ?? '' );
		echo '<ul class="hs-decks-context hs-decks-head__stats">';
		if ( '' !== $patch ) {
			echo '<li>Патч <b>' . esc_html( $patch ) . '</b></li>';
		}
		echo '<li>' . esc_html( self::MODES[ $mode ] ?? ( '' === $mode ? 'Все режимы' : 'Выбранный режим' ) ) . '</li>';
		if ( $updated > 0 ) {
			echo '<li>Последняя колода <b><time data-feed-updated="' . (int) $updated . '" datetime="' . esc_attr( gmdate( 'c', $updated ) ) . '">' . esc_html( (string) wp_date( 'd.m.Y H:i T', $updated ) ) . '</time></b></li>';
		}
		echo '</ul>';
	}

	/**
	 * Verified selections come from one editorial source. A missing source leaves the filters available.
	 *
	 * @param string $patch Current patch.
	 */
	private static function selection( string $patch ): void {
		try {
			$rows = apply_filters( 'hs_decks_editorial_picks', array() );
			$html = is_array( $rows ) ? self::picks( $rows, $patch, time() ) : '';
			if ( '' !== $html ) {
				echo wp_kses_post( $html );
			}
		} catch ( Throwable $error ) {
			do_action( 'hs_decks_picks_unavailable', get_class( $error ) );
		}
	}

	/**
	 * Only default feed state is eligible.
	 *
	 * @param array<string, mixed> $filters Feed filters.
	 */
	private static function unfiltered( array $filters ): bool {
		unset( $filters['updated'], $filters['page'], $filters['tags_mode'] );
		if ( 'date' === ( $filters['sort'] ?? '' ) ) {
			unset( $filters['sort'] );
		}
		return array() === array_filter( $filters );
	}

	/**
	 * Resolve at most three reviewed, distinct archetypes with one bulk lookup.
	 *
	 * @param array<mixed> $rows Editorial picks with UTC Unix timestamps.
	 * @param string       $patch Current patch, independent of the picks.
	 * @param int          $now Current UTC timestamp.
	 */
	public static function picks( array $rows, string $patch, int $now ): string {
		$by_id = array();
		foreach ( array_slice( $rows, 0, 3 ) as $row ) {
			if ( is_array( $row ) && self::valid( $row, $patch, $now ) ) {
				$by_id[ $row['deck_id'] ] = $row;
			}
		}
		if ( array() === $by_id ) {
			return '';
		}
		$decks   = get_posts(
			array(
				'post_type'   => 'hs_deck',
				'post_status' => 'publish',
				'post__in'    => array_keys( $by_id ),
				'orderby'     => 'post__in',
				'numberposts' => 3,
			)
		);
		$items   = array();
		$bylines = array();
		foreach ( $decks as $deck ) {
			if ( ! isset( $by_id[ $deck->ID ] ) ) {
				continue;
			}
			$row   = $by_id[ $deck->ID ];
			$terms = get_the_terms( $deck, 'deck_archetype' );
			$key   = is_array( $terms ) ? ( $terms[0]->slug ?? '' ) : '';
			$url   = get_permalink( $deck );
			if ( '' === $key || isset( $items[ $key ] ) || ! $url || ! self::visible( $deck, $row ) ) {
				continue;
			}
			$by             = $row['author'] . ' · ' . wp_date( 'd.m.Y', $row['reviewed_at'] );
			$bylines[ $by ] = true;
			$items[ $key ]  = array(
				$by,
				'<li class="hs-decks-picks__item" data-expires="' . (int) $row['expires_at'] . '"><a class="hs-decks-picks__name" data-pick-id="' . (int) $deck->ID . '" data-patch="' . esc_attr( $patch ) . '" href="' . esc_url( $url ) . '">'
					. esc_html( get_the_title( $deck ) ) . '</a><span class="hs-decks-picks__mode">' . esc_html( self::MODES[ $row['format'] ] ) . '</span>'
					. '<p class="hs-decks-picks__why">' . self::why( $row['why'] ) . '</p>',
			);
		}
		if ( array() === $items ) {
			return '';
		}
		// One signature in the card head when every pick shares it, otherwise under each pick.
		$shared = 1 === count( $bylines );
		$html   = '';
		foreach ( $items as $item ) {
			$html .= $item[1] . ( $shared ? '' : '<span class="hs-decks-picks__by">' . esc_html( $item[0] ) . '</span>' ) . '</li>';
		}
		return '<section class="hs-decks-picks" aria-labelledby="hs-decks-picks-title"><div class="hs-decks-picks__head"><h2 class="hs-decks-picks__title" id="hs-decks-picks-title">Что взять в ладдер</h2>'
			. ( $shared ? '<span class="hs-decks-picks__by">' . esc_html( (string) array_key_first( $bylines ) ) . '</span>' : '' ) . '</div><ul class="hs-decks-picks__list">' . $html . '</ul></section>';
	}

	/**
	 * «Быстрый старт: 14 карт за одну ману.» gets a bold lead before the fact; other text stays as written.
	 *
	 * @param string $why Reviewed reason.
	 */
	private static function why( string $why ): string {
		if ( preg_match( '/^([^:]{3,24}):\s+(\S.*)$/u', $why, $parts ) ) {
			return '<b class="hs-decks-picks__hook">' . esc_html( $parts[1] ) . ':</b> ' . esc_html( $parts[2] );
		}
		return esc_html( $why );
	}

	/**
	 * Validate the review window, patch and required editorial fields.
	 *
	 * @param array<mixed> $row Selection.
	 * @param string       $patch Current patch.
	 * @param int          $now UTC timestamp.
	 */
	private static function valid( array $row, string $patch, int $now ): bool {
		return '' !== $patch && ( $row['patch'] ?? null ) === $patch
			&& is_int( $row['deck_id'] ?? null ) && $row['deck_id'] > 0
			&& is_int( $row['reviewed_at'] ?? null ) && $row['reviewed_at'] > 0 && $row['reviewed_at'] <= $now
			&& is_int( $row['expires_at'] ?? null ) && $row['expires_at'] > $now
			&& is_string( $row['format'] ?? null ) && isset( self::MODES[ $row['format'] ] )
			&& is_string( $row['why'] ?? null ) && '' !== trim( $row['why'] )
			&& is_string( $row['author'] ?? null ) && '' !== trim( $row['author'] );
	}

	/**
	 * Check whether the deck can appear in the recommended format.
	 *
	 * @param WP_Post             $deck Published list.
	 * @param array<string,mixed> $row Reviewed selection.
	 */
	private static function visible( WP_Post $deck, array $row ): bool {
		$code  = get_post_meta( $deck->ID, '_deck_code', true );
		$modes = get_the_terms( $deck, 'deck_mode' );
		return 'hs_deck' === $deck->post_type && 'publish' === $deck->post_status && '' === $deck->post_password
			&& is_array( $modes ) && in_array( $row['format'], array_column( $modes, 'slug' ), true )
			&& '1' !== get_post_meta( $deck->ID, '_hide_from_feed', true )
			&& '1' !== get_post_meta( $deck->ID, '_hs_deck_archived', true )
			&& is_string( $code ) && '' !== trim( $code )
			&& ( ! isset( $row['code_sha256'] ) || hash( 'sha256', $code ) === $row['code_sha256'] );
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
				. '<p>Винрейт относится к указанным играм. На малой выборке результат сильнее зависит от соперников и опыта игрока. Сравните число партий и загляните в <a href="' . esc_url( home_url( '/category/meta-game/' ) ) . '">разборы меты</a>.</p></section>';
		}
	}
}
