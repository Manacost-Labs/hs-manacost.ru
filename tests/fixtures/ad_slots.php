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
function plugins_url( $path, $file ) { return 'https://fixture.invalid/wp-content/mu-plugins/hs-manacost-ad-slots/' . $path; }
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
function is_singular( $type = '' ) { return 'hs_deck' === $type ? ! empty( $GLOBALS['single_deck'] ) : $GLOBALS['article']; }
function in_the_loop() { return $GLOBALS['article']; }
function is_main_query() { return $GLOBALS['article']; }
function is_category() { return $GLOBALS['category'] ?? true; }
function is_front_page() { return ! empty( $GLOBALS['front'] ); }
class HS_Card_Library_Page {
    public static function route() { return $GLOBALS['library_route'] ?? null; }
}
class HS_Meta_Page {
    public static function body() { return $GLOBALS['meta_body'] ?? ''; }
}
class HS_BG_Games_Page {
    public static function current() { return (int) ( $GLOBALS['games'] ?? 0 ); }
}
final class WP_Post { public $post_content = ''; }
function get_post() { $post = new WP_Post(); $post->post_content = $GLOBALS['post_content'] ?? ''; return $post; }
function get_attached_file( $id ) { return 42 === (int) $id ? ( $GLOBALS['asset'] ?? __FILE__ ) : false; }
function wp_check_filetype( $file ) { return array( 'type' => getimagesize( $file )['mime'] ); }
function wp_getimagesize( $file ) { return @getimagesize( $file ); }
function status_header( $status ) { check( 200 === $status, 'Unexpected media status' ); }
function is_page( $name ) { return 'hearthstone-top-decks' === $name && ! empty( $GLOBALS['deck_feed'] ); }
function wp_get_attachment_image_url( $id, $size = 'full' ) { return 'https://hs-manacost.ru/img-' . (int) $id . '-' . $size . '.webp'; }
function has_shortcode( $content, $tag ) { return false !== strpos( (string) $content, '[' . $tag ); }
function get_the_category() { return $GLOBALS['post_categories'] ?? array(); }
function get_the_title() { return $GLOBALS['post_title'] ?? ''; }
function wp_list_pluck( $list, $field ) { return array_map( static fn( $item ) => is_object( $item ) ? $item->$field : $item[ $field ], $list ); }
function wp_cache_add( $key, $value, $group, $ttl ) { if ( isset( $GLOBALS['cache'][ $group . $key ] ) ) { return false; } $GLOBALS['cache'][ $group . $key ] = $value; return true; }
function wp_salt( $scheme ) { return 'salt'; }
function get_queried_object_id() { return 7; }
function get_post_meta( $id, $key, $single = false ) { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function current_user_can( $cap ) { return $GLOBALS['admin']; }
function wp_send_json_success( $data ) { $GLOBALS['json'] = $data; }
function wp_next_scheduled( $hook, $args = array() ) { return $GLOBALS['cron'][ $hook . wp_json( $args ) ] ?? false; }
function wp_schedule_single_event( $time, $hook, $args = array() ) { $GLOBALS['cron'][ $hook . wp_json( $args ) ] = $time; return true; }
function wp_json( $v ) { return json_encode( $v ); }
function number_format_i18n( $n ) { return number_format( (float) $n, 0, ',', ' ' ); }
function hs_manacost_partner_wallpaper_defaults() { return array( 'link' => 'https://sirus.cc/hsmanacost', 'label' => 'Sirus', 'image' => '', 'compact' => '', 'id' => 0 ); }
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
foreach ( array( 'catalog', 'model', 'stats', 'render', 'places', 'partners', 'preview', 'route', 'showcase', 'report', 'cache' ) as $file ) {
	require $root . '/' . $file . '.php';
}
require dirname( $root ) . '/manacost-partner-placements.php';
HS_Ad_Slots_Render::register();
HS_Ad_Slots_Places::register();
HS_Ad_Slots_Partners::register();

// Catalog: 31 places (three carousel slides share one showcase card), a bundled screenshot for every device, all rendered by the site.
$all = HS_Ad_Slots_Catalog::all();
check( 31 === count( $all ), 'Catalog has 31 places' );
$shown = HS_Ad_Slots_Catalog::showcase();
check( 29 === count( $shown ) && count( $shown ) === count( array_unique( array_column( $shown, 'n' ) ) ), 'Showcase numbers are unique' );
foreach ( $all as $key => $slot ) {
	check( isset( HS_Ad_Slots_Catalog::KINDS[ $slot['kind'] ] ), "Known layout for $key" );
	foreach ( HS_Ad_Slots_Catalog::mockups( $slot ) as $file ) {
		check( is_file( $root . '/' . $file ), "Mockup $file exists" );
	}
}
check( array_keys( $all ) === array_keys( HS_Ad_Slots_Catalog::wired() ), 'Every place is rendered by the site' );
check( array( 'header_1', 'header_2', 'article_top', 'branding' ) === HS_Ad_Slots_Catalog::BUILTIN, 'Four places carry a built-in partner' );

// Validation: required fields per layout, unsafe links, erid characters, dates in the site time zone.
$bad = HS_Ad_Slots_Model::sanitize( 'article_lead', array( 'link' => 'javascript:alert(1)', 'erid' => '2Vtz-q!' ) );
check( array( 'link', 'image_id' ) === array_keys( $bad['errors'] ), 'Banner needs only a safe link and a picture: ' . implode( ',', array_keys( $bad['errors'] ) ) );
check( '' === $bad['data']['erid'] && '' === $bad['data']['advertiser'], 'No advertiser or erid is asked or stored from the form' );
check( 'javascript:alert(1)' === $bad['input']['link'], 'Rejected input is kept for correction' );
$line = HS_Ad_Slots_Model::sanitize( 'section_sponsor', array( 'advertiser' => 'A', 'link' => 'https://a.example/' ) );
check( array( 'text' ) === array_keys( $line['errors'] ), 'A line needs its text, not an image' );
$promo = HS_Ad_Slots_Model::sanitize( 'promo_code', array( 'advertiser' => 'A', 'link' => 'https://a.example/' ) );
check( array( 'title', 'code' ) === array_keys( $promo['errors'] ), 'A promo needs a title and a code' );
$tip = HS_Ad_Slots_Model::sanitize( 'partner_tip', array( 'advertiser' => 'A', 'link' => 'https://a.example/' ) );
check( array( 'text', 'title' ) === array_keys( $tip['errors'] ), 'A partner tip needs a title and a text' );
$slide = HS_Ad_Slots_Model::sanitize( 'header_1', array( 'advertiser' => 'A', 'link' => 'https://a.example/' ) );
check( array() === $slide['errors'], 'A built-in partner place keeps its picture when none is chosen' );
$slide = HS_Ad_Slots_Model::sanitize( 'header_1', array( 'advertiser' => 'A', 'link' => 'https://a.example/', 'image_id' => '77' ) );
check( array( 'image_id' ) === array_keys( $slide['errors'] ), 'A chosen non-image is still rejected' );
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
check( 'acme.example' === $ok['data']['advertiser'], 'The site name for the lists comes from the link' );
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

// Markup: escaped, labelled, click through the counter, nothing for empty places.
$raw                         = $third;
$raw['advertiser']           = 'Evil <script>x</script>';
$raw['erid']                 = 'ABC123';
$GLOBALS['options']['hs_ad_slots']['slots']['article_lead'] = $raw;
$banner = HS_Ad_Slots_Render::slot( 'article_lead' );
check( false === strpos( $banner, '<script>' ), 'Stored text is escaped' );
check( false !== strpos( $banner, 'href="https://hs-manacost.ru/ad-go/2/"' ) && false !== strpos( $banner, 'rel="nofollow sponsored noopener"' ), 'Banner links through the click counter, nofollow' );
check( false !== strpos( $banner, '<span class="hs-ad__label">Реклама</span>' ) && false === strpos( $banner, 'erid' ) && false === strpos( $banner, 'Evil' ), 'Visible mark is just «Реклама»' );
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
check( null === HS_Ad_Slots_Places::first_paragraph_end( '<div><p>Всё внутри.</p></div>' ), 'No top-level paragraph, no banner position' );
$GLOBALS['doing'] = 'get_the_excerpt';
check( '<p>Отрывок.</p>' === ( $GLOBALS['filters']['the_content'] )( '<p>Отрывок.</p>' ), 'Excerpts never get advertising' );
$GLOBALS['doing'] = '';
$patch                      = HS_Ad_Slots_Model::save( 'patch_summary', array_merge( $third, array( 'text' => 'Патч за 30 секунд', 'image_id' => 0 ) ) );
$GLOBALS['post_categories'] = array( (object) array( 'slug' => 'novosti' ) );
$GLOBALS['post_title']      = 'Обновление 37.2';
$patched                    = ( $GLOBALS['filters']['the_content'] )( '<aside class="site-opening-note"><a>x</a></aside><p>Текст.</p>' );
check( 0 === strpos( $patched, '<aside class="site-opening-note"><a>x</a></aside><aside class="hs-ad hs-ad--line hs-ad--patch_summary"' ), 'Patch sponsor follows the opening banner of a patch article' );
$GLOBALS['post_title'] = 'Гайд на мага';
check( false === strpos( ( $GLOBALS['filters']['the_content'] )( '<p>Текст.</p>' ), 'patch_summary' ), 'Other news get no patch sponsor' );
$GLOBALS['post_categories'] = array();
$GLOBALS['post_content']    = '<p>Изменения карт</p>[hs_card_changes patch="37.2"]';
check( false !== strpos( ( $GLOBALS['filters']['the_content'] )( '<p>Уже развёрнутый шорткод.</p>' ), 'hs-ad--patch_summary' ), 'Articles with card changes get the patch sponsor although shortcodes are already expanded' );
$GLOBALS['post_content']    = '';

// An editor moves the banner by hand or switches automatic places off for one article.
$GLOBALS['post_title'] = 'Гайд на мага';
$moved                 = ( $GLOBALS['shortcodes']['hs_ad'] )( array( 'slot' => 'article_lead' ) );
check( false !== strpos( $moved, 'hs-ad--article_lead' ) && '' === ( $GLOBALS['shortcodes']['hs_ad'] )( array( 'slot' => 'article_lead' ) ), 'A moved automatic banner renders once where it was put' );
$by_hand = ( $GLOBALS['filters']['the_content'] )( '<p>Один.</p><p>Два.</p>' . $moved . '<p>Три.</p>' );
check( 1 === substr_count( $by_hand, 'hs-ad--article_lead' ) && false !== strpos( $by_hand, '<p>Два.</p>' . $moved ), 'The banner put by hand replaces the automatic one' );
$GLOBALS['meta'][7]['_hs_ad_off'] = array( 'article_lead', 'article_end', 'article_top' );
$quiet                            = ( $GLOBALS['filters']['the_content'] )( '<p>Один.</p><p>Два.</p>' );
check( false === strpos( $quiet, 'hs-ad--article_lead' ) && false === strpos( $quiet, 'hs-ad--article_end' ), 'Places switched off for the article are not added' );
check( null === HS_Ad_Slots_Places::opening( array( 'name' => 'Sirus' ), 'opening' ) && array( 'name' => 'x' ) === HS_Ad_Slots_Places::opening( array( 'name' => 'x' ), 'primary' ), 'Switching off the banner over the text hides only that partner' );
$GLOBALS['meta']                  = array();
check( array() === HS_Ad_Slots_Places::off(), 'Without the panel every automatic place stays on' );
$GLOBALS['article'] = false;
check( '<p>x</p>' === ( $GLOBALS['filters']['the_content'] )( '<p>x</p>' ), 'Nothing outside a single article' );

// Shortcodes only for places editors put by hand.
check( '' === ( $GLOBALS['shortcodes']['hs_ad'] )( array( 'slot' => 'article_end' ) ) && '' === ( $GLOBALS['shortcodes']['hs_ad'] )( array( 'slot' => 'mobile_sticky' ) ), 'Outside articles automatic places ignore the shortcode' );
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

// Places requested by our own plugins, the mobile menu and the deck feed.
HS_Ad_Slots_Model::save( 'category_row', array_merge( $third, array( 'title' => 'Материал партнёра' ) ) );
HS_Ad_Slots_Model::save( 'category_tab', array_merge( $third, array( 'text' => 'Тир-лист партнёра' ) ) );
HS_Ad_Slots_Model::save( 'text_link', array_merge( $third, array( 'text' => 'наборы' ) ) );
HS_Ad_Slots_Model::save( 'mobile_menu', $third );
HS_Ad_Slots_Model::save( 'feed_sponsor', array_merge( $third, array( 'text' => 'При поддержке' ) ) );
$GLOBALS['category'] = false;
check( 'x' === ( $GLOBALS['filters']['hs_ad_slot_html'] )( 'x', 'category_row' ), 'Category places stay off other pages' );
$GLOBALS['category'] = true;
$row = ( $GLOBALS['filters']['hs_ad_slot_html'] )( '', 'category_row' );
check( false !== strpos( $row, 'class="hs-ad hs-ad--row hs-ad--category_row"' ) && false !== strpos( $row, '>Материал партнёра</a>' ), 'Category row in the style of an article' );
check( '' === ( $GLOBALS['filters']['hs_ad_slot_html'] )( '', 'category_row' ), 'A hosted place is printed once per page' );
check( '' === ( $GLOBALS['filters']['hs_ad_slot_html'] )( '', 'article_lead' ), 'Only hosted places answer the host filter' );
check( false !== strpos( ( $GLOBALS['filters']['hs_ad_slot_html'] )( '', 'category_tab' ), 'class="hs-cat-tab hs-ad hs-ad--tab' ), 'Partner tab matches the category tabs' );
$link = ( $GLOBALS['shortcodes']['hs_ad'] )( array( 'slot' => 'text_link' ) );
check( 0 === strpos( $link, '<span class="hs-ad hs-ad--inline' ) && false !== strpos( $link, '(Реклама)' ), 'Text link stays inline with its mark' );
check( 'menu' === ( $GLOBALS['filters']['wp_nav_menu'] )( 'menu', (object) array( 'menu_class' => 'td-desktop-menu' ) ), 'Desktop menu is untouched' );
check( 0 === strpos( ( $GLOBALS['filters']['hs_manacost_site_header_panel_end'] )( '' ), '<div class="hs-ad-menu">' ), 'Card at the end of the new header\'s phone panel' );
check( 'menu' === ( $GLOBALS['filters']['wp_nav_menu'] )( 'menu', (object) array( 'menu_class' => 'td-mobile-main-menu' ) ), 'The mobile menu card shows once per page, wherever the menu is' );
check( 'feed' === ( $GLOBALS['filters']['do_shortcode_tag'] )( 'feed', 'hs_decks', array( 'class' => 'mage' ) ), 'Class pages keep their deck feed' );
check( 0 === strpos( ( $GLOBALS['filters']['do_shortcode_tag'] )( 'feed', 'hs_decks', array() ), '<aside class="hs-ad hs-ad--line hs-ad--feed_sponsor"' ), 'Sponsor line above the deck feed' );

// Built-in partners: unchanged without a creative, replaced while live, hidden when switched off.
$playerok = array( 'name' => 'Playerok', 'link' => 'https://bit.ly/x', 'href' => 'https://bit.ly/x', 'src' => '/site-media/primary-mark/', 'alt' => 'Playerok', 'label' => '', 'id' => 0 );
$builtin = ( $GLOBALS['filters']['manacost_partner_item'] )( $playerok, 'primary' );
check( $builtin['id'] > 0 && $builtin['href'] === '/ad-go/' . $builtin['id'] . '/', 'The visible built-in Playerok slide must also have a counter and a tracked link' );
check( $builtin['src'] === $playerok['src'] && $builtin['link'] === $playerok['link'], 'Tracking does not change the built-in picture or landing page' );
check( $builtin['id'] === HS_Ad_Slots_Route::click_id( $builtin['href'] ), 'The built-in click link is routed' );
$_SERVER['HTTP_USER_AGENT'] = 'Test';
$_POST['ids'] = (string) $builtin['id'];
HS_Ad_Slots_Stats::handle_view();
check( 1 === $GLOBALS['json']['counted'], 'A view of the built-in slide reaches the counter' );
$managed = HS_Ad_Slots_Model::save( 'header_1', array_merge( $third, array( 'advertiser' => 'Новый', 'image_id' => 42, 'erid' => 'E1' ) ) );
$item    = ( $GLOBALS['filters']['manacost_partner_item'] )( $playerok, 'primary' );
check( 'Новый' === $item['name'] && 'https://hs-manacost.ru/ad-go/' . $managed['id'] . '/' === $item['href'] && $managed['id'] === $item['id'], 'Live creative replaces the partner link and counts clicks' );
check( 'https://hs-manacost.ru/site-media/mark/' . $managed['id'] . '/?v=' . $managed['updated'] === $item['src'] && '' === $item['label'], 'Picture from the site address, no extra label on the slide' );
check( ! isset( $item['webp'] ), 'No mobile variant without a matching asset' );
if ( isset( $argv[1] ) ) {
    $GLOBALS['asset'] = $argv[1];
    if ( 'opening' === $argv[2] ) {
        $GLOBALS['article'] = true;
        $opening = HS_Ad_Slots_Model::save( 'article_top', array_merge( $third, array( 'image_id' => 42 ) ) );
        $banner = HS_Ad_Slots_Partners::item( $playerok, 'opening' );
        check( $banner['id'] === $opening['id'], 'Keep the article placement counter' );
        echo $banner['webp'] ?? '';
        exit;
    }
    $GLOBALS['library_route'] = 'library' === $argv[2] ? ['view' => 'list'] : ('card' === $argv[2] ? ['view' => 'card'] : null);
    $GLOBALS['meta_body'] = 'meta' === $argv[2] ? '<table></table>' : '';
    $GLOBALS['front'] = 'home' === $argv[2];
    $GLOBALS['games'] = 'games' === $argv[2];
    $GLOBALS['article'] = 'article' === $argv[2];
    $GLOBALS['single_deck'] = 'single_deck' === $argv[2];
    $GLOBALS['category'] = 'category' === $argv[2];
    $GLOBALS['deck_feed'] = in_array( $argv[2], [ 'item', 'original', 'webp' ], true );
    $mobile = HS_Ad_Slots_Partners::item( $item, 'primary' );
    $base = '/site-media/mark/' . $managed['id'] . '/';
    check( $mobile['href'] === $item['href'] && $mobile['src'] === $item['src'], 'Preserve the click and original asset' );
    check( null === HS_Ad_Slots_Route::media_id( $base . 'webp/foo/' ), 'No other suffixes' );
    check( null === HS_Ad_Slots_Route::click_id( '/ad-go/1/webp/' ), 'The click handler has no variants' );
    if ( in_array( $argv[2], [ 'item', 'home', 'games', 'article', 'single_deck', 'category', 'other', 'meta', 'library', 'card' ], true ) ) {
        echo $mobile['webp'] ?? '';
        exit;
    }
    $_SERVER['REQUEST_URI'] = $base . ( 'original' === $argv[2] ? '' : 'webp/' ) . '?v=123';
    HS_Ad_Slots_Route::dispatch();
    exit( 2 );
}
$kept = HS_Ad_Slots_Model::save( 'header_1', array_merge( $managed, array( 'image_id' => 0 ) ) );
check( '/site-media/primary-mark/' === ( $GLOBALS['filters']['manacost_partner_item'] )( $playerok, 'primary' )['src'], 'Without a picture the partner keeps its current one' );
HS_Ad_Slots_Model::save( 'header_1', array_merge( $kept, array( 'starts' => time() + 3600 ) ) );
check( $builtin === ( $GLOBALS['filters']['manacost_partner_item'] )( $playerok, 'primary' ), 'A scheduled replacement keeps the partner and its separate counter until it starts' );
HS_Ad_Slots_Model::save( 'header_1', array_merge( $kept, array( 'enabled' => false ) ) );
check( null === ( $GLOBALS['filters']['manacost_partner_item'] )( $playerok, 'primary' ), 'Switched-off creative hides the partner' );
$GLOBALS['cache'] = array();
HS_Ad_Slots_Stats::handle_view();
check( 0 === $GLOBALS['json']['counted'], 'Stale markup cannot count views for a hidden built-in slide' );
check( $playerok === ( $GLOBALS['filters']['manacost_partner_item'] )( $playerok, 'other' ), 'Unknown partner keys are untouched' );
$wall = hs_manacost_partner_wallpaper_defaults();
$tracked_wall = ( $GLOBALS['filters']['manacost_partner_wallpaper'] )( $wall );
$wall_id = HS_Ad_Slots_Partners::builtin_counter( 'branding' );
check( $wall_id > 0 && $wall_id === $tracked_wall['id'], 'Built-in wallpaper has its own counter' );
check( $wall_id === HS_Ad_Slots_Route::click_id( $tracked_wall['link'] ) && $wall['link'] === HS_Ad_Slots_Partners::builtin_link( 'branding' ), 'Wallpaper link counts clicks to the original landing page' );
$_POST['ids'] = (string) $wall_id;
HS_Ad_Slots_Stats::handle_view();
check( 1 === $GLOBALS['json']['counted'], 'Built-in wallpaper receives impressions' );
$brand = HS_Ad_Slots_Model::save( 'branding', array_merge( $third, array( 'image_id' => 41 ) ) );
$wp    = ( $GLOBALS['filters']['manacost_partner_wallpaper'] )( $wall );
check( 'https://hs-manacost.ru/ad-go/' . $brand['id'] . '/' === $wp['link'] && 'https://hs-manacost.ru/img-41-full.webp' === $wp['image'] && 'https://hs-manacost.ru/img-41-medium_large.webp' === $wp['compact'], 'Branding replaces the wallpaper artwork and link' );
$_POST['ids'] = $wall_id . ',' . $brand['id'];
HS_Ad_Slots_Stats::handle_view();
check( 1 === $GLOBALS['json']['counted'] && str_contains( end( $GLOBALS['wpdb']->queries ), 'VALUES (' . $brand['id'] . ', ' ), 'A managed wallpaper uses a separate live counter; older pages do not inflate the built-in counter' );
$offloaded = HS_Ad_Slots_Model::save( 'header_2', array_merge( $third, array( 'image_id' => 41 ) ) );
check( 'https://hs-manacost.ru/img-41-full.webp' === ( $GLOBALS['filters']['manacost_partner_item'] )( $playerok, 'secondary' )['src'], 'Offloaded pictures are linked directly, without a redirect' );
check( array( '/x.js', '/wp-content/mu-plugins/hs-manacost-ad-slots/public.js', '/wp-content/mu-plugins/hs-manacost-ad-slots/public.css' ) === HS_Ad_Slots_Places::preserve_assets( array( '/x.js' ) ), 'Optimizers keep the counter and the styles' );
check( 42 === HS_Ad_Slots_Route::media_id( '/site-media/mark/42/' ) && null === HS_Ad_Slots_Route::media_id( '/site-media/mark/x/' ), 'Partner picture route' );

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
check( ! HS_Ad_Slots_Stats::record( $third['id'], 'click' ), 'Owner clicks are not counted' );
$GLOBALS['admin'] = false;
$old = HS_Ad_Slots_Model::save( 'article_end', $card );
HS_Ad_Slots_Model::remove( 'article_end' );
$_POST['ids'] = (string) $old['id'];
HS_Ad_Slots_Stats::handle_view();
check( 0 === $GLOBALS['json']['counted'], 'A previously live creative in the archive cannot gain views from stale markup' );
check( '—' === HS_Ad_Slots_Stats::ctr( 0, 0 ) && '2,50%' === HS_Ad_Slots_Stats::ctr( 400, 10 ), 'CTR format' );

// Routes.
check( 12 === HS_Ad_Slots_Route::click_id( '/ad-go/12/' ) && 12 === HS_Ad_Slots_Route::click_id( '/ad-go/12' ), 'Click route' );
check( null === HS_Ad_Slots_Route::click_id( '/ad-go/0/' ) && null === HS_Ad_Slots_Route::click_id( '/ad-go/12/x' ) && null === HS_Ad_Slots_Route::click_id( '/x/ad-go/1/' ), 'Other paths are not clicks' );
check( HS_Ad_Slots_Route::is_showcase( '/reklama-na-sajte/mesta' ) && ! HS_Ad_Slots_Route::is_showcase( '/reklama-na-sajte/' ), 'Showcase route' );
check( HS_Ad_Slots_Route::is_trial( '/reklama-na-sajte/primer/' ) && ! HS_Ad_Slots_Route::is_trial( '/reklama-na-sajte/primer/x/' ), 'Trial page route' );

// Trial page: demo creatives are never counted and link straight to their address.
check( ! HS_Ad_Slots_Preview::active(), 'Ordinary pages are never in trial mode' );
$GLOBALS['admin'] = false;
$demo = HS_Ad_Slots_Preview::creative( 'promo_code' );
check( null !== $demo && 0 === $demo['id'] && 'MANACOST15' === $demo['code'] && str_ends_with( (string) ( $demo['src'] ?? '' ), 'demo/logo.webp' ), 'Demo promo with a bundled logo' );
check( null === HS_Ad_Slots_Preview::creative( 'header_1' ), 'Real partners stay in the trial carousel' );
$GLOBALS['admin'] = true;
$saved            = HS_Ad_Slots_Preview::creative( 'header_1' );
check( null !== $saved && 0 === $saved['id'] && 'Новый' === $saved['advertiser'], 'The owner previews a saved creative, even switched off, without counters' );
$GLOBALS['admin'] = false;
foreach ( array_keys( $all ) as $key ) {
	$demo = HS_Ad_Slots_Preview::creative( $key );
	if ( null !== $demo ) {
		check( '' === HS_Ad_Slots_Render::tracking( $demo ), "Demo of $key is not counted" );
	}
}
$robots = "User-agent: *\nDisallow: /wp-admin/\n\nSitemap: https://hs-manacost.ru/sitemap.xml\n";
check( "User-agent: *\nDisallow: /ad-go/\nDisallow: /wp-admin/\n\nSitemap: https://hs-manacost.ru/sitemap.xml\n" === HS_Ad_Slots_Route::robots( $robots, true ), 'Crawlers are kept off the click route inside the common group' );
check( $robots === HS_Ad_Slots_Route::robots( $robots, false ), 'Private sites keep their robots text' );

// Showcase: noindex, every place with its screenshots.
$doc = HS_Ad_Slots_Showcase::document();
check( str_contains( $doc, 'showcase.css?ver=' . substr( hash_file( 'sha256', $root . '/showcase.css' ), 0, 16 ) ), 'Public showcase uses the current stylesheet' );
check( false !== strpos( $doc, '<meta name="robots" content="noindex, nofollow">' ), 'Showcase is noindex' );
check( 29 === substr_count( $doc, 'class="hs-ad-sc-card"' ), 'Showcase lists every place once' );
check( 54 === substr_count( $doc, '<img src="https://fixture.invalid/wp-content/mu-plugins/hs-manacost-ad-slots/mockups/' ), 'Showcase shows all 54 screenshots' );
check( false !== strpos( $doc, 'href="https://hs-manacost.ru/reklama-na-sajte/primer/"' ), 'Showcase links to the trial page' );
check( false === strpos( $doc, 'Работает на сайте' ) && false !== strpos( HS_Ad_Slots_Showcase::gallery( true ), 'Работает на сайте' ), 'Wiring status only in the admin' );

// Cache: purge now and at future boundaries only.
$GLOBALS['purges'] = 0;
$GLOBALS['cron']   = array();
HS_Ad_Slots_Cache::refresh( array( 'starts' => 1, 'ends' => time() + 3600 ) );
check( 1 === $GLOBALS['purges'] && 1 === count( $GLOBALS['cron'] ), 'Purge now and once at the future end' );

// Header carousel delay: 6 s by default, kept within 3–30 s, loaded with every page.
check( 6 === HS_Ad_Slots_Model::rotation(), 'Header slides change every 6 seconds by default' );
check( 30 === HS_Ad_Slots_Model::save_rotation( 90 ) && 30 === HS_Ad_Slots_Model::rotation() && true === $GLOBALS['autoload'][ HS_Ad_Slots_Model::ROTATION ], 'Delay is capped at 30 seconds and autoloaded' );
check( 3 === HS_Ad_Slots_Model::save_rotation( 1 ) && 8 === HS_Ad_Slots_Model::save_rotation( 8 ), 'Delay is at least 3 seconds' );

// Advertiser report: a secret link per creative, found among current and archived creatives.
$token = HS_Ad_Slots_Report::token( $card );
check( 1 === preg_match( '/^[a-f0-9]{24}$/', $token ) && $token !== HS_Ad_Slots_Report::token( $patch ), 'Each creative has its own 24-character report token' );
check( 'https://hs-manacost.ru/reklama-otchet/' . $token . '/' === HS_Ad_Slots_Report::url( $card ), 'Report link lives under /reklama-otchet/' );
check( $token === HS_Ad_Slots_Report::token_from_path( '/reklama-otchet/' . $token . '/' ) && null === HS_Ad_Slots_Report::token_from_path( '/reklama-otchet/../wp-admin/' ), 'Only a well-formed report path is accepted' );
check( null !== HS_Ad_Slots_Report::find( $token ) && $card['id'] === HS_Ad_Slots_Report::find( $token )['id'] && null === HS_Ad_Slots_Report::find( str_repeat( '0', 24 ) ), 'A token finds its creative and nothing else' );
$csv = HS_Ad_Slots_Report::csv( $card );
check( str_starts_with( $csv, "\xEF\xBB\xBFДата;Показы;Клики;CTR\r\n" ) && 1 === preg_match( '/\r\n\d{4}-\d{2}-\d{2};\d+;\d+;/', $csv ), 'CSV has a header Excel reads as UTF-8 and one line per day' );

// Deadlines: days left for a running placement, and which places need a decision.
$day = DAY_IN_SECONDS;
$run = array( 'enabled' => true, 'starts' => 0, 'ends' => 1000 * $day );
check( 2 === HS_Ad_Slots_Model::days_left( $run, 997 * $day + 10 ) && 0 === HS_Ad_Slots_Model::days_left( $run, 1000 * $day - 60 ), 'Whole days left until the end' );
check( null === HS_Ad_Slots_Model::days_left( array( 'enabled' => true, 'starts' => 0, 'ends' => 0 ), 5 ) && null === HS_Ad_Slots_Model::days_left( $run, 1000 * $day ), 'No countdown without an end date or after it' );
$saved_store                                         = $GLOBALS['options']['hs_ad_slots'];
$GLOBALS['options']['hs_ad_slots']['slots']          = array();
$GLOBALS['options']['hs_ad_slots']['slots']['article_lead'] = array_merge( $card, array( 'ends' => 1000 * $day ) );
$GLOBALS['options']['hs_ad_slots']['slots']['article_end']  = array_merge( $card, array( 'ends' => 2000 * $day ) );
$due = HS_Ad_Slots_Model::attention( 998 * $day );
check( array( 'article_lead' ) === array_keys( $due ) && 'ending' === $due['article_lead']['state'] && 2 === $due['article_lead']['days'], 'A placement two days from its end needs attention, a distant one does not' );
$due = HS_Ad_Slots_Model::attention( 1500 * $day );
check( 'ended' === ( $due['article_lead']['state'] ?? '' ) && ! isset( $due['article_end'] ), 'An ended placement still needs a decision' );
$GLOBALS['options']['hs_ad_slots'] = $saved_store;

echo "PASS\n";
