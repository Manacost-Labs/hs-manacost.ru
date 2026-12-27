<?php
/** Verify IndexPilot\Sitemap\NewsProvider excludes paywalled posts and honors indexpilot_news_sitemap_include_post. */
declare( strict_types=1 );

define( 'ABSPATH', '/' );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'ARRAY_A', 'ARRAY_A' );
define( 'OBJECT', 'OBJECT' );

function check( bool $ok, string $message ): void {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}

class WP_Post {
	public int $ID;
	public string $post_type     = 'post';
	public string $post_status   = 'publish';
	public string $post_password = '';
	public string $post_title;
	public string $post_content;

	public function __construct( int $id, string $title, string $content ) {
		$this->ID           = $id;
		$this->post_title   = $title;
		$this->post_content = $content;
	}
}

function wp_strip_all_tags( string $text ): string {
	return trim( strip_tags( $text ) );
}
function _prime_post_caches( array $ids, bool $update_term_cache = true, bool $update_meta_cache = true ): void {}
function get_post( $id ) {
	return $GLOBALS['posts'][ (int) $id ] ?? null;
}
function get_permalink( $post ): string {
	return $post instanceof WP_Post ? 'https://hs-manacost.ru/post-' . $post->ID . '/' : '';
}
function get_the_title( $post ): string {
	return $post instanceof WP_Post ? $post->post_title : '';
}
function has_shortcode( string $content, string $tag ): bool {
	return str_contains( $content, '[' . $tag );
}
function has_category( string $cat, $post = null ): bool {
	return $post instanceof WP_Post && in_array( $post->ID, $GLOBALS['vip_category_ids'], true ) && 'vip' === $cat;
}
function add_action( string $hook, $fn, int $priority = 10, int $args = 1 ): void {
	$GLOBALS['hooks'][ $hook ][ $priority ][] = $fn;
}
function add_filter( string $hook, $fn, int $priority = 10, int $args = 1 ): void {
	add_action( $hook, $fn, $priority, $args );
}
function apply_filters( string $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['hooks'][ $hook ] ) ) {
		return $value;
	}
	ksort( $GLOBALS['hooks'][ $hook ] );
	foreach ( $GLOBALS['hooks'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $fn ) {
			$value = $fn( $value, ...$args );
		}
	}
	return $value;
}

class wpdb {
	public string $posts = 'wp_posts';
	/** @var list<array<string, mixed>> */
	public array $rows = array();

	public function prepare( string $query, ...$args ): string {
		return $query;
	}

	/** @return list<array<string, mixed>> */
	public function get_results( string $query, $output = OBJECT ): array {
		return $this->rows;
	}
}

spl_autoload_register(
	static function ( string $class ): void {
		if ( ! str_starts_with( $class, 'IndexPilot\\' ) ) {
			return;
		}
		$rel  = str_replace( '\\', '/', substr( $class, strlen( 'IndexPilot\\' ) ) );
		$path = dirname( __DIR__, 2 ) . '/wordpress/plugins/indexpilot/src/' . $rel . '.php';
		if ( is_file( $path ) ) {
			require_once $path;
		}
	}
);

require_once dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-seo-audit/class-article.php';
HS_Manacost_SEO_Article::register();

$now = 1798380000;
$recent = gmdate( 'Y-m-d H:i:s', $now - 3600 );

$GLOBALS['posts'] = array(
	1 => new WP_Post( 1, 'Открытый гайд', 'Обычный текст гайда без замков.' ),
	2 => new WP_Post( 2, 'VIP через vip_locker', 'Тизер [vip_locker]Скрыто[/vip_locker]' ),
	3 => new WP_Post( 3, 'VIP через panelVIP', 'Тизер [panelVIP]Скрыто[/panelVIP]' ),
	4 => new WP_Post( 4, 'VIP по рубрике', 'Тизер без шорткода' ),
	5 => new WP_Post( 5, 'Цитата с block', 'Текст [quote_block]Цитата[/quote_block]' ),
);
$GLOBALS['vip_category_ids'] = array( 4 );

$db       = new wpdb();
$db->rows = array(
	array( 'ID' => 1, 'post_type' => 'post', 'post_date_gmt' => $recent ),
	array( 'ID' => 2, 'post_type' => 'post', 'post_date_gmt' => $recent ),
	array( 'ID' => 3, 'post_type' => 'post', 'post_date_gmt' => $recent ),
	array( 'ID' => 4, 'post_type' => 'post', 'post_date_gmt' => $recent ),
	array( 'ID' => 5, 'post_type' => 'post', 'post_date_gmt' => $recent ),
);

$settings = new IndexPilot\Settings\Settings(
	array(
		'post_type' => array(
			'post' => array( 'noindex' => false ),
		),
	)
);
$data     = new class() implements IndexPilot\Resolver\DataSource {
	public function meta( IndexPilot\Resolver\Context $context, string $key ): mixed { return ''; }
	public function text( IndexPilot\Resolver\Context $context, string $source ): string { return ''; }
	public function url( IndexPilot\Resolver\Context $context ): string { return 'https://hs-manacost.ru/post-' . $context->object_id . '/'; }
	public function paged_url( IndexPilot\Resolver\Context $context ): string { return $this->url( $context ); }
	public function is_private( IndexPilot\Resolver\Context $context ): bool { return false; }
	public function count( IndexPilot\Resolver\Context $context ): int { return -1; }
	public function image_id( IndexPilot\Resolver\Context $context ): int { return 0; }
};
$resolver = new IndexPilot\Resolver\MetaResolver( $settings, new IndexPilot\Variables\Renderer( new IndexPilot\Variables\VariableRegistry() ), $data );

$redirected = ( new ReflectionClass( IndexPilot\Redirects\RedirectedPosts::class ) )->newInstanceWithoutConstructor();
$r_map      = ( new ReflectionClass( IndexPilot\Redirects\RedirectedPosts::class ) )->getProperty( 'map' );
$r_map->setAccessible( true );
$r_map->setValue( $redirected, array() );

$provider = new IndexPilot\Sitemap\NewsProvider( $db, $resolver, $redirected );
$entries  = $provider->entries( array( 'post' ), $now );
$locs     = array_column( $entries, 'loc' );

check(
	array( 'https://hs-manacost.ru/post-1/', 'https://hs-manacost.ru/post-5/' ) === $locs,
	'Expected only open posts 1 and 5 in news sitemap, got: ' . implode( ', ', $locs )
);

echo "PASS\n";
