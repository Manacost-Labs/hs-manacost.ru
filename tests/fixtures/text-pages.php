<?php
// Text pages: the closed list, the masthead facts and the cleaner of old texts. Only WordPress formatting is substituted.
define( 'ABSPATH', '/' );
function add_filter( $hook, $cb, $prio = 10, $args = 1 ) { $GLOBALS['hooks'][ $hook ][ $prio ] = $cb; }
function add_action( $hook, $cb, $prio = 10, $args = 1 ) { add_filter( $hook, $cb, $prio, $args ); }
function remove_filter( $hook, $cb, $prio = 10 ) { unset( $GLOBALS['hooks'][ $hook ][ $prio ] ); }
function has_action( $hook ) { return $GLOBALS['masthead'] ?? true; }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8', false ); }
function esc_attr( $v ) { return esc_html( $v ); }
function esc_url( $v ) { return esc_html( $v ); }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function untrailingslashit( $v ) { return rtrim( $v, '/' ); }
function user_trailingslashit( $v ) { return rtrim( $v, '/' ) . '/'; }
function wp_strip_all_tags( $v ) { return trim( strip_tags( (string) $v ) ); }
function wpautop( $text ) {
	$block = '~^<(?:/?(?:h\d|ul|ol|li|table|tbody|tr|td|div|p)\b)~';
	return implode( "\n", array_map( static fn( $part ) => preg_match( $block, $part ) ? $part : '<p>' . str_replace( "\n", '<br>', $part ) . '</p>', array_filter( array_map( 'trim', preg_split( '~\n\s*\n~', $text ) ) ) ) );
}
function is_page() { return $GLOBALS['is_page'] ?? true; }
function is_preview() { return $GLOBALS['is_preview'] ?? false; }
function is_embed() { return false; }
function get_page_uri( $post ) { return $post->path; }
function get_queried_object() { return $GLOBALS['post']; }
function get_queried_object_id() { return $GLOBALS['post']->ID; }
function get_the_ID() { return $GLOBALS['post']->ID; }
function get_the_title() { return $GLOBALS['post']->post_title; }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['settings'] ?? ''; }
function in_the_loop() { return true; }
class WP_Post {
	public $ID = 7;
	public $post_status = 'publish';
	public $post_password = '';
	public $post_title = 'Старая страница';
	public $path = '';
	public function __construct( $path ) { $this->path = $path; }
}
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }

$root = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/';
require $root . 'hs-text-pages.php';
check( HS_Text_Pages::class === $GLOBALS['hooks']['template_include'][100][0], 'The page template is replaced after tagDiv' );

// The list: every artwork is a head picture or a category masthead, every section link is a path of the site.
preg_match( '~const ARTS\b.*?\n\t\);~s', file_get_contents( $root . 'hs-manacost-category-archive/archive.php' ), $art );
$pages = HS_Text_Pages_List::service() + HS_Text_Pages_List::archive();
check( count( $pages ) === count( HS_Text_Pages_List::service() ) + count( HS_Text_Pages_List::archive() ), 'A page is listed once' );
foreach ( $pages as $path => $page ) {
	check( isset( $art[0] ) && ( str_contains( $art[0], "'" . $page['art'] . "'" ) || is_file( $root . 'hs-manacost-category-archive/heads/' . $page['art'] . '-960.webp' ) ), "Known artwork: $path" );
	check( in_array( $page['body'], array( 'stored', 'clean', 'rating', 'none' ), true ), "Known body: $path" );
	check( 'none' !== $page['body'] || array() !== ( $page['links'] ?? array() ), "A page without text offers links: $path" );
	foreach ( array_keys( $page['edit'] ?? array() ) as $pattern ) {
		check( false !== @preg_match( $pattern, '' ), "Valid pattern: $path $pattern" );
	}
	foreach ( array_merge( isset( $page['now'] ) ? array( $page['now'] ) : array(), ...array_values( $page['links'] ?? array() ) ) as $link ) {
		check( (bool) preg_match( '~^(?:/[a-z0-9/_-]*/(?:#[a-z]+)?|https?://[^\s"<>]+)$~i', $link[0] ) && '' !== $link[1], "Link: $path {$link[0]}" );
	}
}
check( null === HS_Text_Pages_List::find( 'hearthstone-top-decks' ), 'Other pages keep the theme' );

