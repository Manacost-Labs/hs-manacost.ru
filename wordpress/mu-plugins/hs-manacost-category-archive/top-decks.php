<?php
/**
 * «Топ колоды» section: the /top-kolody/ hub and one page per class, plus 301s from the removed
 * «Рейтинг топ колод» pages.
 *
 * The pages keep their URLs and SEO settings. Their old editor content (news ticker, 2018 banner, repeated
 * heading and separator images) is replaced with the category page header (class art, crest, counters,
 * class strip) and the deck feed of the class; the hub gets a card per class.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Template switch, model and view of the «Топ колоды» pages.
 *
 * Kill switch without a deploy: `wp option update hs_top_decks_disabled 1` returns the editor content
 * (the rating redirects stay: those pages are gone).
 */
final class HS_Category_Archive_Top_Decks {

	public const DISABLE_OPTION = 'hs_top_decks_disabled';

	/** Page path of the hub. */
	public const HUB = 'top-kolody';

	public const STATS_TTL = 15 * MINUTE_IN_SECONDS;

	/** Decks listed on a class card of the hub. */
	public const CARD_DECKS = 3;

	/** Decks per page of the deck feed: three full rows of the full-width feed (the old pages showed 8). */
	public const PER_PAGE = 9;

	/**
	 * Class key => page path, deck feed class slug, guide rubric slug, name, genitive and the slug of the
	 * removed rating page (empty when there was none). In-game class order.
	 */
	public const CLASSES = array(
		'deathknight' => array( 'top-kolody-rycarya-smerti', 'death-knight', 'deathknight-hearthstone', 'Рыцарь смерти', 'Рыцаря смерти', '' ),
		'demonhunter' => array( 'top-kolody/top-kolody-oxotnik-na-demonov', 'oxotnik-na-demonov', 'oxotnik-na-demonov', 'Охотник на демонов', 'Охотника на демонов', '' ),
		'druid'       => array( 'top-kolody/top-koloda-druida', 'druid', 'druid-hearthstone', 'Друид', 'Друида', 'druida' ),
		'hunter'      => array( 'top-kolody/top-kolody-oxotnika', 'oxotnik', 'hunter-hearthstone', 'Охотник', 'Охотника', 'oxotnika' ),
		'mage'        => array( 'top-kolody/top-kolody-maga', 'mag', 'mage-hearthstone', 'Маг', 'Мага', 'maga' ),
		'paladin'     => array( 'top-kolody/top-kolody-paladina', 'paladin', 'paladin-hearthstone', 'Паладин', 'Паладина', 'paladina' ),
		'priest'      => array( 'top-kolody/top-kolody-zhreca', 'zhrec', 'zhrec', 'Жрец', 'Жреца', 'zhreca' ),
		'rogue'       => array( 'top-kolody/top-kolody-razbojnika', 'razbojnik', 'rogue-hearthstone', 'Разбойник', 'Разбойника', 'razbojnika' ),
		'shaman'      => array( 'top-kolody/top-kolody-shamana', 'shaman', 'shaman-hearthstone', 'Шаман', 'Шамана', 'shamana' ),
		'warlock'     => array( 'top-kolody/top-kolody-chernoknizhnika', 'chernoknizhnik', 'lock-hearthstone', 'Чернокнижник', 'Чернокнижника', 'chernoknizhnika' ),
		'warrior'     => array( 'top-kolody/top-kolody-voina', 'voin', 'warrior-hearthstone', 'Воин', 'Воина', 'voina' ),
	);

	private const UNIT = array( 'колода', 'колоды', 'колод' );

	/** Key of the every-class row of stats(). */
	public const ALL = 'all';

	/**
	 * Page model of the current request, built once in template_redirect.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $page = null;

	/** Hook registration (called by HS_Category_Archive::register()). */
	public static function register(): void {
		// Before redirect_canonical (10), which would guess a random post for the removed pages.
		add_action( 'template_redirect', array( self::class, 'redirect_rating' ), 1 );
		add_action( 'template_redirect', array( self::class, 'prepare' ) );
		// After tdc_template_include (99), like the category pages.
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
	}

	/**
	 * Where a «Рейтинг топ колод» URL now lives, or an empty string for any other path.
	 *
	 * @param string $path Request path.
	 */
	public static function rating_target( string $path ): string {
		$parts = array_values( array_filter( explode( '/', strtolower( $path ) ), static fn( string $part ): bool => '' !== $part ) );
		if ( array() === $parts || 'rejting-top-kolod' !== $parts[0] || count( $parts ) > 2 ) {
			return '';
		}
		if ( isset( $parts[1] ) ) {
			foreach ( self::CLASSES as $class ) {
				if ( '' !== $class[5] && $class[5] === $parts[1] ) {
					return '/hearthstone-top-decks/' . $class[1] . '/';
				}
			}
			if ( 'vse' !== $parts[1] && ! preg_match( '/^page$|^\d+$/', $parts[1] ) ) {
				return '';
			}
		}
		return '/hearthstone-top-decks/';
	}

