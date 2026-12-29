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
class WP_Post {
	public $ID = 0;
	public $post_type = 'hs_vacancy';
	public $post_status = 'publish';
	public $post_password = '';
	public $post_content = '';
	public $post_title = 'Монтажёр';
	public $post_name = 'montazher';
	public function __construct( $id, $type = 'hs_vacancy', $status = 'publish' ) { $this->ID = $id; $this->post_type = $type; $this->post_status = $status; }
}
function is_singular( $type = '' ) { return $GLOBALS['singular'] ?? false; }
function get_post( $id = null ) { return null === $id ? ( $GLOBALS['current'] ?? null ) : ( $GLOBALS['posts'][ $id ] ?? null ); }
function get_post_meta( $id, $key, $single ) { return str_starts_with( $key, '_indexpilot' ) ? ( $GLOBALS['meta_by_key'][ $id ][ $key ] ?? '' ) : ( $GLOBALS['meta'][ $id ] ?? '' ); }
function get_the_terms( $post, $tax ) { return false; }
function wp_date( $format, $ts = null ) { return null === $ts ? '2026-11-30' : gmdate( $format, $ts ); }
function wp_timezone() { return new DateTimeZone( 'Europe/Moscow' ); }
function sanitize_textarea_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function sanitize_email( $v ) { return preg_replace( '/[^A-Za-z0-9@._+-]/', '', (string) $v ); }
function is_email( $v ) { return (bool) filter_var( $v, FILTER_VALIDATE_EMAIL ); }
function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
function esc_url_raw( $v ) { return (string) $v; }
function get_privacy_policy_url() { return 'https://example.test/politika/'; }
function is_user_logged_in() { return false; }
function rest_url( $path ) { return 'https://example.test/wp-json/' . $path; }
function wp_make_link_relative( $url ) { return preg_replace( '#^https?://[^/]+#', '', $url ); }
function has_shortcode( $content, $tag ) { return str_contains( (string) $content, '[' . $tag ); }
function get_page_by_path( $path ) { return $GLOBALS['list_page'] ?? null; }
function get_permalink( $post ) { return 'https://example.test/jobs/'; }
function get_site_icon_url( $size ) { return ''; }
function url_to_postid( $url ) { return 'https://example.test/top-geroev/' === $url ? 70 : 0; }
function get_the_post_thumbnail_url( $post, $size ) { return 70 === $post->ID ? 'https://example.test/wp-content/uploads/top.jpg' : false; }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
class WP_Error {}
function wp_safe_remote_get( $url, $args ) { $GLOBALS['fetched'][] = $url; return str_contains( $url, 'down' ) ? new WP_Error() : array( 'code' => 200, 'body' => '<meta property="og:title" content="Мета-отчет #11 &amp; аберрации"><meta property="og:image" content="https://kolodahearthstone.com/wp-content/uploads/meta.png">' ); }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function get_post_type( $id ) { $post = get_post( $id ); return $post ? $post->post_type : false; }
function get_post_time( $format, $gmt, $post ) { return '2026-11-28T10:00:00+00:00'; }

$root = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-jobs';
require $root . '/examples.php';
require $root . '/model.php';
require $root . '/render.php';
require $root . '/list.php';
require $root . '/single.php';
require $root . '/applications-records.php';
require $root . '/applications.php';
require $root . '/seo.php';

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
check( ! str_contains( $page, '<h1' ), 'The title and the facts are in the masthead' );
check( str_contains( $page, 'Срочно' ) && str_contains( $page, 'Скрыта' ), 'Urgent and hidden labels' );
check( 3 === substr_count( $page, 'class="mcj-chip"' ), 'One chip per category plus «Все»' );
$urgent = HS_Jobs_List::html( array( vacancy( 1, 'edit', 1, array( 'hot' => true ) ), vacancy( 2, 'edit', 1, array( 'hot' => true ) ) ) );
check( str_contains( $urgent, 'Все вакансии срочные' ) && ! str_contains( $urgent, '>Срочно<' ), 'One notice covers a list of exclusively urgent jobs' );
check( ! str_contains( $urgent, 'aria-label="Категории"' ) && str_contains( $urgent, 'type="search"' ), 'One category needs search only' );
check( str_contains( $urgent, 'id="mcj-list"' ), 'The list keeps its anchor' );
check( str_contains( HS_Jobs_List::html( array( vacancy( 1, 'edit', 1, array( 'hot' => true ) ) ) ), '>Срочно<' ), 'A single urgent job keeps its label' );
check( str_contains( $page, 'id="mcj-open" hidden' ), 'Free application form starts collapsed' );
check( str_contains( HS_Jobs_List::html( array() ), 'Сейчас открытых вакансий нет' ), 'Empty list state' );

