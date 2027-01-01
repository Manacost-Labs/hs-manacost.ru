<?php
/**
 * Hub pages built on a rubric: «VIP-раздел» (/viprazdel/) and «Вольный формат» (/volnyj/).
 *
 * The pages keep their URLs and SEO settings; their tagDiv layout is replaced with the category page
 * design plus filters by material type and class, a lead card and, for VIP, the Boosty subscription.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Template switch, filtered query and model of the hub pages.
 *
 * Kill switch without a deploy: `wp option update hs_category_hubs_disabled 1` returns the tagDiv layout.
 */
final class HS_Category_Archive_Hubs {

	/** Option that switches the hub pages back to their tagDiv layout. */
	public const DISABLE_OPTION = 'hs_category_hubs_disabled';

	/** Query argument of the filter tabs. */
	public const FILTER_ARG = 'f';

	public const COUNTS_TTL = 30 * MINUTE_IN_SECONDS;

	public const BOOSTY_URL = 'https://boosty.to/kolodahearthstone';

	/**
	 * Page slug => rubric slug, header copy, type filters (key => [label, rubric slugs]), shortcut links
	 * ([title, text, url]; shown on phones, where the sidebar drops below the list), whether the header
	 * offers the Boosty subscription and the sidebar block: «decks» of a deck feed mode or the «vip» offer.
	 */
	public const HUBS = array(
		'volnyj'    => array(
			'rubric'      => 'volnyj-rezhim',
			'art'         => 'wild',
			'title'       => 'Вольный формат',
			'description' => 'Мета-отчёты, гайды и подборки колод для Вольного формата Hearthstone. Выберите тип материала или класс — лента покажет только нужное.',
			'filters'     => array(
				'gaidy'   => array( 'Гайды', array( 'gajdy-hearthstone' ) ),
				'kolody'  => array( 'Подборки колод', array( 'top-decks-article' ) ),
				'meta'    => array( 'Мета-отчёты', array( 'meta-game' ) ),
				'novosti' => array( 'Новости и патчи', array( 'novosti', 'bluepost', 'new-dopolnenie' ) ),
			),
			'links'       => array(
				array( 'Колоды Вольного', 'Свежие списки с кодами для копирования', '/hearthstone-top-decks/?hs_mode=volnyj' ),
				array( 'Архетипы и винрейты', 'Статистика архетипов Вольного формата', '/archetypes/wild/' ),
			),
			'cta'         => false,
			'aside'       => 'decks',
			'deck_mode'   => 'volnyj',
		),
		'viprazdel' => array(
			'rubric'      => 'vip',
			'title'       => 'VIP-раздел',
			'description' => 'Мета-отчёты, большие гайды по колодам и статистика hearthpulse.net для подписчиков Manacost на Boosty.',
			'filters'     => array(
				'meta'  => array( 'Мета-отчёты', array( 'meta-game' ) ),
				'gaidy' => array( 'Гайды', array( 'gajdy-hearthstone' ) ),
				'polya' => array( 'Поля сражений', array( 'polya-srazhenij' ) ),
			),
			'links'       => array(),
			'cta'         => true,
			'aside'       => 'vip',
			'deck_mode'   => '',
		),
	);