// Template: only a public page of the list, and only while the shared masthead exists.
$template = static function ( string $path, array $state = array() ) {
	$GLOBALS['post'] = new WP_Post( $path );
	foreach ( array( 'post_status', 'post_password' ) as $field ) {
		$GLOBALS['post']->$field = $state[ $field ] ?? $GLOBALS['post']->$field;
	}
	$GLOBALS['is_preview'] = $state['preview'] ?? false;
	$GLOBALS['masthead']   = $state['masthead'] ?? true;
	return HS_Text_Pages::template( 'theme.php' );
};
check( 'theme.php' === $template( 'unknown' ), 'Unknown page' );
check( 'theme.php' === $template( 'jobs', array( 'post_status' => 'private' ) ), 'Private page' );
check( 'theme.php' === $template( 'jobs', array( 'post_password' => 'x' ) ), 'Page with a password' );
check( 'theme.php' === $template( 'jobs', array( 'preview' => true ) ), 'Preview' );
check( 'theme.php' === $template( 'jobs', array( 'masthead' => false ) ), 'No masthead, no template' );
$GLOBALS['settings'] = array( 'td_sidebar_position' => 'no_sidebar' );
check( str_ends_with( $template( 'jobs' ), '/hs-text-pages/template.php' ) && ! HS_Text_Pages::has_sidebar(), 'A service page follows its own setting' );
check( '[hs_jobs]' === HS_Text_Pages::content( '[hs_jobs]' ), 'Stored content is not touched' );
check( str_ends_with( $template( 'contacts' ), '/hs-text-pages/template.php' ) && HS_Text_Pages::has_sidebar(), 'An archive page keeps the reading width' );
$GLOBALS['settings'] = array( 'td_sidebar' => 'cs', 'td_page_layout' => 'x' );
check( array( 'page-pagebuilder-title.php' ) === HS_Text_Pages::theme_settings( null, 7, '_wp_page_template' ), 'The logo is not a second H1' );
check( array( array( 'td_page_layout' => 'x' ) ) === HS_Text_Pages::theme_settings( null, 7, 'td_page' ) && isset( $GLOBALS['hooks']['get_post_metadata'][10] ), 'The page takes the common sidebar' );
check( null === HS_Text_Pages::theme_settings( null, 8, 'td_page' ) && null === HS_Text_Pages::theme_settings( null, 7, '_thumbnail_id' ), 'Other posts and settings are left alone' );
check( '<p>Форма вопросов по турниру закрыта.</p>' === HS_Text_Pages::content( '<iframe src="https://example.org/form"></iframe>' ), 'A dead form gives way to a sentence' );
$template( 'rejting-top-kolod-hearthstone' );
check( ! HS_Text_Pages::has_sidebar(), 'The wide table takes the whole width' );
check( '<h2 class="hs-article-component hs-v-section">А</h2><h2 class="own">Б</h2><h2 class="hs-article-component hs-v-section" id="c">В</h2>' === HS_Text_Pages::titles( '<h2>А</h2><h2 class="own">Б</h2><h2 id="c">В</h2>' ), 'Bare titles get the common look' );
check(
	array( 'страница 2016 года', array( 'before' => 'сейчас — ', 'text' => 'Мета', 'url' => 'https://example.test/meta/' ) ) === HS_Text_Pages::facts( array( 'year' => 2016, 'now' => array( '/meta/', 'Мета' ) ) ),
	'An archive page names its year and the current section'
);

// Cleaner.
$clean = static fn( string $raw, array $lost = array() ): string => HS_Text_Pages_Clean::html( $raw, 'Правила турниров', $lost );
$old   = <<<'HTML'
[vc_row][vc_column width="1/2"]<h2 style="color:red"><span>Правила турниров</span></h2>
<h2 style="text-align: center;"><strong>Условия: </strong></h2>

<span style="color: #0000ff;" onclick="alert(1)">Обычный <strong>текст</strong> и <em>курсив</em>.</span><script>alert(2)</script>

<ul><li>Первый<ul><li>Вложенный</li></ul></li><li> </li><li>[hs_card id="EX1_015"]Инженер[/hs_card]</li></ul>

<h3><strong>Мы предоставляем:</strong></h3>

<strong>Отдельная строка:</strong>
[/vc_column][/vc_row]
[vc_raw_html]PGI+[/vc_raw_html]
HTML;
$html = $clean( $old );
check( ! str_contains( $html, 'Правила турниров' ), 'The title of the page is not repeated' );
check( str_contains( $html, '<h2>Условия</h2>' ) && str_contains( $html, '<h3>Мы предоставляем</h3>' ) && str_contains( $html, '<h2>Отдельная строка</h2>' ), 'Two levels of titles without colons' );
check( str_contains( $html, '<p>Обычный <strong>текст</strong> и <em>курсив</em>.</p>' ), 'Emphasis stays, colours go' );
check( str_contains( $html, '<li>Первый<ul><li>Вложенный</li></ul></li>' ) && ! str_contains( $html, '<li></li>' ), 'Nested lists without empty entries' );
check( str_contains( $html, '[hs_card id="EX1_015"]Инженер[/hs_card]' ), 'Card names stay for their plugin' );
check( ! preg_match( '~style=|onclick|alert|vc_|PGI~', $html ), 'No decoration, scripts or builder shortcodes' );

