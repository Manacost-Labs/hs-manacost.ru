<?php
/**
 * Radar page selection and frontend assets for pages and embedded shortcodes.
 *
 * @package HSParsesGraphsWP
 */

defined( 'ABSPATH' ) || exit;

/**
 * Register assets without loading them on unrelated pages.
 * They will be enqueued dynamically in shortcode callbacks.
 */
add_action( 'wp_enqueue_scripts', 'hs_parses_graphs_register_assets' );
function hs_parses_graphs_register_assets() {
	$url = plugin_dir_url( __FILE__ ) . 'assets/';
	wp_register_style(
		'hs-parses-graphs-style',
		$url . 'css/graphs.css',
		array(),
		(string) filemtime( __DIR__ . '/assets/css/graphs.css' )
	);

	wp_register_script(
		'hs-parses-vs-radar',
		$url . 'js/vs-radar.js',
		array(),
		(string) filemtime( __DIR__ . '/assets/js/vs-radar.js' ),
		true
	);
}

/**
 * Give only the published radar directory and its class pages the site masthead.
 * Shortcodes embedded in other pages and posts retain their original template.
 *
 * @param string $template Theme template.
 */
function hs_parses_radar_template( string $template ): string {
	if ( ! is_page() || is_preview() || ! has_action( 'hs_render_section_head' ) ) {
		return $template;
	}
	$page = get_queried_object();
	if ( ! $page instanceof WP_Post || 'publish' !== $page->post_status || '' !== $page->post_password ) {
		return $template;
	}
	$path  = (string) get_page_uri( $page );
	$index = 'vs-radar' === $path;
	if ( ! $index && ( 'vs-radar' !== dirname( $path ) || ! in_array( basename( $path ), array_column( hs_parses_graphs_radar_classes(), 0 ), true ) ) ) {
		return $template;
	}
	if ( ! has_shortcode( $page->post_content, $index ? 'hs_vs_radar_index' : 'hs_vs_radar_chart' ) ) {
		return $template;
	}
	add_action( 'wp_enqueue_scripts', 'hs_parses_radar_page_assets', 20 );
	return __DIR__ . '/radar-page.php';
}
add_filter( 'template_include', 'hs_parses_radar_template', 100 );

/** Load section and chart styles before the first paint. */
function hs_parses_radar_page_assets(): void {
	do_action( 'hs_enqueue_section_style' );
	wp_enqueue_style( 'hs-parses-graphs-style' );
	do_action( 'hs_enqueue_tool_controls', 'hs-parses-graphs-style' );
}