	/** 301 from the removed rating pages to the matching «Топ колоды» page. */
	public static function redirect_rating(): void {
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- only compared with fixed paths.
		$target = self::rating_target( (string) wp_parse_url( $uri, PHP_URL_PATH ) );
		if ( '' !== $target && wp_safe_redirect( home_url( $target ), 301, 'HS Manacost' ) ) {
			exit;
		}
	}

	/**
	 * Class key of a page path, 'hub' for the hub, or an empty string.
	 *
	 * @param string $path Page path as get_page_uri() returns it.
	 */
	public static function key_for_path( string $path ): string {
		$path = trim( strtolower( $path ), '/' );
		if ( self::HUB === $path ) {
			return 'hub';
		}
		foreach ( self::CLASSES as $key => $class ) {
			if ( $class[0] === $path ) {
				return $key;
			}
		}
		return '';
	}

	/** Class key ('hub' for the hub) of the current request, or an empty string. */
	public static function key(): string {
		if ( ! is_page() || is_feed() || get_option( self::DISABLE_OPTION ) ) {
			return '';
		}
		$post = get_queried_object();
		return $post instanceof WP_Post ? self::key_for_path( (string) get_page_uri( $post ) ) : '';
	}

	/** Whether the current request is a «Топ колоды» page with the new layout. */
	public static function is_request(): bool {
		return '' !== self::key();
	}

	/** Build the page model. */
	public static function prepare(): void {
		$key = self::key();
		if ( '' === $key ) {
			return;
		}
		$stats      = self::stats();
		$base       = plugin_dir_url( __FILE__ );
		self::$page = self::model( $key, $stats, $base, time() );
	}

	/**
	 * Page model for a class key or 'hub'.
	 *
	 * @param string                              $key   Class key or 'hub'.
	 * @param array<string, array<string, mixed>> $stats Result of stats().
	 * @param string                              $base  Plugin URL.
	 * @param int                                 $now   Unix time.
	 * @return array<string, mixed>
	 */
	public static function model( string $key, array $stats, string $base, int $now ): array {
		$hub   = 'hub' === $key;
		$class = $hub ? null : self::CLASSES[ $key ];
		return array(
			'key'         => $key,
			'art'         => HS_Category_Archive::art( $hub ? 'top-decks' : 'decks-' . $key, $base ),
			'crumbs'      => self::crumbs( $key ),
			'crest'       => $hub ? '' : $base . 'crests/' . $key . '.webp',
			'crest_base'  => $base . 'crests/',
			'title'       => null === $class ? 'Топ колоды Hearthstone' : 'Топ колоды: ' . $class[3],
			'description' => null === $class
				? 'Лучшие колоды каждого класса: сборки из легенды, турниров и от стримеров с кодами для копирования, винрейтом и стоимостью в пыли. Выберите класс.'
				: 'Лучшие колоды ' . $class[4] . ' из легенды, турниров и от стримеров: коды для копирования, винрейт и стоимость в пыли. Список пополняется каждый день.',
			'stats'       => self::totals( $stats[ $hub ? self::ALL : $key ] ?? array() ) + array( 'unit' => self::UNIT ),
			'now'         => $now,
			'tabs'        => self::tabs( $key ),
			'tabs_label'  => 'Классы',
			'links'       => $hub ? array() : self::links( $key ),
			'cards'       => $hub ? self::cards( $stats, $base ) : array(),
			'shortcode'   => '[hs_decks' . ( null === $class ? '' : ' class="' . $class[1] . '"' ) . ' deck="' . self::PER_PAGE . '"]',
			'feed_title'  => null === $class ? 'Свежие колоды всех классов' : 'Колоды ' . $class[4],
		);
	}

	/**
	 * Header counters of one stats() row.
	 *
	 * @param array<string, mixed> $row Row of stats().
	 * @return array{total: int, recent: int, latest: int}
	 */
	public static function totals( array $row ): array {
		return array(
			'total'  => (int) ( $row['total'] ?? 0 ),
			'recent' => (int) ( $row['recent'] ?? 0 ),
			'latest' => (int) ( $row['latest'] ?? 0 ),
		);
	}

	/**
	 * Trail: home, the hub and, on a class page, the class.
	 *
	 * @param string $key Class key or 'hub'.
	 * @return list<array{label: string, url: string}>
	 */
	private static function crumbs( string $key ): array {
		$hub    = 'hub' === $key;
		$crumbs = array(
			array(
				'label' => 'Главная',
				'url'   => home_url( '/' ),
			),
			array(
				'label' => 'Топ колоды',
				'url'   => $hub ? '' : home_url( '/' . self::HUB . '/' ),
			),
		);
		if ( ! $hub ) {
			$crumbs[] = array(
				'label' => self::CLASSES[ $key ][3],
				'url'   => '',
			);
		}
		return $crumbs;
	}