	/**
	 * Page model of the current request, built once in template_redirect.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $page = null;

	/** Hook registration (called by HS_Category_Archive::register()). */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'prepare' ) );
		// After tdc_template_include (99), like the category pages.
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
	}

	/** Slug of the hub page of the current request, or an empty string. */
	public static function slug(): string {
		if ( ! is_page( array_keys( self::HUBS ) ) || is_feed() || get_option( self::DISABLE_OPTION ) ) {
			return '';
		}
		$post = get_queried_object();
		// Only the top-level pages: a child page that happens to share the slug keeps its own layout.
		return $post instanceof WP_Post && 0 === (int) $post->post_parent && isset( self::HUBS[ $post->post_name ] ) ? $post->post_name : '';
	}

	/** Whether the current request is a hub page with the new layout. */
	public static function is_request(): bool {
		return '' !== self::slug();
	}

	/** Whether the current hub URL duplicates another listing. */
	public static function is_variant(): bool {
		return self::is_duplicate( self::slug(), self::paged() );
	}

	/**
	 * Allowed filter value of a hub: a type filter key or a class key; anything else means «Все».
	 *
	 * @param string $slug Hub page slug.
	 * @param string $raw  Requested value.
	 */
	public static function filter( string $slug, string $raw ): string {
		if ( ! isset( self::HUBS[ $slug ] ) ) {
			return '';
		}
		if ( isset( self::HUBS[ $slug ]['filters'][ $raw ] ) || in_array( $raw, HS_Category_Archive_Data::CLASSES, true ) ) {
			return $raw;
		}
		return '';
	}

	/**
	 * Rubric slugs a filter narrows the hub to (children included by the query).
	 *
	 * @param string $slug   Hub page slug.
	 * @param string $filter Allowed filter value.
	 * @return string[]
	 */
	public static function filter_rubrics( string $slug, string $filter ): array {
		if ( '' === $filter ) {
			return array();
		}
		if ( isset( self::HUBS[ $slug ]['filters'][ $filter ] ) ) {
			return self::HUBS[ $slug ]['filters'][ $filter ][1];
		}
		$rubric = array_search( $filter, HS_Category_Archive_Data::CLASSES, true );
		return false === $rubric ? array() : array( (string) $rubric );
	}

	/**
	 * Number of hub posts per filter.
	 *
	 * @param array<int, string[]> $post_rubrics Post ID => rubric slugs of the post and their parents.
	 * @param string               $slug         Hub page slug.
	 * @return array<string, int> Filter value => posts; '' is the whole hub.
	 */
	public static function tally( array $post_rubrics, string $slug ): array {
		$keys   = array_merge( array_keys( self::HUBS[ $slug ]['filters'] ), array_values( HS_Category_Archive_Data::CLASSES ) );
		$counts = array( '' => count( $post_rubrics ) );
		foreach ( $keys as $key ) {
			$wanted         = self::filter_rubrics( $slug, $key );
			$counts[ $key ] = count( array_filter( $post_rubrics, static fn( array $rubrics ): bool => array() !== array_intersect( $wanted, $rubrics ) ) );
		}
		return $counts;
	}

	/**
	 * Filter tabs: «Все», type filters with posts, then class crests with at least two posts.
	 *
	 * @param string             $slug    Hub page slug.
	 * @param array<string, int> $counts  Result of tally().
	 * @param string             $current Current filter value.
	 * @param string             $url     First page URL of the hub.
	 * @return list<array{label: string, url: string, count: int|null, current: bool, crest: string}>
	 */
	public static function tabs( string $slug, array $counts, string $current, string $url ): array {
		$tabs = array(
			array(
				'label'   => 'Все',
				'url'     => $url,
				'count'   => $counts[''] ?? 0,
				'current' => '' === $current,
				'crest'   => '',
			),
		);
		foreach ( self::HUBS[ $slug ]['filters'] as $key => $filter ) {
			if ( ( $counts[ $key ] ?? 0 ) > 0 ) {
				$tabs[] = array(
					'label'   => $filter[0],
					'url'     => self::url( $url, $key ),
					'count'   => $counts[ $key ],
					'current' => $key === $current,
					'crest'   => '',
				);
			}
		}
		foreach ( HS_Category_Archive_Data::CLASSES as $class ) {
			if ( ( $counts[ $class ] ?? 0 ) >= 2 || $class === $current ) {
				$tabs[] = array(
					'label'   => self::class_label( $class ),
					'url'     => self::url( $url, $class ),
					'count'   => null,
					'current' => $class === $current,
					'crest'   => $class,
				);
			}
		}
		return $tabs;
	}

	/**
	 * Hub URL with a filter.
	 *
	 * @param string $url    First page URL of the hub.
	 * @param string $filter Filter value; empty for «Все».
	 */
	public static function url( string $url, string $filter ): string {
		return '' === $filter ? $url : $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . self::FILTER_ARG . '=' . rawurlencode( $filter );
	}

	/**
	 * Russian class name for a crest tab.
	 *
	 * @param string $key Class key.
	 */
	public static function class_label( string $key ): string {
		$labels = array(
			'deathknight' => 'Рыцарь смерти',
			'demonhunter' => 'Охотник на демонов',
			'druid'       => 'Друид',
			'hunter'      => 'Охотник',
			'mage'        => 'Маг',
			'paladin'     => 'Паладин',
			'priest'      => 'Жрец',
			'rogue'       => 'Разбойник',
			'shaman'      => 'Шаман',
			'warlock'     => 'Чернокнижник',
			'warrior'     => 'Воин',
		);
		return $labels[ $key ] ?? $key;
	}

	/** Build the page model, or answer 404 for a page past the end. */
	public static function prepare(): void {
		$slug = self::slug();
		if ( '' === $slug ) {
			return;
		}
		$term = get_term_by( 'slug', self::HUBS[ $slug ]['rubric'], 'category' );
		$post = get_queried_object();
		if ( ! $term instanceof WP_Term || ! $post instanceof WP_Post ) {
			return;
		}

		$filter = self::filter( $slug, self::raw_filter() );
		$paged  = self::paged();
		$query  = new WP_Query( self::query_args( $term, self::filter_rubrics( $slug, $filter ), $paged ) );
		if ( $paged > max( 1, (int) $query->max_num_pages ) ) {
			global $wp_query;
			$wp_query->set_404();
			status_header( 404 );
			nocache_headers();
			return;
		}

		if ( 'viprazdel' === $slug ) {
			HS_Category_Archive_Seo::vip_meta( $post, $paged, self::is_duplicate( $slug, $paged ) );
		}

		$base   = (string) get_permalink( $post );
		$url    = self::url( $base, $filter );
		$hub    = self::HUBS[ $slug ];
		$counts = self::counts( $term, $slug );
		$page   = HS_Category_Archive::model( $term, $query, $paged, $url );
		if ( isset( $hub['art'] ) ) {
			$page['art'] = HS_Category_Archive::art( $hub['art'], plugin_dir_url( __FILE__ ) );
		}
		if ( 'new' === $page['sort'] && 1 === $paged ) {
			// The view opens page 1 with a lead card and two smaller cards; give them sharper images.
			$sharp = count( $page['rows'] ) >= HS_Category_Archive_View::CARDS_MIN_ROWS ? 3 : 1;
			foreach ( array_slice( $query->posts, 0, $sharp ) as $i => $first ) {
				if ( $first instanceof WP_Post && isset( $page['rows'][ $i ] ) ) {
					$page['rows'][ $i ]['image'] = HS_Category_Archive_Data::image( $first, true );
				}
			}
		}
		if ( 'vip' === $hub['aside'] ) {
			// Everything here is VIP: the lock label would repeat on every row, so show «Новое» instead.
			foreach ( $page['rows'] as $i => $row ) {
				$page['rows'][ $i ]['vip'] = false;
				$page['rows'][ $i ]['new'] = $row['time'] > 0 && $page['now'] - $row['time'] < HS_Category_Archive_Data::NEW_SECONDS;
			}
		}
		self::$page = $page + array(
			'title'         => $hub['title'],
			'description'   => $hub['description'],
			'crumbs'        => array(
				array(
					'label' => 'Главная',
					'url'   => home_url( '/' ),
				),
				array(
					'label' => $hub['title'],
					'url'   => '',
				),
			),
			'crest'         => '',
			'tabs'          => self::tabs( $slug, $counts, $filter, $base ),
			'tabs_label'    => 'Фильтр материалов',
			'crest_label'   => 'Класс',
			'links'         => $hub['links'],
			'cta'           => $hub['cta'] ? self::cta() : array(),
			'lead'          => true,
			'sidebar'       => true,
			'aside'         => 'vip' === $hub['aside'] ? self::vip_offer( $slug, $counts ) : HS_Category_Archive_Hub_Decks::block( $hub['deck_mode'], $hub['links'] ),
			'theme_sidebar' => 'vip' !== $hub['aside'],
			'empty'         => '' === $filter ? 'В этом разделе пока нет материалов.' : 'По этому фильтру пока нет материалов.',
		);
	}

	/**
	 * Demotes tagDiv's <h1 class="td-logo"> wrapper to <div class="td-logo"> on hub pages
	 * so the hub heading remains the sole <h1> on /volnyj/ and /viprazdel/.
	 *
	 * @param string $html Rendered header markup.
	 */
	public static function demote_header_logo( string $html ): string {
		return preg_replace( '~<h1 class="td-logo">((?:(?!<h1\b).)*?)</h1>~s', '<div class="td-logo">$1</div>', $html ) ?? $html;
	}

	/**
	 * Use the hub template on hub pages.
	 *
	 * @param string $template Template chosen so far.
	 */
	public static function template( string $template ): string {
		return null !== self::$page && self::is_request() ? __DIR__ . '/hub-template.php' : $template;
	}

	/**
	 * Model built in prepare().
	 *
	 * @return array<string, mixed>
	 */
	public static function page(): array {
		return self::$page ?? array();
	}

	/** Drop cached filter counters when a post enters or leaves the published state. */
	public static function forget(): void {
		foreach ( self::HUBS as $slug => $hub ) {
			delete_transient( 'hs_cat_hub_' . $slug );
		}
	}

	/**
	 * «Что внутри VIP»: real counts of the VIP filters and the subscription button.
	 *
	 * @param string             $slug   Hub page slug.
	 * @param array<string, int> $counts Result of tally().
	 * @return array<string, mixed>
	 */
	public static function vip_offer( string $slug, array $counts ): array {
		$texts = array(
			'meta'  => array( 'мета-отчёт', 'мета-отчёта', 'мета-отчётов', 'Расклад сил и лучшие колоды недели' ),
			'gaidy' => array( 'гайд', 'гайда', 'гайдов', 'Большие разборы колод и архетипов' ),
			'polya' => array( 'материал', 'материала', 'материалов', 'По Полям сражений: стратегии и герои' ),
		);
		$items = array();
		foreach ( $texts as $key => $text ) {
			$n = (int) ( $counts[ $key ] ?? 0 );
			if ( $n > 0 && isset( self::HUBS[ $slug ]['filters'][ $key ] ) ) {
				$items[] = array(
					'n'     => $n,
					'label' => HS_Category_Archive_View::plural( $n, $text[0], $text[1], $text[2] ),
					'text'  => $text[3],
				);
			}
		}
		$items[] = array(
			'n'     => 0,
			'label' => 'Статистика hearthpulse.net',
			'text'  => 'Для подписчиков Manacost',
		);
		return array(
			'kind'  => 'vip',
			'items' => $items,
			'cta'   => self::cta(),
		);
	}

	/**
	 * Boosty subscription button of the VIP hub; the price comes from the site feed when it is loaded.
	 *
	 * @return array{url: string, label: string, note: string}
	 */
	private static function cta(): array {
		$price = (int) apply_filters( 'hs_vip_price_from', 0 );
		return array(
			'url'   => self::BOOSTY_URL,
			'label' => $price > 0 ? 'Подписаться — от ' . $price . ' ₽ в месяц' : 'Подписаться на Boosty',
			'note'  => 'через Boosty',
		);
	}

	/**
	 * Listing query: the hub rubric, optionally narrowed by a filter, newest or most viewed first.
	 *
	 * @param WP_Term  $term    Hub rubric.
	 * @param string[] $rubrics Rubric slugs of the filter.
	 * @param int      $paged   Page number.
	 * @return array<string, mixed>
	 */
	private static function query_args( WP_Term $term, array $rubrics, int $paged ): array {
		$tax = array(
			array(
				'taxonomy' => 'category',
				'field'    => 'term_id',
				'terms'    => array( $term->term_id ),
			),
		);
		if ( array() !== $rubrics ) {
			$tax[] = array(
				'taxonomy' => 'category',
				'field'    => 'slug',
				'terms'    => $rubrics,
			);
		}
		$args = array(
			'post_type'           => 'post',
			'post_status'         => 'publish',
			'posts_per_page'      => max( 1, (int) get_option( 'posts_per_page' ) ),
			'paged'               => $paged,
			'ignore_sticky_posts' => true,
			'tax_query'           => array( 'relation' => 'AND' ) + $tax, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- the hub is a rubric listing.
		);
		if ( HS_Category_Archive::POPULAR === HS_Category_Archive::sort() ) {
			$args['meta_key'] = HS_Category_Archive_Data::VIEWS_META; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- explicit opt-in sort, as on category pages.
			$args['orderby']  = array(
				'meta_value_num' => 'DESC',
				'date'           => 'DESC',
			);
		}
		return $args;
	}

	/**
	 * Filter counters of a hub, cached and dropped when any post changes its published state.
	 *
	 * @param WP_Term $term Hub rubric.
	 * @param string  $slug Hub page slug.
	 * @return array<string, int>
	 */
	private static function counts( WP_Term $term, string $slug ): array {
		$key    = 'hs_cat_hub_' . $slug;
		$cached = get_transient( $key );
		if ( is_array( $cached ) && isset( $cached[''] ) ) {
			return array_map( 'intval', $cached );
		}

		$ids = get_posts(
			array(
				'cat'              => $term->term_id,
				'post_type'        => 'post',
				'post_status'      => 'publish',
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);
		$ids = array_map( 'intval', $ids );
		// One query fills the term cache of every post; get_the_terms() then reads from it.
		update_object_term_cache( $ids, 'post' );
		$slugs        = array();
		$post_rubrics = array();
		foreach ( $ids as $id ) {
			$post_rubrics[ $id ] = array();
			$terms               = get_the_terms( $id, 'category' );
			foreach ( is_array( $terms ) ? $terms : array() as $node ) {
				if ( ! isset( $slugs[ $node->term_id ] ) ) {
					$slugs[ $node->term_id ] = array( $node->slug );
					foreach ( HS_Category_Archive_Data::ancestors( $node ) as $parent ) {
						$slugs[ $node->term_id ][] = $parent->slug;
					}
				}
				$post_rubrics[ $id ] = array_merge( $post_rubrics[ $id ], $slugs[ $node->term_id ] );
			}
		}
		$counts = self::tally( $post_rubrics, $slug );
		set_transient( $key, $counts, self::COUNTS_TTL );
		return $counts;
	}

	/** Requested filter value before validation. */
	private static function raw_filter(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only listing filter, validated against an allowlist.
		return isset( $_GET[ self::FILTER_ARG ] ) && is_string( $_GET[ self::FILTER_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::FILTER_ARG ] ) ) : '';
	}

	/** Page number from /page/N/. */
	private static function paged(): int {
		return max( 1, (int) get_query_var( 'paged' ) );
	}

	/**
	 * Only unfiltered VIP continuations have their own indexable URL.
	 *
	 * @param string $slug  Current hub slug, empty outside a hub.
	 * @param int    $paged Listing page number.
	 */
	private static function is_duplicate( string $slug, int $paged ): bool {
		if ( '' === $slug ) {
			return false;
		}
		if ( 'viprazdel' === $slug && $paged > 1 ) {
			$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			return '/viprazdel/page/' . $paged . '/' !== $uri;
		}
		return $paged > 1 || '' !== self::filter( $slug, self::raw_filter() ) || HS_Category_Archive::POPULAR === HS_Category_Archive::sort();
	}
}
