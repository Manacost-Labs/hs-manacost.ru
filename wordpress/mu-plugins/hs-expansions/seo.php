<?php
/**
 * Hearthstone expansions: title, description, canonical and social tags of /expansions/.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meta of the page for core, AIOSEO and IndexPilot. The page is a fixed, indexable list, so the
 * site's robots directives stay as they are (index on the primary host; the mirror and staging
 * keep their own noindex rules).
 */
final class HS_Expansions_Seo {

	private const TITLE = 'Все дополнения Hearthstone по годам — даты выхода | Манакост';
	/** Within IndexPilot's 156 characters, so search results show it whole. */
	private const DESCRIPTION = 'Все дополнения, приключения и мини-наборы Hearthstone с 2014 года по годам: от Проклятия Наксрамаса до новейших наборов, с датами выхода.';
	private const IMAGE_ALT   = 'Дополнения Hearthstone';
	/** Name of the page node: the page heading's subject, without the site suffix of the title. */
	private const NAME = 'Все дополнения Hearthstone по годам';
	/** Social tags whose content is replaced in the head of the page (IndexPilot resolves it as the home page). */
	private const SOCIAL = '/(<meta\s+(?:property|name)="(og:title|og:description|og:image|og:image:secure_url|og:image:width|og:image:height|og:image:alt|twitter:title|twitter:description|twitter:image|twitter:card)"\s+content=")[^"]*(")/i';
	/** Link preview picture: the six newest sets as JPEG, which every network reads (WebP previews are not certain on VK). */
	private const SHARE = array( 'share.jpg', 1200, 630 );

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
		// IndexPilot prints title (also through wp_title for Newspaper), description, canonical and social tags.
		add_filter( 'indexpilot_title', array( self::class, 'indexpilot_title' ), 20, 2 );
		add_filter( 'indexpilot_description', array( self::class, 'indexpilot_description' ), 20, 2 );
		add_filter( 'indexpilot_canonical', array( self::class, 'indexpilot_canonical' ), 20, 2 );
		// Before the mirror filter (1000), which maps the mirror host back to the primary one.
		add_filter( 'aioseo_canonical_url', array( self::class, 'canonical' ), 20 );
		add_filter( 'aioseo_facebook_tags', array( self::class, 'social' ), 20 );
		add_filter( 'aioseo_twitter_tags', array( self::class, 'social' ), 20 );
		// IndexPilot resolves a virtual page as the home page and has no filter for its social tags: they are
		// corrected in the printed head, inside its own dedupe buffer (PHP_INT_MIN … PHP_INT_MAX).
		add_action( 'wp_head', array( self::class, 'head_start' ), PHP_INT_MIN + 1 );
		add_action( 'wp_head', array( self::class, 'head_finish' ), PHP_INT_MAX - 1 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'schema_graph' ), 20, 2 );
	}

	/** Buffer the head of the page. */
	public static function head_start(): void {
		if ( HS_Expansions_Page::current() && ! self::$buffering ) {
			self::$buffering = ob_start();
		}
	}

	/** Print the buffered head with this page's social title, description and picture. */
	public static function head_finish(): void {
		if ( ! self::$buffering ) {
			return;
		}
		self::$buffering = false;
		$html            = ob_get_clean();
		echo self::social_head( false === $html ? '' : $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head printed by WordPress and plugins; only attribute values are replaced, escaped.
	}

	/**
	 * Head markup with the Open Graph and Twitter fields of this page instead of the home page's.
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
			// The site picture was replaced; its alternative text is added next to it.
			return (string) preg_replace_callback( '/<meta\s+property="og:image"\s+content="[^"]*">/i', static fn( array $tag ): string => $tag[0] . "\n" . $alt, $html, 1 );
		}
		// No site picture to replace: the page picture goes inside the SEO block, or at the end.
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
	 * this page's address, its crumbs, the list of sets as its main entity and its own picture.
	 * Everything here is visible on the page.
	 *
	 * @param mixed $graph   IndexPilot schema graph.
	 * @param mixed $context IndexPilot page context (unused: the route decides).
	 */
	public static function schema_graph( $graph, $context = null ): void {
		unset( $context );
		if ( ! HS_Expansions_Page::current() || ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$home   = home_url( '/' );
		$url    = HS_Expansions_Page::url();
		$crumbs = self::breadcrumbs( $url . '#breadcrumb' );
		$list   = self::item_list( $url . '#sets' );
		$image  = self::share_image();
		$graph->add( $crumbs );
		$graph->add( $list );
		if ( null !== $image ) {
			// A node of this page: the home page's #primaryimage keeps meaning the logo.
			$graph->add(
				array(
					'@type'      => 'ImageObject',
					'@id'        => $url . '#primaryimage',
					'url'        => $image['url'],
					'contentUrl' => $image['url'],
					'width'      => $image['width'],
					'height'     => $image['height'],
				)
			);
		}
		foreach ( (array) $graph->nodes() as $node ) {
			$id = is_array( $node ) ? (string) ( $node['@id'] ?? '' ) : '';
			if ( is_array( $node ) && ( $node['url'] ?? '' ) === $home && str_ends_with( $id, '#webpage' ) ) {
				$node['@type']      = 'CollectionPage';
				$node['url']        = $url;
				$node['name']       = self::NAME;
				$node['breadcrumb'] = array( '@id' => $crumbs['@id'] );
				$node['mainEntity'] = array( '@id' => $list['@id'] );
				if ( null !== $image ) {
					$node['primaryImageOfPage'] = array( '@id' => $url . '#primaryimage' );
				}
				$graph->add( $node );
			}
		}
	}

	/**
	 * BreadcrumbList of the crumbs in the heading band.
	 *
	 * @param string $id Node id.
	 * @return array<string, mixed>
	 */
	public static function breadcrumbs( string $id ): array {
		return array(
			'@type'           => 'BreadcrumbList',
			'@id'             => $id,
			'itemListElement' => array(
				array(
					'@type'    => 'ListItem',
					'position' => 1,
					'name'     => 'Главная',
					'item'     => home_url( '/' ),
				),
				array(
					'@type'    => 'ListItem',
					'position' => 2,
					'name'     => 'Дополнения',
					'item'     => HS_Expansions_Page::url(),
				),
			),
		);
	}

	/**
	 * The sets as the page lists them, newest first, with the address of the set's tag where the
	 * card links to one.
	 *
	 * @param string $id Node id.
	 * @return array<string, mixed>
	 */
	public static function item_list( string $id ): array {
		$links = HS_Expansions_Page::tag_links();
		$items = array();
		foreach ( HS_Expansions_Data::sets() as $set ) {
			$item = array(
				'@type'    => 'ListItem',
				'position' => count( $items ) + 1,
				'name'     => $set['name'],
			);
			if ( isset( $links[ $set['tag'] ] ) ) {
				$item['url'] = $links[ $set['tag'] ];
			}
			$items[] = $item;
		}
		return array(
			'@type'           => 'ItemList',
			'@id'             => $id,
			'name'            => 'Дополнения и приключения Hearthstone',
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
		return HS_Expansions_Page::current() ? self::TITLE : $title;
	}

	/**
	 * Escaped title for core's title tag.
	 *
	 * @param mixed $title Title from WordPress.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		return HS_Expansions_Page::current() ? esc_html( self::TITLE ) : $title;
	}

	/**
	 * IndexPilot title; IndexPilot escapes it when printing.
	 *
	 * @param mixed $title   Resolved title.
	 * @param mixed $context IndexPilot page context (unused: the route decides).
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
		return HS_Expansions_Page::current() ? self::DESCRIPTION : $description;
	}

	/**
	 * Self-referencing canonical.
	 *
	 * @param mixed $url AIOSEO canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		return HS_Expansions_Page::current() ? HS_Expansions_Page::url() : $url;
	}

	/**
	 * Open Graph and Twitter fields.
	 *
	 * @param mixed $tags AIOSEO social tags.
	 * @return mixed
	 */
	public static function social( $tags ) {
		if ( ! HS_Expansions_Page::current() || ! is_array( $tags ) ) {
			return $tags;
		}
		foreach ( array( 'og:title', 'twitter:title' ) as $key ) {
			$tags[ $key ] = self::TITLE;
		}
		foreach ( array( 'og:description', 'twitter:description' ) as $key ) {
			$tags[ $key ] = self::DESCRIPTION;
		}
		$tags['og:url']  = HS_Expansions_Page::url();
		$tags['og:type'] = 'website';
		$image           = self::share_image();
		if ( null !== $image ) {
			$tags['og:image']            = $image['url'];
			$tags['og:image:secure_url'] = $image['url'];
			$tags['og:image:width']      = (string) $image['width'];
			$tags['og:image:height']     = (string) $image['height'];
			$tags['og:image:alt']        = self::IMAGE_ALT;
			$tags['twitter:image']       = $image['url'];
			$tags['twitter:card']        = 'summary_large_image';
		}
		return $tags;
	}

	/**
	 * Link preview picture of the page, or null when its file is missing.
	 *
	 * @return array{url: string, width: int, height: int}|null
	 */
	public static function share_image(): ?array {
		$file = __DIR__ . '/' . self::SHARE[0];
		if ( ! is_file( $file ) ) {
			return null;
		}
		return array(
			'url'    => plugin_dir_url( $file ) . self::SHARE[0],
			'width'  => self::SHARE[1],
			'height' => self::SHARE[2],
		);
	}
}
