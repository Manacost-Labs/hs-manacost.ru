<?php
/**
 * Plugin Name: HS Manacost SEO Audit Fixes
 * Description: Clean class deck URLs (/hearthstone-top-decks/{class}/), single-hop 301 consolidation, IndexPilot schema/title guards, content image alt enrichment, and AdSense CLS reservation.
 * Version: 1.0.0
 * Author: Manacost
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-manacost-seo-audit/class-decks-routes.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-decks-schema.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-decks-sitemap.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-sections-sitemap.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-legacy-shortcodes.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-content-seo.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-feed.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-feed-sitemap.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-archives.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-article.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-attachments.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-archive-cards.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-archive-media.php';
require_once __DIR__ . '/hs-manacost-seo-audit/class-pagination.php';

/**
 * Facade exposing SEO audit helpers for plugins, templates, and unit tests.
 */
final class HS_Manacost_SEO_Audit {

	public const CLASSES = HS_Manacost_SEO_Decks_Routes::CLASSES;

	/**
	 * Boots all SEO audit modules.
	 */
	public static function bootstrap(): void {
		HS_Manacost_SEO_Decks_Routes::register();
		HS_Manacost_SEO_Decks_Schema::register();
		HS_Manacost_SEO_Decks_Sitemap::register();
		add_action( 'parse_request', array( HS_Manacost_SEO_Feed_Sitemap::class, 'start' ), 0 );
		HS_Manacost_SEO_Sections_Sitemap::register();
		HS_Manacost_SEO_Legacy_Shortcodes::register();
		HS_Manacost_SEO_Content::register();
		HS_Manacost_SEO_Archives::register();
		HS_Manacost_SEO_Article::register();
		add_filter( 'the_content', array( HS_Manacost_Archive_Media::class, 'content' ), 96 );
		add_action( 'template_redirect', array( HS_Manacost_SEO_Attachments::class, 'resolve' ), 1 );
		add_action( 'template_redirect', array( HS_Manacost_SEO_Pagination::class, 'resolve' ), 1 );
		add_action( 'get_header', array( HS_Manacost_SEO_Feed::class, 'header' ) );
	}

	/** Preserve the normal theme error page without guessing an unrelated redirect. */
	public static function not_found(): void {
		global $wp_query;
		remove_action( 'template_redirect', 'redirect_canonical' );
		remove_action( 'template_redirect', 'wp_old_slug_redirect' );
		$wp_query->set_404();
		status_header( 404 );
		nocache_headers();
	}

	/**
	 * Extracts a known deck class slug from /hearthstone-top-decks/{slug}/.
	 *
	 * @param string $path URL path.
	 * @return string
	 */
	public static function class_slug_from_path( string $path ): string {
		return HS_Manacost_SEO_Decks_Routes::class_slug_from_path( $path );
	}

	/**
	 * Returns the active clean class slug for the current request, or empty string.
	 *
	 * @return string
	 */
	public static function current_class_slug(): string {
		return HS_Manacost_SEO_Decks_Routes::current_class_slug();
	}

	/**
	 * Returns metadata for a known class slug, or null.
	 *
	 * @param string $slug Deck class slug.
	 * @return array{slug: string, name: string, genitive: string, guide_rubric: string, url: string}|null
	 */
	public static function class_info( string $slug ): ?array {
		return HS_Manacost_SEO_Decks_Routes::class_info( $slug );
	}

	/**
	 * Computes a single-hop 301 target path for legacy class deck URLs.
	 *
	 * @param string               $path  Request path.
	 * @param array<string, mixed> $query Parsed query parameters.
	 * @return string
	 */
	public static function legacy_redirect_target( string $path, array $query = array() ): string {
		return HS_Manacost_SEO_Decks_Routes::legacy_redirect_target( $path, $query );
	}

	/**
	 * Builds the SEO title for a clean class deck page.
	 *
	 * @param string $slug Deck class slug.
	 * @return string
	 */
	public static function class_title( string $slug ): string {
		return HS_Manacost_SEO_Decks_Routes::class_title( $slug );
	}

	/**
	 * Builds the SEO meta description for a clean class deck page.
	 *
	 * @param string $slug Deck class slug.
	 * @return string
	 */
	public static function class_description( string $slug ): string {
		return HS_Manacost_SEO_Decks_Routes::class_description( $slug );
	}

	/**
	 * Enriches a short singular post title (< 40 UTF-8 chars without Hearthstone/Манакост).
	 *
	 * @param string $title Resolved title.
	 * @return string
	 */
	public static function enrich_short_title( string $title ): string {
		return HS_Manacost_SEO_Content::enrich_short_title( $title );
	}

	/**
	 * Downgrades NewsArticle to Article for posts older than 30 days.
	 *
	 * @param mixed $graph   IndexPilot schema graph instance.
	 * @param mixed $context IndexPilot context object.
	 */
	public static function filter_schema_graph( $graph, $context ): void {
		HS_Manacost_SEO_Content::filter_schema_graph( $graph, $context );
	}

	/**
	 * Checks whether a NewsArticle timestamp is older than the allowed freshness window.
	 *
	 * @param int $published_ts Publish Unix timestamp.
	 * @param int $now          Current Unix timestamp.
	 * @return bool
	 */
	public static function should_downgrade_news_article( int $published_ts, int $now ): bool {
		return HS_Manacost_SEO_Content::should_downgrade_news_article( $published_ts, $now );
	}

	/**
	 * Resolves a Hearthstone card name from a card image URL.
	 *
	 * @param string                $src        Image URL.
	 * @param array<string, string> $card_names Uppercase card ID => Russian card name.
	 * @return string
	 */
	public static function resolve_card_alt_from_src( string $src, array $card_names ): string {
		return HS_Manacost_SEO_Content::resolve_card_alt_from_src( $src, $card_names );
	}
}

if ( function_exists( 'add_action' ) ) {
	HS_Manacost_SEO_Audit::bootstrap();
}
