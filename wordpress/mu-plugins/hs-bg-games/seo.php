<?php
/**
 * Battlegrounds games: title, description, canonical, robots and social tags.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meta of the feed and game pages for core, AIOSEO and IndexPilot (which prints them on
 * production). Only the first unfiltered feed page is indexable.
 */
final class HS_BG_Games_Seo {

	private const TITLE = 'финальные столы Полей сражений';

	/** Social tags whose content is replaced in the head of these pages. */
	private const SOCIAL = '/(<meta\s+(?:property|name)="(og:title|og:description|og:image|og:image:secure_url|og:image:width|og:image:height|og:image:alt|twitter:title|twitter:description|twitter:image|twitter:card)"\s+content=")[^"]*(")/i';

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
		// After IndexPilot (999), which replaces the whole directive set.
		add_filter( 'wp_robots', array( self::class, 'robots' ), 1000 );
		add_filter( 'aioseo_robots_meta', array( self::class, 'aioseo_robots' ), 1000 );
		// IndexPilot resolves a virtual page as the home page and has no filter for its social tags: they are
		// corrected in the printed head, inside its own dedupe buffer (PHP_INT_MIN … PHP_INT_MAX).
		add_action( 'wp_head', array( self::class, 'head_start' ), PHP_INT_MIN + 1 );
		add_action( 'wp_head', array( self::class, 'head_finish' ), PHP_INT_MAX - 1 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'graph' ), 20, 2 );
	}

	/** Buffer the head of the feed and game pages. */
	public static function head_start(): void {
		if ( HS_BG_Games_Page::current() > 0 && ! self::$buffering ) {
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
	 * Head markup with the Open Graph and Twitter title, description and (game pages) picture of this page.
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
		if ( ! isset( $tags['og:image'] ) ) {
			return $html;
		}
		if ( 1 === preg_match( '/<meta\s+property="og:image"/i', $html ) ) {
			// The site picture was replaced; its alternative text may still be missing.
			$alt = '<meta property="og:image:alt" content="' . esc_attr( (string) $tags['og:image:alt'] ) . '">';
			return 1 === preg_match( '/property="og:image:alt"/i', $html ) ? $html : (string) preg_replace_callback( '/<meta\s+property="og:image"\s+content="[^"]*">/i', static fn( array $tag ): string => $tag[0] . "\n" . $alt, $html, 1 );
		}
		// No site picture to replace: the game picture is added inside the SEO block, or at the end.
		$added = '';
		foreach ( array( 'og:image', 'og:image:width', 'og:image:height', 'og:image:alt' ) as $key ) {
			$added .= '<meta property="' . $key . '" content="' . esc_attr( (string) $tags[ $key ] ) . '">' . "\n";
		}
		$added .= '<meta name="twitter:image" content="' . esc_attr( (string) $tags['twitter:image'] ) . '">' . "\n";
		$close  = strpos( $html, '<!-- /IndexPilot' );
		return false === $close ? $html . $added : substr( $html, 0, $close ) . $added . substr( $html, $close );
	}

	/**
	 * IndexPilot describes a virtual page with the home page's address: the page node gets this page's.
	 *
	 * @param mixed $graph   IndexPilot schema graph.
	 * @param mixed $context IndexPilot page context (unused: the route decides).
	 */
	public static function graph( $graph, $context = null ): void {
		unset( $context );
		if ( HS_BG_Games_Page::current() < 1 || ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$home  = home_url( '/' );
		$crumb = (string) self::canonical( '' ) . '#breadcrumb';
		$graph->add( self::breadcrumbs( $crumb ) );
		foreach ( (array) $graph->nodes() as $node ) {
			if ( is_array( $node ) && ( $node['url'] ?? '' ) === $home && str_ends_with( (string) ( $node['@id'] ?? '' ), '#webpage' ) ) {
				$node['url']        = (string) self::canonical( '' );
				$node['breadcrumb'] = array( '@id' => $crumb );
				$graph->add( $node );
			}
		}
	}

	/**
	 * BreadcrumbList that matches the visible crumbs of the band.
	 *
	 * @param string $id Node id.
	 * @return array<string, mixed>
	 */
	public static function breadcrumbs( string $id ): array {
		$trail    = array( array( 'Главная', home_url( '/' ) ) );
		$category = get_category_by_slug( 'polya-srazhenij' );
		if ( $category instanceof WP_Term ) {
			$trail[] = array( $category->name, (string) get_category_link( $category ) );
		}
		$trail[] = array( 'Финальные столы', HS_BG_Games_Page::url() );
		$game    = HS_BG_Games_Page::current_game();
		$type    = self::landing();
		if ( null !== $game ) {
			$trail[] = array( HS_BG_Games_Render::hero_name( $game ), HS_BG_Games_Page::game_url( (string) $game['id'] ) );
		} elseif ( null !== $type && '' !== $type ) {
			$trail[] = array( HS_BG_Games_Render::TRIBES[ $type ][0], (string) self::canonical( '' ) );
		}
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
	 * Document title.
	 *
	 * @param mixed $title Title from WordPress or AIOSEO.
	 * @return mixed
	 */
	public static function title( $title ) {
		$page = HS_BG_Games_Page::current();
		if ( $page < 1 ) {
			return $title;
		}
		$game = HS_BG_Games_Page::current_game();
		if ( null !== $game ) {
			return HS_BG_Games_Render::hero_name( $game ) . ': путь к итоговому столу на Полях сражений | Манакост';
		}
		$type  = self::landing();
		$patch = HS_BG_Games_Meta::patch( HS_BG_Games_Sync::feed()['games'] );
		$name  = null !== $type && '' !== $type
			? HS_BG_Games_Meta::build_name( $type ) . ' на Полях сражений — финальные столы'
			: 'Сборки и ' . self::TITLE;
		return $name . ( '' !== $patch ? ', патч ' . $patch : '' ) . ( $page > 1 ? ' — страница ' . $page : '' ) . ' | Манакост';
	}

	/**
	 * Landing page of the request: '' for the feed, a minion type for its page, null for other selections,
	 * deeper pages and game pages. Only landing pages are indexed.
	 */
	public static function landing(): ?string {
		$page = HS_BG_Games_Page::current();
		if ( $page < 1 || HS_BG_Games_Page::is_game_request() ) {
			return null;
		}
		return HS_BG_Games_Meta::landing( HS_BG_Games_Sync::feed()['games'], HS_BG_Games_Page::filter(), $page );
	}

	/**
	 * Escaped title for core's title tag.
	 *
	 * @param mixed $title Title from WordPress.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		return HS_BG_Games_Page::current() > 0 ? esc_html( (string) self::title( $title ) ) : $title;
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
		return HS_BG_Games_Page::current() > 0 ? self::title( $title ) : $title;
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
		if ( HS_BG_Games_Page::current() < 1 ) {
			return $description;
		}
		$game = HS_BG_Games_Page::current_game();
		if ( null !== $game ) {
			return 'Партия на Полях сражений, герой ' . HS_BG_Games_Render::hero_name( $game ) . ': хрономальные карты, итоговый стол и доска на каждом уровне таверны.';
		}
		$games = HS_BG_Games_Sync::feed()['games'];
		$patch = HS_BG_Games_Meta::patch( $games );
		$patch = '' !== $patch ? ', патч ' . $patch : '';
		$type  = self::landing();
		if ( null !== $type && '' !== $type ) {
			$stats = HS_BG_Games_Meta::stats( array_values( array_filter( $games, static fn( array $game ): bool => $game['tribe'] === $type ) ) );
			$keys  = array_filter( array_map( array( HS_BG_Games_Catalog::class, 'name' ), $stats['tribes'][ $type ]['minions'] ?? array() ) );
			return 'Сборка через ' . HS_BG_Games_Meta::THROUGH[ $type ] . ' на Полях сражений' . $patch . ': ' . $stats['games'] . ' ' . HS_BG_Games_Figures::plural( $stats['games'], 'финальный стол', 'финальных стола', 'финальных столов' ) . ' сильных игроков'
				. ( array() !== $keys ? ', ключевые существа — ' . implode( ', ', $keys ) : '' ) . '; герои и хрономальные карты.';
		}
		return 'Финальные столы сильных игроков на Полях сражений' . $patch . ': сборки по типам существ, герои, хрономальные карты и путь к столу по уровням таверны.';
	}

	/**
	 * Self-referencing canonical of each feed page.
	 *
	 * @param mixed $url AIOSEO canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		$page = HS_BG_Games_Page::current();
		if ( $page < 1 ) {
			return $url;
		}
		$game = HS_BG_Games_Page::current_game();
		if ( null !== $game ) {
			return HS_BG_Games_Page::game_url( (string) $game['id'] );
		}
		// A minion-type page is its own canonical; other selections point to the unfiltered feed.
		$type = self::landing();
		if ( null !== $type && '' !== $type ) {
			return HS_BG_Games_Filters::url(
				array(
					'hero'   => '',
					'type'   => $type,
					'rating' => 0,
				)
			);
		}
		return HS_BG_Games_Filters::active( HS_BG_Games_Page::filter() ) ? HS_BG_Games_Page::url() : HS_BG_Games_Page::url( $page );
	}

	/**
	 * Open Graph and Twitter fields of the feed.
	 *
	 * @param mixed $tags AIOSEO social tags.
	 * @return mixed
	 */
	public static function social( $tags ) {
		$page = HS_BG_Games_Page::current();
		if ( $page < 1 || ! is_array( $tags ) ) {
			return $tags;
		}
		foreach ( array( 'og:title', 'twitter:title' ) as $key ) {
			$tags[ $key ] = (string) self::title( '' );
		}
		foreach ( array( 'og:description', 'twitter:description' ) as $key ) {
			$tags[ $key ] = (string) self::description( '' );
		}
		$tags['og:url']  = (string) self::canonical( '' );
		$tags['og:type'] = 'website';
		$game            = HS_BG_Games_Page::current_game();
		if ( null === $game ) {
			$tags['og:image']            = HS_BG_Games_Page::asset( 'masthead-1640.webp' );
			$tags['og:image:secure_url'] = $tags['og:image'];
			$tags['og:image:width']      = '1640';
			$tags['og:image:height']     = '630';
			$tags['og:image:alt']        = 'Финальные столы на Полях сражений';
			$tags['twitter:image']       = $tags['og:image'];
			$tags['twitter:card']        = 'summary_large_image';
		}
		if ( null !== $game && HS_BG_Games_Share::enabled() ) {
			$tags['og:image']            = HS_BG_Games_Share::url( $game );
			$tags['og:image:secure_url'] = $tags['og:image'];
			$tags['og:image:width']      = '1200';
			$tags['og:image:height']     = '630';
			$tags['og:image:alt']        = 'Итоговый стол: ' . HS_BG_Games_Render::hero_name( $game );
			$tags['twitter:image']       = $tags['og:image'];
			$tags['twitter:card']        = 'summary_large_image';
		}
		return $tags;
	}

	/**
	 * Core robots: the first page is indexable, deeper pages are followed only.
	 *
	 * @param mixed $robots Directives.
	 * @return mixed
	 */
	public static function robots( $robots ) {
		$page = HS_BG_Games_Page::current();
		if ( $page < 1 || ! is_array( $robots ) ) {
			return $robots;
		}
		if ( self::indexable() ) {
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
		$page = HS_BG_Games_Page::current();
		if ( $page < 1 || ! is_array( $meta ) ) {
			return $meta;
		}
		if ( ! self::indexable() ) {
			$meta['noindex']  = 'noindex';
			$meta['nofollow'] = '';
		}
		return $meta;
	}

	/** Only the first feed page is indexed; deeper pages and short-lived game pages are followed only. */
	private static function indexable(): bool {
		return null !== self::landing();
	}
}