check( array( 'вакансия закрыта', 'скрыта от посетителей' ) === array_slice( HS_Jobs_Single::facts( vacancy( 5, 'edit', 1, array( 'open' => false, 'status' => 'private' ) ) ), 0, 2 ), 'The masthead names a closed and a hidden vacancy first' );
check( in_array( 'Удалённо', HS_Jobs_Single::facts( vacancy( 5, 'edit', 1, array( 'tags' => array( 'Удалённо' ) ) ) ), true ), 'The tags are facts of the masthead' );
$detail = HS_Jobs_Single::html( vacancy( 5, 'edit', 1, array( 'tasks' => array( 'Писать <гайды>' ), 'bonus' => array() ) ), array() );
check( str_contains( $detail, 'Писать &lt;гайды&gt;' ), 'Sections escape items' );
check( ! str_contains( $detail, 'Будет плюсом' ), 'Empty sections are omitted' );
check( str_contains( $detail, 'id="mcj-form-5"' ) && str_contains( $detail, 'data-vacancy="5"' ), 'Open vacancy has a form' );
check( ! str_contains( $detail, 'не подключён' ) && str_contains( $detail, 'data-endpoint="/wp-json/hs-jobs/v1/applications"' ), 'Form posts to the relative intake endpoint' );
check( ! str_contains( $detail, 'data-nonce' ), 'Cached visitor pages carry no nonce' );
check( str_contains( $detail, '<fieldset disabled data-enable="js">' ) && str_contains( $detail, 'method="post" action="#"' ), 'Without JS the form is locked and can never GET personal data into a URL' );
check( str_contains( $detail, 'name="website" tabindex="-1"' ) && str_contains( $detail, 'class="mcj-hp" aria-hidden="true"' ), 'Honeypot is hidden from people and assistive tech' );
check( str_contains( $detail, 'href="https://example.test/politika/"' ) && str_contains( $detail, 'не дольше года' ), 'Consent links the privacy policy and states retention' );
check( str_contains( HS_Jobs_Single::html( vacancy( 8, 'edit', 1, array( 'until' => '2026-12-15' ) ), array() ), 'Приём откликов до' ), 'Deadline is shown next to the form' );
check( str_contains( $detail, 'data-views="5"' ), 'Published vacancy counts views' );
check( ! str_contains( HS_Jobs_Single::html( vacancy( 9, 'edit', 1, array( 'status' => 'private' ) ), array() ), 'data-views' ), 'Hidden vacancy does not count views' );
check( str_contains( HS_Jobs_List::html( array(), 77 ), 'data-views="77"' ) && ! str_contains( HS_Jobs_List::html( array() ), 'data-views' ), 'List page counts views only when published' );
check( str_contains( $detail, 'pattern="[A-Za-z0-9_]{5,32}"' ), 'Telegram usernames need at least 5 characters' );
check( ! preg_match( '#<label[^>]*>(?:(?!</label>).)*mcj-cnt#s', $detail ), 'Character counter is not part of the field label' );
$closed = HS_Jobs_Single::html( vacancy( 6, 'edit', 1, array( 'open' => false ) ), array() );
check( ! str_contains( $closed, '<form' ) && str_contains( $closed, 'Набор закрыт' ), 'Closed vacancy has no form' );
check( HS_Jobs_Render::icon( '"><script>' ) === HS_Jobs_Render::icon( 'star' ), 'Unknown icons fall back to a safe icon' );

