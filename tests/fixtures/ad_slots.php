<?php
// Advertising slots: validation, campaigns, scheduling, escaped markup, counters and routes; only WordPress boundaries are stubbed.
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'ARRAY_A', 'ARRAY_A' );
function sanitize_text_field( $v ) { return trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $v ) ) ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $v ) ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url_raw( $v, $protocols = null ) { return (string) $v; }
function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
function absint( $v ) { return abs( (int) $v ); }
function wp_unslash( $v ) { return $v; }
function untrailingslashit( $v ) { return rtrim( (string) $v, '/\\' ); }
function get_option( $name, $default = false ) { return $GLOBALS['options'][ $name ] ?? $default; }
function update_option( $name, $value, $autoload = null ) { $GLOBALS['options'][ $name ] = $value; $GLOBALS['autoload'][ $name ] = $autoload; return true; }
function wp_attachment_is_image( $id ) { return in_array( (int) $id, $GLOBALS['images'], true ); }
function wp_timezone() { return new DateTimeZone( 'Europe/Moscow' ); }
function wp_date( $format, $ts = null ) { return ( new DateTimeImmutable( '@' . ( $ts ?? time() ) ) )->setTimezone( wp_timezone() )->format( $format ); }
function home_url( $path = '' ) { return 'https://hs-manacost.ru' . $path; }
function admin_url( $path = '' ) { return 'https://hs-manacost.ru/wp-admin/' . $path; }
function plugins_url( $path, $file ) { return 'https://hs-manacost.ru/wp-content/mu-plugins/hs-manacost-ad-slots/' . $path; }
function get_site_icon_url( $size ) { return ''; }
function wp_get_attachment_image( $id, $size, $icon, $attrs ) { $html = '<img src="https://hs-manacost.ru/img-' . (int) $id . '.webp"'; foreach ( $attrs as $k => $v ) { $html .= ' ' . $k . '="' . esc_attr( $v ) . '"'; } return $html . '>'; }
function shortcode_atts( $pairs, $atts ) { return array_merge( $pairs, array_intersect_key( $atts, $pairs ) ); }
function add_shortcode( $tag, $cb ) { $GLOBALS['shortcodes'][ $tag ] = $cb; }
function add_filter( $hook, $cb, $priority = 10, $args = 1 ) { $GLOBALS['filters'][ $hook ] = $cb; }
function add_action( $hook, $cb, $priority = 10, $args = 1 ) { $GLOBALS['actions'][ $hook ] = $cb; }
function is_feed() { return false; }
function doing_filter( $hook ) { return $GLOBALS['doing'] === $hook; }
function is_admin() { return false; }
function wp_doing_ajax() { return false; }
function is_singular( $type = '' ) { return $GLOBALS['article']; }
function in_the_loop() { return $GLOBALS['article']; }
function is_main_query() { return $GLOBALS['article']; }
function is_category() { return true; }
function wp_cache_add( $key, $value, $group, $ttl ) { if ( isset( $GLOBALS['cache'][ $group . $key ] ) ) { return false; } $GLOBALS['cache'][ $group . $key ] = $value; return true; }
function wp_salt( $scheme ) { return 'salt'; }
function current_user_can( $cap ) { return $GLOBALS['admin']; }
function wp_send_json_success( $data ) { $GLOBALS['json'] = $data; }
function wp_next_scheduled( $hook, $args = array() ) { return $GLOBALS['cron'][ $hook . wp_json( $args ) ] ?? false; }
function wp_schedule_single_event( $time, $hook, $args = array() ) { $GLOBALS['cron'][ $hook . wp_json( $args ) ] = $time; return true; }
function wp_json( $v ) { return json_encode( $v ); }
function number_format_i18n( $n ) { return number_format( (float) $n, 0, ',', ' ' ); }
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
final class Manacost_Cache_Purge { public static function purge_after_ad_slots_change(): void { $GLOBALS['purges'] = ( $GLOBALS['purges'] ?? 0 ) + 1; } }
final class FakeDb {
	public $prefix = 'wp_ksoo_';
	public $queries = array();
	public function prepare( $sql, ...$args ) { return vsprintf( str_replace( array( '%d', '%s' ), array( '%d', "'%s'" ), $sql ), $args ); }
	public function query( $sql ) { $this->queries[] = $sql; return 1; }
	public function get_results( $sql, $mode ) { $this->queries[] = $sql; return array(); }
	public function get_charset_collate() { return ''; }
}
$GLOBALS['wpdb']    = new FakeDb();
$GLOBALS['options'] = array( 'hs_ad_slots_db_version' => '1' );
$GLOBALS['images']  = array( 41, 42 );
$GLOBALS['article'] = false;
$GLOBALS['admin']   = false;
$GLOBALS['doing']   = '';

