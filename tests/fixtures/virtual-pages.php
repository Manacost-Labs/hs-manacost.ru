<?php
/** Execute the query callbacks together, as on a site with all the tools enabled. */
define( 'ABSPATH', __DIR__ );

class WP_Query {
	public bool $is_home = true;
	public bool $is_archive = true;
	public bool $is_404 = true;
	public bool $is_singular = true;
	public bool $is_page = true;

	public function __construct( private array $vars, private bool $main = true ) {}
	public function is_main_query(): bool { return $this->main; }
	public function is_404(): bool { return $this->is_404; }
	public function get( string $name ) { return $this->vars[ $name ] ?? ''; }
}

function wp_unslash( $uri ) { return $uri; }
function wp_parse_url( $uri, $component ) { return parse_url( $uri, $component ); }
function get_option( $key ) {
	$GLOBALS['switch_reads'][] = $key;
	return $GLOBALS['disabled_option'] === $key;
}

$routes = array(
	'hs_archetypes'        => 'list',
	'hs_arena_card_tiers'  => 'all',
	'hs_arena_class_tiers' => 2,
	'hs_arena_legendaries' => 1,
	'hs_assemble'          => 1,
	'hs_bg_games'          => 1,
	'hs_bg_heroes'         => 1,
	'hs_bg_timewarp'       => 1,
	'hs_bg_video'          => 1,
	'hs_card_library'      => 1,
	'hs_expansions'        => 'expansions',
	'hs_matchups'          => 'wild',
);
foreach ( $routes as $key => $value ) {
	require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/' . str_replace( '_', '-', $key ) . '/page.php';
}

$posts = array( (object) array( 'ID' => 41 ) );
foreach ( $routes as $key => $value ) {
	$page = $key . '_Page';
	foreach ( array( new WP_Query( array( $key => $value ), false ), new WP_Query( array( $key => 0 ) ) ) as $query ) {
		$before = clone $query;
		$page::parse_query( $query );
		if ( $query != $before || $posts !== $page::posts_pre_query( $posts, $query ) ) {
			throw new RuntimeException( "$key changed a secondary or inactive query" );
		}
	}

	$query = new WP_Query( array( $key => $value ) );
	$before = clone $query;
	foreach ( array_keys( $routes ) as $other ) {
		if ( $key === $other ) {
			continue;
		}
		$other_page = $other . '_Page';
		$other_page::parse_query( $query );
		if ( $query != $before || $posts !== $other_page::posts_pre_query( $posts, $query ) || false !== $other_page::pre_handle_404( false, $query ) ) {
			throw new RuntimeException( "$other took over $key" );
		}
	}
	$page::parse_query( $query );
	if ( $query->is_home || $query->is_archive || $query->is_404 || $query->is_singular || $query->is_page
		|| $value !== $query->get( $key ) || array() !== $page::posts_pre_query( null, $query ) ) {
		throw new RuntimeException( "$key kept the guessed post or lost its route" );
	}
	// Newspaper can mark the Arena card list as a 404 after parse_query.
	$query->is_404 = 'hs_arena_card_tiers' === $key;
	if ( true !== $page::pre_handle_404( false, $query ) || $query->is_404 ) {
		throw new RuntimeException( "$key left the virtual page at 404" );
	}
}
$single = array( 'hs_assemble', 'hs_arena_legendaries', 'hs_bg_heroes', 'hs_bg_timewarp', 'hs_bg_video', 'hs_arena_class_tiers' );
foreach ( $single as $key ) {
	$page = $key . '_Page';
	$plain = array( 'pagename' => 'news' );
	$spoof = array( $key => 1 ) + $plain;
	$_SERVER['REQUEST_URI'] = '/wp-admin/edit.php';
	$GLOBALS['switch_reads'] = array();
	$GLOBALS['disabled_option'] = '';
	$wp_query = new WP_Query( $plain );
	$wp_query->is_404 = false;
	if ( $plain !== $page::request( $spoof ) || $page::current() || $GLOBALS['switch_reads'] ) {
		throw new RuntimeException( "$key changed unrelated routing or read its disable switch" );
	}
	foreach ( array( $page::PATH, rtrim( $page::PATH, '/' ) ) as $path ) {
		$_SERVER['REQUEST_URI'] = $path . '?utm_source=test';
		$expected = array( $key => 1 );
		$wp_query = new WP_Query( $expected );
		if ( $expected !== $page::request( $plain ) || $page::current() ) {
			throw new RuntimeException( "$key ignored a valid path or took over a 404" );
		}
		$wp_query->is_404 = false;
		if ( ! $page::current() ) {
			throw new RuntimeException( "$key lost its matching main query" );
		}
		$GLOBALS['disabled_option'] = $page::DISABLE_OPTION;
		if ( $plain !== $page::request( $spoof ) || $page::current() ) {
			throw new RuntimeException( "$key ignored its disable switch" );
		}
		$GLOBALS['disabled_option'] = '';
	}
	if ( $page::matches( $page::PATH . '/' ) || $page::matches( $page::PATH . 'more' ) ) {
		throw new RuntimeException( "$key accepted a malformed path" );
	}
}
echo "PASS\n";
