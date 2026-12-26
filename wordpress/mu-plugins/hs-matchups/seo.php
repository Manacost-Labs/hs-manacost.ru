<?php
/**
 * Matchups: title, description, canonical, robots, social tags and schema.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Metadata for core, AIOSEO and IndexPilot. */
final class HS_Matchups_Seo {
	private const SITEMAP_PATH = '/sitemap-matchups.xml';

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
		add_filter( 'indexpilot_title', array( self::class, 'title' ), 20 );
		add_filter( 'indexpilot_description', array( self::class, 'description' ), 20 );
		add_filter( 'indexpilot_canonical', array( self::class, 'canonical' ), 20 );
		add_filter( 'indexpilot_own_url', array( self::class, 'canonical' ), 20 );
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
		add_action( 'parse_request', array( self::class, 'serve_sitemap' ), 10 );
		// After AIOSEO rebuilds robots.txt at 10000.
		add_filter( 'robots_txt', array( self::class, 'robots_txt' ), 10010, 2 );
	}

	/** Only populated default views belong in the public primary sitemap. */
	public static function sitemap_xml(): string {
		if ( self::hidden() || HS_Matchups_Page::disabled() || HS_Archetypes_Page::disabled() || 'hs-manacost.ru' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
			return '';
		}
		if ( class_exists( 'Manacost_Domain_Mirror' ) && ( Manacost_Domain_Mirror::is_mirror() || Manacost_Domain_Mirror::is_direct_host() ) ) {
			return '';
		}
		$entries = '';
		foreach ( array( 'standard', 'wild' ) as $format ) {
			$view = HS_Matchups_Data::view( $format, HS_Matchups_Page::selection( $format, array() ) );
			if ( $view ) {
				$entries .= '<url><loc>' . esc_url( home_url( HS_Matchups_Page::path( $format ) ) ) . '</loc><lastmod>' . gmdate( 'c', $view['fetched'] ) . "</lastmod></url>\n";
			}
		}
		return $entries ? '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n" . $entries . "</urlset>\n" : '';
	}

	/** Follow the domain mirror redirect and leave unavailable sitemaps to WordPress. */
	public static function serve_sitemap(): void {
		if ( self::SITEMAP_PATH !== HS_Matchups_Page::request_path() ) {
			return;
		}
		$xml = self::sitemap_xml();
		if ( '' === $xml ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo $xml; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Only escaped canonical URLs and ISO dates in the XML.
		exit;
	}

	/**
	 * Advertise the sitemap only when it has entries.
	 *
	 * @param mixed $output    Robots.txt content.
	 * @param mixed $is_public Search visibility.
	 */
	public static function robots_txt( $output, $is_public ): string {
		$output = is_string( $output ) ? $output : '';
		if ( ! $is_public || '' === self::sitemap_xml() ) {
			return $output;
		}
		$line = 'Sitemap: ' . home_url( self::SITEMAP_PATH );
		return str_contains( $output, $line ) ? $output : rtrim( $output ) . "\n" . $line . "\n";
	}

	/** The primary host owns both formats, including on the mirror. */
	public static function url(): string {
		return 'https://hs-manacost.ru' . HS_Matchups_Page::path( HS_Matchups_Page::format() );
	}

	/**
	 * Visible breadcrumbs use local links. Schema always identifies the primary host.
	 *
	 * @param string $format Format.
	 * @return list<array{0:string,1:string}>
	 */
	public static function trail( string $format ): array {
		$trail = array(
			array( 'Главная', '/' ),
			array( 'Колоды', '/hearthstone-top-decks/' ),
			array( 'Матчапы', HS_Matchups_Page::BASE ),
		);
		if ( 'wild' === $format ) {
			$trail[] = array( 'Вольный формат', HS_Matchups_Page::path( $format ) );
		}
		return $trail;
	}

	/** Document title. */
	public static function page_title(): string {
		return 'wild' === HS_Matchups_Page::format()
			? 'Матчапы Вольного формата Hearthstone | Манакост'
			: 'Матчапы Hearthstone — винрейты колод Стандарта | Манакост';
	}

	/** Search description. */
	public static function page_description(): string {
		$format = 'wild' === HS_Matchups_Page::format() ? 'Вольного формата' : 'Стандарта';
		return 'Матчапы архетипов ' . $format . ' в Hearthstone. Сравните винрейты колод против каждого соперника и оцените популярность архетипов на выбранном ранге.';
	}

	/** Only populated, unfiltered routes may be indexed. */
	public static function indexable(): bool {
		return ! empty( HS_Matchups_Page::view() ) && empty( $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence of query arguments only.
	}

	/**
	 * Share image: the list banner.
	 *
	 * @return array{url: string, width: int, height: int}|null
	 */
	private static function image(): ?array {
		$key = 'wild' === HS_Matchups_Page::format() ? 'elise' : 'brann';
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
		return HS_Matchups_Page::current() ? self::page_title() : $title;
	}

	/**
	 * Escaped title for core's title tag.
	 *
	 * @param mixed $title Title.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		return HS_Matchups_Page::current() ? esc_html( self::page_title() ) : $title;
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
		if ( ! HS_Matchups_Page::current() || self::indexable() || self::hidden() ) {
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
		return HS_Matchups_Page::current() ? self::page_description() : $description;
	}

	/**
	 * Canonical: filtered lists point to the plain list.
	 *
	 * @param mixed $url Canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		return HS_Matchups_Page::current() ? self::url() : $url;
	}

	/**
	 * Open Graph and Twitter fields.
	 *
	 * @param mixed $tags Social tags.
	 * @return mixed
	 */
	public static function social( $tags ) {
		if ( ! HS_Matchups_Page::current() || ! is_array( $tags ) ) {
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
			$tags['og:image:alt']        = 'Матчапы Hearthstone';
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
		if ( ! HS_Matchups_Page::current() || ! is_array( $robots ) || self::indexable() || self::hidden() ) {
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
		if ( ! HS_Matchups_Page::current() || ! is_array( $meta ) || self::indexable() || self::hidden() ) {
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
		if ( HS_Matchups_Page::current() && ! self::$buffering ) {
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
		if ( ! HS_Matchups_Page::current() || ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$home      = home_url( '/' );
		$canonical = self::url();
		$crumb     = $canonical . '#breadcrumb';
		$view      = HS_Matchups_Page::view();
		$format    = HS_Matchups_Page::format();
		$trail     = self::trail( $format );
		foreach ( $trail as $i => $entry ) {
			$trail[ $i ][1] = 'https://hs-manacost.ru' . $entry[1];
		}
		$graph->add( HS_Archetypes_Seo::breadcrumbs( $crumb, $trail ) );
		$items = array();
		foreach ( array_slice( $view['items'] ?? array(), 0, 10 ) as $row ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => count( $items ) + 1,
				'name'     => $row['name'],
				'url'      => 'https://hs-manacost.ru' . HS_Archetypes_Page::detail_path( $format, $row['slug'] ),
			);
		}
		foreach ( (array) $graph->nodes() as $node ) {
			if ( ! is_array( $node ) || ! in_array( $node['url'] ?? '', array( $canonical, $home ), true ) || ! str_ends_with( (string) ( $node['@id'] ?? '' ), '#webpage' ) ) {
				continue;
			}
			$node['@type']      = 'CollectionPage';
			$node['url']        = $canonical;
			$node['name']       = self::page_title();
			$node['breadcrumb'] = array( '@id' => $crumb );
			if ( $items ) {
				$node['dateModified'] = gmdate( 'c', $view['fetched'] );
				$node['mainEntity']   = array(
					'@type'           => 'ItemList',
					'itemListElement' => $items,
				);
			}
			$graph->add( $node );
		}
	}
}