// Closed vacancies are noindex in core robots and in AIOSEO, which removes core robots filters.
$GLOBALS['singular'] = true;
$GLOBALS['current']  = new WP_Post( 41 );
$GLOBALS['meta'][41] = array( 'closed' => true );
$core = HS_Jobs_Render::robots( array( 'index' => true, 'follow' => true, 'max-image-preview' => 'large' ) );
check( true === $core['noindex'] && ! isset( $core['index'] ) && ! isset( $core['max-image-preview'] ), 'Core robots: closed vacancy is noindex even after IndexPilot set index' );
check( array( 'noindex' => 'noindex', 'follow' => 'follow' ) == HS_Jobs_Render::aioseo_robots( array( 'index' => 'index', 'follow' => 'follow' ) ), 'AIOSEO robots: closed vacancy is noindex' );
$GLOBALS['meta'][41] = array( 'until' => '2026-11-30' );
check( array( 'index' => 'index' ) === HS_Jobs_Render::aioseo_robots( array( 'index' => 'index' ) ), 'AIOSEO robots: open vacancy keeps index' );
$GLOBALS['singular'] = false;
$GLOBALS['meta'][41] = array( 'closed' => true );
check( array( 'index' => 'index' ) === HS_Jobs_Render::aioseo_robots( array( 'index' => 'index' ) ), 'Other pages are untouched' );

// Application fields.
list( $app, $bad ) = HS_Jobs_Applications::validate(
	array(
		'name'      => '  <b>Аня</b> ',
		'telegram'  => 'https://t.me/anya_hs/',
		'email'     => 'Anya@Example.COM',
		'portfolio' => 'https://example.org/works',
		'about'     => str_repeat( 'я', 900 ),
		'agree'     => true,
	)
);
check( array() === $bad, 'Valid application passes: ' . implode( ',', $bad ) );
check( 'Аня' === $app['name'] && 'anya_hs' === $app['telegram'] && 'anya@example.com' === $app['email'], 'Fields are normalized' );
check( 800 === mb_strlen( $app['about'] ), 'About is limited to 800 characters' );
check( 'anya_hs' === HS_Jobs_Applications::telegram( '@anya_hs' ) && 'anya_hs' === HS_Jobs_Applications::telegram( 't.me/anya_hs' ), 'Telegram accepts @name and t.me links' );
check( '203.0.113.7' === HS_Jobs_Applications::network( '203.0.113.7' ), 'IPv4 is limited per address' );
check( HS_Jobs_Applications::network( '2001:db8:1:2::1' ) === HS_Jobs_Applications::network( '2001:db8:1:2:ffff::9' ) && HS_Jobs_Applications::network( '2001:db8:1:2::1' ) !== HS_Jobs_Applications::network( '2001:db8:1:3::1' ), 'IPv6 is limited per /64' );
list( , $bad ) = HS_Jobs_Applications::validate( array( 'name' => 'A', 'telegram' => 'ab', 'email' => 'nope', 'portfolio' => 'javascript:alert(1)', 'agree' => '0' ) );
check( array( 'name', 'telegram', 'email', 'portfolio', 'agree' ) === $bad, 'Invalid fields are reported: ' . implode( ',', $bad ) );
list( , $bad ) = HS_Jobs_Applications::validate( array( 'name' => 'Аня', 'telegram' => 'anya_hs', 'agree' => 'on', 'portfolio' => 'ftp://x.test/a' ) );
check( array( 'portfolio' ) === $bad, 'Only http(s) portfolio links are accepted' );
list( , $bad ) = HS_Jobs_Applications::validate( array( 'name' => array( 'x' ), 'telegram' => array(), 'agree' => array( 1 ) ) );
check( array( 'name', 'telegram', 'agree' ) === $bad, 'Non-scalar input is rejected, not cast' );
check( 'https://example.org/%D0%B3%D0%B0%D0%B9%D0%B4' === HS_Jobs_Applications::validate( array( 'portfolio' => ' https://example.org/%D0%B3%D0%B0%D0%B9%D0%B4 ' ) )[0]['portfolio'], 'Percent-encoded portfolio links survive' );
check( '/wp-json/hs-jobs/v1/applications' === HS_Jobs_Applications::endpoint(), 'Endpoint is relative for the mirror' );