$root = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-ad-slots';
foreach ( array( 'catalog', 'model', 'stats', 'render', 'route', 'showcase', 'cache' ) as $file ) {
	require $root . '/' . $file . '.php';
}
HS_Ad_Slots_Render::register();

// Catalog: 28 places, unique numbers, a bundled screenshot for every device, ten already rendered by the site.
$all = HS_Ad_Slots_Catalog::all();
check( 28 === count( $all ), 'Catalog has 28 places' );
check( count( $all ) === count( array_unique( array_column( $all, 'n' ) ) ), 'Mockup numbers are unique' );
foreach ( $all as $key => $slot ) {
	check( isset( HS_Ad_Slots_Catalog::KINDS[ $slot['kind'] ] ), "Known layout for $key" );
	foreach ( HS_Ad_Slots_Catalog::mockups( $slot ) as $file ) {
		check( is_file( $root . '/' . $file ), "Mockup $file exists" );
	}
}
check( array( 'header', 'mobile_sticky', 'feed_card', 'collection_card', 'article_lead', 'section_sponsor', 'guide_sponsor', 'promo_code', 'article_end', 'category_sidebar' ) === array_keys( HS_Ad_Slots_Catalog::wired() ), 'Ten wired places' );

// Validation: required fields per layout, unsafe links, erid characters, dates in the site time zone.
$bad = HS_Ad_Slots_Model::sanitize( 'article_lead', array( 'link' => 'javascript:alert(1)', 'erid' => '2Vtz-q!' ) );
check( array( 'advertiser', 'link', 'image_id' ) === array_keys( $bad['errors'] ), 'Banner needs advertiser, safe link and image: ' . implode( ',', array_keys( $bad['errors'] ) ) );
check( '2Vtzq' === $bad['data']['erid'], 'erid keeps letters and digits only' );
check( 'javascript:alert(1)' === $bad['input']['link'], 'Rejected input is kept for correction' );
$line = HS_Ad_Slots_Model::sanitize( 'section_sponsor', array( 'advertiser' => 'A', 'link' => 'https://a.example/' ) );
check( array( 'text' ) === array_keys( $line['errors'] ), 'A line needs its text, not an image' );
$promo = HS_Ad_Slots_Model::sanitize( 'promo_code', array( 'advertiser' => 'A', 'link' => 'https://a.example/' ) );
check( array( 'title', 'code' ) === array_keys( $promo['errors'] ), 'A promo needs a title and a code' );
$dates = HS_Ad_Slots_Model::sanitize( 'article_lead', array( 'advertiser' => 'A', 'link' => 'https://a.example/', 'image_id' => '41', 'starts' => '2026-12-10T10:00', 'ends' => '2026-12-10T09:00' ) );
check( array( 'ends' ) === array_keys( $dates['errors'] ), 'End before start is rejected' );
check( 1796886000 === $dates['data']['starts'], 'Dates use the Moscow time zone' );
$garbage = HS_Ad_Slots_Model::sanitize( 'article_lead', array( 'advertiser' => 'A', 'link' => 'https://a.example/', 'image_id' => '41', 'starts' => 'tomorrow' ) );
check( isset( $garbage['errors']['starts'] ), 'Unparsed date is reported' );
$unknown = HS_Ad_Slots_Model::sanitize( 'nope', array() );
check( isset( $unknown['errors']['slot'] ), 'Unknown slot is reported' );

