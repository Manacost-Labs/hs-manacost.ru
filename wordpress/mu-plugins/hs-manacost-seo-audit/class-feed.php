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
		echo '<style>.hs-decks-class-header{overflow-wrap:anywhere}.hs-decks-picks h2{font-size:1.25em;margin:12px 0 6px}.hs-decks-picks ul{margin:0;padding-inline-start:1.25em}.hs-decks-picks li{margin:0 0 6px;line-height:1.45}'
			. ':is(.hs-decks-class-header,.hs-decks-method,.hs-decks-class-nav) a{color:#075887;text-decoration:underline;text-underline-offset:3px}'
			. 'html[data-hs-theme="dark"] :is(.hs-decks-class-header,.hs-decks-method,.hs-decks-class-nav) a{color:#92d8ff}'
			. ':is(.hs-decks-class-header,.hs-decks-method,.hs-decks-class-nav) a:focus-visible{outline:2px solid currentColor;outline-offset:3px}</style>';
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
			echo '<h1 class="hs-decks-class-heading" style="margin:0;font-size:26px;line-height:1.25">' . esc_html( self::heading( $genitive ) ) . '</h1>';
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
	 * Title and the newest result's publication date, never the page render time.
	 *
	 * @param array<string, mixed> $filters Normalized feed filters.
	 */
	public static function intro( array $filters ): void {
		echo '<header class="hs-decks-class-header" style="margin:0 0 16px">';
		self::render_heading();
		if ( '' === self::$shown && 1 === ( $filters['page'] ?? 1 ) ) {
			self::selection( $filters );
		}
		echo '</header>';
	}

	/**
	 * Verified selections come from one editorial source. A missing source leaves the filters available.
	 *
	 * @param array<string, mixed> $filters Feed filters.
	 */
	private static function selection( array $filters ): void {
		$updated = (int) ( $filters['updated'] ?? 0 );
		$mode    = (string) ( $filters['mode'] ?? '' );
		try {
			$patch = apply_filters( 'hs_decks_current_patch', '' );
		} catch ( Throwable $error ) {
			$patch = '';
			do_action( 'hs_decks_picks_unavailable', get_class( $error ) );
		}
		$patch = is_string( $patch ) && preg_match( '/^\d+(?:\.\d+){1,3}$/D', $patch ) ? $patch : '';
		echo '<div class="hs-decks-context">';
		if ( '' !== $patch ) {
			echo 'Патч ' . esc_html( $patch ) . ' · ';
		}
		echo esc_html( self::MODES[ $mode ] ?? ( '' === $mode ? 'Все режимы' : 'Выбранный режим' ) );
		if ( $updated > 0 ) {
			echo ' · Последняя колода <time data-feed-updated="' . (int) $updated . '" datetime="' . esc_attr( gmdate( 'c', $updated ) ) . '">' . esc_html( (string) wp_date( 'd.m.Y H:i T', $updated ) ) . '</time>';
		}
		echo '</div>';
		if ( '' === $patch || ! self::unfiltered( $filters ) ) {
			return;
		}
		try {
			$rows = apply_filters( 'hs_decks_editorial_picks', array() );
			$html = is_array( $rows ) ? self::picks( $rows, $patch, time() ) : '';
			if ( '' !== $html ) {
				echo '<section class="hs-decks-picks"><h2>Что взять в ладдер</h2><ul>' . wp_kses_post( $html ) . '</ul></section>';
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
		$decks = get_posts(
			array(
				'post_type'   => 'hs_deck',
				'post_status' => 'publish',
				'post__in'    => array_keys( $by_id ),
				'orderby'     => 'post__in',
				'numberposts' => 3,
			)
		);
		$items = array();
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
			$items[ $key ] = '<li data-expires="' . (int) $row['expires_at'] . '"><a data-pick-id="' . (int) $deck->ID . '" data-patch="' . esc_attr( $patch ) . '" href="' . esc_url( $url ) . '">'
				. esc_html( get_the_title( $deck ) ) . '</a> · ' . esc_html( self::MODES[ $row['format'] ] ) . ' — ' . esc_html( $row['why'] )
				. ' <small>(' . esc_html( $row['author'] . ', ' . wp_date( 'd.m.Y', $row['reviewed_at'] ) ) . ')</small></li>';
		}
		return implode( '', $items );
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
