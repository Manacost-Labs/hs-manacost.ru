<?php
/**
 * Card library: title, description, canonical, robots, social tags, schema and sitemap.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meta for core, AIOSEO (staging) and IndexPilot (production), following HS_BG_Heroes_Seo.
 * Only the clean state of a page with real data is indexable, every page of a list included; filters
 * and other rank groups are followed but not indexed and point to the clean address.
 */
final class HS_Card_Library_Seo {

	public const SITEMAP_PATH = '/sitemap-library.xml';

	public const BRAND = ' | Манакост';

	/** Social tags whose content is replaced in the head of the page. */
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
		add_filter( 'aioseo_canonical_url', array( self::class, 'canonical' ), 20 );
		add_filter( 'aioseo_facebook_tags', array( self::class, 'social' ), 20 );
		add_filter( 'aioseo_twitter_tags', array( self::class, 'social' ), 20 );
		add_filter( 'wp_robots', array( self::class, 'robots' ), 1000 );
		add_filter( 'aioseo_robots_meta', array( self::class, 'aioseo_robots' ), 1000 );
		add_action( 'wp_head', array( self::class, 'head_start' ), PHP_INT_MIN + 1 );
		add_action( 'wp_head', array( self::class, 'head_finish' ), PHP_INT_MAX - 1 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'graph' ), 20, 2 );
		add_action( 'parse_request', array( HS_Card_Library_Sitemap::class, 'serve_sitemap' ), 10 );
		add_filter( 'robots_txt', array( HS_Card_Library_Sitemap::class, 'robots_txt' ), 10010, 2 );
	}

	/* ---------- Filters ---------- */

	/**
	 * Document title.
	 *
	 * @param mixed $title Title.
	 * @return mixed
	 */
	public static function title( $title ) {
		$meta = HS_Card_Library_Meta::current();
		return null === $meta ? $title : $meta['title'];
	}

	/**
	 * Escaped title for core.
	 *
	 * @param mixed $title Title.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		$meta = HS_Card_Library_Meta::current();
		return null === $meta ? $title : esc_html( $meta['title'] );
	}

	/**
	 * IndexPilot title.
	 *
	 * @param mixed $title   Title.
	 * @param mixed $context Unused.
	 * @return mixed
	 */
	public static function indexpilot( $title, $context = null ) {
		unset( $context );
		return self::title( $title );
	}

	/**
	 * Meta description.
	 *
	 * @param mixed $description Description.
	 * @return mixed
	 */
	public static function description( $description ) {
		$meta = HS_Card_Library_Meta::current();
		return null === $meta ? $description : $meta['description'];
	}

	/**
	 * IndexPilot description.
	 *
	 * @param mixed $description Description.
	 * @param mixed $context     Unused.
	 * @return mixed
	 */
	public static function indexpilot_description( $description, $context = null ) {
		unset( $context );
		return self::description( $description );
	}

	/**
	 * Canonical: the clean address, or the page of a list, on the primary host (the mirror filter maps .com later).
	 *
	 * @param mixed $url Canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		$meta = HS_Card_Library_Meta::current();
		return null === $meta ? $url : home_url( $meta['path'] );
	}

	/**
	 * IndexPilot canonical.
	 *
	 * @param mixed $canonical Canonical.
	 * @param mixed $context   Unused.
	 * @return mixed
	 */
	public static function indexpilot_canonical( $canonical, $context = null ) {
		unset( $context );
		return self::canonical( $canonical );
	}

	/**
	 * Open Graph and Twitter fields.
	 *
	 * @param mixed $tags Tags.
	 * @return mixed
	 */
	public static function social( $tags ) {
		$meta = HS_Card_Library_Meta::current();
		if ( null === $meta || ! is_array( $tags ) ) {
			return $tags;
		}
		foreach ( array( 'og:title', 'twitter:title' ) as $key ) {
			$tags[ $key ] = $meta['title'];
		}
		foreach ( array( 'og:description', 'twitter:description' ) as $key ) {
			$tags[ $key ] = $meta['description'];
		}
		list( $image, $width, $height, $alt ) = $meta['image'];
		$tags['og:url']                       = home_url( $meta['path'] );
		$tags['og:type']                      = 'website';
		$tags['og:image']                     = $image;
		$tags['og:image:secure_url']          = $image;
		$tags['og:image:width']               = (string) $width;
		$tags['og:image:height']              = (string) $height;
		$tags['og:image:alt']                 = $alt;
		$tags['twitter:image']                = $image;
		$tags['twitter:card']                 = 'summary_large_image';
		return $tags;
	}

	/** Buffer the head of the page. */
	public static function head_start(): void {
		if ( HS_Card_Library_Page::current() && ! self::$buffering ) {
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
		// Some head providers omit the description entirely. Preserve other metadata.
		$description = '<meta name="description" content="' . esc_attr( $tags['og:description'] ) . '">';
		$pattern     = '~<meta\s+[^>]*?\bname\s*=\s*["\']description["\'][^>]*>~i';
		$html        = (string) preg_replace_callback( $pattern, static fn(): string => $description, $html, 1, $matches );
		if ( ! $matches ) {
			$html .= $description . "\n";
		}
		$html = (string) preg_replace_callback(
			self::SOCIAL,
			static fn( array $tag ): string => isset( $tags[ strtolower( $tag[2] ) ] ) ? $tag[1] . esc_attr( (string) $tags[ strtolower( $tag[2] ) ] ) . $tag[3] : $tag[0],
			$html
		);
		if ( 0 === preg_match( '/<meta\s+property="og:url"/i', $html ) ) {
			$url   = '<meta property="og:url" content="' . esc_url( (string) $tags['og:url'] ) . '">' . "\n";
			$close = strpos( $html, '<!-- /IndexPilot' );
			$html  = false === $close ? $html . $url : substr( $html, 0, $close ) . $url . substr( $html, $close );
		}
		$added = '';
		foreach ( array( 'og:image', 'og:image:width', 'og:image:height', 'og:image:alt', 'twitter:image', 'twitter:card' ) as $key ) {
			$attribute = str_starts_with( $key, 'og:' ) ? 'property' : 'name';
			if ( ! preg_match( '/<meta\s+(?:property|name)="' . preg_quote( $key, '/' ) . '"/i', $html ) ) {
				$added .= '<meta ' . $attribute . '="' . $key . '" content="' . esc_attr( (string) $tags[ $key ] ) . '">' . "\n";
			}
		}
		$close = strpos( $html, '<!-- /IndexPilot' );
		return false === $close ? $html . $added : substr( $html, 0, $close ) . $added . substr( $html, $close );
	}

	/**
	 * Core robots: noindex, follow unless the clean state has data.
	 *
	 * @param mixed $robots Directives.
	 * @return mixed
	 */
	public static function robots( $robots ) {
		if ( ! HS_Card_Library_Page::current() || ! is_array( $robots ) || HS_Card_Library_Meta::indexable() ) {
			return $robots;
		}
		unset( $robots['index'], $robots['nofollow'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
		$robots['noindex'] = true;
		$robots['follow']  = true;
		return $robots;
	}

	/**
	 * Same rule for AIOSEO.
	 *
	 * @param mixed $meta Robots attributes.
	 * @return mixed
	 */
	public static function aioseo_robots( $meta ) {
		if ( ! HS_Card_Library_Page::current() || ! is_array( $meta ) || HS_Card_Library_Meta::indexable() ) {
			return $meta;
		}
		$meta['noindex']  = 'noindex';
		$meta['nofollow'] = '';
		return $meta;
	}

	/* ---------- Schema ---------- */

	/**
	 * Enrich IndexPilot's graph: canonical URL, breadcrumbs, image and the visible
	 * list (lists) or the card the page is about (card pages).
	 *
	 * @param mixed $graph   IndexPilot schema graph.
	 * @param mixed $context Unused.
	 */
	public static function graph( $graph, $context = null ): void {
		unset( $context );
		$route = HS_Card_Library_Page::route();
		if ( null === $route || ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$meta      = HS_Card_Library_Meta::shown( $route );
		$home      = home_url( '/' );
		$canonical = home_url( $meta['path'] );
		$crumb     = $canonical . '#breadcrumb';
		$image_id  = $canonical . '#primaryimage';
		$nodes     = (array) $graph->nodes();
		foreach ( $nodes as $node ) {
			if ( is_array( $node ) && ( $home . '#primaryimage' ) === (string) ( $node['@id'] ?? '' ) ) {
				$image_id = $home . '#primaryimage';
				break;
			}
		}
		$graph->add( self::breadcrumbs( $crumb ) );
		$graph->add(
			array(
				'@type'      => 'ImageObject',
				'@id'        => $image_id,
				'url'        => $meta['image'][0],
				'contentUrl' => $meta['image'][0],
				'width'      => $meta['image'][1],
				'height'     => $meta['image'][2],
				'caption'    => $meta['image'][3],
			)
		);
		$main = null;
		if ( HS_Card_Library_Page::is_clean() ) {
			$main = self::main_entity( $route, $canonical, $meta['image'][0], $meta['description'] );
			if ( null !== $main ) {
				$graph->add( $main );
			}
		}
		foreach ( $nodes as $node ) {
			if ( is_array( $node ) && in_array( $node['url'] ?? '', array( $canonical, $home ), true ) && str_ends_with( (string) ( $node['@id'] ?? '' ), '#webpage' ) ) {
				$node['url']                = $canonical;
				$node['name']               = preg_replace( '/ \| Манакост$/u', '', $meta['title'] );
				$node['description']        = $meta['description'];
				$node['breadcrumb']         = array( '@id' => $crumb );
				$node['primaryImageOfPage'] = array( '@id' => $image_id );
				// Neither the home page's date nor a snapshot import dates this library page.
				unset( $node['dateModified'] );
				if ( null !== $main ) {
					$node[ 'ItemList' === $main['@type'] ? 'mainEntity' : 'about' ] = array( '@id' => $main['@id'] );
					if ( 'ItemList' === $main['@type'] ) {
						$node['@type'] = array( 'WebPage', 'CollectionPage' );
					}
				}
				$graph->add( $node );
			}
		}
	}

	/**
	 * BreadcrumbList matching the visible breadcrumbs.
	 *
	 * @param string $id Node id.
	 * @return array<string, mixed>
	 */
	public static function breadcrumbs( string $id ): array {
		$items = array();
		foreach ( HS_Card_Library_Meta::trail() as $index => list( $name, $url ) ) {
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
	 * ItemList of the first cards on the shown page of a list, or the card a detail page is about.
	 *
	 * @param array<string, mixed> $route     Route.
	 * @param string               $canonical Canonical URL.
	 * @param string               $image Preview URL.
	 * @param string               $description Page description.
	 * @return array<string, mixed>|null
	 */
	private static function main_entity( array $route, string $canonical, string $image, string $description ): ?array {
		$view = (string) $route['view'];
		if ( 'card' === $view || 'bgcard' === $view ) {
			$card = 'card' === $view ? HS_Card_Library_Snapshot::card( (int) $route['dbf'] ) : HS_Card_Library_Meta::bg_card( $route );
			if ( null === $card ) {
				return null;
			}
			$thing   = array(
				'@type'       => 'Thing',
				'@id'         => $canonical . '#card',
				'name'        => (string) $card['name'],
				'url'         => $canonical,
				'image'       => $image,
				'description' => $description,
			);
			$english = HS_Card_Library_Meta::english_name( $card );
			return '' === $english ? $thing : $thing + array( 'alternateName' => $english );
		}
		$items = array();
		$first = ( HS_Card_Library_Page::list_page() - 1 ) * HS_Card_Library_Page::PER_PAGE;
		if ( 'list' === $view ) {
			$format = (string) $route['format'];
			$items  = HS_Card_Library_Render_List::found( $format, HS_Card_Library_Filters::selection( $route, array() ) );
			$items  = array_map( static fn( array $card ): array => array( (string) $card['name'], home_url( HS_Card_Library_Page::card_path( $card ) ) ), array_slice( $items, $first, 10 ) );
		} elseif ( 'kind' === $view ) {
			$kind      = HS_Card_Library_Data::BG_KINDS[ $route['kind'] ][0];
			$selection = HS_Card_Library_Filters::selection( $route, array() );
			$stats     = HS_Card_Library_Snapshot::bg_stats( $kind );
			$items     = HS_Card_Library_Filters::battlegrounds( HS_Card_Library_Snapshot::bg_cards( $kind ), $selection, null === $stats ? null : $stats['rows'] );
			$items     = array_map( static fn( array $card ): array => array( (string) $card['name'], home_url( HS_Card_Library_Page::bg_card_path( $card ) ) ), array_slice( $items, $first, 10 ) );
		} elseif ( 'bg' === $view ) {
			foreach ( HS_Card_Library_Data::BG_KINDS as $slug => $info ) {
				if ( array() !== HS_Card_Library_Snapshot::bg_cards( $info[0] ) ) {
					$items[] = array( $info[1], home_url( HS_Card_Library_Page::BG_PATH . $slug . '/' ) );
				}
			}
		}
		if ( array() === $items ) {
			return null;
		}
		$elements = array();
		foreach ( $items as $index => list( $name, $url ) ) {
			$elements[] = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'name'     => $name,
				'url'      => $url,
			);
		}
		return array(
			'@type'           => 'ItemList',
			'@id'             => $canonical . '#list',
			'numberOfItems'   => count( $elements ),
			'itemListElement' => $elements,
		);
	}
}
