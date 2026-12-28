<?php
/**
 * Opt-in Reader discussion integration. Native comments and WP identities stay disabled.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/assets.php';
require_once __DIR__ . '/comments-editorial.php';
require_once __DIR__ . '/comments-editorial-control.php';
require_once __DIR__ . '/article-favorite.php';
require_once __DIR__ . '/article-cards.php';
// A release copies this file a moment before the new one.
if ( is_readable( __DIR__ . '/favorite-cards.php' ) ) {
	require_once __DIR__ . '/favorite-cards.php';
}
if ( is_readable( __DIR__ . '/site-authors.php' ) ) {
	require_once __DIR__ . '/site-authors.php';
}
if ( is_readable( __DIR__ . '/article-reactions.php' ) ) {
	require_once __DIR__ . '/article-reactions.php';
}
require_once __DIR__ . '/user-route.php';

/** Register opt-in public shells, never a WordPress authentication adapter. */
function hs_reader_comments_bootstrap(): void {
	if ( ! hs_reader_comments_enabled() ) {
		return;
	}
	HS_Reader_Comments_Editorial_Control::boot();
	if ( function_exists( 'hs_reader_site_authors_boot' ) ) {
		hs_reader_site_authors_boot();
	}
	require_once __DIR__ . '/comments.php';
	require_once __DIR__ . '/public-profile.php';
	add_action( 'rest_api_init', 'hs_reader_editorial_routes' );
	add_action( 'rest_api_init', 'hs_reader_article_cards_route' );
	if ( function_exists( 'hs_reader_favorite_cards_route' ) ) {
		add_action( 'rest_api_init', 'hs_reader_favorite_cards_route' );
	}
	add_filter( 'comments_template', 'hs_reader_comments_template', 100 );
	add_filter( 'the_content', 'hs_reader_article_favorite_content', 20 );
	if ( function_exists( 'hs_reader_article_reactions_content' ) ) {
		// Right after the text: the author card (25), the advert (30) and the links (40, 45) follow.
		add_filter( 'the_content', 'hs_reader_article_reactions_content', 24 );
	}
	add_action( 'wp_enqueue_scripts', 'hs_reader_comments_assets', 20 );
	// These small dynamic bundles must survive minify cache cleanup and RUCSS.
	add_filter( 'rocket_exclude_js', 'hs_reader_comments_asset_exclusions' );
	add_filter( 'rocket_exclude_css', 'hs_reader_comments_css_asset_exclusions' );
	add_filter( 'rocket_delay_js_exclusions', 'hs_reader_comments_asset_exclusions' );
	add_filter( 'rocket_rucss_external_exclusions', 'hs_reader_comments_asset_exclusions' );
	add_filter( 'perfmatters_minify_js_exclusions', 'hs_reader_comments_asset_exclusions' );
	add_filter( 'perfmatters_minify_css_exclusions', 'hs_reader_comments_asset_exclusions' );
	add_filter( 'perfmatters_delay_js_exclusions', 'hs_reader_comments_asset_exclusions' );
	add_filter( 'perfmatters_rucss_excluded_stylesheets', 'hs_reader_comments_asset_exclusions' );
}

/**
 * Preserve source URLs and styles for Reader without disabling site optimization.
 *
 * @param string[] $exclusions Existing optimizer exclusions.
 * @return string[]
 */
function hs_reader_comments_asset_exclusions( array $exclusions ): array {
	return array_values( array_unique( array_merge( $exclusions, array( '/wp-content/mu-plugins/hs-manacost-reader/' ) ) ) );
}

/**
 * Rocket CSS anchors the complete pathname, unlike its JS and literal exclusions.
 *
 * @param string[] $exclusions Existing CSS exclusion patterns.
 * @return string[]
 */
function hs_reader_comments_css_asset_exclusions( array $exclusions ): array {
	return array_values( array_unique( array_merge( $exclusions, array( '/wp-content/mu-plugins/hs-manacost-reader/(.*)' ) ) ) );
}

/** Whether this is a public-profile request, including malformed IDs. */
function hs_reader_public_profile_request(): bool {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public, read-only routing; no private identity is read.
	return hs_reader_comments_enabled() && isset( $_GET['reader'] );
}

/** Read one opaque public UUID; invalid input must not fall back to a private editor. */
function hs_reader_public_profile_id(): string {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public routing, strictly validated below.
	$value = isset( $_GET['reader'] ) && is_string( $_GET['reader'] ) ? sanitize_text_field( wp_unslash( $_GET['reader'] ) ) : '';
	return preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-5][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $value ) ? strtolower( $value ) : '';
}

/**
 * Replace the native template only for reviewed pilot articles.
 *
 * @param string $template Original template path.
 */
function hs_reader_comments_template( string $template ): string {
	return is_singular( 'post' ) && hs_reader_comment_article( (int) get_the_ID() )['allowed']
		? __DIR__ . '/reader-comments-page.php' : $template;
}

/** Load discussion and favorite bundles only on their matching safe public surfaces. */
function hs_reader_comments_assets(): void {
	$page     = hs_manacost_reader_page();
	$public   = ( $page && is_page( $page->ID ) && hs_reader_public_profile_request() ) || hs_reader_user_route_number() > 0;
	$thread   = is_singular( 'post' ) && hs_reader_comment_article( (int) get_the_ID() )['allowed'];
	$favorite = is_singular( 'post' ) && hs_reader_favorite_article( (int) get_the_ID() )['allowed'];
	if ( ! $public && ! $thread && ! $favorite ) {
		return;
	}
	hs_manacost_reader_enqueue_style( 'ui' );
	if ( $public ) {
		hs_manacost_reader_enqueue_style( 'profile' );
	} elseif ( $thread ) {
		hs_manacost_reader_enqueue_style( 'comments' );
		hs_manacost_reader_enqueue_style( 'reactions' );
	}
	if ( $favorite ) {
		hs_manacost_reader_enqueue_style( 'favorite' );
		hs_manacost_reader_enqueue_script( 'favorite' );
	}
	if ( $thread ) {
		hs_manacost_reader_enqueue_script( 'community' );
	}
	if ( $public || $thread ) {
		hs_manacost_reader_enqueue_script( $public ? 'public-profile' : 'comments' );
	}
}