$links = $clean( '<a href="http://hs-manacost.ru/meta">Мета</a> <a href="https://vk.com/manacost" onclick="x()">ВК</a> <a href="http://dead.example/">Потеряна</a> <a href="/a.png">Картинка</a> <a href="javascript:alert(1)">Скрипт</a>', array( 'http://dead.example/' ) );
check( '<p><a href="https://example.test/meta/">Мета</a> <a href="https://vk.com/manacost" target="_blank" rel="nofollow noopener">ВК</a> Потеряна Картинка Скрипт</p>' === $links, 'Own, outside, lost and unsafe links: ' . $links );
check( '<p>Сайт - о <strong>играх</strong></p>' === $clean( '<h5><a href="http://dead.example/">Сайт</a> - о <strong>играх</strong></h5>', array( 'http://dead.example/' ) ), 'A line with a lost address is still a line' );
check( '<h2>Раздел</h2>' === $clean( '<h2><a id="20"></a>Раздел</h2>' ), 'A bare anchor does not turn a title into a line' );

$columns = $clean( '<table><tr><td><ul><li>А</li></ul></td><td><ul><li>Б</li></ul></td></tr></table>' );
check( '<div class="hs-text-columns"><div><ul><li>А</li></ul></div><div><ul><li>Б</li></ul></div></div>' === $columns, 'A layout table becomes columns' );
$table = $clean( '<table style="width:9px"><tr><td>1 место</td><td>2 место</td></tr><tr><td>32</td><td>16</td></tr></table>' );
check( '<div class="hs-article-component hs-v-table"><table><tbody><tr><td>1 место</td><td>2 место</td></tr><tr><td>32</td><td>16</td></tr></tbody></table></div>' === $table, 'A table of data stays a table' );
$nested = $clean( '<table><tr><td>Кон<table><tbody><tr><td>Жрец</td></tr></tbody></table></td><td>Про</td></tr><tr><td>1</td><td>2</td></tr></table>' );
check( 1 === substr_count( $nested, 'Жрец' ) && 1 === substr_count( $nested, 'Про' ), 'A table inside a cell is shown once: ' . $nested );
foreach ( array(
	'https://hs-manacost.ru/rules.pdf' => 'https://example.test/rules.pdf',
	'/o-nas/#soczseti'                 => 'https://example.test/o-nas/#soczseti',
	'/feedback?type=bug'               => 'https://example.test/feedback/?type=bug',
	'http://hs-manacost.ru'            => 'https://example.test/',
	'mailto:a@example.test'            => 'mailto:a@example.test',
) as $stored => $shown ) {
	check( '<p><a href="' . $shown . '">А</a></p>' === $clean( '<p><a href="' . $stored . '">А</a></p>' ), 'Own address: ' . $stored . ' ' . $clean( '<p><a href="' . $stored . '">А</a></p>' ) );
}
check( str_contains( $clean( '<p><a href="//cdn.example/x">А</a></p>' ), 'href="//cdn.example/x" target="_blank"' ), 'A bare host is an outside address' );
check( '<p>Карта [hs_card id="EX1_015"]Инженер[/hs_card]</p>' === $clean( '<h2>Карта [hs_card id="EX1_015"]Инженер[/hs_card]</h2>' ), 'A card in a heading keeps its shortcode' );
check( '' === $clean( '<p><img src="/lost.jpg"></p><iframe src="https://example.org/"></iframe>' ), 'Lost pictures and widgets leave nothing' );

$plate  = '<div class="tamlier-feature-margin"><h2>Чётный Шаман</h2><p>Винрейт: 56.85%</p><p>Всего игр: 201231</p><p>Популярность: 13.57%</p><p>Лучший противник: Разбойник (Винрейт - 86.66%)</p><a href="http://hs-manacost.ru/gajd/">Гайд</a></div>';
$rating = HS_Text_Pages_Clean::rating( $plate . $plate );
check( 1 === substr_count( $rating, '<th scope="row">Чётный Шаман</th><td>56,85%</td><td>201 231</td><td>13,57%</td><td>Разбойник, 86,66%</td><td>—</td>' ), 'One row per archetype: ' . $rating );
check( str_contains( $rating, '<h2>Гайды 2018 года</h2><ul><li><a href="https://example.test/gajd/">Гайд</a></li></ul>' ), 'Guides under the table' );
check( '' === HS_Text_Pages_Clean::rating( '<p>Другая разметка</p>' ), 'Unknown markup gives no empty table' );
echo "PASS\n";