// Salary for JobPosting.
check( array( '@type' => 'MonetaryAmount', 'currency' => 'RUB', 'value' => array( '@type' => 'QuantitativeValue', 'unitText' => 'MONTH', 'minValue' => 30000.0 ) ) == HS_Jobs_Seo::salary( 'от 30 000 ₽', 'в месяц' ), 'From-salary per month' );
check( array( 'minValue' => 30000.0, 'maxValue' => 50000.0 ) == array_intersect_key( HS_Jobs_Seo::salary( '30 000–50 000 руб.', 'в месяц' )['value'], array_flip( array( 'minValue', 'maxValue' ) ) ), 'Salary range' );
check( 2000.0 === HS_Jobs_Seo::salary( 'до 2 000 ₽', 'в час' )['value']['maxValue'], 'Up-to salary' );
check( null === HS_Jobs_Seo::salary( 'от 1 500 ₽', 'за статью' ), 'Per-article pay has no schema.org unit' );
check( null === HS_Jobs_Seo::salary( '1 500 ₽ (2 статьи)', 'в неделю' ), 'Two unrelated numbers are not a range' );
check( 50000.0 === HS_Jobs_Seo::salary( 'от 30 000 до 50 000 ₽', 'в месяц' )['value']['maxValue'], '«от … до …» is a range' );
check( null === HS_Jobs_Seo::salary( 'Обсуждается', 'в месяц' ) && null === HS_Jobs_Seo::salary( '5000', 'в месяц' ), 'No amount or currency, no salary' );

// Titles and descriptions.
$job = vacancy( 11, 'edit', 1, array( 'title' => 'Автор гайдов', 'summary' => 'Тир-листы и разборы патчей', 'pay' => 'от 1 500 ₽', 'pay_unit' => 'за статью', 'load' => '1–2 статьи в неделю', 'tags' => array( 'Удалённо' ), 'tasks' => array( 'Писать <гайды>' ) ) );
check( 'Автор гайдов — вакансия, удалённо | Манакост' === HS_Jobs_Seo::vacancy_title( $job ), 'Vacancy title' );
check( 'Автор подборок колод для Стандарта — вакансия | Манакост' === HS_Jobs_Seo::vacancy_title( array_merge( $job, array( 'title' => 'Автор подборок колод для Стандарта' ) ) ), 'A long title drops «удалённо» first' );
check( 'Автор гайдов по колодам Вольного формата — вакансия' === HS_Jobs_Seo::vacancy_title( array_merge( $job, array( 'title' => 'Автор гайдов по колодам Вольного формата' ) ) ), 'A very long title drops the brand' );
$desc = HS_Jobs_Seo::vacancy_description( $job );
check( 'Автор гайдов — от 1 500 ₽ за статью, удалённо. Тир-листы и разборы патчей. Отклик онлайн за 3 минуты.' === $desc, 'Vacancy description: ' . $desc );
check( mb_strlen( HS_Jobs_Seo::vacancy_description( vacancy( 12, 'edit', 1, array( 'summary' => str_repeat( 'слово ', 60 ) ) ) ) ) <= 160, 'Description fits 160 characters' );
$list = HS_Jobs_Seo::list_description( array( $job, vacancy( 13, 'video', 2 ), vacancy( 14, 'video', 2 ) ) );
check( str_starts_with( $list, '3 открытые вакансии Hearthstone в Манакосте: edit, video.' ), 'List description counts public vacancies: ' . $list );
check( str_contains( HS_Jobs_Seo::list_description( array() ), 'открытых вакансий нет' ), 'Empty list description' );

