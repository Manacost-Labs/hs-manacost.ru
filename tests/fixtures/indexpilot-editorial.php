<?php
define( 'ABSPATH', __DIR__ );
class WP_Post {
	public $post_type = 'post';
	public $post_status = 'publish';
	public $post_password = '';
}
function get_option( $key, $default ) { return $GLOBALS['dictionary'] ?? $default; }
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
function esc_html( $value ) { return htmlspecialchars( $value ); }
function is_admin() { return false; }
function add_action( $hook, $callback ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function get_post( $id ) { return 12 === $id ? $GLOBALS['article'] : null; }
function get_the_terms( $id, $taxonomy ) { return $GLOBALS['terms'][ $taxonomy ] ?? false; }
function check( $ok, $case ) { if ( ! $ok ) { throw new RuntimeException( $case ); } }
require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-seo-audit/class-decks-routes.php';
require __DIR__ . '/../../wordpress/mu-plugins/hs-indexpilot-editorial.php';
$registry = new class() {
	public $vars = array();
	public function register( $name, $value ) { $this->vars[ $name ] = $value; }
};
check( array_keys( $hooks ) === array( 'indexpilot_register_variables' ), 'opt-in only' );
$hooks['indexpilot_register_variables']( null );
$hooks['indexpilot_register_variables']( $registry );
$ctx = (object) array( 'type' => 'post', 'subtype' => 'post', 'object_id' => 12 );
$article = new WP_Post();
$term = static fn( $slug, $name = '' ) => (object) compact( 'slug', 'name' );
$topic = $registry->vars['hs_article_topic'];
$hub = $registry->vars['hs_article_hub'];
foreach ( HS_Manacost_SEO_Decks_Routes::CLASSES as $slug => $info ) {
	$terms = array( 'category' => array( $term( 'top-decks-article' ), $term( $info[2] ) ) );
	check( 'Колоды ' . $info[1] === $topic( $ctx ), $slug );
	check( '/hearthstone-top-decks/' . $slug . '/' === $hub( $ctx ), $slug );
}
$terms = array( 'category' => array( $term( 'top-decks-article' ) ) );
check( 'Колоды Hearthstone' === $topic( $ctx ), 'general decks' );
check( '/hearthstone-top-decks/' === $hub( $ctx ), 'general target' );
$terms['post_tag'] = array( $term( 'home', 'Жрец' ) );
check( 'Колоды Hearthstone' === $topic( $ctx ), 'service tag ignored' );
$terms['post_tag'] = array( $term( 'priest', 'Прист' ) );
check( 'Колоды Жреца' === $topic( $ctx ), 'alias' );
check( '/hearthstone-top-decks/zhrec/' === $hub( $ctx ), 'current class target' );
$terms['category'][] = $term( 'mage-hearthstone' );
check( 'Колоды Hearthstone' === $topic( $ctx ), 'multiple classes' );
$terms['category'] = array( $term( 'novosti' ) );
check( '' === $topic( $ctx ), 'news with priest tag' );
$terms['category'] = array( $term( 'polya-srazhenij' ) );
check( '' === $topic( $ctx ), 'general BG is not a strategy' );
$terms['post_tag'] = array( $term( 'builds', 'Сборки' ) );
check( '/battleground/strategies/' === $hub( $ctx ), 'BG combination' );
$terms['category'][] = $term( 'top-decks-article' );
check( '' === $topic( $ctx ), 'mixed mode' );
$terms = array( 'category' => array( $term( 'gajdy-po-strategijam-polej-srazhenij' ) ) );
check( 'Сборки Полей сражений' === $topic( $ctx ), 'strategies' );
foreach ( array( null, (object) array(), (object) array( 'type' => 'term', 'subtype' => 'post_tag', 'object_id' => 12 ) ) as $bad ) {
	check( '' === $topic( $bad ), 'invalid context' );
}
foreach ( array( 'post_password' => 'locked', 'post_status' => 'draft', 'post_type' => 'page' ) as $key => $value ) {
	$article = new WP_Post();
	$article->$key = $value;
	check( '' === $hub( $ctx ), $key );
}
$brief = HS_IndexPilot_Editorial::brief( array( 'top-decks-article' ), array( 'прист' ) );
check( 'zhrec' === $brief['group'] && in_array( 'топ колоды жреца', $brief['queries'], true ), 'curated queries' );
check( ! empty( $brief['questions'] ) && 2 === count( $registry->vars ), 'editorial fields stay internal' );
check( array() === HS_IndexPilot_Editorial::brief( array( 'novosti' ), array() ), 'no irrelevant prompts' );
check( array() === HS_IndexPilot_Editorial::brief( array( 'top-decks-article', 'volnyj-rezhim' ), array() ), 'wild format excluded' );
foreach ( HS_Manacost_SEO_Decks_Routes::CLASSES as $slug => $info ) {
	$brief = HS_IndexPilot_Editorial::brief( array( 'top-decks-article', $info[2] ), array() );
	check( ! empty( $brief['queries'] ) && ! empty( $brief['intent'] ), 'class queries ' . $slug );
}
check( 'arena' === HS_IndexPilot_Editorial::brief( array( 'arena-hearthstone' ), array() )['group'], 'arena' );
check( 'wild' === HS_IndexPilot_Editorial::brief( array( 'volnyj-rezhim' ), array() )['group'], 'wild' );
$rule = array( 'categories' => array( 7 ), 'tags' => array(), 'topic' => 'Класс', 'hub' => '/test/', 'synonyms' => array() );
$exact = array( 'tags' => array( 42 ), 'topic' => 'Сборка' ) + $rule;
check( 'Сборка' === HS_IndexPilot_Topics::match_rules( array( $rule, $exact ), array( 7 ), array( 42 ) )['topic'], 'most specific' );
check( 'Класс' === HS_IndexPilot_Topics::match_rules( array( $exact, $rule ), array( 7 ), array() )['topic'], 'tag removed' );
check( ! empty( HS_IndexPilot_Topics::match_rules( array( $rule, array( 'topic' => 'Другая' ) + $rule ), array( 7 ), array() )['conflict'] ), 'conflict' );

$high = array( 'priority' => 10000, 'topic' => 'Главная' ) + $rule;
$other = array( 'categories' => array( 8 ) ) + $rule;
$third = array( 'categories' => array( 9 ) ) + $rule;
foreach ( array( array( $third, $other, $high ), array( $high, $third, $other ) ) as $ordered ) {
	check( 'Главная' === ( HS_IndexPilot_Topics::match_rules( $ordered, array( 7, 8, 9 ), array() )['topic'] ?? '' ), 'priority after tie' );
}
check( 'Сборка' === HS_IndexPilot_Topics::match_rules( array( $high, $exact ), array( 7 ), array( 42 ) )['topic'], 'specificity before priority' );
check( ! empty( HS_IndexPilot_Topics::match_rules( array( $high, array( 'priority' => 10000 ) + $other ), array( 7, 8 ), array() )['conflict'] ), 'equal priorities' );
$generic = $high + array( 'format' => 'Стандарт', 'queries' => array(), 'questions' => array(), 'intent' => 'Выбор' );
$dictionary = array( 'current' => array( 'version' => 1, 'owner' => 1, 'date' => 'today', 'json' => json_encode( array( $generic ) ) ) );
$cats = array( (object) array( 'slug' => 'top-decks-article', 'term_id' => 7 ) );
$selected = HS_IndexPilot_Topics::selection( $cats, array() );
check( 'Главная' === $selected['topic'] && ! isset( $selected['priority'] ), 'private priority' );
check( 'zhrec' === ( HS_IndexPilot_Topics::selection( $cats, array(), array( 'Прист' ) )['group'] ?? '' ), 'pending class refines generic decks' );
check( 'Главная' === HS_IndexPilot_Topics::selection( $cats, array(), array( 'Обзор' ) )['topic'], 'unrelated pending tag' );
$saved = array( (object) array( 'slug' => 'prist', 'term_id' => 77, 'name' => 'Прист' ) );
check( 'zhrec' === ( HS_IndexPilot_Topics::selection( $cats, $saved )['group'] ?? '' ), 'saved class refines generic decks' );
$with_class = array_merge( $cats, array( (object) array( 'slug' => HS_Manacost_SEO_Decks_Routes::CLASSES['zhrec'][2], 'term_id' => 80 ) ) );
$unrelated = array( (object) array( 'slug' => 'review', 'term_id' => 81, 'name' => 'Обзор' ) );
check( $selected === HS_IndexPilot_Topics::selection( $with_class, $unrelated ), 'saved unrelated tag must preserve the configured topic and hub' );
check( $selected === HS_IndexPilot_Topics::selection( $with_class, array(), array( 'Обзор' ) ), 'pending unrelated tag must preserve the configured topic and hub' );
$dictionary['current']['json'] = json_encode( array( $generic, $exact + $generic ) );
$selected = HS_IndexPilot_Topics::selection( $cats, array( (object) array( 'slug' => 'special', 'term_id' => 42, 'name' => 'Тест' ) ), array( 'Прист' ) );
check( 'Сборка' === $selected['topic'], 'updated dictionary and explicit tag win' );

// Discover cover width and og:image mismatch checks in HS_IndexPilot_Admin.
require __DIR__ . '/../../wordpress/mu-plugins/hs-indexpilot-editorial/admin.php';
$GLOBALS['attach_meta'] = array(
	101 => array( 'width' => 1176, 'height' => 597 ),
	102 => array( 'width' => 1200, 'height' => 630 ),
	103 => array( 'width' => 1280, 'height' => 720 ),
);
function wp_get_attachment_metadata( $id ) { return $GLOBALS['attach_meta'][ $id ] ?? false; }
$narrow = HS_IndexPilot_Admin::cover_warnings( 101, 0 );
check( 1 === count( $narrow ) && str_contains( $narrow[0], '1176×597' ) && str_contains( $narrow[0], '1200 px' ), 'warns on 1176x597 cover' );
check( array() === HS_IndexPilot_Admin::cover_warnings( 102, 0 ), '1200x630 passes Discover width check' );
check( array() === HS_IndexPilot_Admin::cover_warnings( 102, 102 ), 'matching og:image and thumbnail passes' );
$mismatch = HS_IndexPilot_Admin::cover_warnings( 101, 103 );
check( 1 === count( $mismatch ) && str_contains( $mismatch[0], 'og:image' ), 'large og:image over narrow thumb warns only about mismatch' );
$both = HS_IndexPilot_Admin::cover_warnings( 103, 101 );
check( 2 === count( $both ) && str_contains( $both[0], '1176×597' ) && str_contains( $both[1], 'og:image' ), 'narrow og:image over large thumb warns on both width and mismatch' );
check( 0 === HS_IndexPilot_Admin::resolve_cover_id( array( 'og_image_id' => '' ), 'og_image_id', 101 ), 'explicit empty og_image_id clears saved DB fallback' );
check( 0 === HS_IndexPilot_Admin::resolve_cover_id( array( 'thumbnail_id' => '-1' ), 'thumbnail_id', 101 ), 'WP -1 thumbnail_id resolves to 0' );
check( 101 === HS_IndexPilot_Admin::resolve_cover_id( array(), 'og_image_id', 101 ), 'omitted og_image_id falls back to saved DB value' );
echo "PASS\n";
