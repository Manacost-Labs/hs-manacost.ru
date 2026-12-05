<?php
/**
 * Battlegrounds timewarp: title, description, canonical, robots and social tags.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meta of the page for core, AIOSEO and IndexPilot (which prints them on production), following
 * HS_BG_Games_Seo. Only the default slice is indexable; other slices point to it.
 */
final class HS_BG_Timewarp_Seo {

	private const TITLE       = 'Хрономальные карты на Полях сражений — тир-лист и статистика | Манакост';
	private const DESCRIPTION = 'Тир-лист хрономальных карт Полей сражений Hearthstone: среднее место, доля первых мест и частота выбора на малой и большой хрономалии по статистике рейтинговых партий.';

	/** Social tags whose content is replaced in the head of the page. */
	private const SOCIAL = '/(<meta\s+(?:property|name)="(og:title|og:description|twitter:title|twitter:description)"\s+content=")[^"]*(")/i';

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

	/** Buffer the head of the page. */
	public static function head_start(): void {
		if ( HS_BG_Timewarp_Page::current() && ! self::$buffering ) {
			self::$buffering = ob_start();
		}
	}

	/** Print the buffered head with the page's social title and description. */
	public static function head_finish(): void {
		if ( ! self::$buffering ) {
			return;
		}
		self::$buffering = false;
		$html            = ob_get_clean();
		echo self::social_head( false === $html ? '' : $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head printed by WordPress and plugins; only attribute values are replaced, escaped.
	}

	/**
	 * Head markup with the Open Graph and Twitter title and description of the page.
	 *
	 * @param string $html Head markup.
	 */
	public static function social_head( string $html ): string {
		$tags = array(
			'og:title'            => self::TITLE,
			'twitter:title'       => self::TITLE,
			'og:description'      => self::DESCRIPTION,
			'twitter:description' => self::DESCRIPTION,
		);
		return (string) preg_replace_callback(
			self::SOCIAL,
			static fn( array $tag ): string => $tag[1] . esc_attr( $tags[ strtolower( $tag[2] ) ] ) . $tag[3],
			$html
		);
	}

	/**
	 * IndexPilot describes a virtual page with the home page's address: the page node gets the page's.
	 *
	 * @param mixed $graph   IndexPilot schema graph.
	 * @param mixed $context IndexPilot page context (unused: the route decides).
	 */
	public static function graph( $graph, $context = null ): void {
		unset( $context );
		if ( ! HS_BG_Timewarp_Page::current() || ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$home = home_url( '/' );
		foreach ( (array) $graph->nodes() as $node ) {
			if ( is_array( $node ) && ( $node['url'] ?? '' ) === $home && str_ends_with( (string) ( $node['@id'] ?? '' ), '#webpage' ) ) {
				$node['url'] = HS_BG_Timewarp_Page::url();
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
		return HS_BG_Timewarp_Page::current() ? self::TITLE : $title;
	}

	/**
	 * Escaped title for core's title tag.
	 *
	 * @param mixed $title Title from WordPress.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		return HS_BG_Timewarp_Page::current() ? esc_html( self::TITLE ) : $title;
	}

	/**
	 * IndexPilot title; IndexPilot escapes it when printing.
	 *
	 * @param mixed $title   Resolved title.
	 * @param mixed $context IndexPilot page context (unused).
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
		return HS_BG_Timewarp_Page::current() ? self::DESCRIPTION : $description;
	}

	/**
	 * Every slice points to the default one.
	 *
	 * @param mixed $url AIOSEO canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		return HS_BG_Timewarp_Page::current() ? HS_BG_Timewarp_Page::url() : $url;
	}

	/**
	 * Open Graph and Twitter fields.
	 *
	 * @param mixed $tags AIOSEO social tags.
	 * @return mixed
	 */
	public static function social( $tags ) {
		if ( ! HS_BG_Timewarp_Page::current() || ! is_array( $tags ) ) {
			return $tags;
		}
		foreach ( array( 'og:title', 'twitter:title' ) as $key ) {
			$tags[ $key ] = self::TITLE;
		}
		foreach ( array( 'og:description', 'twitter:description' ) as $key ) {
			$tags[ $key ] = self::DESCRIPTION;
		}
		$tags['og:url']  = HS_BG_Timewarp_Page::url();
		$tags['og:type'] = 'website';
		return $tags;
	}

	/**
	 * Core robots: the default slice is indexable once it has statistics, the others are followed only.
	 *
	 * @param mixed $robots Directives.
	 * @return mixed
	 */
	public static function robots( $robots ) {
		if ( ! HS_BG_Timewarp_Page::current() || ! is_array( $robots ) || self::indexable() ) {
			return $robots;
		}
		unset( $robots['index'], $robots['nofollow'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
		$robots['noindex'] = true;
		$robots['follow']  = true;
		return $robots;
	}

	/**
	 * Only the default slice with statistics is indexable: before the first import (or with the
	 * provider switched off) the page holds nothing but a loading note.
	 */
	private static function indexable(): bool {
		$key = HS_BG_Timewarp_Data::key( HS_BG_Timewarp_Data::DEFAULT_MMR, HS_BG_Timewarp_Data::DEFAULT_PERIOD );
		return HS_BG_Timewarp_Page::is_default() && isset( HS_BG_Timewarp_Data::snapshot()['slices'][ $key ] );
	}

	/**
	 * Same rule for All in One SEO.
	 *
	 * @param mixed $meta AIOSEO robots attributes.
	 * @return mixed
	 */
	public static function aioseo_robots( $meta ) {
		if ( ! HS_BG_Timewarp_Page::current() || ! is_array( $meta ) || self::indexable() ) {
			return $meta;
		}
		$meta['noindex']  = 'noindex';
		$meta['nofollow'] = '';
		return $meta;
	}
}
