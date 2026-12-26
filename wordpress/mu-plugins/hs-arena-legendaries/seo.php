<?php
/**
 * Arena legendary groups: title, description, canonical, robots and social tags.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meta of the page for core, AIOSEO and IndexPilot. The page is indexable once it lists
 * groups; an empty page is followed only. When the statistics change, the page is offered to
 * IndexNow search engines (Yandex, Bing) through IndexPilot's queue, at most once a day.
 */
final class HS_Arena_Legendaries_Seo {

	public const INDEXNOW_OPTION = 'hs_arena_legendaries_indexnow';

	private const TITLE = 'Легендарные группы на Арене Hearthstone — процент побед и частота выбора | Манакост';
	/** Within IndexPilot's 156 characters, so search results show it whole. */
	private const DESCRIPTION = 'Легендарные группы Арены Hearthstone: процент побед и частота выбора каждой легендарки, карты в группе, фильтр по классу. Обновляется ежедневно.';
	private const IMAGE_ALT   = 'Легендарные группы на Арене Hearthstone';
	/** Social tags whose content is replaced in the head of the page (IndexPilot resolves it as the home page). */
	private const SOCIAL        = '/(<meta\s+(?:property|name)="(og:title|og:description|og:image|og:image:secure_url|og:image:width|og:image:height|og:image:alt|twitter:title|twitter:description|twitter:image|twitter:card)"\s+content=")[^"]*(")/i';
	private const INDEXNOW_HOOK = 'indexpilot_indexnow_send';
	/**
	 * Link preview picture: the heading art cropped to 1.91:1 as JPEG, which every network reads
	 * (WebP previews are not certain on VK or LinkedIn).
	 */
	private const SHARE = array( 'share.jpg', 838, 439 );
	/**
	 * Least time between two IndexNow offers. A day less an hour: the hourly job runs at a few
	 * seconds' jitter, so a strict day would skip every other daily slot.
	 */
	private const INDEXNOW_GAP = 82800;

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
		// After IndexPilot (999), which replaces the whole directive set.
		add_filter( 'wp_robots', array( self::class, 'robots' ), 1000 );
		add_filter( 'aioseo_robots_meta', array( self::class, 'aioseo_robots' ), 1000 );
		// IndexPilot resolves a virtual page as the home page and has no filter for its social tags: they are
		// corrected in the printed head, inside its own dedupe buffer (PHP_INT_MIN … PHP_INT_MAX).
		add_action( 'wp_head', array( self::class, 'head_start' ), PHP_INT_MIN + 1 );
		add_action( 'wp_head', array( self::class, 'head_finish' ), PHP_INT_MAX - 1 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'schema_graph' ), 20, 2 );
	}

	/** Buffer the head of the page. */
	public static function head_start(): void {
		if ( HS_Arena_Legendaries_Page::current() && ! self::$buffering ) {
			self::$buffering = ob_start();
		}
	}

	/** Print the buffered head with this page's social title and description. */
	public static function head_finish(): void {
		if ( ! self::$buffering ) {
			return;
		}
		self::$buffering = false;
		$html            = ob_get_clean();
		echo self::social_head( false === $html ? '' : $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head printed by WordPress and plugins; only attribute values are replaced, escaped.
	}

	/**
	 * Head markup with the Open Graph and Twitter fields of this page: title, description and the
	 * heading art instead of the site logo.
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
	 * this page's address, its crumbs, the collection time, the list of groups as its main entity
	 * and the heading art as its own primary image. Everything here is visible on the page.
	 *
	 * @param mixed $graph   IndexPilot schema graph.
	 * @param mixed $context IndexPilot page context (unused: the route decides).
	 */
	public static function schema_graph( $graph, $context = null ): void {
		unset( $context );
		if ( ! HS_Arena_Legendaries_Page::current() || ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$home   = home_url( '/' );
		$url    = HS_Arena_Legendaries_Page::url();
		$stored = HS_Arena_Legendaries_Sync::stored();
		$crumbs = self::breadcrumbs( $url . '#breadcrumb' );
		$list   = self::item_list( $url . '#groups', $stored['groups'] );
		$image  = HS_Arena_Legendaries_Render::band_sources();
		$graph->add( $crumbs );
		if ( null !== $list ) {
			$graph->add( $list );
		}
		if ( null !== $image ) {
			// A node of this page: the home page's #primaryimage keeps meaning the logo.
			$graph->add(
				array(
					'@type'      => 'ImageObject',
					'@id'        => $url . '#primaryimage',
					'url'        => $image['large'],
					'contentUrl' => $image['large'],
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
				$node['breadcrumb'] = array( '@id' => $crumbs['@id'] );
				if ( null !== $image ) {
					$node['primaryImageOfPage'] = array( '@id' => $url . '#primaryimage' );
				}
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
	 * @param string $id Node id.
	 * @return array<string, mixed>
	 */
	public static function breadcrumbs( string $id ): array {
		$trail    = array( array( 'Главная', home_url( '/' ) ) );
		$category = get_category_by_slug( 'arena-hearthstone' );
		if ( $category instanceof WP_Term ) {
			$trail[] = array( $category->name, (string) get_category_link( $category ) );
		}
		$trail[] = array( 'Легендарные группы', HS_Arena_Legendaries_Page::url() );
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
	 * The groups as the page lists them by default (most picked first): position and legendary name.
	 *
	 * @param string                     $id     Node id.
	 * @param list<array<string, mixed>> $groups Stored groups.
	 * @return array<string, mixed>|null
	 */
	public static function item_list( string $id, array $groups ): ?array {
		$items = array();
		foreach ( $groups as $group ) {
			$name = (string) $group['name'];
			if ( '' !== $name ) {
				$items[] = array(
					'@type'    => 'ListItem',
					'position' => count( $items ) + 1,
					'name'     => $name,
				);
			}
		}
		if ( array() === $items ) {
			return null;
		}
		return array(
			'@type'           => 'ItemList',
			'@id'             => $id,
			'name'            => 'Легендарные группы на Арене',
			'itemListOrder'   => 'https://schema.org/ItemListOrderDescending',
			'numberOfItems'   => count( $items ),
			'itemListElement' => $items,
		);
	}

	/**
	 * Offer the page to IndexNow search engines after its statistics changed, at most once a day.
	 * Only from the indexable public host: never from staging, a closed site or the mirror.
	 *
	 * @param object|null $notifier IndexPilot IndexNow notifier (tests); IndexPilot's own by default.
	 * @param int|null    $now      Current time (tests).
	 * @return bool Whether the page was queued.
	 */
	public static function notify( ?object $notifier = null, ?int $now = null ): bool {
		if ( HS_Arena_Legendaries_Page::disabled() || ! self::public_host() || array() === HS_Arena_Legendaries_Sync::stored()['groups'] ) {
			return false;
		}
		$time = $now ?? time();
		if ( $time - (int) get_option( self::INDEXNOW_OPTION, 0 ) < self::INDEXNOW_GAP ) {
			return false;
		}
		$notifier ??= self::notifier();
		if ( null === $notifier || ! method_exists( $notifier, 'enabled' ) || ! method_exists( $notifier, 'queue' ) || ! $notifier->enabled() ) {
			return false;
		}
		$queue = $notifier->queue();
		if ( ! is_object( $queue ) || ! method_exists( $queue, 'add' ) ) {
			return false;
		}
		$queue->add( HS_Arena_Legendaries_Page::url() );
		if ( ! wp_next_scheduled( self::INDEXNOW_HOOK ) ) {
			wp_schedule_single_event( $time + MINUTE_IN_SECONDS, self::INDEXNOW_HOOK );
		}
		update_option( self::INDEXNOW_OPTION, $time, false );
		return true;
	}

	/** Whether this site is the open, indexable primary host (not staging, a closed site or the mirror). */
	private static function public_host(): bool {
		if ( '0' === (string) get_option( 'blog_public' ) || ( function_exists( 'wp_get_environment_type' ) && 'staging' === wp_get_environment_type() ) ) {
			return false;
		}
		$primary = defined( 'MANACOST_PRIMARY_HOST' ) ? (string) MANACOST_PRIMARY_HOST : 'hs-manacost.ru';
		return wp_parse_url( home_url(), PHP_URL_HOST ) === $primary;
	}

	/** IndexPilot's IndexNow notifier, or null when the plugin is absent. */
	private static function notifier(): ?object {
		$factory = array( 'IndexPilot\\Plugin', 'instance' );
		if ( ! is_callable( $factory ) ) {
			return null;
		}
		$plugin = $factory();
		if ( ! is_object( $plugin ) || ! method_exists( $plugin, 'indexnow' ) ) {
			return null;
		}
		$notifier = $plugin->indexnow();
		return is_object( $notifier ) ? $notifier : null;
	}

	/**
	 * Document title.
	 *
	 * @param mixed $title Title from WordPress or AIOSEO.
	 * @return mixed
	 */
	public static function title( $title ) {
		return HS_Arena_Legendaries_Page::current() ? self::TITLE : $title;
	}

	/**
	 * Escaped title for core's title tag.
	 *
	 * @param mixed $title Title from WordPress.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		return HS_Arena_Legendaries_Page::current() ? esc_html( self::TITLE ) : $title;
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
		return HS_Arena_Legendaries_Page::current() ? self::DESCRIPTION : $description;
	}

	/**
	 * Self-referencing canonical.
	 *
	 * @param mixed $url AIOSEO canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		return HS_Arena_Legendaries_Page::current() ? HS_Arena_Legendaries_Page::url() : $url;
	}

	/**
	 * Open Graph and Twitter fields.
	 *
	 * @param mixed $tags AIOSEO social tags.
	 * @return mixed
	 */
	public static function social( $tags ) {
		if ( ! HS_Arena_Legendaries_Page::current() || ! is_array( $tags ) ) {
			return $tags;
		}
		foreach ( array( 'og:title', 'twitter:title' ) as $key ) {
			$tags[ $key ] = self::TITLE;
		}
		foreach ( array( 'og:description', 'twitter:description' ) as $key ) {
			$tags[ $key ] = self::DESCRIPTION;
		}
		$tags['og:url']  = HS_Arena_Legendaries_Page::url();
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

	/**
	 * Core robots: an empty page is followed only.
	 *
	 * @param mixed $robots Directives.
	 * @return mixed
	 */
	public static function robots( $robots ) {
		if ( ! HS_Arena_Legendaries_Page::current() || ! is_array( $robots ) || self::indexable() ) {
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
		if ( ! HS_Arena_Legendaries_Page::current() || ! is_array( $meta ) || self::indexable() ) {
			return $meta;
		}
		$meta['noindex']  = 'noindex';
		$meta['nofollow'] = '';
		return $meta;
	}

	/** The page is indexed once it lists groups. */
	private static function indexable(): bool {
		return array() !== HS_Arena_Legendaries_Sync::stored()['groups'];
	}
}
