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

	private const TITLE       = 'Игры на Полях сражений — итоговые столы и хрономальные карты';
	private const DESCRIPTION = 'Лента свежих партий на Полях сражений Hearthstone: герой, хрономальные карты, итоговый стол и как он собирался на каждом уровне таверны.';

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
		return self::TITLE . ( $page > 1 ? ' — страница ' . $page : '' ) . ' | Манакост';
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
		return null === $game ? self::DESCRIPTION : 'Партия на Полях сражений, герой ' . HS_BG_Games_Render::hero_name( $game ) . ': хрономальные карты, итоговый стол и доска на каждом уровне таверны.';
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
		// Filtered selections point to the unfiltered feed.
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
		return 1 === HS_BG_Games_Page::current() && ! HS_BG_Games_Page::is_game_request() && ! HS_BG_Games_Filters::active( HS_BG_Games_Page::filter() );
	}
}
