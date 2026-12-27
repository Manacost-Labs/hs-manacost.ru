<?php
/**
 * Context and heading fixes for reviewed archives. Stored content and revisions stay intact.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** A deliberately closed list of archives, not an automatic rule for a whole category. */
final class HS_Manacost_SEO_Archives {

	private const STRATEGIES = '5-absolyutno-novyh-silnyh-strategij-polej-srazhenij';
	private const HEROES     = 'luchshie-i-xudshie-geroi-polej-srazhenij';
	private const PREVIEW    = '10-strategij-iz-rannego-dostupa-15-go-sezona-polej-srazhenij';
	private const EARLIER    = array(
		'3-novyx-strategij-na-polyax-srazhenij-v-patche-34-6',
		'elemental-cherez-pogloshhenie-char-absolyutno-novaya-strategiya-13-sezona-polej-srazhenij',
	);
	private const MARKER     = '<aside class="hs-season-note"';

	/** Only reviewed entries with a direct successor. Match ID, permalink and post type. */
	private const REPLACEMENTS = array(
		5493  => array( '/o-nas/kollektiv-sajta/', '/jobs/', 'page' ),
		29854 => array( '/reklama/', '/reklama-na-sajte/', 'page' ),
		9956  => array( '/dopolneniya-hearthstone/', '/expansions/', 'page' ),
		7091  => array( '/spisok-vsex-kart/', '/library/wild/', 'post' ),
	);

	/** Both desktop and mobile templates already supply the title for these articles. */
	private const EXTRA_HEADINGS = array(
		12336,
		17659,
		18174,
		40964,
		56337,
		57069,
		58918,
		65692,
		65916,
		66046,
		66834,
		79576,
		89595,
		122537,
		309802,
		311009,
		315284,
		316437,
		316460,
		319201,
		320424,
	);

	/** Register only on the public HTML route. */
	public static function register(): void {
		add_filter( 'the_content', array( self::class, 'content' ), 35 );
		add_filter( 'indexpilot_robots', array( self::class, 'page_robots' ), 32, 2 );
		add_action( 'template_redirect', array( self::class, 'redirect_page' ), 1 );
		add_action( 'template_redirect', array( self::class, 'prepare' ), 99 );
	}

	/**
	 * Shared decision for the request and IndexPilot's post and page sitemaps.
	 *
	 * @param int $id Post or page ID.
	 */
	private static function replacement( int $id ): string {
		if ( ! isset( self::REPLACEMENTS[ $id ] ) ) {
			return '';
		}
		$page                         = get_post( $id );
		list( $path, $target, $type ) = self::REPLACEMENTS[ $id ];
		return $page instanceof WP_Post && $type === $page->post_type && 'publish' === $page->post_status
			&& '' === $page->post_password && wp_parse_url( get_permalink( $page ), PHP_URL_PATH ) === $path ? $target : '';
	}