	/**
	 * «Все классы» plus a crest per class page.
	 *
	 * @param string $current Class key or 'hub'.
	 * @return list<array{label: string, url: string, count: int|null, current: bool, crest: string}>
	 */
	public static function tabs( string $current ): array {
		$tabs = array(
			array(
				'label'   => 'Все классы',
				'url'     => home_url( '/' . self::HUB . '/' ),
				'count'   => null,
				'current' => 'hub' === $current,
				'crest'   => '',
			),
		);
		foreach ( self::CLASSES as $key => $class ) {
			$tabs[] = array(
				'label'   => $class[3],
				'url'     => home_url( '/' . $class[0] . '/' ),
				'count'   => null,
				'current' => $key === $current,
				'crest'   => $key,
			);
		}
		return $tabs;
	}

	/**
	 * Shortcuts of a class page: the class guides and the whole deck feed of the class.
	 *
	 * @param string $key Class key.
	 * @return list<array{0: string, 1: string, 2: string}>
	 */
	private static function links( string $key ): array {
		$class = self::CLASSES[ $key ];
		$links = array();
		$term  = get_term_by( 'slug', $class[2], 'category' );
		if ( $term instanceof WP_Term ) {
			$link = get_term_link( $term );
			if ( is_string( $link ) ) {
				$links[] = array( 'Гайды по классу ' . $class[3], 'Разборы архетипов, мулиганы и советы', (string) wp_parse_url( $link, PHP_URL_PATH ) );
			}
		}
		$links[] = array( 'Все колоды ' . $class[4], 'Лента со всеми фильтрами: режим, пыль, архетип', '/hearthstone-top-decks/?hs_class=' . rawurlencode( $class[1] ) );
		return $links;
	}

	/**
	 * Hub cards, one per class.
	 *
	 * @param array<string, array<string, mixed>> $stats Result of stats().
	 * @param string                              $base  Plugin URL.
	 * @return list<array<string, mixed>>
	 */
	public static function cards( array $stats, string $base ): array {
		$cards = array();
		foreach ( self::CLASSES as $key => $class ) {
			$row     = $stats[ $key ] ?? array();
			$cards[] = array(
				'key'    => $key,
				'name'   => $class[3],
				'gen'    => $class[4],
				'url'    => home_url( '/' . $class[0] . '/' ),
				'art'    => $base . 'art/card-' . $key . '.webp',
				'crest'  => $base . 'crests/' . $key . '.webp',
				'total'  => (int) ( $row['total'] ?? 0 ),
				'recent' => (int) ( $row['recent'] ?? 0 ),
				'decks'  => $row['decks'] ?? array(),
			);
		}
		return $cards;
	}

	/**
	 * Feed-visible decks per class and for every class (ALL): total, last 30 days, newest time and the newest
	 * decks. Cached briefly.
	 *
	 * @return array<string, array{total: int, recent: int, latest: int, decks: list<array{title: string, url: string, time: int}>}>
	 */
	public static function stats(): array {
		$cached = get_transient( 'hs_top_decks_stats' );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$stats = array();
		if ( post_type_exists( 'hs_deck' ) ) {
			// '' is every class: the hub counts what its «все классы» feed finds, decks of no class included.
			foreach ( array( self::ALL => array( '', '' ) ) + self::CLASSES as $key => $class ) {
				$all    = new WP_Query( self::deck_query( $class[1], self::CARD_DECKS ) );
				$recent = new WP_Query(
					self::deck_query( $class[1], 1 ) + array(
						'fields'     => 'ids',
						'date_query' => array( array( 'after' => '30 days ago' ) ),
					)
				);
				$decks  = array();
				foreach ( $all->posts as $deck ) {
					if ( $deck instanceof WP_Post ) {
						$decks[] = array(
							'title' => html_entity_decode( get_the_title( $deck ), ENT_QUOTES, 'UTF-8' ),
							'url'   => (string) get_permalink( $deck ),
							'time'  => (int) get_post_time( 'U', true, $deck ),
						);
					}
				}
				$stats[ $key ] = array(
					'total'  => (int) $all->found_posts,
					'recent' => (int) $recent->found_posts,
					'latest' => $decks[0]['time'] ?? 0,
					'decks'  => $decks,
				);
			}
		}
		set_transient( 'hs_top_decks_stats', $stats, self::STATS_TTL );
		return $stats;
	}