// JobPosting.
$org  = array( '@id' => 'https://example.test/#organization' );
$node = HS_Jobs_Seo::job_posting( array_merge( $job, array( 'until' => '2026-12-15', 'employment' => 'PART_TIME', 'summary' => '<script>x</script>' ) ), $org, '2026-11-28T10:00:00+00:00' );
check( 'JobPosting' === $node['@type'] && 'TELECOMMUTE' === $node['jobLocationType'] && 'Country' === $node['applicantLocationRequirements']['@type'], 'Remote JobPosting' );
check( '2026-12-15T23:59:59+03:00' === $node['validThrough'] && 'PART_TIME' === $node['employmentType'] && $org === $node['hiringOrganization'], 'Deadline in site time, employment, organization reference' );
check( ! isset( $node['baseSalary'] ) && ! str_contains( $node['description'], '<script' ) && str_contains( $node['description'], '<li>' ), 'Description escapes text; per-article pay is omitted' );
check( null === HS_Jobs_Seo::job_posting( array_merge( $job, array( 'open' => false ) ), $org, '' ), 'Closed vacancy has no JobPosting' );
check( null === HS_Jobs_Seo::job_posting( array_merge( $job, array( 'format' => 'Офис в Москве' ) ), $org, '' ), 'Office vacancy without an address has no JobPosting' );

// IndexPilot integration through its public filters.
class Stub_Graph {
	public $nodes = array();
	public function add( array $node ) { $this->nodes[ $node['@id'] ] = $node; }
	public function first( $type ) { foreach ( $this->nodes as $n ) { if ( $type === $n['@type'] ) { return $n; } } return null; }
}
class Stub_Context { public $type = 'post'; public $object_id; public function __construct( $id ) { $this->object_id = $id; } }
$GLOBALS['posts'][50] = new WP_Post( 50 );
$GLOBALS['meta'][50]  = array( 'summary' => 'Монтаж роликов', 'format' => '' );
$GLOBALS['meta_by_key'] = array();
$graph = new Stub_Graph();
$graph->add( array( '@type' => 'Organization', '@id' => 'https://example.test/#organization' ) );
$graph->add( array( '@type' => 'BreadcrumbList', '@id' => 'https://example.test/jobs/v50/#breadcrumb', 'itemListElement' => array( array( '@type' => 'ListItem', 'position' => 1, 'name' => 'Главная', 'item' => 'https://example.test/' ), array( '@type' => 'ListItem', 'position' => 2, 'name' => 'Монтажёр', 'item' => '' ) ) ) );
$GLOBALS['list_page'] = new WP_Post( 60, 'page', 'publish' );
HS_Jobs_Seo::graph( $graph, new Stub_Context( 50 ) );
$posting = $graph->first( 'JobPosting' );
check( null !== $posting && array( '@id' => 'https://example.test/#organization' ) === $posting['hiringOrganization'], 'Graph gets a JobPosting that references the site organization' );
check( array( 'Главная', 'Вакансии', 'Монтажёр' ) === array_column( $graph->first( 'BreadcrumbList' )['itemListElement'], 'name' ) && array( 1, 2, 3 ) === array_column( $graph->first( 'BreadcrumbList' )['itemListElement'], 'position' ), 'Breadcrumb goes through «Вакансии»' );
$GLOBALS['list_page'] = new WP_Post( 60, 'page', 'private' );
$graph2 = new Stub_Graph();
$graph2->add( array( '@type' => 'BreadcrumbList', '@id' => 'b', 'itemListElement' => array( array( 'name' => 'Главная', 'item' => '/' ), array( 'name' => 'Монтажёр', 'item' => '' ) ) ) );
HS_Jobs_Seo::graph( $graph2, new Stub_Context( 50 ) );
check( 2 === count( $graph2->first( 'BreadcrumbList' )['itemListElement'] ) && 'Organization' === $graph2->first( 'JobPosting' )['hiringOrganization']['@type'], 'Private list page is not linked; organization is inlined when the graph has none' );
$GLOBALS['posts'][51] = new WP_Post( 51, 'hs_vacancy', 'private' );
$graph3 = new Stub_Graph();
HS_Jobs_Seo::graph( $graph3, new Stub_Context( 51 ) );
check( array() === $graph3->nodes, 'Private vacancy gets no markup' );
$d50 = HS_Jobs_Seo::description( '', new Stub_Context( 50 ) );
check( 'Монтажёр — оплата обсуждается, удалённо. Монтаж роликов. Отклик онлайн за 3 минуты.' === $d50, 'IndexPilot description for a vacancy: ' . $d50 );
check( 'Своё описание' === HS_Jobs_Seo::description( 'Своё описание', new Stub_Context( 999 ) ), 'Other pages keep IndexPilot values' );
$GLOBALS['meta'][50] = array( 'closed' => true );
check( array( 'noindex', 'follow' ) === HS_Jobs_Seo::robots( array( 'index', 'follow' ), new Stub_Context( 50 ) ), 'IndexPilot robots: closed vacancy is noindex (also drops it from the sitemap)' );
check( array( 'index', 'follow' ) === HS_Jobs_Seo::robots( array( 'index', 'follow' ), new Stub_Context( 999 ) ), 'IndexPilot robots: other pages untouched' );
check( array( 'noindex', 'nofollow' ) === HS_Jobs_Seo::robots( array( 'index', 'nofollow' ), new Stub_Context( 50 ) ), 'An editor nofollow survives closing' );
$page_post = new WP_Post( 60, 'page', 'publish' );
$page_post->post_content = '[hs_jobs]';
$GLOBALS['posts'][60] = $page_post;
check( 'Вакансии Hearthstone в Манакосте — удалённая работа' === HS_Jobs_Seo::title( 'Вакансии | Сайт', new Stub_Context( 60 ) ), 'List page title' );
$GLOBALS['posts'][52] = new WP_Post( 52 );
$GLOBALS['meta'][52]  = array( 'summary' => 'Монтаж роликов' );
check( 'Монтаж роликов' === HS_Jobs_Seo::excerpt( '', 52 ) && 'Своё' === HS_Jobs_Seo::excerpt( 'Своё', 52 ), 'Vacancy excerpt is its summary unless an excerpt is set' );
check( '' === HS_Jobs_Seo::excerpt( '', 51 ) && '' === HS_Jobs_Seo::excerpt( '', 999 ), 'Hidden vacancies and other posts keep an empty excerpt' );
$GLOBALS['posts'][53]                = new WP_Post( 53 );
$GLOBALS['posts'][53]->post_password = 'secret';
$GLOBALS['meta'][53]                 = array( 'summary' => 'Секрет' );
check( '' === HS_Jobs_Seo::excerpt( '', 53 ), 'Password-protected vacancy is not described' );
$GLOBALS['meta_by_key'][60]['_indexpilot_title'] = 'Заголовок редактора';
check( 'Из IndexPilot' === HS_Jobs_Seo::title( 'Из IndexPilot', new Stub_Context( 60 ) ), 'An editor title in IndexPilot wins' );
class Stub_Preview extends Stub_Context { public $values = array(); public function override( $key ) { return $this->values[ $key ] ?? null; } }
$preview = new Stub_Preview( 60 );
$preview->values['seo_title'] = '';
check( 'Вакансии Hearthstone в Манакосте — удалённая работа' === HS_Jobs_Seo::title( 'x', $preview ), 'Preview with a cleared title shows the generated one' );
$preview->values['seo_title'] = 'Черновик';
check( 'Из превью' === HS_Jobs_Seo::title( 'Из превью', $preview ), 'Preview with an unsaved editor title keeps it' );

