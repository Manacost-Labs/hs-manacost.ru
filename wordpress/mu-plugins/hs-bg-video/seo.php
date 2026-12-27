<?php
/**
 * Battlegrounds videos: title, description, canonical, robots, social tags and VideoObject data.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meta of the video page for core, AIOSEO and IndexPilot. The page is indexable once it
 * lists a video; an empty page is followed only.
 */
final class HS_BG_Video_Seo {

	private const TITLE = 'Видео по Полям сражений Hearthstone — партии и разборы на русском | Манакост';
	/** Social tags whose content is replaced in the head of the page (IndexPilot resolves it as the home page). */
	private const SOCIAL = '/(<meta\s+(?:property|name)="(og:title|og:description|twitter:title|twitter:description|og:image|og:image:secure_url|og:image:width|og:image:height|twitter:image)"\s+content=")[^"]*(")/i';

	/**
	 * Whether head_start() opened a buffer.
	 *
	 * @var bool
	 */
	private static $buffering = false;

	private const DESCRIPTION = 'Ролики по Полям сражений Hearthstone на русском: партии и разборы сильных игроков с дубляжом и переведёнными картами. Новые видео с YouTube-канала Манакоста появляются автоматически.';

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
		add_action( 'wp_head', array( self::class, 'structured_data' ), 30 );
		// IndexPilot resolves a virtual page as the home page and has no filter for its social tags: they are
		// corrected in the printed head, inside its own dedupe buffer (PHP_INT_MIN … PHP_INT_MAX).
		add_action( 'wp_head', array( self::class, 'head_start' ), PHP_INT_MIN + 1 );
		add_action( 'wp_head', array( self::class, 'head_finish' ), PHP_INT_MAX - 1 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'schema_graph' ), 20, 2 );
	}

	/** Buffer the head of the page. */
	public static function head_start(): void {
		if ( HS_BG_Video_Page::current() && ! self::$buffering ) {
			self::$buffering = ob_start();
		}
	}

	/** Print the buffered head with this page's social title, description and image. */
	public static function head_finish(): void {
		if ( ! self::$buffering ) {
			return;
		}
		self::$buffering = false;
		$html            = ob_get_clean();
		echo self::social_head( false === $html ? '' : $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head printed by WordPress and plugins; only attribute values are replaced, escaped.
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
		return (string) preg_replace_callback(
			self::SOCIAL,
			static fn( array $tag ): string => isset( $tags[ strtolower( $tag[2] ) ] ) ? $tag[1] . esc_attr( (string) $tags[ strtolower( $tag[2] ) ] ) . $tag[3] : $tag[0],
			$html
		);
	}

	/**
	 * IndexPilot describes a virtual page with the home page's address: the page node gets this page's.
	 *
	 * @param mixed $graph   IndexPilot schema graph.
	 * @param mixed $context IndexPilot page context (unused: the route decides).
	 */
	public static function schema_graph( $graph, $context = null ): void {
		unset( $context );
		if ( ! HS_BG_Video_Page::current() || ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$home = home_url( '/' );
		foreach ( (array) $graph->nodes() as $node ) {
			if ( is_array( $node ) && ( $node['url'] ?? '' ) === $home && str_ends_with( (string) ( $node['@id'] ?? '' ), '#webpage' ) ) {
				$node['url'] = HS_BG_Video_Page::url();
				$graph->add( $node );
			}
		}
	}

	/**
	 * Document title.
	 *
	 * @param mixed $title Title from WordPress or AIOSEO.
	 * @return mixed
	 */
	public static function title( $title ) {
		return HS_BG_Video_Page::current() ? self::TITLE : $title;
	}

	/**
	 * Escaped title for core's title tag.
	 *
	 * @param mixed $title Title from WordPress.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		return HS_BG_Video_Page::current() ? esc_html( self::TITLE ) : $title;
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
		return HS_BG_Video_Page::current() ? self::DESCRIPTION : $description;
	}

	/**
	 * Self-referencing canonical.
	 *
	 * @param mixed $url AIOSEO canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		return HS_BG_Video_Page::current() ? HS_BG_Video_Page::url() : $url;
	}

	/**
	 * Open Graph and Twitter fields; the newest cover is the share image.
	 *
	 * @param mixed $tags AIOSEO social tags.
	 * @return mixed
	 */
	public static function social( $tags ) {
		if ( ! HS_BG_Video_Page::current() || ! is_array( $tags ) ) {
			return $tags;
		}
		foreach ( array( 'og:title', 'twitter:title' ) as $key ) {
			$tags[ $key ] = self::TITLE;
		}
		foreach ( array( 'og:description', 'twitter:description' ) as $key ) {
			$tags[ $key ] = self::DESCRIPTION;
		}
		$tags['og:url']  = HS_BG_Video_Page::url();
		$tags['og:type'] = 'website';
		$videos          = HS_BG_Video_Sync::feed()['videos'];
		if ( array() !== $videos ) {
			$image                       = self::cover( $videos[0] );
			$local                       = '' !== HS_BG_Video_Thumbs::url( $videos[0], 1280 );
			$tags['og:image']            = $image;
			$tags['og:image:secure_url'] = $image;
			$tags['twitter:image']       = $image;
			// A local copy is 1280×720 (or the widest the source allowed); YouTube's hqdefault is 480×360.
			$width                   = $local ? (int) ( $videos[0]['thumb']['widths'][0] ?? 480 ) : 480; // Widths are stored widest first.
			$tags['og:image:width']  = (string) $width;
			$tags['og:image:height'] = (string) ( $local ? (int) round( $width * 9 / 16 ) : 360 );
		}
		return $tags;
	}

	/**
	 * Core robots: an empty page is followed only.
	 *
	 * @param mixed $robots Directives.
	 * @return mixed
	 */
	public static function robots( $robots ) {
		if ( ! HS_BG_Video_Page::current() || ! is_array( $robots ) || self::indexable() ) {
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
		if ( ! HS_BG_Video_Page::current() || ! is_array( $meta ) || self::indexable() ) {
			return $meta;
		}
		$meta['noindex']  = 'noindex';
		$meta['nofollow'] = '';
		return $meta;
	}

	/** Print the video list as schema.org ItemList of VideoObject. */
	public static function structured_data(): void {
		if ( ! HS_BG_Video_Page::current() ) {
			return;
		}
		$data = self::graph( HS_BG_Video_Sync::feed()['videos'] );
		if ( null === $data ) {
			return;
		}
		echo '<script type="application/ld+json">' . wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP ) . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON with <, > and & hex-escaped.
	}

	/**
	 * Structured data of the page, or null without videos.
	 *
	 * @param list<array<string, mixed>> $videos Stored videos.
	 * @return array<string, mixed>|null
	 */
	public static function graph( array $videos ): ?array {
		if ( array() === $videos ) {
			return null;
		}
		$items = array();
		foreach ( $videos as $index => $video ) {
			$id     = rawurlencode( (string) $video['id'] );
			$object = array(
				'@type'        => 'VideoObject',
				'name'         => (string) $video['title'],
				'description'  => '' !== (string) ( $video['summary'] ?? '' ) ? (string) $video['summary'] : (string) $video['title'],
				'thumbnailUrl' => array( self::cover( $video ) ),
				'uploadDate'   => gmdate( 'c', (int) $video['published'] ),
				'embedUrl'     => 'https://www.youtube.com/embed/' . $id,
				'url'          => 'https://www.youtube.com/watch?v=' . $id,
				'inLanguage'   => 'ru',
			);
			if ( (int) ( $video['views'] ?? 0 ) > 0 ) {
				$object['interactionStatistic'] = array(
					'@type'                => 'InteractionCounter',
					'interactionType'      => array( '@type' => 'WatchAction' ),
					'userInteractionCount' => (int) $video['views'],
				);
			}
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'item'     => $object,
			);
		}
		return array(
			'@context'        => 'https://schema.org',
			'@type'           => 'ItemList',
			'name'            => 'Видео по Полям сражений Hearthstone',
			'url'             => HS_BG_Video_Page::url(),
			'numberOfItems'   => count( $items ),
			'itemListElement' => $items,
		);
	}

	/**
	 * Cover for crawlers and share previews; until a local copy exists, YouTube's own image
	 * (fetched by the crawler or messenger, never by a reader's browser).
	 *
	 * @param array<string, mixed> $video Stored video.
	 */
	private static function cover( array $video ): string {
		$local = HS_BG_Video_Thumbs::url( $video, 1280 );
		return '' !== $local ? $local : 'https://i.ytimg.com/vi/' . rawurlencode( (string) $video['id'] ) . '/hqdefault.jpg';
	}

	/** The page is indexed once it lists a video. */
	private static function indexable(): bool {
		return array() !== HS_BG_Video_Sync::feed()['videos'];
	}
}
