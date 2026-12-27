<?php
define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
require __DIR__ . '/provider.php';
function check( $ok, $message ) { if ( ! $ok ) { fwrite( STDERR, $message . PHP_EOL ); exit( 1 ); } }
function add_filter( $hook, $fn, $priority = 10 ) { $GLOBALS['hooks'][ $hook ][ $priority ][] = $fn; }
function add_action( ...$args ) { add_filter( ...$args ); }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = null ) {
	check( false === $autoload, 'Snapshots must not autoload' );
	$GLOBALS['options'][ $key ] = $value;
	return true;
}
function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
function wp_unslash( $s ) { return $s; }
function get_transient( $key ) { return false; }
function set_transient( ...$args ) {}
function delete_transient( ...$args ) {}
function do_action( $key, ...$args ) {
	foreach ( $GLOBALS['hooks'][ $key ] ?? array() as $callbacks ) {
		foreach ( $callbacks as $callback ) { $callback( ...$args ); }
	}
}
function wp_clear_scheduled_hook( $hook ) {}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function sanitize_text_field( $value ) { return trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $value ) ) ); }
function apply_filters( $key, $value ) {
	$groups = $GLOBALS['hooks'][ $key ] ?? array();
	ksort( $groups );
	foreach ( $groups as $callbacks ) {
		foreach ( $callbacks as $callback ) { $value = $callback( $value ); }
	}
	return $value;
}
function esc_html( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $value ) { return htmlspecialchars( (string) $value, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $value ) {
	$value = trim( (string) $value );
	if ( '' === $value || preg_match( '/^(?:javascript|data|vbscript):/i', $value ) ) {
		return '';
	}
	return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' );
}
function home_url( $path = '' ) { return 'https://hs-manacost.ru' . $path; }
function add_query_arg( $args, $url ) {
	$query = http_build_query( $args );
	return '' === $query ? $url : $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $query;
}
function wp_date( $format, $timestamp = null ) { return gmdate( $format, null === $timestamp ? time() : (int) $timestamp ); }
function plugin_dir_url( $file ) { return 'https://hs-manacost.ru/wp-content/mu-plugins/' . basename( dirname( $file ) ) . '/'; }
function hs_deck_tiles( $cards, $name ) { return ''; }
function hs_deck_view_switch( $flag = false ) { return ''; }
class HS_Soft_Nav {
	public static function region( string $key, string $html ): string { return $html; }
	public static function dependency(): array { return array(); }
	public static function enqueue_controls( string $handle ): void {}
}
class HS_Archetypes_Page {
	public static function disabled(): bool { return true; }
	public static function detail_url( string $format, string $slug ): string { return ''; }
}
class WP_Error {}
class Manacost_Koloda_API {
	public static string $mode = '';
	public static int $calls = 0;
	public static array $paths = array();
	public static function get( $path, $query ) {
		++self::$calls;
		self::$paths[] = $path;
		check( ! str_starts_with( $path, '/v1/leaderboards' ), 'Nickname-guessing leaderboard request forbidden: ' . $path );
		$data = streamers_response( $path );
		if ( 'paged' === self::$mode && '/v1/hsguru/streamers/snow_ice/decks' === $path ) {
			$data['meta']['count'] = 201;
			$data['data'] = array_fill( 0, $query['offset'] === 0 ? 200 : 1, $data['data'][0] );
			if ( $query['offset'] === 200 ) {
				$data['data'][0]['deck_code'] = 'AAECAf0EAA8BAgMEBQYHCAkKCwwNDg8A';
				$data['data'][0]['format'] = 'wild';
			}
		}
		switch ( self::$mode ) {
			case 'error': return new WP_Error();
			case 'empty': $data['data'] = array(); break;
			case 'old': $data['meta']['fetched_at'] = $data['meta']['observed_at'] = '2000-01-01T00:00:00Z'; break;
			case 'short': $data['meta']['count'] = 9; break;
			case 'dir_error':
				if ( '/v1/hsguru/streamers' === $path ) {
					return new WP_Error();
				}
				break;
		}
		return array( 'data' => $data, 'stale' => false );
	}
}
class HS_Archetypes_Names {
	public static function russian( string $value ): bool { return false; }
	public static function site_card( int $dbf, string $id = '' ): ?array { return null; }
	public static function mana( int $dbf ): ?int { return null; }
}
class HS_Archetypes_Seo {
	public static function breadcrumbs( string $id, array $trail ): array {
		return array( '@id' => $id, '@type' => 'BreadcrumbList', 'itemListElement' => $trail );
	}
}
$mu = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/';
require $mu . 'hs-archetypes/values.php';
require $mu . 'hs-archetypes/parse.php';
require $mu . 'hs-archetypes/data.php';
require $mu . 'hs-archetypes/render-parts.php';
if ( is_file( $mu . 'hs-streamers.php' ) ) { require $mu . 'hs-streamers.php'; }
check( isset( $hooks['pre_handle_404'][20] ), 'No streamers route after Newspaper 404 handling' );
function route( $url ) {
	$_SERVER['REQUEST_URI'] = $url;
	return HS_Streamers_Page::request( array( 'other' => 1 ) );
}
check( isset( route( '/else/' )['other'] ), 'Foreign route intercepted' );
check( isset( route( '/streamers/' )['hs_streamers'] ), 'Missing catalogue' );
check( isset( route( '/streamers/foo/bar/' )['error'] ), 'Invalid subpath accepted' );
HS_Streamers_Sync::run();
check( isset( route( '/streamers/snow_ice/' )['hs_streamers'] ), 'Missing profile' );
check( isset( route( '/streamers/sparse_player/' )['hs_streamers'] ), 'Missing sparse profile' );
check( isset( route( '/streamers/unknown/' )['error'] ), 'Unknown profile accepted' );
$snapshot = get_option( 'hs_streamers_index' );
check( isset( $snapshot['players']['snow_ice'] ), 'Provider row missing' );
check( ! str_contains( serialize( $snapshot ), 'invalid.example' ), 'Foreign avatar accepted' );
check( ! str_contains( serialize( $snapshot ), 'javascript:' ), 'Unsafe javascript URL accepted' );
check( ! str_contains( serialize( $snapshot ), 'evil.example' ), 'Unvetted domain accepted' );
check( ! str_contains( serialize( $snapshot ), 'gaming.amazon.com' ), 'Non-social link accepted' );
check( ! str_contains( serialize( $snapshot ), 'user:pass@' ), 'Credentialed URL accepted' );
check( ! str_contains( serialize( $snapshot ), 'http://x.com' ), 'Insecure HTTP URL accepted' );
check( ! str_contains( serialize( $snapshot ), '<script>' ), 'Raw script tag persisted in description' );

// Normalized real social links without duplicates.
$snow_links = $snapshot['players']['snow_ice']['links'] ?? array();
check( ( $snow_links['youtube'] ?? '' ) === 'https://www.youtube.com/@snow_ice', 'Missing normalized YouTube link' );
check( ( $snow_links['x'] ?? '' ) === 'https://x.com/snow_ice_hs', 'Missing normalized X link' );
check( ( $snow_links['telegram'] ?? '' ) === 'https://t.me/snow_ice_hs', 'Missing normalized Telegram link' );
check( ( $snow_links['discord'] ?? '' ) === 'https://discord.gg/snowice', 'Missing normalized Discord link' );
check( ( $snow_links['vk'] ?? '' ) === 'https://vk.com/snow_ice', 'Missing normalized VK link' );
check( ( $snow_links['boosty'] ?? '' ) === 'https://boosty.to/snow_ice', 'Missing normalized Boosty link' );
check( ( $snow_links['kick'] ?? '' ) === 'https://kick.com/snow_ice', 'Missing normalized Kick link' );
check( ! isset( $snow_links['twitter.com'] ) && ! isset( $snow_links['discord.com'] ), 'Duplicate platform links not deduplicated' );
check( 'sparse_player' === ( $snapshot['players']['sparse_player']['login'] ?? '' ), 'Empty login did not fall back to slug' );

// Transient directory failure must preserve index and facets.
$facets_before = get_option( 'hs_streamers_facets' );
foreach ( array( 'empty', 'error', 'old', 'short', 'dir_error' ) as $mode ) {
	Manacost_Koloda_API::$mode = $mode;
	HS_Streamers_Sync::run();
	check( get_option( 'hs_streamers_index' ) === $snapshot, "Replaced good data with $mode" );
	check( get_option( 'hs_streamers_facets' ) === $facets_before, "Wiped facets on $mode" );
}
Manacost_Koloda_API::$mode = '';

// Staler recent_decks must NOT overwrite newer history deck with the same code.
$options['hs_streamers_decks_snow_ice']['decks'][0]['wins']   = 15;
$options['hs_streamers_decks_snow_ice']['decks'][0]['played'] = time() - 10;
$merged_view = HS_Streamers_Data::view( 'snow_ice', array() );
check( 15 === $merged_view['rows'][0]['wins'], 'Staler recent_decks overwrote newer history deck' );

// Restore original synced wins for rendering checks.
$options['hs_streamers_decks_snow_ice']['decks'][0]['wins'] = 9;

$calls = Manacost_Koloda_API::$calls;
$view  = HS_Streamers_Data::view( '', array( 'q' => 'snow', 'language' => 'ru', 'live' => '1' ) );
check( count( $view['rows'] ) === 1, 'Fresh live channel missing' );

// Directory rendering: live block links known streamer to standalone profile, no double spaces.
HS_Streamers_Page::$slug = '';
$dir_view                = HS_Streamers_Data::view( '', array() );
HS_Streamers_Page::$view = $dir_view;
$dir_html                = HS_Streamers_Render::page( $dir_view, array() );
check( str_contains( $dir_html, 'https://hs-manacost.ru/streamers/snow_ice/' ), 'Directory missing profile link' );
check( str_contains( $dir_html, 'https://www.twitch.tv/external_live' ), 'Live non-directory streamer missing Twitch link' );
check( ! str_contains( $dir_html, '·  Ladder' ), 'Broken empty mode spacing in broadcasts' );

// Rich profile rendering: real date-based SVG charts, real social links with human labels, VOD, no nickname guess.
HS_Streamers_Page::$slug = 'snow_ice';
$snow_view               = HS_Streamers_Data::view( 'snow_ice', array() );
HS_Streamers_Page::$view = $snow_view;
$snow_html               = HS_Streamers_Render::page( $snow_view, array() );
check( ! str_contains( $snow_html, 'В таблице по нику' ), 'Nickname guess still rendered' );
check( ! str_contains( $snow_html, '>youtube.com<' ) && ! str_contains( $snow_html, '>t.me<' ), 'Raw domains rendered as social labels' );
check( str_contains( $snow_html, '>YouTube<' ) && str_contains( $snow_html, '>Telegram<' ) && str_contains( $snow_html, '>Discord<' ) && str_contains( $snow_html, '>Boosty<' ), 'Human social link labels missing' );
check( str_contains( $snow_html, 'id="hs-stream-charts"' ), 'Missing streamer charts section' );
check( preg_match( '/data-chart="rank".*?<polyline[^>]+points="([^"]+)"/s', $snow_html, $rank_match ) === 1, 'Missing date-based rank SVG chart' );
// Verify real calendar-date spacing: 3 points at -9d, -2d, 0d -> gap1=7d (77.78%), gap2=2d (22.22%), so middle x must be ~777.8, NOT 500!
$rank_pts = preg_split( '/\s+/', trim( $rank_match[1] ) );
check( count( $rank_pts ) === 3, 'Expected 3 date points on rank chart' );
$mid_x = (float) explode( ',', $rank_pts[1] )[0];
check( $mid_x > 700 && $mid_x < 850, 'Rank chart is not date-scaled (middle x=' . $mid_x . ')' );
// Better rank (#23 at end) must be higher (smaller SVG y) than worse rank (#120 at start).
$first_y = (float) explode( ',', $rank_pts[0] )[1];
$last_y  = (float) explode( ',', $rank_pts[2] )[1];
check( $last_y < $first_y, 'Rank chart Y-axis not inverted (better rank must be higher)' );
check( preg_match( '/data-chart="winrate".*?<polyline[^>]+points="([^"]+)"/s', $snow_html ) === 1, 'Missing date-based winrate SVG chart' );
check( str_contains( $snow_html, 'data-chart="classes"' ), 'Missing class distribution chart' );
check( str_contains( $snow_html, 'Топ-25 Легенды на ДК' ), 'VOD title missing' );
check( ! str_contains( $snow_html, '<script>' ), 'XSS leaked into profile HTML' );

// Five observations near one edge must not place overlapping date labels there.
foreach ( array( array( 0, 1, 2, 3, 100 ), array( 0, 97, 98, 99, 100 ), array( 0, 1, 2, 50, 100 ) ) as $days ) {
	$points = array();
	foreach ( $days as $day ) {
		$points[] = array( 'played' => 1704067200 + $day * DAY_IN_SECONDS, 'peak' => 4 + $day, 'wins' => 5, 'losses' => 4 ) + $snow_view['filtered'][0];
	}
	$chart = HS_Streamers_Charts::render( $points, array() );
	preg_match_all( '/class="hs-stream-plot__x" style="left:([0-9.]+)%"/', $chart, $mid_labels );
	check( $mid_labels[1] === ( in_array( 50, $days, true ) ? array( '50', '50' ) : array() ), 'Middle date labels must stay clear of both end dates' );
	check( substr_count( $chart, 'hs-stream-plot__dot' ) === 10, 'Keep all rank and win-rate observations' );
}

// Sparse profile: honest empty states for charts and extra socials, valid Twitch URL fallback, no fake polyline or 0% winrate.
HS_Streamers_Page::$slug = 'sparse_player';
$sparse_view             = HS_Streamers_Data::view( 'sparse_player', array() );
HS_Streamers_Page::$view = $sparse_view;
$sparse_html             = HS_Streamers_Render::page( $sparse_view, array() );
check( str_contains( $sparse_html, 'https://www.twitch.tv/sparse_player' ), 'Broken Twitch URL for fallback login' );
check( str_contains( $sparse_html, 'Другие соцсети в профиле канала не указаны' ), 'Missing honest empty state for socials' );
check( ! str_contains( $sparse_html, '<polyline' ), 'Fake chart line rendered for sparse profile without data' );
check( str_contains( $sparse_html, 'нет данных о рангах' ), 'Missing honest empty state for rank chart' );
check( str_contains( $sparse_html, 'Нет данных о победах' ), 'Missing honest empty state for winrate chart' );

// Single-day ranked profile: honest 1-day summary, no fake 2-point polyline.
HS_Streamers_Page::$slug = 'single_day_pro';
$one_view                = HS_Streamers_Data::view( 'single_day_pro', array() );
HS_Streamers_Page::$view = $one_view;
$one_html                = HS_Streamers_Render::page( $one_view, array() );
check( ! str_contains( $one_html, '<polyline' ), 'Fake chart line rendered for single-day profile' );
check( str_contains( $one_html, '#15' ), 'Single-day confirmed rank missing' );
check( str_contains( $one_html, '5–2' ), 'Single-day confirmed record missing' );

// Schema.org ProfilePage mainEntity includes sameAs with vetted links.
HS_Streamers_Page::$slug = 'snow_ice';
HS_Streamers_Page::$view = $snow_view;
$graph                   = new class() {
	public array $items = array(
		'webpage' => array( '@id' => 'https://hs-manacost.ru/streamers/snow_ice/#webpage' ),
	);
	public function add( array $node ): void { $this->items[ $node['@id'] ?? 'other' ] = $node; }
	public function nodes(): array { return array_values( $this->items ); }
};
HS_Streamers_Seo::graph( $graph );
$webpage = $graph->items['https://hs-manacost.ru/streamers/snow_ice/#webpage'];
check( in_array( 'https://www.twitch.tv/snow_ice', $webpage['mainEntity']['sameAs'] ?? array(), true ), 'ProfilePage schema missing Twitch sameAs' );
check( in_array( 'https://www.youtube.com/@snow_ice', $webpage['mainEntity']['sameAs'] ?? array(), true ), 'ProfilePage schema missing YouTube sameAs' );

// Existing expiry, filtering, paging and kill-switch checks.
$options['hs_streamers_live']['observed'] = 1;
check( ! HS_Streamers_Data::view( '', array( 'live' => '1' ) )['rows'], 'Expired live observation shown' );
check( ! HS_Streamers_Data::view( 'snow_ice', array( 'format' => 'wild' ) )['rows'], 'Wrong format' );
$profile = HS_Streamers_Data::view( 'snow_ice', array( 'class' => 'deathknight' ) );
check( 9 === $profile['rows'][0]['wins'], 'Profile deck missing' );
check( 15 === $profile['week']['wins'], 'Week summary mismatch' );
check( $calls === Manacost_Koloda_API::$calls, 'Rendering made network requests' );
Manacost_Koloda_API::$mode = 'paged';
HS_Streamers_Sync::run();
check( 1 === HS_Streamers_Data::view( 'snow_ice', array( 'format' => 'wild' ) )['total'], 'Missing deck beyond first 200' );
check( 2 === HS_Streamers_Data::view( '', array( 'format' => 'wild' ) )['total'], 'Directory lost active decks outside recent preview' );
$calls = Manacost_Koloda_API::$calls;
$options['hs_streamers_disabled'] = true;
check( isset( route( '/streamers/' )['error'] ), 'Switch ignored' );
HS_Streamers_Sync::run();
check( $calls === Manacost_Koloda_API::$calls, 'Render or disabled cron made network requests' );
require_once $mu . 'hs-leaderboards.php';
check( '' === HS_Tool_Controls::players( 'leaderboards' ), 'Disabled profile link must disappear' );
unset( $options['hs_streamers_disabled'] );
$nav = HS_Tool_Controls::players( 'streamers' );
check( str_contains( $nav, '/leaderboards/' ) && str_contains( $nav, '/streamers/' ), 'Both tools must be linked after enabling' );
$options['hs_leaderboards_disabled'] = true;
check( '' === HS_Tool_Controls::players( 'streamers' ), 'Disabled ranking link must disappear' );
function rocket_clean_files( $urls ) { $GLOBALS['purged'] = array_merge( $GLOBALS['purged'] ?? array(), $urls ); }
foreach ( array( HS_Streamers_Page::class, HS_Leaderboards_Page::class ) as $page ) {
	$purged = array();
	$page::switched();
	foreach ( array( 'https://hs-manacost.ru', 'https://hs-manacost.com' ) as $host ) {
		foreach ( array( '/leaderboards/', '/streamers/', '/streamers/snow_ice/' ) as $path ) {
			check( in_array( $host . $path, $purged, true ), $page . ' left stale player navigation on ' . $host . $path );
		}
	}
}
echo "PASS\n";