	/**
	 * Newest decks of a class that the deck feed shows (not hidden, not archived).
	 *
	 * @param string $class_slug Deck class slug; empty for every class.
	 * @param int    $limit      Decks to load.
	 * @return array<string, mixed>
	 */
	private static function deck_query( string $class_slug, int $limit ): array {
		return array(
			'post_type'              => 'hs_deck',
			'post_status'            => 'publish',
			'posts_per_page'         => $limit,
			'ignore_sticky_posts'    => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'orderby'                => 'date',
			'order'                  => 'DESC',
			// phpcs:disable WordPress.DB.SlowDBQuery -- same visibility rules as the deck feed, cached above.
			'tax_query'              => '' === $class_slug ? array() : array(
				array(
					'taxonomy' => 'deck_class',
					'field'    => 'slug',
					'terms'    => $class_slug,
				),
			),
			'meta_query'             => array(
				'relation' => 'AND',
				array(
					'relation' => 'OR',
					array(
						'key'     => '_hide_from_feed',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_hide_from_feed',
						'value'   => '1',
						'compare' => '!=',
					),
				),
				array(
					'relation' => 'OR',
					array(
						'key'     => '_hs_deck_archived',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_hs_deck_archived',
						'value'   => '1',
						'compare' => '!=',
					),
				),
			),
			// phpcs:enable WordPress.DB.SlowDBQuery
		);
	}

	/**
	 * Use the «Топ колоды» template on its pages.
	 *
	 * @param string $template Template chosen so far.
	 */
	public static function template( string $template ): string {
		return null !== self::$page && self::is_request() ? __DIR__ . '/top-decks-template.php' : $template;
	}

	/**
	 * Model built in prepare().
	 *
	 * @return array<string, mixed>
	 */
	public static function page(): array {
		return self::$page ?? array();
	}

	/**
	 * Hub grid: a card per class with art, counters, the newest decks and a link to the class page.
	 *
	 * @param list<array<string, mixed>> $cards Result of cards().
	 * @param int                        $now   Unix time.
	 */
	public static function grid( array $cards, int $now ): string {
		$html = '';
		foreach ( $cards as $card ) {
			$decks = '';
			foreach ( $card['decks'] as $deck ) {
				$decks .= '<li><a href="' . esc_url( $deck['url'] ) . '">' . esc_html( $deck['title'] ) . '</a>'
					. '<time datetime="' . esc_attr( gmdate( 'c', $deck['time'] ) ) . '">' . esc_html( HS_Category_Archive_View::date( $deck['time'], $now ) ) . '</time></li>';
			}
			$recent = $card['recent'] > 0
				? '<span class="hs-cat-tdk__new">+' . esc_html( number_format_i18n( $card['recent'] ) ) . ' за 30 дней</span>'
				: '';
			$html  .= '<li class="hs-cat-tdk__card hs-cat-tdk__card--' . esc_attr( $card['key'] ) . '">'
				. '<a class="hs-cat-tdk__top" href="' . esc_url( $card['url'] ) . '">'
				. '<img class="hs-cat-tdk__art" src="' . esc_url( $card['art'] ) . '" width="480" height="240" alt="" loading="lazy" decoding="async">'
				. '<span class="hs-cat-tdk__name"><img src="' . esc_url( $card['crest'] ) . '" width="40" height="40" alt="" loading="lazy" decoding="async">' . esc_html( $card['name'] ) . '</span></a>'
				. '<p class="hs-cat-tdk__meta"><span><b>' . esc_html( number_format_i18n( $card['total'] ) ) . '</b> ' . esc_html( HS_Category_Archive_View::plural( $card['total'], self::UNIT[0], self::UNIT[1], self::UNIT[2] ) ) . '</span>' . $recent . '</p>'
				. ( '' !== $decks ? '<ul class="hs-cat-tdk__decks" aria-label="' . esc_attr( 'Свежие колоды ' . $card['gen'] ) . '">' . $decks . '</ul>' : '' )
				. '<a class="hs-cat-tdk__go" href="' . esc_url( $card['url'] ) . '" aria-label="' . esc_attr( 'Все колоды ' . $card['gen'] ) . '">Все колоды<span aria-hidden="true">→</span></a>'
				. '</li>';
		}
		// Eleven classes leave the grid one short (4 × 3, 3 × 4, 2 × 6): the whole feed fills it.
		$html .= '<li class="hs-cat-tdk__card hs-cat-tdk__card--feed"><a class="hs-cat-tdk__all" href="' . esc_url( home_url( '/hearthstone-top-decks/' ) ) . '">'
			. '<b>Лента колод</b><span>Все классы и режимы, фильтры по пыли, архетипу и винрейту</span><span class="hs-cat-tdk__go">Открыть ленту<span aria-hidden="true">→</span></span></a></li>';
		return '<ul class="hs-cat-tdk">' . $html . '</ul>';
	}
}
