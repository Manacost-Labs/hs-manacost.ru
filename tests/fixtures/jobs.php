<?php
// Vacancy data rules and markup escaping; only WordPress formatting boundaries are substituted.
define( 'ABSPATH', '/' );
function sanitize_text_field( $v ) { return trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $v ) ) ); }
function sanitize_html_class( $v ) { return preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $v ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_url( $v ) { return preg_match( '#^(https?:)?/#', (string) $v ) ? htmlspecialchars( (string) $v, ENT_QUOTES ) : ''; }
function human_time_diff( $from ) { return '2 дня'; }
function home_url( $path = '' ) { return 'https://example.test' . $path; }
function wp_get_upload_dir() { return array( 'baseurl' => 'https://example.test/wp-content/uploads' ); }
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }
class WP_Post { public $ID = 0; public function __construct( $id ) { $this->ID = $id; } }
function is_singular( $type = '' ) { return $GLOBALS['singular'] ?? false; }
function get_post() { return $GLOBALS['current'] ?? null; }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ] ?? ''; }
function wp_date( $format ) { return '2026-11-30'; }

$root = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-jobs';
require $root . '/model.php';
require $root . '/render.php';
require $root . '/list.php';
require $root . '/single.php';

// Stored fields are normalized from form input.
$data = HS_Jobs_Model::sanitize(
	array(
		'summary'      => '<b>Гайды</b>   и   тир-листы',
		'pay'          => str_repeat( 'x', 100 ),
		'tags'         => "Удалённо, Сдельно\nУдалённо,  ,Частичная занятость, a, b, c, d",
		'tasks'        => "Писать гайды\r\n\r\n  Разбирать патчи  \n<script>alert(1)</script>",
		'requirements' => array( 'Рейтинг 8 000+', array( 'nested' ), '' ),
		'until'        => '2026-02-30',
		'hot'          => '1',
		'unknown'      => 'dropped',
	)
);
check( 'Гайды и тир-листы' === $data['summary'], 'Strips tags and collapses whitespace' );
check( 60 === mb_strlen( $data['pay'] ), 'Limits text length' );
check( array( 'Удалённо', 'Сдельно', 'Частичная занятость', 'a', 'b', 'c' ) === $data['tags'], 'Tags split by commas/lines, deduplicated, at most 6' );
check( array( 'Писать гайды', 'Разбирать патчи', 'alert(1)' ) === $data['tasks'], 'One list item per non-empty line, tags stripped' );
check( array( 'Рейтинг 8 000+' ) === $data['requirements'], 'Non-scalar and empty list items are dropped' );
check( '' === $data['until'], 'Impossible dates are rejected' );
check( true === $data['hot'] && false === $data['closed'], 'Flags become booleans' );
check( ! isset( $data['unknown'] ), 'Unknown keys are not stored' );
check( HS_Jobs_Model::sanitize( $data ) === $data, 'Sanitizing stored data is idempotent' );
check( HS_Jobs_Model::sanitize( 'garbage' )['tags'] === array(), 'Non-array meta is treated as empty' );
check( '2026-12-31' === HS_Jobs_Model::sanitize( array( 'until' => '2026-12-31' ) )['until'], 'Valid dates are kept' );

// Category style is safelisted.
check( array( 'color' => 'navy', 'icon' => 'star', 'order' => 0 ) === HS_Jobs_Model::sanitize_style( array( 'color' => 'red;}body{', 'icon' => '../x', 'order' => 'x' ) ), 'Unknown style values fall back' );
check( 999 === HS_Jobs_Model::sanitize_style( array( 'order' => 5000 ) )['order'], 'Order is bounded' );

// Open/closed rules.
check( HS_Jobs_Model::is_open( array( 'closed' => false, 'until' => '' ), '2026-11-30' ), 'No deadline means open' );
check( HS_Jobs_Model::is_open( array( 'closed' => false, 'until' => '2026-11-30' ), '2026-11-30' ), 'Deadline day is inclusive' );
check( ! HS_Jobs_Model::is_open( array( 'closed' => false, 'until' => '2026-11-29' ), '2026-11-30' ), 'Past deadline closes' );
check( ! HS_Jobs_Model::is_open( array( 'closed' => true, 'until' => '' ), '2026-11-30' ), 'Closed flag wins' );

// Grouping follows category order, then name.
function vacancy( $id, $slug, $order, $extra = array() ) {
	return array_merge(
		HS_Jobs_Model::sanitize( array() ),
		array(
			'id'       => $id,
			'slug'     => 'v' . $id,
			'title'    => 'Вакансия ' . $id,
			'url'      => 'https://example.test/jobs/v' . $id . '/',
			'status'   => 'publish',
			'time'     => 1000 + $id,
			'open'     => true,
			'format'   => 'Удалённо',
			'start'    => 'Сразу после тестового',
			'category' => array( 'slug' => $slug, 'name' => strtoupper( $slug ), 'color' => '#2a77bf', 'icon' => 'dev', 'order' => $order ),
		),
		$extra
	);
}
$groups = HS_Jobs_Model::group( array( vacancy( 1, 'video', 2 ), vacancy( 2, 'edit', 1 ), vacancy( 3, 'video', 2 ) ) );
check( array( 'edit', 'video' ) === array_column( array_column( $groups, 'category' ), 'slug' ), 'Groups ordered by category order' );
check( 2 === count( $groups[1]['items'] ), 'Vacancies stay in their group' );

