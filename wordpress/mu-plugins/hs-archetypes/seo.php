<?php
/**
 * Archetypes: title, description, canonical, robots, social tags, schema and sitemap.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meta of the pages for core, AIOSEO (staging) and IndexPilot (production), following HS_BG_Heroes_Seo.
 * Lists without filters and archetype pages with a fair sample are indexable; filtered lists point to the
 * plain list and are followed only.
 */
final class HS_Archetypes_Seo extends HS_Archetypes_Seo_Sitemap {

	private const BRAND = ' | Манакост';

	/** Social tags whose content is replaced in the head of the pages. */
	private const SOCIAL = '/(<meta\s+(?:property|name)="(og:title|og:description|og:url|og:image|og:image:secure_url|og:image:width|og:image:height|og:image:alt|twitter:title|twitter:description|twitter:image|twitter:card)"\s+content=")[^"]*(")/i';

	/**
	 * Whether head_start() opened a buffer.
	 *
	 * @var bool
	 */
	private static $buffering = false;

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'pre_get_document_title', array( self::class, 'document_title' ), 1000 );
		add_filter( 'aioseo_title', array( self::class, 'title' ), 1000 );
		add_filter( 'aioseo_description', array( self::class, 'description' ), 1000 );
		add_filter( 'indexpilot_title', array( self::class, 'indexpilot' ), 20, 2 );
		add_filter( 'indexpilot_description', array( self::class, 'indexpilot_description' ), 20, 2 );
		add_filter( 'indexpilot_canonical', array( self::class, 'indexpilot_canonical' ), 20, 2 );
		add_filter( 'indexpilot_own_url', array( self::class, 'indexpilot_canonical' ), 20, 2 );
		add_filter( 'indexpilot_robots', array( self::class, 'indexpilot_robots' ), 20, 2 );
		// Before the mirror filter (1000), which maps the mirror host back to the primary one.
		add_filter( 'aioseo_canonical_url', array( self::class, 'canonical' ), 20 );
		add_filter( 'aioseo_facebook_tags', array( self::class, 'social' ), 20 );
		add_filter( 'aioseo_twitter_tags', array( self::class, 'social' ), 20 );
		// After IndexPilot (999), which replaces the whole directive set.
		add_filter( 'wp_robots', array( self::class, 'robots' ), 1000 );
		add_filter( 'aioseo_robots_meta', array( self::class, 'aioseo_robots' ), 1000 );
		// IndexPilot resolves a virtual page as the home page and has no filter for its social tags.
		add_action( 'wp_head', array( self::class, 'head_start' ), PHP_INT_MIN + 1 );
		add_action( 'wp_head', array( self::class, 'head_finish' ), PHP_INT_MAX - 1 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'graph' ), 20, 2 );
		// After Manacost_Domain_Mirror::redirect_mirror_sitemaps (-1000).
		add_action( 'parse_request', array( self::class, 'serve_sitemap' ), 10 );
		// After AIOSEO (10000), which rebuilds robots.txt.
		add_filter( 'robots_txt', array( self::class, 'robots_txt' ), 10010, 2 );
	}

	// --- Page model -----------------------------------------------------------------

	/**
	 * Archetype of the current page, or null on a list.
	 *
	 * @return array<string, mixed>|null
	 */
	private static function item(): ?array {
		return HS_Archetypes_Page::is_detail() ? HS_Archetypes_Data::item( HS_Archetypes_Page::format(), HS_Archetypes_Page::slug() ) : null;
	}

	/** Canonical URL of the current page. */
	public static function url(): string {
		$item = self::item();
		return null === $item
			? HS_Archetypes_Page::list_url( HS_Archetypes_Page::format() )
			: HS_Archetypes_Page::detail_url( HS_Archetypes_Page::format(), (string) $item['slug'] );
	}

	/**
	 * Breadcrumbs shown in the masthead and described in the schema.
	 *
	 * @param string                    $format Public format value.
	 * @param array<string, mixed>|null $item   Archetype of an archetype page.
	 * @return list<array{0: string, 1: string}>
	 */
	public static function trail( string $format, ?array $item = null ): array {
		$trail = array(
			array( 'Главная', home_url( '/' ) ),
			array( 'Колоды', home_url( '/hearthstone-top-decks/' ) ),
			array( 'Архетипы', HS_Archetypes_Page::list_url( 'standard' ) ),
		);
		if ( 'wild' === $format ) {
			$trail[] = array( 'Вольный формат', HS_Archetypes_Page::list_url( 'wild' ) );
		}
		if ( null !== $item ) {
			$trail[] = array( (string) $item['name'], HS_Archetypes_Page::detail_url( $format, (string) $item['slug'] ) );
		}
		return $trail;
	}

	/** Title of the current page without escaping. */
	public static function page_title(): string {
		$item   = self::item();
		$format = HS_Archetypes_Page::format();
		if ( null !== $item ) {
			$name     = $item['name'] . ( 'wild' === $format ? ' (Вольный)' : '' );
			$sections = HS_Archetypes_Page::sections();
			$topics   = array_filter(
				array(
					isset( $sections['decks'] ) ? ( 1 === $sections['decks'] ? 'колода' : 'колоды' ) : '',
					null !== $item['wr'] ? 'винрейт' : '',
					isset( $sections['mulligan'] ) ? 'муллиган' : '',
				)
			);
			if ( ! $topics ) {
				$topics[] = 'статистика игр';
			}
			$title = self::with_topics( $name . ' — ', array_values( $topics ), self::BRAND, 65 );
			return mb_strlen( $title ) > 65 ? $name . self::BRAND : $title;
		}
		return ( 'wild' === $format ? 'Архетипы Вольного формата Hearthstone: винрейт' : 'Архетипы Hearthstone: винрейт и популярность колод' ) . self::BRAND;
	}

	/**
	 * Drop whole trailing topics to fit a snippet, keeping the archetype name intact.
	 *
	 * @param string   $lead   Required facts or page name.
	 * @param string[] $topics Available subjects in priority order.
	 * @param string   $end    Punctuation or brand.
	 * @param int      $limit  Target length.
	 */
	private static function with_topics( string $lead, array $topics, string $end, int $limit ): string {
		while ( isset( $topics[1] ) ) {
			$last = array_pop( $topics );
			$text = $lead . implode( ', ', $topics ) . ' и ' . $last . $end;
			if ( mb_strlen( $text ) <= $limit ) {
				return $text;
			}
		}
		return $lead . implode( '', $topics ) . $end;
	}

	/** Description of the current page, 70–170 characters, from the data. */
	public static function page_description(): string {
		$item   = self::item();
		$format = HS_Archetypes_Page::format();
		if ( null !== $item ) {
			$games    = (int) $item['games'];
			$text     = $item['name'] . ( 'wild' === $format ? ' в Вольном формате' : ' в Стандарте' ) . ' Hearthstone. В выборке '
				. HS_Archetypes_Render::number( $games ) . ' ' . HS_Archetypes_Render::plural( $games, 'игра', 'игры', 'игр' );
			$text    .= null !== $item['wr'] ? ', винрейт ' . HS_Archetypes_Render::pct( $item['wr'] ) : '';
			$sections = HS_Archetypes_Page::sections();
			$topics   = array_intersect_key(
				array(
					'decks'    => 1 === ( $sections['decks'] ?? 0 ) ? 'колода с кодом' : 'колоды с кодами',
					'mulligan' => 'муллиган',
					'matchups' => 'матчапы',
					'ranks'    => 'статистика по рангам',
					'history'  => 'динамика по дням',
				),
				$sections
			);
			if ( ! $topics ) {
				return $text . ( null !== $item['pop'] ? ', популярность ' . HS_Archetypes_Render::pct( $item['pop'] ) : '' ) . '.';
			}
			$topics    = array_values( $topics );
			$topics[0] = mb_strtoupper( mb_substr( $topics[0], 0, 1 ) ) . mb_substr( $topics[0], 1 );
			$summary   = self::with_topics( $text . '. ', $topics, '.', 170 );
			return mb_strlen( $summary ) > 170 ? $text . '.' : $summary;
		}
		$count = count( HS_Archetypes_Data::items( $format ) );
		$lead  = $count > 0 ? $count . ' ' . HS_Archetypes_Render::plural( $count, 'архетип', 'архетипа', 'архетипов' ) : 'Архетипы';
		return $lead . ( 'wild' === $format ? ' Вольного формата' : ' Стандарта' ) . ' Hearthstone. Винрейт, популярность и число игр по рангам и периодам. Поиск по названию и фильтр по классу.';
	}

	/** Whether the current page may be indexed. */
	public static function indexable(): bool {
		$item = self::item();
		if ( null !== $item ) {
			return ! isset( $_GET['builds'] ) && ! isset( $_GET['site_decks'] ) && HS_Archetypes_Data::indexable( $item ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- pagination is read-only.
		}
		return HS_Archetypes_Page::is_list() && HS_Archetypes_Page::is_default() && array() !== HS_Archetypes_Data::items( HS_Archetypes_Page::format() );
	}

	/** Update time of the data shown. */
	private static function modified(): int {
		return HS_Archetypes_Data::modified( HS_Archetypes_Page::format(), HS_Archetypes_Page::slug() );
	}

	/**
	 * Share image: the list banner.
	 *
	 * @return array{url: string, width: int, height: int}|null
	 */
	private static function image(): ?array {
		$key = 'wild' === HS_Archetypes_Page::format() ? 'elise' : 'brann';
		if ( ! class_exists( 'HS_Category_Archive' ) ) {
			return null;
		}
		return array(
			'url'    => HS_Archetypes_Render::category_base() . 'art/' . $key . '-1400.webp',
			'width'  => (int) HS_Category_Archive::ARTS[ $key ][0],
			'height' => (int) HS_Category_Archive::ARTS[ $key ][1],
		);
	}

	// --- Filters --------------------------------------------------------------------

	/**
	 * Document title.
	 *
	 * @param mixed $title Title.
	 * @return mixed
	 */
	public static function title( $title ) {
		return HS_Archetypes_Page::current() ? self::page_title() : $title;
	}

	/**
	 * Escaped title for core's title tag.
	 *
	 * @param mixed $title Title.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		return HS_Archetypes_Page::current() ? esc_html( self::page_title() ) : $title;
	}

	/**
	 * IndexPilot title.
	 *
	 * @param mixed $title   Resolved title.
	 * @param mixed $context Page context (unused).
	 * @return mixed
	 */
	public static function indexpilot( $title, $context = null ) {
		unset( $context );
		return self::title( $title );
	}

	/**
	 * IndexPilot description.
	 *
	 * @param mixed $description Resolved description.
	 * @param mixed $context     Page context (unused).
	 * @return mixed
	 */
	public static function indexpilot_description( $description, $context = null ) {
		unset( $context );
		return self::description( $description );
	}

	/**
	 * IndexPilot canonical.
	 *
	 * @param mixed $canonical Resolved canonical.
	 * @param mixed $context   Page context (unused).
	 * @return mixed
	 */
	public static function indexpilot_canonical( $canonical, $context = null ) {
		unset( $context );
		return self::canonical( $canonical );
	}

	/**
	 * IndexPilot robots: a list of directive words (array( 'index', 'follow', … )).
	 *
	 * @param mixed $robots  Resolved robots.
	 * @param mixed $context Page context (unused).
	 * @return mixed
	 */
	public static function indexpilot_robots( $robots, $context = null ) {
		unset( $context );
		if ( ! HS_Archetypes_Page::current() || self::indexable() || self::hidden() ) {
			return $robots;
		}
		return is_array( $robots ) ? array( 'noindex', 'follow' ) : $robots;
	}

	/**
	 * Description.
	 *
	 * @param mixed $description Description.
	 * @return mixed
	 */
	public static function description( $description ) {
		return HS_Archetypes_Page::current() ? self::page_description() : $description;
	}

	/**
	 * Canonical: filtered lists point to the plain list.
	 *
	 * @param mixed $url Canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		return HS_Archetypes_Page::current() ? self::url() : $url;
	}

	/**
	 * Open Graph and Twitter fields.
	 *
	 * @param mixed $tags Social tags.
	 * @return mixed
	 */
	public static function social( $tags ) {
		if ( ! HS_Archetypes_Page::current() || ! is_array( $tags ) ) {
			return $tags;
		}
		$title = self::page_title();
		foreach ( array( 'og:title', 'twitter:title' ) as $key ) {
			$tags[ $key ] = $title;
		}
		foreach ( array( 'og:description', 'twitter:description' ) as $key ) {
			$tags[ $key ] = self::page_description();
		}
		$tags['og:url']  = self::url();
		$tags['og:type'] = 'website';
		$image           = self::image();
		if ( null !== $image ) {
			$tags['og:image']            = $image['url'];
			$tags['og:image:secure_url'] = $image['url'];
			$tags['og:image:width']      = (string) $image['width'];
			$tags['og:image:height']     = (string) $image['height'];
			$tags['og:image:alt']        = 'Архетипы Hearthstone';
			$tags['twitter:image']       = $image['url'];
			$tags['twitter:card']        = 'summary_large_image';
		}
		return $tags;
	}

	/**
	 * Core robots.
	 *
	 * @param mixed $robots Directives.
	 * @return mixed
	 */
	public static function robots( $robots ) {
		if ( ! HS_Archetypes_Page::current() || ! is_array( $robots ) || self::indexable() || self::hidden() ) {
			return $robots;
		}
		unset( $robots['index'], $robots['nofollow'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
		$robots['noindex'] = true;
		$robots['follow']  = true;
		return $robots;
	}

	/**
	 * Same rule for All in One SEO.
	 *
	 * @param mixed $meta AIOSEO robots attributes.
	 * @return mixed
	 */
	public static function aioseo_robots( $meta ) {
		if ( ! HS_Archetypes_Page::current() || ! is_array( $meta ) || self::indexable() || self::hidden() ) {
			return $meta;
		}
		$meta['noindex']  = 'noindex';
		$meta['nofollow'] = '';
		return $meta;
	}

	/**
	 * A site hidden from search engines (staging) keeps its own noindex, nofollow everywhere.
	 *
	 * @return bool
	 */
	public static function hidden(): bool {
		return '0' === (string) get_option( 'blog_public', '1' );
	}

	// --- Head -------------------------------------------------------------------------

	/** Buffer the head of the page. */
	public static function head_start(): void {
		if ( HS_Archetypes_Page::current() && ! self::$buffering ) {
			self::$buffering = ob_start();
		}
	}

	/** Print the buffered head with the page's social fields. */
	public static function head_finish(): void {
		if ( ! self::$buffering ) {
			return;
		}
		self::$buffering = false;
		$html            = ob_get_clean();
		echo self::social_head( false === $html ? '' : $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head printed by WordPress and plugins; only attribute values are replaced, escaped.
	}

	/**
	 * Head markup with the page's Open Graph and Twitter values.
	 *
	 * @param string $html Head markup.
	 */
	public static function social_head( string $html ): string {
		$tags = self::social( array() );
		if ( ! is_array( $tags ) || ! isset( $tags['og:title'] ) ) {
			return $html;
		}
		$html = (string) preg_replace_callback(
			self::SOCIAL,
			static fn( array $tag ): string => isset( $tags[ strtolower( $tag[2] ) ] ) ? $tag[1] . esc_attr( (string) $tags[ strtolower( $tag[2] ) ] ) . $tag[3] : $tag[0],
			$html
		);
		if ( ! isset( $tags['og:image'] ) || 1 === preg_match( '/<meta\s+property="og:image"/i', $html ) ) {
			return $html;
		}
		$added = '';
		foreach ( array( 'og:image', 'og:image:width', 'og:image:height', 'og:image:alt' ) as $key ) {
			$added .= '<meta property="' . $key . '" content="' . esc_attr( (string) $tags[ $key ] ) . '">' . "\n";
		}
		$added .= '<meta name="twitter:image" content="' . esc_attr( (string) $tags['twitter:image'] ) . '">' . "\n";
		$close  = strpos( $html, '<!-- /IndexPilot' );
		return false === $close ? $html . $added : substr( $html, 0, $close ) . $added . substr( $html, $close );
	}

	/**
	 * Schema graph for IndexPilot: breadcrumbs, the web page with its update time and either the list of
	 * archetypes or the archetype it is about.
	 *
	 * @param mixed $graph   IndexPilot schema graph.
	 * @param mixed $context Page context (unused).
	 */
	public static function graph( $graph, $context = null ): void {
		unset( $context );
		if ( ! HS_Archetypes_Page::current() || ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$home      = home_url( '/' );
		$canonical = self::url();
		$crumb     = $canonical . '#breadcrumb';
		$item      = self::item();
		$format    = HS_Archetypes_Page::format();
		$graph->add( self::breadcrumbs( $crumb, self::trail( $format, $item ) ) );
		// The top-10 list describes the default table only: a filtered view shows other rows.
		$main = null === $item ? ( HS_Archetypes_Page::is_default() ? self::item_list( $canonical . '#archetypes', $format ) : null ) : self::about( $item );
		if ( null !== $main && null === $item ) {
			$graph->add( $main );
		}
		foreach ( (array) $graph->nodes() as $node ) {
			if ( is_array( $node ) && in_array( $node['url'] ?? '', array( $canonical, $home ), true ) && str_ends_with( (string) ( $node['@id'] ?? '' ), '#webpage' ) ) {
				$node['@type']       = null === $item ? 'CollectionPage' : 'WebPage';
				$node['url']         = $canonical;
				$node['name']        = self::page_title();
				$node['description'] = self::page_description();
				$node['breadcrumb']  = array( '@id' => $crumb );
				if ( self::modified() > 0 ) {
					$node['dateModified'] = gmdate( 'c', self::modified() );
				}
				if ( null !== $item ) {
					$node['about'] = $main;
				} elseif ( null !== $main ) {
					$node['mainEntity'] = array( '@id' => $canonical . '#archetypes' );
				}
				$graph->add( $node );
			}
		}
	}

	/**
	 * BreadcrumbList matching the visible breadcrumbs.
	 *
	 * @param string                            $id    Node id.
	 * @param list<array{0: string, 1: string}> $trail Breadcrumbs.
	 * @return array<string, mixed>
	 */
	public static function breadcrumbs( string $id, array $trail ): array {
		$items = array();
		foreach ( $trail as $index => list( $name, $url ) ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'name'     => $name,
				'item'     => $url,
			);
		}
		return array(
			'@type'           => 'BreadcrumbList',
			'@id'             => $id,
			'itemListElement' => $items,
		);
	}

	/**
	 * ItemList of the most popular archetypes, in the order of the visible table.
	 *
	 * @param string $id     Node id.
	 * @param string $format Public format value.
	 * @return array<string, mixed>|null
	 */
	public static function item_list( string $id, string $format ): ?array {
		$rows = HS_Archetypes_Data::listing_rows( $format, HS_Archetypes_Data::DEFAULT_RANK, HS_Archetypes_Data::DEFAULT_PERIOD );
		$top  = array_slice( HS_Archetypes_Data::sort( $rows, 'popularity' ), 0, 10 );
		if ( array() === $top ) {
			return null;
		}
		$items = array();
		foreach ( $top as $index => $row ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'name'     => (string) $row['name'],
				'url'      => HS_Archetypes_Page::detail_url( $format, (string) $row['slug'] ),
			);
		}
		return array(
			'@type'           => 'ItemList',
			'@id'             => $id,
			'name'            => 'Популярные архетипы ' . ( 'wild' === $format ? 'Вольного формата' : 'Стандарта' ),
			'itemListOrder'   => 'https://schema.org/ItemListOrderDescending',
			'numberOfItems'   => count( $items ),
			'itemListElement' => $items,
		);
	}

	/**
	 * What an archetype page is about.
	 *
	 * @param array<string, mixed> $item Archetype.
	 * @return array<string, mixed>
	 */
	private static function about( array $item ): array {
		return array(
			'@type' => 'Thing',
			'name'  => (string) $item['name'],
		);
	}
}
