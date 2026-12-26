<?php
/**
 * Arena card tier list: title, description, canonical, robots, social tags and schema.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meta of the pages for core, AIOSEO and IndexPilot. Each page with cards is indexable with its own
 * title and description; filtered or re-sorted states and an empty snapshot are followed only, with
 * the canonical of the plain page.
 */
final class HS_Arena_Card_Tiers_Seo {

	/** Social tags whose content is replaced in the head of the page (IndexPilot resolves it as the home page). */
	private const SOCIAL = '/(<meta\s+(?:property|name)="(og:title|og:description|og:url|og:image|og:image:secure_url|og:image:width|og:image:height|og:image:alt|twitter:title|twitter:description|twitter:image|twitter:card)"\s+content=")[^"]*(")/i';

	/** Link preview picture: the Arena heading art cropped to 1.91:1 as JPEG. */
	private const SHARE = array( 'share.jpg', 838, 439 );

	/** Cards listed in the schema ItemList: the first screen of the default order. */
	private const LISTED = 20;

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
		add_filter( 'indexpilot_title', array( self::class, 'indexpilot_title' ), 20, 2 );
		add_filter( 'indexpilot_description', array( self::class, 'indexpilot_description' ), 20, 2 );
		add_filter( 'indexpilot_canonical', array( self::class, 'indexpilot_canonical' ), 20, 2 );
		add_filter( 'indexpilot_own_url', array( self::class, 'indexpilot_canonical' ), 20, 2 );
		// Before the mirror filter (1000), which maps the mirror host back to the primary one.
		add_filter( 'aioseo_canonical_url', array( self::class, 'canonical' ), 20 );
		add_filter( 'aioseo_facebook_tags', array( self::class, 'social' ), 20 );
		add_filter( 'aioseo_twitter_tags', array( self::class, 'social' ), 20 );
		// After IndexPilot (999), which replaces the whole directive set.
		add_filter( 'wp_robots', array( self::class, 'robots' ), 1000 );
		add_filter( 'aioseo_robots_meta', array( self::class, 'aioseo_robots' ), 1000 );
		add_action( 'wp_head', array( self::class, 'head_start' ), PHP_INT_MIN + 1 );
		add_action( 'wp_head', array( self::class, 'head_finish' ), PHP_INT_MAX - 1 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'schema_graph' ), 20, 2 );
		HS_Arena_Card_Tiers_Sitemap::register();
	}

	/**
	 * Title of a page with the brand.
	 *
	 * @param string $page 'all' or a class slug.
	 */
	public static function page_title( string $page ): string {
		if ( 'all' === $page ) {
			return 'Тир-лист карт Арены Hearthstone: лучшие карты | Манакост';
		}
		if ( 'neutral' === $page ) {
			return 'Тир-лист нейтральных карт Арены Hearthstone | Манакост';
		}
		return 'Тир-лист карт ' . HS_Arena_Card_Tiers_Data::GENITIVE[ $page ] . ' на Арене | Манакост';
	}

	/**
	 * Description of a page, within IndexPilot's 156 characters.
	 *
	 * @param string $page 'all' or a class slug.
	 */
	public static function page_description( string $page ): string {
		if ( 'all' === $page ) {
			return 'Лучшие карты Арены Hearthstone: тиры S и A, винрейт колоды и частота выбора. Тир-листы каждого класса, фильтры по мане, редкости и типу.';
		}
		if ( 'neutral' === $page ) {
			return 'Нейтральные карты Арены Hearthstone по тирам от S до F: винрейт колоды и при розыгрыше, частота выбора и предложения. Фильтры и сортировка.';
		}
		return 'Карты ' . HS_Arena_Card_Tiers_Data::GENITIVE[ $page ] . ' и нейтральные для драфта Арены Hearthstone: тир от S до F, винрейт колоды, частота выбора. Фильтры по мане и редкости.';
	}

	/** Buffer the head of the page. */
	public static function head_start(): void {
		if ( HS_Arena_Card_Tiers_Page::current() && ! self::$buffering ) {
			self::$buffering = ob_start();
		}
	}

	/** Print the buffered head with this page's social fields. */
	public static function head_finish(): void {
		if ( ! self::$buffering ) {
			return;
		}
		self::$buffering = false;
		$html            = ob_get_clean();
		echo self::complete_head( self::social_head( false === $html ? '' : $html ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head printed by WordPress and plugins; only attribute values are replaced, escaped.
	}

	/**
	 * Head markup with the tags no SEO plugin printed. IndexPilot (production) prints them all;
	 * AIOSEO (staging) treats a virtual page as nothing it knows and prints only the canonical, so
	 * the description, the robots rule of a filtered state and the social text are added here.
	 *
	 * @param string $html Head markup.
	 */
	public static function complete_head( string $html ): string {
		$page = HS_Arena_Card_Tiers_Page::key();
		if ( '' === $page ) {
			return $html;
		}
		if ( ! self::indexable() ) {
			$html = (string) preg_replace( '/<meta\s+name=(["\'])robots\1[^>]*>\s*/i', '', $html );
		}
		$tags  = (array) self::social( array() );
		$wants = array(
			'name="description"'         => array( 'description', self::page_description( $page ) ),
			'name="robots"'              => self::indexable() ? null : array( 'robots', 'noindex, follow' ),
			'property="og:title"'        => array( 'og:title', $tags['og:title'] ),
			'property="og:description"'  => array( 'og:description', $tags['og:description'] ),
			'property="og:url"'          => array( 'og:url', $tags['og:url'] ),
			'property="og:type"'         => array( 'og:type', $tags['og:type'] ),
			'name="twitter:title"'       => array( 'twitter:title', $tags['twitter:title'] ),
			'name="twitter:description"' => array( 'twitter:description', $tags['twitter:description'] ),
		);
		$added = '';
		foreach ( $wants as $attribute => $tag ) {
			if ( null === $tag || false !== stripos( $html, $attribute ) || false !== stripos( $html, str_replace( '"', "'", $attribute ) ) ) {
				continue;
			}
			$kind   = str_starts_with( $attribute, 'property=' ) ? 'property' : 'name';
			$added .= '<meta ' . $kind . '="' . esc_attr( $tag[0] ) . '" content="' . esc_attr( (string) $tag[1] ) . '">' . "\n";
		}
		if ( '' === $added ) {
			return $html;
		}
		$close = strpos( $html, '<!-- /IndexPilot' );
		return false === $close ? $html . $added : substr( $html, 0, $close ) . $added . substr( $html, $close );
	}

	/**
	 * Head markup with the Open Graph and Twitter fields of this page.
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
		if ( ! isset( $tags['og:image'] ) || 1 === preg_match( '/property="og:image:alt"/i', $html ) ) {
			return $html;
		}
		$alt = '<meta property="og:image:alt" content="' . esc_attr( (string) $tags['og:image:alt'] ) . '">';
		if ( 1 === preg_match( '/<meta\s+property="og:image"\s/i', $html ) ) {
			return (string) preg_replace_callback( '/<meta\s+property="og:image"\s+content="[^"]*">/i', static fn( array $tag ): string => $tag[0] . "\n" . $alt, $html, 1 );
		}
		$added = '';
		foreach ( array( 'og:image', 'og:image:width', 'og:image:height' ) as $key ) {
			$added .= '<meta property="' . $key . '" content="' . esc_attr( (string) $tags[ $key ] ) . '">' . "\n";
		}
		$added .= $alt . "\n" . '<meta name="twitter:image" content="' . esc_attr( (string) $tags['twitter:image'] ) . '">' . "\n";
		if ( 1 !== preg_match( '/name="twitter:card"/i', $html ) ) {
			$added .= '<meta name="twitter:card" content="summary_large_image">' . "\n";
		}
		$close = strpos( $html, '<!-- /IndexPilot' );
		return false === $close ? $html . $added : substr( $html, 0, $close ) . $added . substr( $html, $close );
	}

	/**
	 * IndexPilot describes a virtual page with the home page's address and logo. The page node gets
	 * this page's address, crumbs, collection time and the first cards as its main entity.
	 *
	 * @param mixed $graph   IndexPilot schema graph.
	 * @param mixed $context IndexPilot page context (unused: the route decides).
	 */
	public static function schema_graph( $graph, $context = null ): void {
		unset( $context );
		$page = HS_Arena_Card_Tiers_Page::key();
		if ( '' === $page || ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$home   = home_url( '/' );
		$url    = HS_Arena_Card_Tiers_Page::url( $page );
		$stored = HS_Arena_Card_Tiers_Sync::stored();
		$crumbs = self::breadcrumbs( $page, $url . '#breadcrumb' );
		$list   = self::item_list( $url . '#cards', $page, HS_Arena_Card_Tiers_Data::for_page( $stored['cards'], $page ) );
		$graph->add( $crumbs );
		if ( null !== $list ) {
			$graph->add( $list );
		}
		foreach ( (array) $graph->nodes() as $node ) {
			$id = is_array( $node ) ? (string) ( $node['@id'] ?? '' ) : '';
			if ( is_array( $node ) && in_array( $node['url'] ?? '', array( $url, $home ), true ) && str_ends_with( $id, '#webpage' ) ) {
				$node['@type']      = 'CollectionPage';
				$node['url']        = $url;
				$node['name']       = HS_Arena_Card_Tiers_Render::heading( $page );
				$node['breadcrumb'] = array( '@id' => $crumbs['@id'] );
				unset( $node['primaryImageOfPage'] );
				if ( $stored['fetched_at'] > 0 ) {
					$node['dateModified'] = gmdate( 'c', $stored['fetched_at'] );
				}
				if ( null !== $list ) {
					$node['mainEntity'] = array( '@id' => $list['@id'] );
				}
				$graph->add( $node );
			}
		}
	}

	/**
	 * BreadcrumbList of the crumbs in the heading band.
	 *
	 * @param string $page 'all' or a class slug.
	 * @param string $id   Node id.
	 * @return array<string, mixed>
	 */
	public static function breadcrumbs( string $page, string $id ): array {
		$trail = array(
			array( 'Главная', home_url( '/' ) ),
			array( 'Арена', home_url( '/arena/' ) ),
			array( 'Тир-лист карт', HS_Arena_Card_Tiers_Page::url() ),
		);
		if ( 'all' !== $page ) {
			$trail[] = array( HS_Arena_Card_Tiers_Render::label( $page ), HS_Arena_Card_Tiers_Page::url( $page ) );
		}
		$items = array();
		foreach ( $trail as $index => list( $name, $item ) ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'name'     => $name,
				'item'     => $item,
			);
		}
		return array(
			'@type'           => 'BreadcrumbList',
			'@id'             => $id,
			'itemListElement' => $items,
		);
	}

	/**
	 * The first cards as the page lists them by default: position and card name.
	 *
	 * @param string                     $id    Node id.
	 * @param string                     $page  'all' or a class slug.
	 * @param list<array<string, mixed>> $cards Cards of the page, best first.
	 * @return array<string, mixed>|null
	 */
	public static function item_list( string $id, string $page, array $cards ): ?array {
		$items = array();
		foreach ( $cards as $card ) {
			if ( '' !== (string) $card['name'] ) {
				$items[] = array(
					'@type'    => 'ListItem',
					'position' => count( $items ) + 1,
					'name'     => (string) $card['name'],
				);
			}
			if ( count( $items ) >= self::LISTED ) {
				break;
			}
		}
		if ( array() === $items ) {
			return null;
		}
		return array(
			'@type'           => 'ItemList',
			'@id'             => $id,
			'name'            => HS_Arena_Card_Tiers_Render::heading( $page ),
			'itemListOrder'   => 'https://schema.org/ItemListOrderDescending',
			'numberOfItems'   => count( $items ),
			'itemListElement' => $items,
		);
	}

	/**
	 * Document title.
	 *
	 * @param mixed $title Title from WordPress or AIOSEO.
	 * @return mixed
	 */
	public static function title( $title ) {
		$page = HS_Arena_Card_Tiers_Page::key();
		return '' === $page ? $title : self::page_title( $page );
	}

	/**
	 * Escaped title for core's title tag.
	 *
	 * @param mixed $title Title from WordPress.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		$page = HS_Arena_Card_Tiers_Page::key();
		return '' === $page ? $title : esc_html( self::page_title( $page ) );
	}

	/**
	 * IndexPilot title; IndexPilot escapes it when printing.
	 *
	 * @param mixed $title   Resolved title.
	 * @param mixed $context IndexPilot page context (unused).
	 * @return mixed
	 */
	public static function indexpilot_title( $title, $context = null ) {
		unset( $context );
		return self::title( $title );
	}

	/**
	 * IndexPilot description.
	 *
	 * @param mixed $description Resolved description.
	 * @param mixed $context     IndexPilot page context (unused).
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
	 * @param mixed $context   IndexPilot page context (unused).
	 * @return mixed
	 */
	public static function indexpilot_canonical( $canonical, $context = null ) {
		unset( $context );
		return self::canonical( $canonical );
	}

	/**
	 * Meta description.
	 *
	 * @param mixed $description AIOSEO description.
	 * @return mixed
	 */
	public static function description( $description ) {
		$page = HS_Arena_Card_Tiers_Page::key();
		return '' === $page ? $description : self::page_description( $page );
	}

	/**
	 * Canonical: the plain page, whatever filters the address carries.
	 *
	 * @param mixed $url AIOSEO canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		$page = HS_Arena_Card_Tiers_Page::key();
		return '' === $page ? $url : HS_Arena_Card_Tiers_Page::url( $page );
	}

	/**
	 * Open Graph and Twitter fields.
	 *
	 * @param mixed $tags AIOSEO social tags.
	 * @return mixed
	 */
	public static function social( $tags ) {
		$page = HS_Arena_Card_Tiers_Page::key();
		if ( '' === $page || ! is_array( $tags ) ) {
			return $tags;
		}
		foreach ( array( 'og:title', 'twitter:title' ) as $key ) {
			$tags[ $key ] = self::page_title( $page );
		}
		foreach ( array( 'og:description', 'twitter:description' ) as $key ) {
			$tags[ $key ] = self::page_description( $page );
		}
		$tags['og:url']  = HS_Arena_Card_Tiers_Page::url( $page );
		$tags['og:type'] = 'website';
		$image           = self::share_image();
		if ( null !== $image ) {
			$tags['og:image']            = $image['url'];
			$tags['og:image:secure_url'] = $image['url'];
			$tags['og:image:width']      = (string) $image['width'];
			$tags['og:image:height']     = (string) $image['height'];
			$tags['og:image:alt']        = HS_Arena_Card_Tiers_Render::heading( $page );
			$tags['twitter:image']       = $image['url'];
			$tags['twitter:card']        = 'summary_large_image';
		}
		return $tags;
	}

	/**
	 * Link preview picture, or null when its file is missing.
	 *
	 * @return array{url: string, width: int, height: int}|null
	 */
	public static function share_image(): ?array {
		$file = __DIR__ . '/' . self::SHARE[0];
		if ( ! is_file( $file ) ) {
			return null;
		}
		return array(
			'url'    => HS_Arena_Card_Tiers_Render::asset( $file ),
			'width'  => self::SHARE[1],
			'height' => self::SHARE[2],
		);
	}

	/**
	 * Core robots: filtered states and an empty page are followed only.
	 *
	 * @param mixed $robots Directives.
	 * @return mixed
	 */
	public static function robots( $robots ) {
		if ( ! HS_Arena_Card_Tiers_Page::current() || ! is_array( $robots ) || self::indexable() ) {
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
		if ( ! HS_Arena_Card_Tiers_Page::current() || ! is_array( $meta ) || self::indexable() ) {
			return $meta;
		}
		$meta['noindex']  = 'noindex';
		$meta['nofollow'] = '';
		return $meta;
	}

	/** The plain page with cards is indexed; a filtered state or an empty page is not. */
	public static function indexable(): bool {
		$page = HS_Arena_Card_Tiers_Page::key();
		if ( '' === $page || HS_Arena_Card_Tiers_Render::filtered( HS_Arena_Card_Tiers_Page::state() ) ) {
			return false;
		}
		return array() !== HS_Arena_Card_Tiers_Data::for_page( HS_Arena_Card_Tiers_Sync::stored()['cards'], $page );
	}
}