// Campaigns: text edits keep statistics, a new link starts a new campaign, removal archives it.
$ok    = HS_Ad_Slots_Model::sanitize( 'article_lead', array( 'enabled' => '1', 'advertiser' => ' <b>Acme</b> ', 'link' => 'https://acme.example/?a=1&b=2', 'image_id' => '41', 'erid' => 'ABC123', 'alt' => 'Баннер' ) );
check( array() === $ok['errors'], 'Valid banner passes' );
check( 'Acme' === $ok['data']['advertiser'], 'Tags are stripped from text fields' );
$first = HS_Ad_Slots_Model::save( 'article_lead', $ok['data'] );
check( 1 === $first['id'] && 2 === HS_Ad_Slots_Model::store()['next_id'], 'First campaign gets id 1' );
check( true === $GLOBALS['autoload']['hs_ad_slots'], 'The store is autoloaded for public pages' );
check( ! isset( $GLOBALS['options']['hs_ad_slots']['archive'] ), 'The archive is not part of the autoloaded store' );
$edit         = $ok['data'];
$edit['alt']  = 'Новый текст';
$second       = HS_Ad_Slots_Model::save( 'article_lead', $edit );
check( 1 === $second['id'], 'Editing the description keeps the campaign' );
$edit['link'] = 'https://other.example/';
$third        = HS_Ad_Slots_Model::save( 'article_lead', $edit );
check( 2 === $third['id'] && 1 === HS_Ad_Slots_Model::history( 'article_lead' )[0]['id'], 'New link starts campaign 2 and archives campaign 1' );
check( false === $GLOBALS['autoload']['hs_ad_slots_archive'], 'The archive option is not autoloaded' );
check( null !== HS_Ad_Slots_Model::find( 1 ), 'Archived campaigns stay findable for clicks and reports' );

// Scheduling.
$c = array( 'enabled' => true, 'starts' => 100, 'ends' => 200 );
check( 'scheduled' === HS_Ad_Slots_Model::state( $c, 50 ), 'Before start' );
check( 'live' === HS_Ad_Slots_Model::state( $c, 150 ), 'Between dates' );
check( 'ended' === HS_Ad_Slots_Model::state( $c, 200 ), 'At the end' );
check( 'off' === HS_Ad_Slots_Model::state( array( 'enabled' => false, 'starts' => 0, 'ends' => 0 ), 150 ), 'Disabled' );
$GLOBALS['options']['hs_ad_slots']['slots']['home_tile'] = $first;
check( null === HS_Ad_Slots_Model::live( 'home_tile' ), 'A slot the site does not render is never live' );

// Markup: escaped, labelled, click through the counter, nothing for empty places.
$raw                         = $third;
$raw['advertiser']           = 'Evil <script>x</script>';
$raw['erid']                 = 'ABC123';
$GLOBALS['options']['hs_ad_slots']['slots']['article_lead'] = $raw;
$banner = HS_Ad_Slots_Render::slot( 'article_lead' );
check( false === strpos( $banner, '<script>' ), 'Stored text is escaped' );
check( false !== strpos( $banner, 'href="https://hs-manacost.ru/ad-go/2/"' ) && false !== strpos( $banner, 'rel="nofollow sponsored noopener"' ), 'Banner links through the click counter, nofollow' );
check( false !== strpos( $banner, 'Реклама · Evil &lt;script&gt;x&lt;/script&gt; · erid: ABC123' ), 'Visible label carries advertiser and erid' );
check( false !== strpos( $banner, 'data-hs-ad="2"' ), 'Banner is observable for views' );
check( '' === HS_Ad_Slots_Render::slot( 'article_end' ), 'Empty place renders nothing' );

