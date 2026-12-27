<?php
/** Exercise tagDiv filter behaviour without a WordPress database. */
define( 'ABSPATH', __DIR__ );
function add_action( $hook, $callback ) { $GLOBALS['actions'][ $hook ][] = $callback; }
function plugin_dir_url( $file ) { return '/wp-content/mu-plugins/'; }
function wp_enqueue_style( $name, $url ) { $GLOBALS['styles'][] = $url; }
function add_filter( $hook, $callback, $priority = 10 ) { $GLOBALS['filters'][ $hook ][ $priority ][] = $callback; }
function get_category( $id ) { return (object) array( 'slug' => 2006 === $id ? 'vip' : 'novosti' ); }
function is_admin() { return false; }
function wp_doing_ajax() { return false; }
function is_front_page() { return 'home' === ( $GLOBALS['argv'][1] ?? '' ); }
function add_shortcode( $tag, $callback ) { $GLOBALS['shortcode_tags'][ $tag ] = $callback; }
class td_global_blocks {
	public static function proxy_function( $atts, $content, $tag ) {
		return json_encode( $atts );
	}
}
function is_singular( $type ) { return 'post' === $type; }
function get_queried_object_id() { return 12; }
class WP_Post {
	public function __construct( public int $ID, public string $post_type ) {}
}
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-page-feeds.php';
if ( is_front_page() ) {
	foreach ( $GLOBALS['actions']['wp_enqueue_scripts'] ?? array() as $enqueue ) {
		$enqueue();
	}
	$tag = 'td_flex_block_1';
	add_shortcode( $tag, array( 'td_global_blocks', 'proxy_function' ) );
	ob_start();
	HS_Page_Feeds::start();
	ob_end_clean();
	$callback = $shortcode_tags[ $tag ];
	$attrs = array( 'ajax_pagination' => 'next_prev', 'category_id' => '2269', 'limit' => '2' );
	$classes = array(
		'ajax_pagination'       => 'next_prev',
		'category_ids'          => '13, 29, 17, 19, 12, 8, 11, 15, 16, 2253, 2337',
		'td_ajax_filter_type'   => 'td_category_ids_filter',
		'custom_title'          => 'Сортировка:',
		'td_filter_default_txt' => 'Все классы ',
		'limit'                 => '5',
	);
	$remember = static function ( $ids ) {
		foreach ( $ids as $id ) {
			HS_Page_Feeds::remember( null, new WP_Post( $id, 'post' ) );
		}
	};
	$remember( range( 1, 9 ) );
	$grid = static function ( $atts ) {
		$args = array(
			'offset' => (int) $atts['offset'], 'post__not_in' => array( 101 ), 'posts_per_page' => 3,
			'post_status' => 'publish', 'meta_query' => array( array( 'key' => 'visibility', 'compare' => 'NOT EXISTS' ) ),
		);
		$filters = $GLOBALS['filters']['td_data_source_blocks_query_args'];
		ksort( $filters );
		foreach ( $filters as $callbacks ) {
			foreach ( $callbacks as $filter ) {
				$args = $filter( $args, $atts );
			}
		}
		return $args;
	};
	$vip = array( 'grid_layout' => '3', 'category_id' => '2006', 'offset' => '1' );
	$grids = array(
		$grid( $vip ),
		$grid( array( 'grid_layout' => '4', 'offset' => '5' ) ),
		$grid( array( 'category_id' => '26' ) + $vip ),
		$grid( array( 'post_ids' => '2,5,8' ) + $vip ),
		$grid( array( 'ajax_pagination' => 'next_prev' ) + $vip ),
		$grid( array( 'installed_post_types' => 'hs_deck' ) + $vip ),
	);
	$remember( range( 10, 28 ) );
	$bg = $callback( $attrs, null, $tag );
	$remember( range( 29, 33 ) );
	$guides = $callback( $classes, null, $tag );
	$remember( range( 34, 38 ) );
	echo json_encode( array( $bg, $guides, $callback( $attrs + array( 'post_ids' => '1,2' ), null, $tag ), $grids, $GLOBALS['styles'] ?? array() ) );
	exit;
}
HS_Page_Feeds::start();
HS_Page_Feeds::remember( null, new WP_Post( 17, 'post' ) );
HS_Page_Feeds::remember( null, new WP_Post( 18, 'hs_deck' ) );
$pages = array();
foreach ( array( 'load_more', 'next_prev', 'infinite', 'numbered' ) as $mode ) {
	$source = array( 12, 17, 3, 4, 5 );
	$args = HS_Page_Feeds::exclude( array( 'post__in' => $source ), array( 'ajax_pagination' => $mode ) );
	$pages[] = array_merge( array_slice( $args['post__in'], 0, 2 ), array_slice( $source, 2, 2 ) );
}
$initial = HS_Page_Feeds::exclude( array( 'post__not_in' => array( 9, 17 ) ) );
$blocks  = array();
foreach ( array( array( 12, 21, 22 ), array( 22, 23, 24 ), array( 21, 23, 25 ) ) as $ids ) {
	$filtered = HS_Page_Feeds::exclude( array( 'post__in' => $ids ) );
	$blocks[] = $filtered['post__in'];
	foreach ( $filtered['post__in'] as $id ) {
		HS_Page_Feeds::remember( null, new WP_Post( $id, 'post' ) );
	}
}
echo json_encode(
	array(
		$initial,
		HS_Page_Feeds::exclude( array( 'post__in' => array( 12, 17 ) ) ),
		HS_Page_Feeds::exclude( array( 'post__in' => array( 18, 17, 5 ) ) ),
		HS_Page_Feeds::exclude( array( 'post_type' => 'hs_deck' ) ),
		$pages,
		$blocks,
		HS_Page_Feeds::exclude( array( 'offset' => 2, 'posts_per_page' => 3 ), array( 'offset' => '2' ) ),
		HS_Page_Feeds::exclude( array( 'offset' => 5, 'post__in' => array( 17, 30 ) ) ),
	)
);
