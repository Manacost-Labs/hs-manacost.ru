<?php
// Exercise the frontend hook and the real masthead and article renderers, without a database.
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'MINUTE_IN_SECONDS', 60 );

class WP_User {
	public $ID = 5;
	public $display_name = 'Автор <А>';
	public $user_url = 'https://example.test/team/';
	public $description = 'Об авторе и его колодах';
	public $telegram = 'https://example.test/contact/';
}
class td_social_icons {
	public static $td_social_icons_array = array( 'telegram' => 'Telegram' );
}
class td_global {
	public static $current_author_obj;
}
class WP_Post {
	public $post_type = 'post';
	public $post_status = 'publish';
	public $post_password = '';
	public $post_excerpt = '';
	public $post_content = 'Начало [su_private]Для редакции[/su_private] [su_members]Для участников[/su_members] [vip_locker]Закрытый текст[/vip_locker]';
	public function __construct( public int $ID, public string $post_title ) {}
}
class WP_Query {
	public $posts = array();
	public $found_posts = 23;
	public $max_num_pages = 2;
	public function __construct( $args = null ) {
		if ( $args && '404-empty' !== $GLOBALS['kind'] ) {
			$this->posts = array( new WP_Post( 4, 'Свежая статья' ) );
		}
	}
}

function add_filter( $hook, $callback, $priority = 10, $args = 1 ) { $GLOBALS['hooks'][ $hook ][] = $callback; }
function add_action( ...$args ) { add_filter( ...$args ); }
function is_search() { return in_array( $GLOBALS['kind'], array( 'search', 'empty', 'feed' ), true ); }
function is_feed() { return 'feed' === $GLOBALS['kind']; }
function is_author() { return in_array( $GLOBALS['kind'], array( 'author', 'unknown' ), true ); }
function is_404() { return in_array( $GLOBALS['kind'], array( '404', '404-empty' ), true ); }
function get_queried_object() { return 'author' === $GLOBALS['kind'] ? $GLOBALS['author'] : null; }
function count_user_posts( $id, $type = 'post', $public = false ) { return 5 === $id && $public ? $GLOBALS['articles'] : 0; }
function get_comments( $args ) {
	return ! empty( $args['count'] ) && 5 === $args['user_id'] && 'approve' === $args['status'] ? $GLOBALS['comments'] : 0;
}
function get_the_author_meta( $key, $id ) { return $GLOBALS['author']->$key ?? ''; }
function get_search_query( $escape = true ) { return $escape ? esc_attr( $GLOBALS['term'] ) : $GLOBALS['term']; }
function get_query_var( $key ) { return 'paged' === $key ? 1 : ''; }
function get_header() { echo '<header></header>'; }
function get_footer() { echo '<footer></footer>'; }
function get_sidebar() {
	echo '<aside>Виджеты';
	if ( td_global::$current_author_obj instanceof WP_User ) {
		echo ' автора ' . esc_html( td_global::$current_author_obj->display_name );
	}
	echo '</aside>';
}
function home_url( $path ) { return 'https://example.test' . $path; }
function plugin_dir_url( $path ) { return '/wp-content/mu-plugins/' . basename( dirname( $path ) ) . '/'; }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_attr( $value ) { return esc_html( $value ); }
function esc_url( $value ) { return esc_html( $value ); }
function wp_kses_allowed_html( $context ) { return array( 'img' => array() ); }
function wp_kses( $html, $allowed ) { return $html; }
function wp_kses_post( $html ) { return $html; }
function wp_strip_all_tags( $html ) { return strip_tags( $html ); }
function wp_trim_words( $text, $length, $more ) { return $text; }
function wp_date( $format, $time ) { return gmdate( $format, $time ); }
function get_post_time( $format, $gmt, $post ) { return 1735689600; }
function get_post_meta( $id, $key, $single ) { return ''; }
function get_permalink( $post ) { return '/post-' . $post->ID . '/'; }
function get_the_title( $post ) { return $post->post_title; }
function has_category( $slug, $post ) { return 1 === $post->ID && 'vip' === $slug; }
function update_post_thumbnail_cache( $query ) {}
function get_post_thumbnail_id( $post ) { return 1 === $post->ID ? 11 : 0; }
function wp_get_attachment_image( $id, $size, $icon, $attrs ) {
	$width = 'medium' === $size ? 300 : 696;
	return '<img alt="" width="' . $width . '" src="/cover.jpg" sizes="' . esc_attr( $attrs['sizes'] ) . '">';
}
function paginate_links( $args ) {
	return '<a class="page-numbers" href="/page/2/?s=mag">2</a>';
}

$dir = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins';
require $dir . '/hs-archetypes/render-parts.php';
require $dir . '/hs-manacost-category-archive/archive.php';
require $dir . '/hs-manacost-category-archive/data.php';
require $dir . '/hs-manacost-category-archive/view.php';
require $dir . '/hs-article-cards/render.php';
function apply_filters( $hook, $value ) {
	foreach ( $GLOBALS['hooks'][ $hook ] ?? array() as $filter ) {
		$value = $filter( $value );
	}
	return $value;
}
require $dir . '/manacost-social-links.php';
require $dir . '/hs-manacost-search/ui.php';
HS_Search_Ui::register();

$kind     = $argv[1];
$articles = (int) ( $argv[2] ?? 3466 );
$comments = (int) ( $argv[3] ?? 1 );
$author   = new WP_User();
$term     = 'Маг "Лёд" & <А>';
$wp_query = new WP_Query();
if ( 'empty' === $kind ) {
	$wp_query->found_posts = $wp_query->max_num_pages = 0;
} else {
	$locked = new WP_Post( 3, 'Под паролем' );
	$locked->post_password = 'protected';
	$locked->post_content = 'Скрытый текст';
	$wp_query->posts = array( new WP_Post( 2, 'Маг &amp; лёд' ), new WP_Post( 1, 'Маг <А>' ), $locked );
}

$original = is_404() ? '404.php' : ( is_search() ? 'search.php' : ( is_author() ? 'author.php' : 'single.php' ) );
$template = $original;
foreach ( $GLOBALS['hooks']['template_include'] ?? array() as $filter ) {
	$template = $filter( $template );
}
if ( $original === $template ) {
	echo 'Newspaper/' . $original;
	return;
}
require $template;