$GLOBALS['options']['hs_ad_slots']['slots']['article_lead'] = $third;
$card = HS_Ad_Slots_Model::save( 'article_end', array_merge( $third, array( 'title' => 'Заголовок', 'text' => '', 'cta' => '' ) ) );
$GLOBALS['article'] = true;
$content            = ( $GLOBALS['filters']['the_content'] )( '<p>Первый абзац.</p><p>Второй.</p>' );
check( 0 === strpos( $content, '<p>Первый абзац.</p><aside class="hs-ad hs-ad--banner hs-ad--article_lead"' ), 'Banner follows the first paragraph' );
check( str_ends_with( $content, '</aside>' ) && false !== strpos( $content, 'hs-ad--card hs-ad--article_end' ), 'Card closes the article' );
check( false !== strpos( $content, '>Подробнее</a>' ) && false === strpos( $content, 'hs-ad__text' ), 'Default button text, no empty text paragraph' );
check( $content === ( $GLOBALS['filters']['the_content'] )( $content ), 'Content that already has the places is not changed again' );
$nested = ( $GLOBALS['filters']['the_content'] )( '<p>Версия статьи.</p>' );
check( false !== strpos( $nested, 'hs-ad--article_lead' ) && false !== strpos( $nested, 'hs-ad--article_end' ), 'A re-rendered version gets its own places' );
$quoted = ( $GLOBALS['filters']['the_content'] )( '<blockquote><p>Цитата.</p></blockquote><div class="x"><p>Внутри.</p></div><p>Абзац.</p><p>Ещё.</p>' );
check( false !== strpos( $quoted, '<p>Абзац.</p><aside class="hs-ad hs-ad--banner' ), 'Banner skips quotes and wrappers and follows the first top-level paragraph' );
check( null === HS_Ad_Slots_Render::first_paragraph_end( '<div><p>Всё внутри.</p></div>' ), 'No top-level paragraph, no banner position' );
$GLOBALS['doing'] = 'get_the_excerpt';
check( '<p>Отрывок.</p>' === ( $GLOBALS['filters']['the_content'] )( '<p>Отрывок.</p>' ), 'Excerpts never get advertising' );
$GLOBALS['doing'] = '';
$GLOBALS['article'] = false;
check( '<p>x</p>' === ( $GLOBALS['filters']['the_content'] )( '<p>x</p>' ), 'Nothing outside a single article' );

// Shortcodes only for places editors put by hand.
check( '' === ( $GLOBALS['shortcodes']['hs_ad'] )( array( 'slot' => 'article_lead' ) ), 'Automatic places ignore the shortcode' );
$promo_saved = HS_Ad_Slots_Model::save( 'promo_code', array_merge( $third, array( 'title' => 'Скидка 10%', 'code' => 'MANACOST10', 'image_id' => 0 ) ) );
$promo_html  = ( $GLOBALS['shortcodes']['hs_ad'] )( array( 'slot' => 'promo_code' ) );
check( false !== strpos( $promo_html, '<code class="hs-ad__code">MANACOST10</code>' ) && false !== strpos( $promo_html, '>Перейти</a>' ), 'Promo code box' );

// Header slide and deck feed integration.
HS_Ad_Slots_Model::save( 'header', $third );
$slide = ( $GLOBALS['filters']['manacost_partner_header_extra_items'] )( '' );
check( false !== strpos( $slide, 'class="site-partnership__item hs-ad-header"' ) && false !== strpos( $slide, 'loading="eager"' ) && false !== strpos( $slide, 'data-no-lazy="1"' ), 'Header slide joins the carousel and is never lazy' );
check( '' === ( $GLOBALS['filters']['hs_decks_feed_ad_cache_salt'] )( '' ), 'Feed cache keys stay unchanged without a creative' );
check( '<old>' === ( $GLOBALS['filters']['hs_decks_feed_ad_card_html'] )( '<old>', 1 ), 'Built-in feed promo stays without a creative' );
$feed = HS_Ad_Slots_Model::save( 'feed_card', $third );
check( 'hs-ad:' . $feed['id'] . '-' . $feed['updated'] === ( $GLOBALS['filters']['hs_decks_feed_ad_cache_salt'] )( '' ), 'Feed cache salt follows the creative' );
check( 0 === strpos( ( $GLOBALS['filters']['hs_decks_feed_ad_card_html'] )( '', 1 ), '<article class="deck-card hs-decks-ad-card hs-ad-deck-card">' ), 'Feed card replaces the promo' );

