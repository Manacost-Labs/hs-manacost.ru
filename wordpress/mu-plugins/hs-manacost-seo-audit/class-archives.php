<?php
/**
 * Context for three historical Battlegrounds articles. Stored content and revisions stay intact.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** A deliberately closed list of archives, not an automatic rule for a whole category. */
final class HS_Manacost_SEO_Archives {

	private const STRATEGIES = '5-absolyutno-novyh-silnyh-strategij-polej-srazhenij';
	private const HEROES     = 'luchshie-i-xudshie-geroi-polej-srazhenij';
	private const PREVIEW    = '10-strategij-iz-rannego-dostupa-15-go-sezona-polej-srazhenij';
	private const MARKER     = '<aside class="hs-season-note"';

	/** Register only on the public HTML route. */
	public static function register(): void {
		add_filter( 'the_content', array( self::class, 'content' ), 35 );
		add_action( 'template_redirect', array( self::class, 'prepare' ), 99 );
	}

	/** Current public article, excluding previews and secondary representations. */
	private static function article(): ?WP_Post {
		if ( ! is_singular( 'post' ) || is_admin() || is_feed() || is_preview() || wp_doing_ajax()
			|| wp_is_json_request() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || defined( 'MANACOST_GUIDE_PDF_RENDERING' ) ) {
			return null;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password
			|| ! in_array( $post->post_name, array( self::STRATEGIES, self::HEROES, self::PREVIEW ), true ) ) {
			return null;
		}
		return apply_filters( 'hs_bg_archive_notice_enabled', true, $post->ID ) ? $post : null;
	}

	/** Newspaper templates vary by device and may use an H3 for the article title. */
	public static function prepare(): void {
		$post = self::article();
		if ( null === $post ) {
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
		$before = strpos( $html, self::MARKER );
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
		$post = self::article();
		if ( null === $post ) {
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
		if ( self::PREVIEW === $slug ) {
			return '<strong>Эти стратегии мы разобрали на примере партий раннего доступа.</strong> После запуска сезона проверьте, ' . $games . 'какие сборки доходят до финала</a> и ' . $heroes . 'как герои выступают в текущем патче</a>.';
		}
		return '<strong>Этот разбор относится к 14-му сезону.</strong> Чтобы выбрать стратегию сейчас, посмотрите ' . $games . 'сборки Полей сражений за последние дни</a> и ' . $heroes . 'актуальный рейтинг героев</a>.';
	}
}
