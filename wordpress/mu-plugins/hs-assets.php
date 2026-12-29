<?php
/**
 * Plugin Name: HS Manacost Assets
 * Description: Каталог графики Hearthstone на /assets/.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** A virtual Newspaper page with no database record. */
final class HS_Assets {
	private const PATH = '/assets/';

	/** Register routing before WordPress tries to find a matching post. */
	public static function register(): void {
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts' ), 10, 2 );
		// After tagDiv's priority-10 handler.
		add_filter( 'pre_handle_404', array( self::class, 'handle' ), 20, 2 );
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
	}

	/** Read only the route, never the filter text. */
	private static function path(): string {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		return (string) wp_parse_url( $uri, PHP_URL_PATH );
	}

	/**
	 * Reserve the private marker for this exact route.
	 *
	 * @param array<string,mixed> $vars Parsed query.
	 * @return array<string,mixed>
	 */
	public static function request( array $vars ): array {
		unset( $vars['hs_assets'] );
		return in_array( self::path(), array( '/assets', self::PATH ), true ) ? array( 'hs_assets' => 1 ) : $vars;
	}

	/**
	 * Do not turn the empty query into a blog or archive.
	 *
	 * @param WP_Query $query Parsed query.
	 */
	public static function parse_query( WP_Query $query ): void {
		if ( $query->is_main_query() && $query->get( 'hs_assets' ) ) {
			$query->is_home     = false;
			$query->is_archive  = false;
			$query->is_singular = false;
			$query->is_page     = false;
			$query->is_404      = false;
		}
	}

	/**
	 * Skip the unrelated post lookup.
	 *
	 * @param mixed    $posts Earlier result.
	 * @param WP_Query $query Current query.
	 */
	public static function posts( mixed $posts, WP_Query $query ): mixed {
		return $query->is_main_query() && $query->get( 'hs_assets' ) ? array() : $posts;
	}

	/**
	 * Let WordPress serve this empty main query.
	 *
	 * @param mixed    $handled Earlier result.
	 * @param WP_Query $query   Current query.
	 */
	public static function handle( mixed $handled, WP_Query $query ): mixed {
		return $query->is_main_query() && $query->get( 'hs_assets' ) ? true : $handled;
	}

	/** Set up page-specific hooks only on the catalogue. */
	public static function prepare(): void {
		if ( ! get_query_var( 'hs_assets' ) ) {
			return;
		}
		if ( self::PATH !== self::path() ) {
			wp_safe_redirect( self::PATH, 301 );
			exit;
		}
		status_header( 200 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'schema' ), 20 );
		add_filter( 'template_include', static fn(): string => __DIR__ . '/hs-assets/template.php', 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		foreach ( array( 'pre_get_document_title', 'aioseo_title', 'indexpilot_title' ) as $hook ) {
			add_filter( $hook, static fn(): string => 'Ассеты Hearthstone — скачать иконки | Манакост', 1000 );
		}
		foreach ( array( 'aioseo_description', 'indexpilot_description' ) as $hook ) {
			add_filter( $hook, static fn(): string => 'Скачайте значки рангов Hearthstone, типов существ и уровней таверны в PNG и WebP.', 1000 );
		}
		foreach ( array( 'aioseo_canonical_url', 'indexpilot_canonical', 'indexpilot_own_url' ) as $hook ) {
			add_filter( $hook, static fn(): string => 'https://hs-manacost.ru/assets/', 20 );
		}
	}

	/**
	 * Use the same canonical as the catalogue head on all filter views.
	 *
	 * @param mixed $graph IndexPilot graph.
	 */
	public static function schema( $graph ): void {
		if ( ! is_object( $graph ) || ! method_exists( $graph, 'node' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$page = $graph->node( home_url( '/' ) . '#webpage' );
		if ( is_array( $page ) ) {
			$page['url'] = 'https://hs-manacost.ru/assets/';
			$graph->add( $page );
		}
	}

	/** Scoped styles. */
	public static function enqueue(): void {
		$base = plugin_dir_url( __FILE__ ) . 'hs-assets/';
		do_action( 'hs_enqueue_section_style' );
		if ( class_exists( 'HS_Article_Cards_Render' ) ) {
			HS_Article_Cards_Render::component_assets();
		}
		wp_enqueue_style( 'hs-assets', $base . 'catalog.css', array(), '1.3.0' );
		do_action( 'hs_enqueue_tool_controls', 'hs-assets' );
	}
}

HS_Assets::register();
