<?php
define( 'ABSPATH', __DIR__ );
define( 'DAY_IN_SECONDS', 86400 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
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
function apply_filters( $key, $value, ...$arguments ) {
	$groups = $GLOBALS['hooks'][ $key ] ?? array();
	ksort( $groups );
	foreach ( $groups as $callbacks ) {
		foreach ( $callbacks as $callback ) { $value = $callback( $value, ...$arguments ); }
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
function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
function plugin_dir_url( $file ) { return 'https://hs-manacost.ru/wp-content/mu-plugins/' . basename( dirname( $file ) ) . '/'; }
function hs_deck_tiles( $cards, $name ) { return ''; }
function hs_deck_view_switch() { return ''; }
final class HS_Category_Archive {
	public static function art( $key, $base ) { return array( 'kind' => 'own', 'src' => "/heads/$key-960.webp", 'srcset' => "/heads/$key-960.webp 960w", 'sizes' => '960px', 'width' => 960, 'height' => 260 ); }
}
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
	public static bool $fresh = false;
	public static int $calls = 0;
	public static array $paths = array();
	public static function get( $path, $query ) {
		++self::$calls;
		self::$paths[] = $path;
		check( ! str_starts_with( $path, '/v1/leaderboards' ), 'Nickname-guessing leaderboard request forbidden: ' . $path );
		if ( ! self::$fresh && '/datasets/hsreplay_streamer_decks' === $path ) {
			return new WP_Error();
		}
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
			case 'bad_row':
				if ( '/v1/hsguru/streamers' === $path ) {
					$data['data'][]        = array(
						'slug'         => 'broken_channel',
						'display_name' => 'Broken',
						'recent_decks' => array(),
					);
					$data['meta']['count'] = count( $data['data'] );
				}
				break;
			case 'mixed_case':
				if ( '/v1/hsguru/streamers/snow_ice/decks' === $path ) {
					$data['streamer']['slug'] = 'Snow_Ice';
				}
				break;
			case 'slow_paged':
				if ( '/v1/hsguru/streamers/pocketbacon_tv/decks' === $path ) {
					$data['meta']['count'] = 400;
					$data['data']          = array_fill( 0, 200, $data['data'][0] );
					usleep( 1100000 );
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
check( preg_match( '/<h1[^>]*>.*Snow Ice.*<\/h1>.*class="hs-stream-facts"/s', $snow_html ) === 1, 'Profile masthead lacks the name or its numbers' );
check( preg_match( '~hs-cat-head--class"><img class="hs-cat-head__art" src="[^"]+/art/class-[a-z]+\.webp" width="512" height="512"~', $snow_html ) === 1, 'The profile shows its own hero, not the head of the class' );
$skin = ( new ReflectionMethod( HS_Streamers_Render::class, 'hero_image' ) )->invoke( null, 'druid', 'https://art.hearthstonejson.com/v1/512x/HERO_06ba.webp' );
check( 'own' === $skin['kind'] && str_contains( $skin['scene'], '<img src="https://art.hearthstonejson.com/v1/512x/HERO_06ba.webp"' ) && str_contains( $skin['scene'], ';--x:' ) && str_contains( $skin['scene'], '/locations/druid-' ), 'A skin stands before a location of its class, its face in place' );
check( str_contains( $snow_html, 'id="hs-stream-decks"' ), 'Missing deck section, the target of the directory links' );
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
check( str_contains( $snow_html, 'data-chart="classes"' ), 'Missing class distribution chart' );
check( ! str_contains( $snow_html, '<script>' ), 'XSS leaked into profile HTML' );

// The rank scale is logarithmic and every day keeps its own point with a date.
$points = array();
foreach ( array( 0, 1, 2, 50, 100 ) as $index => $day ) {
	$points[] = array( 'played' => 1704067200 + $day * DAY_IN_SECONDS, 'peak' => array( 1000, 100, 100, 10, 100 )[ $index ], 'latest' => null, 'wins' => 5, 'losses' => 4 ) + $snow_view['filtered'][0];
}
$chart = HS_Streamers_Charts::render( $points, true );
check( substr_count( $chart, '<i ' ) === 5 && str_contains( $chart, 'title="02.01 · #100"' ), 'Keep all rank observations with their dates' );
check( str_contains( $chart, 'points="0,1000 10,500 20,500 500,0 1000,500"' ), 'Rank scale must be logarithmic' );
check( str_contains( $chart, 'data-chart="classes"' ) && str_contains( $chart, '45 игр' ) && str_contains( $chart, '>56%<' ), 'Class results must sum games' );
check( str_contains( HS_Streamers_Charts::render( $points, false ), 'data-chart="archetypes"' ), 'A selected class must list its archetypes' );
check( '' === HS_Streamers_Charts::render( array(), true ), 'No decks, no side sections' );

// A deck tells when it was played, the place and the recording.
$played = HS_Streamers_Parts::played( array( 'vod' => 'https://www.twitch.tv/videos/1', 'vod_title' => 'Топ-25 Легенды на ДК' ) + $points[0] );
check( str_contains( $played, '#1' ) && str_contains( $played, '>Запись</a>' ) && str_contains( $played, 'Топ-25 Легенды на ДК' ), 'Date, place or VOD link missing' );
check( ! str_contains( HS_Streamers_Parts::played( array( 'played' => 1704067200 ) ), '·' ), 'Unknown place and recording must not be shown' );
check( '' === HS_Streamers_Parts::result( array( 'wins' => 1, 'losses' => 0 ), HS_Streamers_Charts::MIN_GAMES ), 'A tiny sample must not show a win rate' );
check( 'mage' === HS_Streamers_Parts::favourite( array( array( 'class' => 'druid' ), array( 'class' => 'mage' ), array( 'class' => 'mage' ) ) ), 'Favourite class is the most played one' );

// Sparse profile: no empty sections, valid Twitch URL fallback, no fake polyline or 0% winrate.
HS_Streamers_Page::$slug = 'sparse_player';
$sparse_view             = HS_Streamers_Data::view( 'sparse_player', array() );
HS_Streamers_Page::$view = $sparse_view;
$sparse_html             = HS_Streamers_Render::page( $sparse_view, array() );
check( str_contains( $sparse_html, 'https://www.twitch.tv/sparse_player' ), 'Broken Twitch URL for fallback login' );
check( str_contains( HS_Streamers_Render::page( array_merge( $sparse_view, array( 'favourites' => array() ) ), array() ), 'src="/heads/streamers-960.webp"' ), 'A profile without decks keeps the head of the section' );
check( ! str_contains( $sparse_html, '<polyline' ), 'Fake chart line rendered for sparse profile without data' );
check( ! str_contains( $sparse_html, 'data-chart="rank"' ), 'Rank section without ranks' );

// Single-day ranked profile: honest 1-day summary, no fake 2-point polyline.
HS_Streamers_Page::$slug = 'single_day_pro';
$one_view                = HS_Streamers_Data::view( 'single_day_pro', array() );
HS_Streamers_Page::$view = $one_view;
$one_html                = HS_Streamers_Render::page( $one_view, array() );
check( ! str_contains( $one_html, '<polyline' ), 'Fake chart line rendered for single-day profile' );
check( str_contains( $one_html, '#15' ), 'Single-day confirmed rank missing' );
check( str_contains( $one_html, '71%' ) || str_contains( $one_html, '71,4%' ), 'Single-day confirmed result missing' );

// Partial history profile (like live /streamers/thijs/: 163 total decks, only 2 saved preview decks):
// metrics must be clearly scoped to saved decks, never implying 163, with freshness & partial notice.
$saved_bacon_history = $options['hs_streamers_decks_pocketbacon_tv'] ?? null;
unset( $options['hs_streamers_decks_pocketbacon_tv'] );
HS_Streamers_Page::$slug = 'pocketbacon_tv';
$partial_view            = HS_Streamers_Data::view( 'pocketbacon_tv', array() );
HS_Streamers_Page::$view = $partial_view;
$partial_html            = HS_Streamers_Render::page( $partial_view, array() );
check( ! $partial_view['history_loaded'], 'Partial profile should report history_loaded=false' );
check( 2 === (int) ( $partial_view['summary']['stored'] ?? 0 ), 'Partial profile stored deck count mismatch' );
check( str_contains( $partial_html, '2 из 163' ), 'Partial profile must clearly scope saved vs total decks (2 из 163)' );
check( str_contains( $partial_html, 'только по этим 2' ) || str_contains( $partial_html, 'по 2 из 163' ), 'Partial profile must clarify metrics cover only saved decks' );
// Stale loaded history: history loaded earlier than newer directory activity must report history freshness & lag.
if ( is_array( $saved_bacon_history ) ) {
	$options['hs_streamers_decks_pocketbacon_tv']                = $saved_bacon_history;
	$options['hs_streamers_decks_pocketbacon_tv']['fetched']     = time() - 3 * DAY_IN_SECONDS;
	$options['hs_streamers_decks_pocketbacon_tv']['complete']    = false;
	$stale_view                                                  = HS_Streamers_Data::view( 'pocketbacon_tv', array() );
	HS_Streamers_Page::$view                                     = $stale_view;
	$stale_html                                                  = HS_Streamers_Render::page( $stale_view, array() );
	check( ! empty( $stale_view['history_stale'] ), 'Stale/incomplete loaded history must be flagged' );
	check( str_contains( $stale_html, 'История' ), 'Loaded history must show freshness details' );
	$options['hs_streamers_decks_pocketbacon_tv'] = $saved_bacon_history;
}

// Filtered profile sample: strictly scoped stats (no profile-wide best rank leak!), reset link, honest empty state.
HS_Streamers_Page::$slug = 'snow_ice';
$mage_args               = array( 'format' => 'standard', 'class' => 'mage' );
$mage_view               = HS_Streamers_Data::view( 'snow_ice', $mage_args );
HS_Streamers_Page::$view = $mage_view;
$mage_html               = HS_Streamers_Render::page( $mage_view, $mage_args );
check( ! empty( $mage_view['is_filtered'] ), 'Filtered profile must set is_filtered=true' );
check( 1 === (int) ( $mage_view['filtered_summary']['stored'] ?? -1 ), 'Filtered summary count mismatch' );
check( 120 === ( $mage_view['filtered_summary']['best'] ?? null ), 'Filtered summary leaked unfiltered best rank instead of #120' );
check( str_contains( $mage_html, 'data-chart="archetypes"' ), 'Class filter must show archetypes' );
check( str_contains( $mage_html, 'hs-stream-sample' ), 'Filtered profile missing scoped sample summary' );
check( str_contains( $mage_html, 'Сбросить' ), 'Filtered profile missing filter reset link' );
$wild_args               = array( 'format' => 'wild' );
$wild_view               = HS_Streamers_Data::view( 'snow_ice', $wild_args );
HS_Streamers_Page::$view = $wild_view;
$wild_html               = HS_Streamers_Render::page( $wild_view, $wild_args );
check( 0 === (int) ( $wild_view['filtered_summary']['stored'] ?? -1 ), 'Empty filtered summary should have 0 stored decks' );
check( array_key_exists( 'best', $wild_view['filtered_summary'] ) && null === $wild_view['filtered_summary']['best'], 'Empty filtered summary leaked rank' );
check( str_contains( $wild_html, 'Ничего не найдено' ) && str_contains( $wild_html, 'Сбросить фильтры' ) && ! str_contains( $wild_html, 'data-chart' ), 'Empty selection needs only a way back' );

// Directory discovery: normalized search (spaces/underscores, login), relevance ordering, full-directory JSON index, direct links.
HS_Streamers_Page::$slug = '';
$search_space            = HS_Streamers_Data::view( '', array( 'q' => 'pocketbacon tv' ) );
check( 1 === count( $search_space['rows'] ) && 'pocketbacon_tv' === $search_space['rows'][0]['slug'], 'Space-separated search failed to find underscore slug' );
$search_compact          = HS_Streamers_Data::view( '', array( 'q' => 'pocketbacontv' ) );
check( 1 === count( $search_compact['rows'] ) && 'pocketbacon_tv' === $search_compact['rows'][0]['slug'], 'Compact search failed to find underscore slug' );
$search_login            = HS_Streamers_Data::view( '', array( 'q' => 'pocketbacon_live' ) );
check( 1 === count( $search_login['rows'] ) && 'pocketbacon_tv' === $search_login['rows'][0]['slug'], 'Search failed to match distinct Twitch login' );
$dir_full_view           = HS_Streamers_Data::view( '', array() );
HS_Streamers_Page::$view = $dir_full_view;
$dir_full_html           = HS_Streamers_Render::page( $dir_full_view, array() );
check( str_contains( $dir_full_html, 'id="hs-streamers-dir-index"' ), 'Directory missing embedded local search index' );
check( str_contains( $dir_full_html, '"pocketbacon_tv"' ), 'Directory local search index missing channel' );

// Stable direct links: distinct login resolves to canonical slug; archived profile with saved history stays 200 after leaving 30d index.
check( 'pocketbacon_tv' === ( route( '/streamers/pocketbacon_live/' )['hs_streamers'] ?? '' ), 'Direct link by distinct Twitch login failed to resolve' );
$saved_index = $options['hs_streamers_index'];
unset( $options['hs_streamers_index']['players']['pocketbacon_tv'] );
check( 'pocketbacon_tv' === ( route( '/streamers/pocketbacon_tv/' )['hs_streamers'] ?? '' ), 'Archived streamer with saved history returned 404 instead of stable direct link' );
$archived_view           = HS_Streamers_Data::view( 'pocketbacon_tv', array() );
HS_Streamers_Page::$slug = 'pocketbacon_tv';
HS_Streamers_Page::$view = $archived_view;
$archived_html           = HS_Streamers_Render::page( $archived_view, array() );
check( ! empty( $archived_view['archived'] ) && 2 === (int) $archived_view['total'], 'Archived profile failed to render saved decks' );
check( str_contains( $archived_html, '30 дней' ), 'Archived profile missing 30-day inactivity notice' );
$options['hs_streamers_index'] = $saved_index;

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
check( $calls === Manacost_Koloda_API::$calls, 'Rendering made network requests' );

// Real sync bugs: unsorted history decks sorted newest-first, bad directory row skipped, mixed-case slug accepted, missing history prioritized.
check( ( $options['hs_streamers_decks_pocketbacon_tv']['decks'][0]['played'] ?? 0 ) >= ( $options['hs_streamers_decks_pocketbacon_tv']['decks'][1]['played'] ?? 0 ), 'Unsorted /decks response not sorted newest-first' );
Manacost_Koloda_API::$mode                = 'bad_row';
$options['hs_streamers_index']['fetched'] = 1;
HS_Streamers_Sync::run();
check( ( $options['hs_streamers_index']['fetched'] ?? 0 ) > 1 && isset( $options['hs_streamers_index']['players']['snow_ice'] ), 'One invalid streamer row froze entire directory refresh' );
Manacost_Koloda_API::$mode = 'mixed_case';
unset( $options['hs_streamers_decks_snow_ice'], $options['hs_streamers_facets']['snow_ice'] );
HS_Streamers_Sync::run();
check( isset( $options['hs_streamers_decks_snow_ice']['decks'] ), 'Mixed-case streamer.slug rejected valid history sync' );
$saved_opts = $options;
$big_map    = array();
$big_facets = array();
for ( $idx = 1; $idx <= 20; ++$idx ) {
	$key                = sprintf( 'chan_%02d', $idx );
	$big_map[ $key ]    = array( 'slug' => $key, 'login' => $key, 'name' => 'Chan ' . $idx ) + $options['hs_streamers_index']['players']['snow_ice'];
	$big_facets[ $key ] = array( 'standard:deathknight' => array( 'format' => 'standard', 'class' => 'deathknight', 'name' => 'Blood DK', 'peak' => 23, 'played' => time() ) );
}
$big_map['pocketbacon_tv']      = $options['hs_streamers_index']['players']['pocketbacon_tv'];
$options['hs_streamers_index']  = array( 'players' => $big_map, 'fetched' => time() + 60 );
$options['hs_streamers_facets'] = $big_facets;
$options['hs_streamers_cursor'] = 0;
unset( $options['hs_streamers_decks_pocketbacon_tv'] );
Manacost_Koloda_API::$mode      = 'dir_error';
HS_Streamers_Sync::run();
check( isset( $options['hs_streamers_decks_pocketbacon_tv']['decks'] ), 'Missing history at end of directory was not prioritized ahead of synced channels' );
$options                   = $saved_opts;
Manacost_Koloda_API::$mode = '';

// Aborted first queued streamer must still advance rotation cursor so subsequent channels are not starved.
$slow_map = array(
	'pocketbacon_tv' => $options['hs_streamers_index']['players']['pocketbacon_tv'],
	'snow_ice'       => $options['hs_streamers_index']['players']['snow_ice'],
);
$slow_facets = array();
$sync_method = new ReflectionMethod( HS_Streamers_Sync::class, 'sync_histories' );
$batch_method = new ReflectionMethod( HS_Streamers_Sync::class, 'select_batch' );
Manacost_Koloda_API::$mode = 'slow_paged';
$slow_res = $sync_method->invokeArgs( null, array( $slow_map, &$slow_facets, 0, time(), 1 ) );
Manacost_Koloda_API::$mode = '';
check( 1 === (int) ( $slow_res['advance'] ?? 0 ) && empty( $slow_res['updated'] ), 'Aborted first streamer did not advance history cursor' );
$next_queue = $batch_method->invoke( null, $slow_map, $slow_facets, 1, time() );
check( 'snow_ice' === ( $next_queue[0]['slug'] ?? '' ), 'Advanced cursor did not rotate past aborted streamer' );

Manacost_Koloda_API::$mode = 'paged';
HS_Streamers_Sync::run();
check( 1 === HS_Streamers_Data::view( 'snow_ice', array( 'format' => 'wild' ) )['total'], 'Missing deck beyond first 200' );
check( 2 === HS_Streamers_Data::view( '', array( 'format' => 'wild' ) )['total'], 'Directory lost active decks outside recent preview' );
$calls = Manacost_Koloda_API::$calls;
$options['hs_streamers_disabled'] = true;
check( isset( route( '/streamers/' )['error'] ), 'Switch ignored' );
HS_Streamers_Sync::run();
check( $calls === Manacost_Koloda_API::$calls, 'Render or disabled cron made network requests' );
unset( $options['hs_streamers_disabled'] );

// The leaderboard shows the picture of a streamer next to the nickname; the switch purges own pages only.
$options['hs_streamers_index']['players']['snow_ice']['avatar'] = 'https://static-cdn.jtvnw.net/snow.png';
require_once $mu . 'hs-leaderboards.php';
$faces = apply_filters( 'hs_leaderboards_faces', array() );
check( 'https://static-cdn.jtvnw.net/snow.png' === ( $faces['snowice']['avatar'] ?? '' ) && 23 === ( $faces['snowice']['best'] ?? 0 ), 'Leaderboard faces need the picture and the best rank' );
check( 'https://hs-manacost.ru/streamers/snow_ice/' === ( $faces['snowice']['url'] ?? '' ), 'A streamer in the leaderboard leads to the channel page' );

// A ladder player gets the decks of the feed and of the channel, without repeats, the viewed mode first.
function _prime_post_caches( $ids ) {}
function get_post( $id ) {
	return (object) array( 'ID' => $id, 'post_title' => 'Колода ' . $id, 'post_status' => 12 === $id ? 'draft' : 'publish', 'post_password' => 13 === $id ? 'secret' : '' );
}
function get_post_time( $format, $gmt, $post ) { return 1700000000 + $post->ID; }
function get_the_title( $post ) { return 'Колода ' . $post->ID; }
function get_permalink( $post ) { return 'https://hs-manacost.ru/decks/' . $post->ID . '/'; }
function get_the_terms( $id, $taxonomy ) { return 14 === $id ? false : array( (object) array( 'name' => 'Рыцарь Смерти' ) ); }
function get_post_meta( $id, $key, $single ) {
	if ( in_array( $key, array( '_hide_from_feed', '_hs_deck_archived' ), true ) ) {
		return ( array( 16 => '_hide_from_feed', 17 => '_hs_deck_archived' )[ $id ] ?? '' ) === $key ? '1' : '0';
	}
	$meta = array( '_deck_peak' => '#3 Legend', '_deck_wins' => '30', '_deck_losses' => '10' );
	return '_deck_code' === $key ? $GLOBALS['feed_codes'][ $id ] : ( $meta[ $key ] ?? '' );
}
$own        = HS_Streamers_Data::view( 'snow_ice', array() )['filtered'];
$feed_codes = array_fill( 11, 7, 'AAEBAf0EAA8BAgMEBQYHCAkKCwwNDg8A' );
$feed_codes[15] = 'broken';
$options['hs_leaderboards_decks'] = array( 'snowice' => array( 11, 12, 13, 14, 15, 16, 17 ) );
$captured = array();
$capture  = static function ( $html, $request = array() ) use ( &$captured ): string {
	$captured = $request['rows'];
	return '<div>decks</div>';
};
add_filter( 'hs_decks_embed', $capture );
$section = HS_Leaderboards_Decks::section( 'Snow_Ice', 'wild', $faces['snowice'] );
$codes   = array_column( $captured, 'code' );
check( $own && count( $codes ) === count( array_unique( $codes ) ) && count( $codes ) <= 6, 'Repeated or unbounded decks of a ladder player' );
check( in_array( 'AAEBAf0EAA8BAgMEBQYHCAkKCwwNDg8A', $codes, true ), 'Decks of the feed are missing' );
check( 'standard' === $own[0]['format'] && end( $codes ) === $own[0]['code'], 'Channel decks are missing or the viewed mode does not come first' );
check( str_contains( $section, 'id="lb-decks"' ) && str_contains( $section, 'https://hs-manacost.ru/streamers/snow_ice/' ), 'No way from the decks to the channel page' );
$options['hs_leaderboards_decks'] = array( 'snowice' => array( 12, 13, 14, 15, 16, 17 ) );
$captured = array();
$empty    = HS_Leaderboards_Decks::section( 'Snow_Ice', 'standard', array() );
check( array() === $captured && str_contains( $empty, 'на сайте пока нет' ) && str_contains( $empty, 'view=decks' ), 'Private, broken, archived decks or decks taken out of the feed are shown' );
// Versions of one deck: the most played of the last month stands for them, a deck without a name stays alone.
$version = static fn( string $code, string $label, int $day, int $games ): array => array(
	'code'   => $code,
	'class'  => 'warrior',
	'format' => 'standard',
	'name'   => '',
	'label'  => $label,
	'played' => 1700000000 - $day * DAY_IN_SECONDS,
	'wins'   => $games,
	'losses' => 0,
);
$shared = array(
	array( 'name' => 'Archmage Paladin', 'class' => 'paladin' ) + $version( 'p1', 'Чистый Паладин', 1, 5 ),
	array( 'name' => 'Pure Paladin', 'class' => 'paladin' ) + $version( 'p2', 'Чистый Паладин', 2, 8 ),
);
check( 2 === count( ( new ReflectionMethod( HS_Leaderboards_Decks::class, 'main' ) )->invoke( null, $shared ) ), 'Shared public names must not merge player archetypes' );
$versions = static fn(): array => array( $version( 'new', 'Дракон Воин', 1, 5 ), $version( 'main', 'Дракон Воин', 3, 40 ), $version( 'old', 'Дракон Воин', 60, 900 ), $version( 'a', 'Воин', 2, 1 ), $version( 'b', 'Воин', 4, 9 ) );
$hooks_before = $hooks['hs_leaderboards_player_decks'] ?? array();
add_filter( 'hs_leaderboards_player_decks', static fn( $decks, $slug ) => 'versions' === $slug ? $versions() : $decks, 99, 2 );
HS_Leaderboards_Decks::section( 'Nobody', 'standard', array( 'slug' => 'versions' ) );
check( array( 'main', 'a', 'b' ) === array_column( $captured, 'code' ) && str_contains( $captured[0]['played_html'], ' · ещё 2 похожие' ) && ! str_contains( $captured[1]['played_html'], 'похож' ), 'Versions of one deck are repeated or the least played one is shown' );
check( 'main' === HS_Leaderboards_Decks::latest( array(), 'versions', 'standard', 1700000000 - 30 * DAY_IN_SECONDS )['code'], 'A trial version stands for the deck of a player' );
// The two sources spell one name differently, other formats and classes are other decks.
$versions = static fn(): array => array(
	$version( 'c1', 'К&#8217;Тун Воин', 1, 5 ),
	$version( 'c2', "К'тун воин", 2, 9 ),
	array( 'format' => 'wild' ) + $version( 'c3', "К'Тун Воин", 3, 1 ),
	array( 'class' => 'druid' ) + $version( 'c4', "К'Тун Воин", 4, 1 ),
	$version( 'c5', 'ВОИН', 5, 1 ),
	$version( 'c6', 'воин', 6, 2 ),
);
$hooks['hs_leaderboards_player_decks'] = $hooks_before;
add_filter( 'hs_leaderboards_player_decks', static fn( $decks, $slug ) => 'versions' === $slug ? $versions() : $decks, 99, 2 );
HS_Leaderboards_Decks::section( 'Nobody', 'standard', array( 'slug' => 'versions' ) );
check( array( 'c2', 'c4', 'c5', 'c6', 'c3' ) === array_column( $captured, 'code' ), 'Spelling splits versions or different decks are joined' );
// One code in both sources: the last game and the fuller score win.
$versions = static fn(): array => array( $version( 'x', 'Икс Воин', 25, 3 ), $version( 'y', 'Игрек Воин', 10, 5 ), $version( 'x', 'Икс Воин', 2, 40 ) );
$hooks['hs_leaderboards_player_decks'] = $hooks_before;
add_filter( 'hs_leaderboards_player_decks', static fn( $decks, $slug ) => 'versions' === $slug ? $versions() : $decks, 99, 2 );
$latest   = HS_Leaderboards_Decks::latest( array(), 'versions', 'standard', 1700000000 - 30 * DAY_IN_SECONDS );
check( 'x' === $latest['code'] && 40 === $latest['wins'] && 1700000000 - 2 * DAY_IN_SECONDS === $latest['played'], 'A repeated code loses its last game' );
$hooks['hs_leaderboards_player_decks'] = $hooks_before;
check( '' === HS_Leaderboards_Decks::section( 'Snow_Ice', 'battlegrounds', $faces['snowice'] ), 'Decks shown outside the constructed ladder' );
function rocket_clean_files( $urls ) { $GLOBALS['purged'] = array_merge( $GLOBALS['purged'] ?? array(), $urls ); }
$purged = array();
HS_Streamers_Page::switched();
foreach ( array( 'https://hs-manacost.ru', 'https://hs-manacost.com' ) as $host ) {
	foreach ( array( '/streamers/', '/streamers/snow_ice/' ) as $path ) {
		check( in_array( $host . $path, $purged, true ), 'Switch left a stale page on ' . $host . $path );
	}
}

// Where the players with known decks stand and what they played last.
$options['hs_leaderboards_decks'] = array( 'feedauthor' => array( 11 ), 'snowice' => array( 11 ) );
$board = static fn( array $top ): array => array( 'at' => 'now', 'top' => $top );
$names = array(
	'standard' => array(
		'EU' => $board( array( 'snowice' => array( 40, 'SnowIce' ), 'stranger' => array( 1, 'Stranger' ), 'feedauthor' => array( 3, 'FeedAuthor' ) ) ),
		'US' => $board( array( 'snowice' => array( 30, 'Snow_Ice' ), 'singledaypro' => array( 9, 'SingleDayPro' ) ) ),
		'AP' => $board( array( 'snowice' => array( 2, 'SnowIce' ) ) ),
	),
	'wild'     => array( 'EU' => $board( array( 'singledaypro' => array( 20, 'SingleDayPro' ) ) ) ),
);
$changes = 0;
add_action( 'hs_leaderboards_places_changed', static function () use ( &$changes ): void { ++$changes; } );
check( HS_Leaderboards_Places::refresh( $names ) && 1 === $changes, 'The index of known players is not built' );
$known = $options['hs_leaderboards_players'];
check( array( 'US', 'EU' ) === array_keys( $known['standard']['snowice']['places'] ) && ! isset( $known['standard']['stranger'] ), 'Places are not sorted, unknown players are kept or a namesake gets the decks of the streamer' );
check( ! isset( $known['standard']['singledaypro'] ) && isset( $known['wild']['singledaypro'] ), 'A namesake above the best place of the streamer is taken for them' );
check( array() === $known['standard']['feedauthor']['deck'] && 'deathknight' === $known['standard']['snowice']['deck']['class'] && '' !== $known['standard']['snowice']['deck']['label'], 'An old deck is called the latest or a recent one has no name' );
check( array() !== HS_Leaderboards_Places::deck( 'standard', 'US', 'SnowIce' ) && array() === HS_Leaderboards_Places::deck( 'standard', 'AP', 'SnowIce' ), 'The row of a namesake shows the deck of the streamer' );
check( ! HS_Leaderboards_Places::refresh( $names ) && 1 === $changes, 'An unchanged index is written again' );
$places = apply_filters( 'hs_leaderboards_player_places', array(), HS_Streamers_Data::index()['players']['snow_ice'] );
check( array( 'Америка №30', 'Европа №40' ) === array_column( $places, 'label' ) && str_contains( $places[1]['url'], 'player=SnowIce' ), 'Wrong places of a streamer' );
check( str_contains( HS_Streamers_Render::page( HS_Streamers_Data::view( 'snow_ice', array() ), array() ), 'Сейчас в таблице лидеров: <a href="' ), 'A profile does not lead to the leaderboard' );
check( 'https://hs-manacost.ru/leaderboards/?region=EU&player=FeedAuthor' === apply_filters( 'hs_deck_player_url', '', 'Feed_Author_TV' ), 'The author of a deck has no player page' );
check( '' === apply_filters( 'hs_deck_player_url', '', 'Stranger' ) && '' === apply_filters( 'hs_deck_player_url', '', 'Unknown' ), 'A deck leads to a page without decks' );
$leaders = HS_Leaderboards_Decks::leaders( 'standard', '' );
check( 1 === count( $captured ) && str_contains( $captured[0]['played_html'], '<b>№30</b> Snow_Ice</a><span class="lb-where">Америка · ' ) && ! str_contains( $captured[0]['played_html'], '#' ), 'A deck of the leaders does not name its player and place' );
HS_Leaderboards_Decks::leaders( 'standard', 'EU' );
check( str_contains( $captured[0]['played_html'], '№40' ), 'The region does not choose the place' );
$options['hs_leaderboards_players']['standard']['snowice']['deck']['id'] = 12;
check( str_contains( HS_Leaderboards_Decks::leaders( 'standard', '' ), 'пока нет' ), 'A deck that has left the feed is shown' );
$options['hs_leaderboards_disabled'] = true;
check( array() === apply_filters( 'hs_leaderboards_player_places', array(), HS_Streamers_Data::index()['players']['snow_ice'] ), 'Links to a disabled section' );
unset( $options['hs_leaderboards_disabled'] );
// Many decks and no channel: the feed has the rest.
$options['hs_leaderboards_decks'] = array( 'feedauthor' => range( 21, 27 ) );
foreach ( range( 1, 7 ) as $n ) {
	$feed_codes[ 20 + $n ] = base64_encode( "\0\1\1\1\xfd\4\0\x0f\1\2\3\4\5\6\7\x08\x09\x0a\x0b\x0c\x0d\x0e" . chr( 15 + $n ) . "\0" );
}
$section = HS_Leaderboards_Decks::section( 'Feed_Author_TV', 'wild', array() );
check( 6 === count( $captured ) && str_contains( $section, 'hs_search=Feed_Author"' ), 'No way to the other decks of the author' );
unset( $hooks['hs_decks_embed'], $options['hs_leaderboards_decks'], $options['hs_leaderboards_players'], $options['hs_leaderboards_disabled'] );

// Decks of the second source: a channel the directory does not know gets a profile, a known one its fresh deck.
$old_index = $options['hs_streamers_index'];
Manacost_Koloda_API::$fresh = true;
$purged = array();
HS_Streamers_Sync::run();
check( ! isset( $options['hs_streamers_index']['players']['fresh_face'] ), 'The saved directory is mixed with the second source' );
check( array( 'pocketbacon_live', 'fresh_face' ) === array_keys( $options['hs_streamers_fresh']['players'] ) && 1 === count( $options['hs_streamers_fresh']['players']['fresh_face']['decks'] ), 'Fresh decks are not saved or a brawl and broken rows are' );
check( in_array( 'https://hs-manacost.ru/streamers/pocketbacon_tv/', $purged, true ) && in_array( 'https://hs-manacost.ru/streamers/fresh_face/', $purged, true ), 'Pages with fresh decks stay cached' );
check( isset( route( '/streamers/fresh_face/' )['hs_streamers'] ), 'No profile for a new channel' );
$new = HS_Streamers_Data::view( 'fresh_face', array() );
check( ! $new['archived'] && 7 === $new['profile']['best'] && 'Fresh Face' === $new['profile']['name'] && 'https://www.twitch.tv/videos/77?t=1h2m3s' === $new['rows'][0]['vod'], 'Wrong profile of a new channel' );
$bacon = HS_Streamers_Data::view( 'pocketbacon_tv', array() );
check( 7 === $bacon['profile']['best'] && 1 < count( $bacon['rows'] ) && $bacon['rows'][0]['played'] > time() - 120, 'The fresh deck of a known channel is missing' );
$mage = array_values( array_filter( $bacon['rows'], static fn( array $deck ): bool => 'mage' === $deck['class'] ) );
check( 1 === count( $mage ) && 7 === $mage[0]['wins'] && 4 === $mage[0]['losses'] && 7 === $mage[0]['peak'], 'A shorter record replaced the longer one of the same deck' );
check( isset( apply_filters( 'hs_leaderboards_faces', array() )['pocketbaconlive'] ), 'A streamer is not found by the Twitch login' );
$options['hs_streamers_index']['players']['pocketbacon_tv']['last_played'] = time();
check( $bacon['profile']['fresh'] > 0 && 0 === HS_Streamers_Data::index()['players']['pocketbacon_tv']['fresh'], 'The second source vouches for the date although the directory knows a later game' );
$saved_fresh = $options['hs_streamers_fresh'];
HS_Streamers_Fresh::sync();
check( $saved_fresh === $options['hs_streamers_fresh'], 'The same dataset is written twice' );
// A month later the channel leaves the directory, the page stays.
$options['hs_streamers_fresh']['players']['fresh_face']['decks'][0]['played'] -= 31 * DAY_IN_SECONDS;
$new = HS_Streamers_Data::view( 'fresh_face', array() );
check( ! isset( HS_Streamers_Data::index()['players']['fresh_face'] ) && $new['archived'] && 1 === count( $new['rows'] ), 'The page of a silent channel is lost' );
Manacost_Koloda_API::$fresh = false;
$options['hs_streamers_index'] = $old_index;
unset( $options['hs_streamers_fresh'] );

// Names by deck code: a wrong class is ignored, a name found earlier stays when the service gives none.
final class HS_Morph_Client {
	public static bool $off = false;
	public static function disabled(): bool {
		return self::$off;
	}
}
$by_code = new ReflectionMethod( HS_Streamers_Sync::class, 'name_by_code' );
$played  = static fn( string $code ): array => array( 'code' => $code, 'class' => 'deathknight', 'name' => 'Provider DK' );
$known   = static fn( string $class ): array => array( 'name' => 'Blood DK', 'label' => 'Рыцарь смерти Крови', 'class' => $class );
$asked   = array();
$answers = array( 'A' => $known( 'deathknight' ), 'B' => $known( 'mage' ), 'E' => null );
add_filter(
	'hs_morph_deck_names',
	static function ( $names, $codes = array() ) use ( &$asked, &$answers ): array {
		$asked = $codes;
		return $answers;
	},
	10,
	2
);
$history = array_map( $played, array( 'A', 'B', 'C', 'D', 'E' ) );
$stored  = array( $played( 'D' ), array( 'code' => 'C' ) + $known( 'deathknight' ), array( 'code' => 'E' ) + $known( 'deathknight' ) );
$named   = $by_code->invoke( null, $history, $stored, 0 );
check( array( 'Blood DK', 'Provider DK', 'Blood DK', 'Provider DK', 'Provider DK' ) === array_column( $named, 'name' ), 'Decks must be named after their codes, and lose a name the service took back' );
$old_deck = array( 'name' => 'Burn Rogue', 'class' => 'rogue', 'label' => 'Берн Разбойник' );
$directory_card = HS_Streamers_Parts::card( array(
	'slug' => 'snow_ice', 'name' => 'Snow Ice', 'decks' => array( $old_deck + array( 'format' => 'standard', 'played' => time() ) ),
), false );
check( str_contains( $directory_card, 'Агро Разбойник' ) && ! str_contains( $directory_card, 'Берн Разбойник' ), 'Use Morph in the streamer directory' );
check( 'Агро Разбойник' === HS_Streamers_Parts::display_label( $old_deck )
	&& 'Берн Разбойник' === HS_Streamers_Parts::label( $old_deck ), 'Update chart and feed labels without merging stored groups' );
check( 'Рыцарь смерти Крови' === HS_Streamers_Parts::label( $named[0] ) && 'Provider DK' === HS_Streamers_Parts::label( $named[1] ), 'The stored label goes first' );
// Switched off, the module leaves no names behind.
$answers              = array();
HS_Morph_Client::$off = true;
check( array( 'Provider DK' ) === array_values( array_unique( array_column( $by_code->invoke( null, $history, $stored, 0 ), 'name' ) ) ), 'The off switch must bring back the names of the provider' );
HS_Morph_Client::$off = false;
// Every code of a long history gets its turn, the newest ones each time.
$long  = array_map( static fn( int $n ): array => $played( 'code' . $n ), range( 1, 950 ) );
$turns = array();
foreach ( range( 0, 3 ) as $turn ) {
	$by_code->invoke( null, $long, array(), $turn );
	check( count( $asked ) <= 400 && 'code1' === $asked[0] && in_array( 'code200', $asked, true ), 'A request must stay bounded and start with the newest decks' );
	$turns = array_merge( $turns, $asked );
}
check( 950 === count( array_unique( $turns ) ), 'A corrected name must reach the oldest deck' );
echo "PASS\n";