// Counters: bounded ids, live creatives only, one count per visitor, owner views ignored.
check( array( 3, 5 ) === HS_Ad_Slots_Stats::parse_ids( '3,3,abc,0,-1,5' ), 'Id list is cleaned' );
check( HS_Ad_Slots_Stats::MAX_IDS === count( HS_Ad_Slots_Stats::parse_ids( implode( ',', range( 1, 40 ) ) ) ), 'Id list is bounded' );
$_SERVER['REMOTE_ADDR']     = '203.0.113.7';
$_SERVER['HTTP_USER_AGENT'] = 'Test';
$ended                      = HS_Ad_Slots_Model::save( 'article_end', array_merge( $card, array( 'starts' => 1, 'ends' => 2 ) ) );
$_POST['ids']               = $third['id'] . ',' . $ended['id'] . ',999';
$before                     = count( $GLOBALS['wpdb']->queries );
HS_Ad_Slots_Stats::handle_view();
check( 1 === $GLOBALS['json']['counted'], 'Only the live creative is counted' );
check( false !== strpos( end( $GLOBALS['wpdb']->queries ), "VALUES (2, '" ) && false !== strpos( end( $GLOBALS['wpdb']->queries ), 'ON DUPLICATE KEY UPDATE' ), 'Atomic daily upsert' );
HS_Ad_Slots_Stats::handle_view();
check( 0 === $GLOBALS['json']['counted'] && $before + 1 === count( $GLOBALS['wpdb']->queries ), 'Repeat from the same visitor is not counted' );
$_SERVER['HTTP_X_REAL_IP'] = '198.51.100.20';
HS_Ad_Slots_Stats::handle_view();
check( 1 === $GLOBALS['json']['counted'], 'Visitors behind the same proxy are told apart by their real address' );
$_SERVER['HTTP_X_REAL_IP']  = '198.51.100.21';
$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (compatible; YandexBot/3.0)';
HS_Ad_Slots_Stats::handle_view();
check( 0 === $GLOBALS['json']['counted'] && ! HS_Ad_Slots_Stats::record( $third['id'], 'click' ), 'Crawlers count neither views nor clicks' );
$_SERVER['HTTP_USER_AGENT'] = 'Test';
$GLOBALS['admin']           = true;
$_SERVER['HTTP_X_REAL_IP']  = '198.51.100.22';
HS_Ad_Slots_Stats::handle_view();
check( 0 === $GLOBALS['json']['counted'], 'Owner views are not counted' );
check( '—' === HS_Ad_Slots_Stats::ctr( 0, 0 ) && '2,50%' === HS_Ad_Slots_Stats::ctr( 400, 10 ), 'CTR format' );

// Routes.
check( 12 === HS_Ad_Slots_Route::click_id( '/ad-go/12/' ) && 12 === HS_Ad_Slots_Route::click_id( '/ad-go/12' ), 'Click route' );
check( null === HS_Ad_Slots_Route::click_id( '/ad-go/0/' ) && null === HS_Ad_Slots_Route::click_id( '/ad-go/12/x' ) && null === HS_Ad_Slots_Route::click_id( '/x/ad-go/1/' ), 'Other paths are not clicks' );
check( HS_Ad_Slots_Route::is_showcase( '/reklama-na-sajte/mesta' ) && ! HS_Ad_Slots_Route::is_showcase( '/reklama-na-sajte/' ), 'Showcase route' );
$robots = "User-agent: *\nDisallow: /wp-admin/\n\nSitemap: https://hs-manacost.ru/sitemap.xml\n";
check( "User-agent: *\nDisallow: /ad-go/\nDisallow: /wp-admin/\n\nSitemap: https://hs-manacost.ru/sitemap.xml\n" === HS_Ad_Slots_Route::robots( $robots, true ), 'Crawlers are kept off the click route inside the common group' );
check( $robots === HS_Ad_Slots_Route::robots( $robots, false ), 'Private sites keep their robots text' );

// Showcase: noindex, every place with its screenshots.
$doc = HS_Ad_Slots_Showcase::document();
check( false !== strpos( $doc, '<meta name="robots" content="noindex, nofollow">' ), 'Showcase is noindex' );
check( 28 === substr_count( $doc, 'class="hs-ad-sc-card"' ), 'Showcase lists every place' );
check( 52 === substr_count( $doc, '<img src="https://hs-manacost.ru/wp-content/mu-plugins/hs-manacost-ad-slots/mockups/' ), 'Showcase shows all 52 screenshots' );
check( false === strpos( $doc, 'Работает на сайте' ) && false !== strpos( HS_Ad_Slots_Showcase::gallery( true ), 'Работает на сайте' ), 'Wiring status only in the admin' );

// Cache: purge now and at future boundaries only.
$GLOBALS['purges'] = 0;
$GLOBALS['cron']   = array();
HS_Ad_Slots_Cache::refresh( array( 'starts' => 1, 'ends' => time() + 3600 ) );
check( 1 === $GLOBALS['purges'] && 1 === count( $GLOBALS['cron'] ), 'Purge now and once at the future end' );

echo "PASS\n";
