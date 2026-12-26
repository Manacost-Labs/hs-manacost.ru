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

	/**
	 * Per page: title, description (within IndexPilot's 156 characters, so search results show it
	 * whole), picture alt, page node name, link preview picture, current crumb, list name.
	 */
	private const META = array(
		'sets'    => array(
			'title'       => 'Все дополнения Hearthstone по годам — даты выхода | Манакост',
			'description' => 'Все дополнения, приключения и мини-наборы Hearthstone с 2014 года по годам: от Проклятия Наксрамаса до новейших наборов, с датами выхода.',
			'image_alt'   => 'Дополнения Hearthstone',
			'name'        => 'Все дополнения Hearthstone по годам',
			'share'       => 'share.jpg',
			'crumb'       => 'Дополнения',
			'list'        => 'Дополнения и приключения Hearthstone',
		),
		'patches' => array(
			'title'       => 'Патчи Hearthstone — изменения карт и режимов | Манакост',
			'description' => 'Патчи Hearthstone с 2014 года. Стандарт, Вольный и Поля сражений. Сравните карты до и после последних обновлений или найдите описание патча по году и номеру.',
			'image_alt'   => 'Патчи Hearthstone',
			'name'        => 'Патчи Hearthstone',
			'share'       => 'share.jpg',
			'crumb'       => 'Патчи',
			'list'        => 'Обновления Hearthstone',
		),
		'seasons' => array(
			'title'       => 'Все сезоны Полей сражений Hearthstone — даты начала | Манакост',
			'description' => 'Все сезоны Полей сражений Hearthstone с датами начала, от запуска режима в 2019 году до нового сезона, и наши статьи о них.',
			'image_alt'   => 'Сезоны Полей сражений Hearthstone',
			'name'        => 'Все сезоны Полей сражений Hearthstone',
			'share'       => 'share-seasons.jpg',
			'crumb'       => 'Сезоны',
			'list'        => 'Сезоны Полей сражений Hearthstone',
		),
	);

	/** Social tags whose content is replaced in the head of the page (IndexPilot resolves it as the home page). */
	private const SOCIAL = '/(<meta\s+(?:property|name)="(og:title|og:description|og:image|og:image:secure_url|og:image:width|og:image:height|og:image:alt|twitter:title|twitter:description|twitter:image|twitter:card)"\s+content=")[^"]*(")/i';
	/** Size of the link preview pictures. */
	private const SHARE_SIZE = array( 1200, 630 );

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
		add_filter( 'indexpilot_own_url', array( self::class, 'indexpilot_canonical' ), 20, 2 );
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
		$page   = HS_Expansions_Page::current_page();
		$url    = HS_Expansions_Page::url( $page );
		$crumbs = self::breadcrumbs( $url . '#breadcrumb', $page );
		$list   = self::item_list( $url . '#' . $page, $page );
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
			if ( is_array( $node ) && in_array( $node['url'] ?? '', array( $url, $home ), true ) && str_ends_with( $id, '#webpage' ) ) {
				$node['@type']      = 'CollectionPage';
				$node['url']        = $url;
				$node['name']       = self::meta()['name'];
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
	 * @param string $id   Node id.
	 * @param string $page sets or seasons.
	 * @return array<string, mixed>
	 */
	public static function breadcrumbs( string $id, string $page = 'sets' ): array {
		$trail = array( array( 'Главная', home_url( '/' ) ) );
		if ( 'seasons' === $page ) {
			$category = get_category_by_slug( 'polya-srazhenij' );
			if ( $category instanceof WP_Term ) {
				$trail[] = array( $category->name, (string) get_category_link( $category ) );
			}
		}
		if ( 'patches' === $page && HS_Expansions_Page::patch() ) {
			$trail[] = array( 'Патчи', home_url( '/patches/' ) );
		}
		$trail[] = array( 'patches' === $page ? self::meta()['crumb'] : ( self::META[ $page ]['crumb'] ?? '' ), HS_Expansions_Page::url( $page ) );
		$items   = array();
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
	 * The sets or seasons as the page lists them, newest first, with the address of the tag where
	 * the card links to one.
	 *
	 * @param string $id   Node id.
	 * @param string $page sets or seasons.
	 * @return array<string, mixed>
	 */
	public static function item_list( string $id, string $page = 'sets' ): array {
		if ( 'patches' === $page ) {
			require_once __DIR__ . '/patches.php';
			return HS_Patch_Archive::schema( $id );
		}
		$links = HS_Expansions_Page::tag_links();
		$items = array();
		foreach ( 'seasons' === $page ? HS_Expansions_Seasons::sets() : HS_Expansions_Data::sets() as $set ) {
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
			'name'            => self::META[ $page ]['list'] ?? '',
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
		return HS_Expansions_Page::current() ? self::meta()['title'] : $title;
	}

	/**
	 * Escaped title for core's title tag.
	 *
	 * @param mixed $title Title from WordPress.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		return HS_Expansions_Page::current() ? esc_html( self::meta()['title'] ) : $title;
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
		return HS_Expansions_Page::current() ? self::meta()['description'] : $description;
	}

	/**
	 * Self-referencing canonical.
	 *
	 * @param mixed $url AIOSEO canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		return HS_Expansions_Page::current() ? HS_Expansions_Page::url( HS_Expansions_Page::current_page() ) : $url;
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
			$tags[ $key ] = self::meta()['title'];
		}
		foreach ( array( 'og:description', 'twitter:description' ) as $key ) {
			$tags[ $key ] = self::meta()['description'];
		}
		$tags['og:url']  = HS_Expansions_Page::url( HS_Expansions_Page::current_page() );
		$tags['og:type'] = 'website';
		$image           = self::share_image();
		if ( null !== $image ) {
			$tags['og:image']            = $image['url'];
			$tags['og:image:secure_url'] = $image['url'];
			$tags['og:image:width']      = (string) $image['width'];
			$tags['og:image:height']     = (string) $image['height'];
			$tags['og:image:alt']        = self::meta()['image_alt'];
			$tags['twitter:image']       = $image['url'];
			$tags['twitter:card']        = 'summary_large_image';
		}
		return $tags;
	}

	/**
	 * Meta of the current page (the expansions page outside both pages, for tests and callers).
	 *
	 * @return array{title: string, description: string, image_alt: string, name: string, share: string, crumb: string, list: string}
	 */
	private static function meta(): array {
		$page = HS_Expansions_Page::current_page();
		$meta = self::META[ '' === $page ? 'sets' : $page ];
		if ( 'patches' === $page && HS_Expansions_Page::patch() ) {
			$entry = HS_Patch_Archive::current();
			$names = array();
			foreach ( array_slice( HS_Patch_Archive::cards( HS_Expansions_Page::patch() ), 0, 3 ) as $card ) {
				$names[] = $card['after']['name'] ?? $card['before']['name'];
			}
			$meta['crumb']       = 'Патч ' . $entry['name'];
			$meta['name']        = $meta['crumb'] . ' Hearthstone';
			$meta['title']       = $meta['name'] . ' — изменения карт | Манакост';
			$meta['description'] = $meta['name'] . ' от ' . HS_Expansions_Data::day( $entry['date'] ) . '. Изменения карт: ' . implode( ', ', $names ) . '. Сравнение версий до и после обновления.';
			$meta['image_alt']   = $meta['name'];
		}
		return $meta;
	}

	/**
	 * Link preview picture of the page, or null when its file is missing.
	 *
	 * @return array{url: string, width: int, height: int}|null
	 */
	public static function share_image(): ?array {
		if ( 'patches' === HS_Expansions_Page::current_page() && HS_Expansions_Page::patch() ) {
			list( $image, $width, $height ) = HS_Patch_Archive::current()['cover'];
			return array(
				'url'    => plugin_dir_url( __FILE__ ) . $image,
				'width'  => $width,
				'height' => $height,
			);
		}
		$name = self::meta()['share'];
		$file = __DIR__ . '/' . $name;
		if ( ! is_file( $file ) ) {
			return null;
		}
		return array(
			'url'    => plugin_dir_url( $file ) . $name,
			'width'  => self::SHARE_SIZE[0],
			'height' => self::SHARE_SIZE[1],
		);
	}
}