// Example articles.
check( array( 70, 71 ) === HS_Jobs_Model::sanitize( array( 'examples' => " https://example.test/top-geroev/\nhttps://evil.test/x\n71\n71\n" ) )['examples'], 'Site links become IDs, foreign links and duplicates are dropped' );
check( array( 70 ) === HS_Jobs_Model::sanitize( array( 'examples' => array( 70, -3, 'x' ) ) )['examples'], 'Stored IDs survive re-sanitizing' );
check( HS_Jobs_Examples::MAX === count( HS_Jobs_Examples::clean( range( 1, 20 ) ) ), 'Examples are capped' );
$GLOBALS['posts'][70]             = new WP_Post( 70, 'post', 'publish' );
$GLOBALS['posts'][70]->post_title = 'Топ <героев>';
$GLOBALS['posts'][71]             = new WP_Post( 71, 'post', 'draft' );
$GLOBALS['posts'][72]             = new WP_Post( 72, 'post', 'publish' );
$GLOBALS['posts'][72]->post_password = 'secret';
$examples = HS_Jobs_Examples::html( array( 70, 71, 72, 999 ) );
check( 1 === substr_count( $examples, 'class="mcj-ex"' ) && str_contains( $examples, 'Топ &lt;героев&gt;' ) && str_contains( $examples, 'top.jpg' ), 'Only published unprotected posts are shown, escaped' );
check( '' === HS_Jobs_Examples::html( array( 71 ) ), 'No visible examples means no section' );
$detail = HS_Jobs_Single::html( vacancy( 5, 'edit', 1, array( 'examples' => array( 70 ) ) ), array() );
check( str_contains( $detail, 'Примеры наших материалов' ), 'Vacancy page shows examples' );