// Russian plurals.
foreach ( array( 1 => 'вакансия', 2 => 'вакансии', 5 => 'вакансий', 11 => 'вакансий', 21 => 'вакансия', 24 => 'вакансии', 112 => 'вакансий' ) as $n => $form ) {
	check( HS_Jobs_List::plural( $n, 'вакансия', 'вакансии', 'вакансий' ) === $form, "Plural for $n" );
}

// Similar vacancies prefer the same category and exclude the current one.
$similar = HS_Jobs_Single::pick_similar( vacancy( 1, 'video', 1 ), array( vacancy( 1, 'video', 1 ), vacancy( 2, 'edit', 1 ), vacancy( 3, 'video', 1 ), vacancy( 4, 'dev', 1 ) ) );
check( array( 3, 2 ) === array_column( $similar, 'id' ), 'Same category first, at most two, never itself' );

// Markup escapes stored values and shows negotiable pay.
$evil = vacancy( 7, 'edit', 1, array( 'title' => '<img src=x onerror=alert(1)>', 'summary' => '"><script>x</script>', 'tags' => array( '<b>tag</b>' ), 'url' => 'javascript:alert(1)', 'pay' => '' ) );
$row  = HS_Jobs_List::row( $evil );
check( ! str_contains( $row, '<img' ) && ! str_contains( $row, '<script' ) && ! str_contains( $row, '<b>tag' ), 'Row escapes text' );
check( str_contains( $row, 'href=""' ), 'Unsafe URLs are dropped' );
check( str_contains( $row, 'Обсуждается' ) && str_contains( $row, 'is-tbd' ), 'Empty pay reads as negotiable' );
$page = HS_Jobs_List::html( array( vacancy( 1, 'video', 2, array( 'hot' => true ) ), vacancy( 2, 'edit', 1, array( 'status' => 'private' ) ) ) );
check( 1 === substr_count( $page, 'id="mc-jobs"' ), 'One root element' );
check( str_contains( $page, '<b>2</b> вакансии' ) && str_contains( $page, '<b>2</b> направления' ), 'Facts count vacancies and categories' );
check( str_contains( $page, 'Срочно' ) && str_contains( $page, 'Скрыта' ), 'Urgent and hidden labels' );
check( 3 === substr_count( $page, 'class="mcj-chip"' ), 'One chip per category plus «Все»' );
check( str_contains( $page, 'id="mcj-open" hidden' ), 'Free application form starts collapsed' );
check( str_contains( HS_Jobs_List::html( array() ), 'Сейчас открытых вакансий нет' ), 'Empty list state' );

$detail = HS_Jobs_Single::html( vacancy( 5, 'edit', 1, array( 'tasks' => array( 'Писать <гайды>' ), 'bonus' => array() ) ), array() );
check( str_contains( $detail, 'Писать &lt;гайды&gt;' ), 'Sections escape items' );
check( ! str_contains( $detail, 'Будет плюсом' ), 'Empty sections are omitted' );
check( str_contains( $detail, 'id="mcj-form-5"' ) && str_contains( $detail, 'data-vacancy="5"' ), 'Open vacancy has a form' );
check( str_contains( $detail, 'Приём откликов ещё не подключён' ), 'Form states upfront that nothing is sent yet' );
check( str_contains( $detail, '<fieldset disabled data-enable="js">' ) && str_contains( $detail, 'method="post" action="#"' ), 'Without JS the form is locked and can never GET personal data into a URL' );
check( str_contains( $detail, 'pattern="[A-Za-z0-9_]{5,32}"' ), 'Telegram usernames need at least 5 characters' );
check( ! preg_match( '#<label[^>]*>(?:(?!</label>).)*mcj-cnt#s', $detail ), 'Character counter is not part of the field label' );
$closed = HS_Jobs_Single::html( vacancy( 6, 'edit', 1, array( 'open' => false ) ), array() );
check( ! str_contains( $closed, '<form' ) && str_contains( $closed, 'Набор закрыт' ), 'Closed vacancy has no form' );
check( HS_Jobs_Render::icon( '"><script>' ) === HS_Jobs_Render::icon( 'star' ), 'Unknown icons fall back to a safe icon' );

// Closed vacancies are noindex in core robots and in AIOSEO, which removes core robots filters.
$GLOBALS['singular'] = true;
$GLOBALS['current']  = new WP_Post( 41 );
$GLOBALS['meta'][41] = array( 'closed' => true );
check( true === HS_Jobs_Render::robots( array( 'max-image-preview' => 'large' ) )['noindex'], 'Core robots: closed vacancy is noindex' );
check( array( 'noindex' => 'noindex', 'follow' => 'follow' ) == HS_Jobs_Render::aioseo_robots( array( 'index' => 'index', 'follow' => 'follow' ) ), 'AIOSEO robots: closed vacancy is noindex' );
$GLOBALS['meta'][41] = array( 'until' => '2026-11-30' );
check( array( 'index' => 'index' ) === HS_Jobs_Render::aioseo_robots( array( 'index' => 'index' ) ), 'AIOSEO robots: open vacancy keeps index' );
$GLOBALS['singular'] = false;
$GLOBALS['meta'][41] = array( 'closed' => true );
check( array( 'index' => 'index' ) === HS_Jobs_Render::aioseo_robots( array( 'index' => 'index' ) ), 'Other pages are untouched' );

echo "PASS\n";