	/** Leave previews, forms and requests with custom parameters alone. */
	public static function redirect_page(): void {
		$id = get_queried_object_id();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Never redirect a form or a filtered view.
		if ( ! isset( self::REPLACEMENTS[ $id ] ) || null === self::article( self::REPLACEMENTS[ $id ][2] ) || ! empty( $_GET ) ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Compare against the exact allowlisted path only.
		$path = isset( $_SERVER['REQUEST_URI'] ) ? wp_parse_url( wp_unslash( $_SERVER['REQUEST_URI'] ), PHP_URL_PATH ) : '';
		if ( ! in_array( $method, array( 'get', 'head' ), true ) || ! is_string( $path )
			|| ! in_array( self::REPLACEMENTS[ $id ][0], array( $path, $path . '/' ), true ) ) {
			return;
		}
		$target = self::replacement( $id );
		if ( '' !== $target && wp_safe_redirect( home_url( $target ), 301, 'HS Manacost SEO' ) ) {
			exit;
		}
	}

	/**
	 * Omit retired URLs from the sitemap without changing other directives.
	 *
	 * @param mixed $robots  IndexPilot directives.
	 * @param mixed $context IndexPilot resolver context.
	 * @return mixed
	 */
	public static function page_robots( $robots, $context ) {
		$id      = (int) ( $context->object_id ?? 0 );
		$subtype = $context->subtype ?? '';
		if ( ! isset( self::REPLACEMENTS[ $id ] ) || 'post' !== ( $context->type ?? '' )
			|| self::REPLACEMENTS[ $id ][2] !== $subtype || ! is_array( $robots )
			|| in_array( 'noindex', $robots, true ) || '' === self::replacement( $id ) ) {
			return $robots;
		}
		$robots[] = 'noindex';
		return array_values( array_diff( $robots, array( 'index' ) ) );
	}

	/**
	 * Current public article, excluding previews and secondary representations.
	 *
	 * @param string $type Expected post type, including pages and decks.
	 */
	public static function article( string $type = 'post' ): ?WP_Post {
		if ( ! is_singular( $type ) || is_admin() || is_feed() || is_preview() || wp_doing_ajax()
			|| is_customize_preview() || wp_is_json_request() || ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			|| defined( 'MANACOST_GUIDE_PDF_RENDERING' ) ) {
			return null;
		}
		$post = get_queried_object();
		return $post instanceof WP_Post && 'publish' === $post->post_status && '' === $post->post_password ? $post : null;
	}

	/**
	 * Only these guides participate in the seasonal notice pilot.
	 *
	 * @param WP_Post $post Current public article.
	 */
	private static function has_notice( WP_Post $post ): bool {
		// The refreshed hero tier list still uses the March archive's URL.
		if ( 135059 === $post->ID ) {
			return false;
		}
		return in_array( $post->post_name, array( self::STRATEGIES, self::HEROES, self::PREVIEW, ...self::EARLIER ), true )
			&& apply_filters( 'hs_bg_archive_notice_enabled', true, $post->ID );
	}

	/** Newspaper templates vary by device and may use an H3 for the article title. */
	public static function prepare(): void {
		$post = self::article();
		if ( defined( HS_Manacost_Archive_Media::class . '::KARAZHAN_POST_ID' ) && HS_Manacost_Archive_Media::KARAZHAN_POST_ID === ( $post->ID ?? 0 ) ) {
			add_filter( 'pre_do_shortcode_tag', array( HS_Manacost_Archive_Media::class, 'karazhan_gallery' ), 20, 3 );
			add_action( 'wp_head', array( HS_Manacost_Archive_Media::class, 'karazhan_style' ) );
			ob_start( static fn( string $html ): string => self::ensure_title( $html, '<div class="td-post-content' ) );
			return;
		}
		if ( null === $post || ! self::has_notice( $post ) ) {
			return;
		}
		add_action( 'wp_head', array( self::class, 'style' ) );
		ob_start( array( self::class, 'title' ) );
	}

	/** Styles inherit the active theme's font, color and column width. */
	public static function style(): void {
		echo '<style>.hs-season-note{border-inline-start:4px solid #bc8126;background:rgba(188,129,38,.09);padding:12px 16px;margin-block:16px;line-height:1.55;overflow-wrap:anywhere}.hs-season-note a{color:#075887;text-decoration:underline;text-underline-offset:3px}html[data-hs-theme="dark"] .hs-season-note a{color:#92d8ff}.hs-season-note a:focus-visible{outline:2px solid currentColor;outline-offset:3px}</style>';
	}

	/**
	 * Preserve the theme's own H1 whenever present.
	 *
	 * @param string $html Rendered article page.
	 */
	public static function title( string $html ): string {
		return self::ensure_title( $html, self::MARKER );
	}

	/**
	 * Reuse the fallback template's linked title before considering an insertion.
	 *
	 * @param string $html   Rendered article page.
	 * @param string $marker Start of the relevant content.
	 */
	private static function ensure_title( string $html, string $marker ): string {
		$before = strpos( $html, $marker );
		if ( false === $before || preg_match( '/<h1\b/i', $html ) ) {
			return $html;
		}
		$promoted = preg_replace(
			'~(<header class="td-post-title">\s*(?:<!--[^>]*-->\s*)?)<h([23])( class="entry-title[^"]*">.*?)</h\2>~s',
			'$1<h1$3</h1>',
			$html,
			1,
			$count
		);
		if ( 1 === $count && null !== $promoted ) {
			return $promoted;
		}
		$post = get_queried_object();
		return $post instanceof WP_Post && '' !== $post->post_title
			? substr_replace( $html, '<h1 class="entry-title">' . esc_html( $post->post_title ) . '</h1>', $before, 0 )
			: $html;
	}

	/**
	 * Filter after the paragraph-based advertising slots. No new paragraphs or shortcodes.
	 *
	 * @param mixed $content Article body.
	 * @return mixed
	 */
	public static function content( $content ) {
		if ( ! is_string( $content ) || '' === $content || ! is_main_query() || ! in_the_loop()
			|| get_the_ID() !== get_queried_object_id() || doing_filter( 'get_the_excerpt' ) || str_contains( $content, 'hs-season-note' ) ) {
			return $content;
		}
		if ( in_array( get_queried_object_id(), array( 9536, 9868 ), true ) && null !== self::article( 'page' ) ) {
			return self::walkthroughs( $content, get_queried_object_id() );
		}
		$post = self::article();
		if ( null === $post ) {
			return $content;
		}
		if ( 319755 === $post->ID ) {
			return strtr(
				$content,
				array(
					'Жлезенорожденную с передовой' => 'Железнорожденную с передовой',
					'Квест Жрец держится полагается на двух существ' => 'Квест Жрец полагается на двух существ',
				)
			);
		}
		if ( 317560 === $post->ID ) {
			return str_replace(
				'Выход дополнения состоится <span style="text-decoration: underline;"><strong>20 октября</strong>',
				'Дата выхода дополнения — <span style="text-decoration: underline;"><strong>20 октября 2026 года</strong>',
				$content
			);
		}
		if ( defined( HS_Manacost_Archive_Media::class . '::KARAZHAN_POST_ID' ) && HS_Manacost_Archive_Media::KARAZHAN_POST_ID === $post->ID ) {
			return HS_Manacost_Archive_Media::karazhan_links( self::legacy_headings( $content ) );
		}
		if ( in_array( $post->ID, self::EXTRA_HEADINGS, true ) ) {
			return self::legacy_headings( $content );
		}
		if ( ! self::has_notice( $post ) ) {
			return $content;
		}
		if ( self::STRATEGIES === $post->post_name && preg_match( '/<h1\b/i', $content ) ) {
			$content = self::headings( $content );
		}
		$notice = self::MARKER . ' aria-label="Актуальные данные" data-post-id="' . (int) $post->ID . '">'
			. self::message( $post->post_name ) . '</aside>';
		return substr_replace( $content, $notice, self::position( $content ), 0 );
	}

	/**
	 * Retain the two adventure pages. Replace only the obsolete category notices.
	 *
	 * @param string $content Page body.
	 * @param int    $id      Page ID.
	 */
	private static function walkthroughs( string $content, int $id ): string {
		$category = 9536 === $id ? 'chernay-gora' : 'naxx';
		$pattern  = '~<h2\b[^>]*>\s*(?:<span\b[^>]*>)?\s*<a\b[^>]*href="https?://hs-manacost\.(?:ru|com)/category/adventure/'
			. $category . '/"[^>]*>(?:<span\b[^>]*>)?Прохождение[^<]*(?:</span>)?</a>\s*(?:</span>)?\s*</h2>~u';
		if ( ! preg_match( $pattern, $content, $notice ) ) {
			return $content;
		}
		$guides = 9536 === $id ? array(
			'gruve-vse-o-pervom-kvartale-chernoj-gory' => 'Глубины Черной горы',
			'rabuin-geroik-2'                          => 'Огненные Недра',
			'rabuin-proxozhdenie'                      => 'Пик Черной горы',
			'rabuin-proxozhdenie-4'                    => 'Логово Крыла Тьмы',
			'rabuin-5'                                 => 'Тайная лаборатория',
		) : array( 'polnyj-gajd-po-hearthstone-glava-9-chast-1-naksramas' => 'Прохождение всех пяти кварталов Наксрамаса' );
		$links  = '';
		foreach ( $guides as $slug => $title ) {
			$links .= '<li><a href="' . esc_url( home_url( '/' . $slug . '/' ) ) . '">' . esc_html( $title ) . '</a></li>';
		}
		$list = 9536 === $id ? '<h2>Прохождение Черной горы по кварталам</h2><ol>' . $links . '</ol>' : '<ul>' . $links . '</ul>';
		return str_replace( $notice[0], $list, $content );
	}

	/**
	 * Avoid inserting into a caption, a locked fragment, or between the lead and its ad.
	 *
	 * @param string $html Rendered article body.
	 */
	private static function position( string $html ): int {
		$end = class_exists( 'HS_Ad_Slots_Places' ) ? HS_Ad_Slots_Places::first_paragraph_end( $html ) : null;
		if ( null === $end || preg_match( '~<(?:h[1-3]|table)\b|svl-wrapper|indexpilot-locked~i', substr( $html, 0, $end ) ) ) {
			return 0;
		}
		if ( preg_match( '~\G\s*<aside class="[^"]*hs-ad--article_lead[^"]*"[^>]*>.*?</aside>~s', $html, $ad, 0, $end ) ) {
			$end += strlen( $ad[0] );
		}
		return $end;
	}

	/**
	 * Keep text sections at H2 and preserve empty or image-only wrappers as divs.
	 *
	 * @param string $html Reviewed legacy article body.
	 */
	private static function legacy_headings( string $html ): string {
		if ( false === stripos( $html, '<h1' ) ) {
			return $html;
		}
		$parts = wp_html_split( $html );
		$start = null;
		foreach ( $parts as $index => $tag ) {
			if ( preg_match( '~^<h1(?:\s|>)~i', $tag ) ) {
				$start = $index;
			} elseif ( null !== $start && preg_match( '~^</h1\s*>$~i', $tag ) ) {
				$inside          = implode( '', array_slice( $parts, $start + 1, $index - $start - 1 ) );
				$name            = '' === trim( wp_strip_all_tags( $inside ) ) ? 'div' : 'h2';
				$parts[ $start ] = substr_replace( $parts[ $start ], $name, 1, 2 );
				$parts[ $index ] = '</' . $name . '>';
				$start           = null;
			}
		}
		return implode( '', $parts );
	}

	/**
	 * Change only heading tag names, retaining attributes, inline content and anchor targets.
	 *
	 * @param string $html August strategies.
	 */
	private static function headings( string $html ): string {
		$parts = wp_html_split( $html );
		foreach ( $parts as $index => $tag ) {
			if ( preg_match( '~^<(/?)h([12])\b~i', $tag, $match ) ) {
				$parts[ $index ] = substr_replace( $tag, (string) ( (int) $match[2] + 1 ), 2 + strlen( $match[1] ), 1 );
			}
		}
		return implode( '', $parts );
	}

	/**
	 * Build the seasonal context and direct links for this article.
	 *
	 * @param string $slug Reviewed archive slug.
	 */
	private static function message( string $slug ): string {
		$games  = '<a data-tool="games" href="' . esc_url( home_url( '/battleground/games/' ) ) . '">';
		$heroes = '<a data-tool="heroes" href="' . esc_url( home_url( '/battleground/heroes/' ) ) . '">';
		if ( self::HEROES === $slug ) {
			return '<strong>Здесь сохранён рейтинг героев за март 2026 года.</strong> Перед выбором героя сверьтесь с ' . $heroes . 'текущим тир-листом</a>. Посмотреть, чем заканчиваются партии, можно в ' . $games . 'примерах финальных столов</a>.';
		}
		$builds = '<a data-tool="strategies" href="' . esc_url( home_url( '/battleground/strategies/' ) ) . '">';
		if ( in_array( $slug, self::EARLIER, true ) ) {
			return '<strong>Архивный разбор.</strong> Смотрите ' . $builds . 'сборки текущего сезона</a> и ' . $games . 'примеры финальных столов</a>.';
		}
		if ( self::PREVIEW === $slug ) {
			return '<strong>Эти стратегии мы разобрали на примере партий раннего доступа.</strong> Сравните их с ' . $builds . 'тир-листом сборок Полей сражений</a>, посмотрите ' . $games . 'финальные столы</a> и ' . $heroes . 'рейтинг героев</a>.';
		}
		return '<strong>Этот разбор относится к 14-му сезону.</strong> Сравните ' . $builds . 'актуальные сборки Полей сражений</a> по среднему месту и числу партий. Посмотрите ' . $games . 'примеры финальных столов</a> и ' . $heroes . 'рейтинг героев</a>.';
	}
}