// Partner-site examples.
$ext = HS_Jobs_Model::sanitize( array( 'examples' => "https://kolodahearthstone.com/meta-11/\nhttp://kolodahearthstone.com/plain/\nhttps://kolodahearthstone.com.evil.test/x/\nhttps://www.kolodahearthstone.com/down/\n70" ) )['examples'];
check( 3 === count( $ext ) && 70 === $ext[2], 'Partner https links are kept, http and look-alike hosts dropped: ' . json_encode( $ext, JSON_UNESCAPED_UNICODE ) );
check( array( 'url' => 'https://kolodahearthstone.com/meta-11/', 'title' => 'Мета-отчет #11 & аберрации', 'image' => 'https://kolodahearthstone.com/wp-content/uploads/meta.png' ) === $ext[0], 'Title and cover come from Open Graph' );
check( 'www.kolodahearthstone.com' === $ext[1]['title'] && '' === $ext[1]['image'], 'Unavailable partner page keeps the link with the host as title' );
$GLOBALS['fetched'] = array();
check( HS_Jobs_Model::sanitize( array( 'examples' => $ext ) )['examples'] === $ext && array() === $GLOBALS['fetched'], 'Stored partner entries are not fetched again' );
$tampered = HS_Jobs_Examples::clean( array( array( 'url' => 'https://kolodahearthstone.com/a/', 'title' => '<b>x</b>', 'image' => 'https://evil.test/i.png' ), array( 'url' => 'javascript:alert(1)', 'title' => 'x' ) ) );
check( 1 === count( $tampered ) && '' === $tampered[0]['image'] && 'x' === $tampered[0]['title'], 'Stored entries are revalidated' );
$ext_html = HS_Jobs_Examples::html( array( array( 'url' => 'https://kolodahearthstone.com/a/', 'title' => 'Отчёт & "B"', 'image' => '' ) ) );
check( str_contains( $ext_html, 'href="https://kolodahearthstone.com/a/"' ) && str_contains( $ext_html, 'Отчёт &amp; &quot;B&quot;' ) && str_contains( $ext_html, 'mcj-ex-ph' ), 'Partner card is escaped, with a placeholder cover' );
check( "https://kolodahearthstone.com/a/" === HS_Jobs_Examples::as_text( array( array( 'url' => 'https://kolodahearthstone.com/a/', 'title' => 't', 'image' => '' ) ) ), 'Admin field lists partner links' );

// Default social image for vacancies.
check( null === HS_Jobs_Seo::og_image( null, 70, '_indexpilot_og_image_id', true ), 'No option, no default image' );
$GLOBALS['options'][ HS_Jobs_Seo::OG_OPTION ] = 900;
$GLOBALS['posts'][80] = new WP_Post( 80 );
check( 900 === HS_Jobs_Seo::og_image( null, 80, '_indexpilot_og_image_id', true ), 'Vacancy gets the default social image' );
check( array( 900 ) === HS_Jobs_Seo::og_image( null, 80, '_indexpilot_og_image_id', false ), 'Non-single request gets a list' );
check( null === HS_Jobs_Seo::og_image( null, 70, '_indexpilot_og_image_id', true ), 'Articles keep their own image logic' );
check( null === HS_Jobs_Seo::og_image( null, 80, '_indexpilot_title', true ), 'Other meta keys are untouched' );

echo "PASS\n";
