<?php
/** No WordPress boot or requests. Only use ordinary, escaped links. */
define( 'ABSPATH', '/' );
function esc_attr( $value ) { return htmlspecialchars( $value, ENT_QUOTES ); }
function esc_html( $value ) { return esc_attr( $value ); }
function esc_url( $value ) { return str_starts_with( $value, '/' ) ? esc_attr( $value ) : ''; }
function home_url( $path ) { return $path; }
function check( $ok, $name ) { if ( ! $ok ) { throw new RuntimeException( $name ); } }

require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-soft-nav/controls.php';
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/common-virtual-page/links.php';

$modes = HS_Tool_Controls::modes( array( 'wild' => '/w/', 'bg' => '/b/', 'standard' => '/s/' ), 'bg' );
check( 3 === substr_count( $modes, '<li>' ) && 1 === substr_count( $modes, 'aria-current=' ), 'One selection' );
check( str_contains( $modes, 'data-hs-mode="bg" aria-current="page">Поля сражений</a>' ), 'Mode key and name' );
check( strpos( $modes, 'Вольный' ) < strpos( $modes, 'Стандарт' ), 'Explicit order' );

$single = HS_Tool_Controls::modes( array( 'wild' => '/a/?format=wild', 'unknown' => '/evil' ), 'wild', true );
check( ! str_contains( $single, '<li>' ) && ! str_contains( $single, '/evil' ) && str_contains( $single, 'data-format="wild"' ), 'Only available inline choices' );
check( str_contains( $single, 'data-hs-mode="wild" aria-current="page">Вольный</a>' ), 'Wild remains wild in the first position' );
$arch = HS_Tool_Controls::modes( array( 'standard' => '', 'wild' => '/w/?q=a&x=b' ), 'standard' );
check( str_contains( $arch, '<span data-hs-mode="standard" aria-current="page">' ) && str_contains( $arch, 'href="/w/?q=a&amp;x=b"' ), 'Current text and escaped URL' );

$rank = HS_Tool_Controls::filter( 'rank', 'Ранг <tier>', array( 'legend' => array( 'Легенда <1>', '/m/' ), 1 => array( 'Топ', '/m/r/' ) ), '1', 'true' );
check( str_contains( $rank, 'data-hs-swap-nav="rank"' ) && str_contains( $rank, 'aria-label="Ранг &lt;tier&gt;"' ), 'Swap and accessible name' );
check( str_contains( $rank, 'Легенда &lt;1&gt;' ) && str_contains( $rank, 'aria-current="true">Топ</a>' ), 'Numeric choices and text' );
$crests = HS_Tool_Controls::crests( array( '' => array( 'Все', '/a/', '' ), 'mage' => array( 'Маг <1>', '/a/?class=mage&q=x', '/mage.webp' ), 'druid' => array( 'Друид', '/a/?class=druid', '/druid.webp', 'Друид — нет колод', true ) ), 'mage' );
check( str_contains( $crests, '>Все</a>' ) && str_contains( $crests, 'aria-current="true" aria-label="Маг &lt;1&gt;"' ) && str_contains( $crests, '?class=mage&amp;q=x' ), 'Crest links keep a name and the selection' );
check( str_contains( $crests, 'class="is-empty"' ) && str_contains( $crests, 'title="Друид — нет колод"' ), 'A class without results is marked' );
$bar = HS_Tool_Controls::bar( $rank, '/a/', '<input name="q">', $crests );
check( str_contains( $bar, 'method="get" action="/a/" data-hs-soft' ) && str_contains( $bar, '<noscript><button type="submit">' ) && str_contains( $bar, 'class="hs-bar__send" type="submit"' ), 'Fields work with and without the script' );
check( ! str_contains( HS_Tool_Controls::bar( $rank, '', '' ), '<form' ), 'No form without fields' );
check( '<details class="hs-bar__more"><summary>Ещё фильтры</summary><div><select></select></div></details>' === HS_Tool_Controls::more( '<select></select>', false ) && str_contains( HS_Tool_Controls::more( '', true ), 'hs-bar__more" open>' ), 'Rare filters fold until one of them is chosen' );
$cover = HS_Tool_Controls::cover( '/art.webp', '<strong>Имя</strong>', '/x/', '/spare.webp' );
check( str_contains( $cover, '<a class="hs-cover" href="/x/">' ) && str_contains( $cover, 'loading="lazy"' ) && str_contains( $cover, '/spare.webp' ) && str_contains( $cover, 'is-broken' ), 'Cover link with a spare picture' );
check( ! str_contains( HS_Tool_Controls::cover( '', 'Имя' ), '<img' ), 'No picture, plain navy' );
$first = HS_Tool_Controls::cover( '/art.webp', 'Имя', '', '', true );
check( str_contains( $first, ' loading="eager" data-no-lazy="1"' ) && ! str_contains( $cover, 'data-no-lazy' ), 'Covers of the first screen do not wait for the lazy loader' );
check( str_contains( HS_Tool_Controls::section( 'Декабрь <2026>', '9 обликов' ), '<h2>Декабрь &lt;2026&gt;</h2><p>9 обликов</p>' ), 'Section title with its fact' );
$links = HS_Section_Links::html( 'Ещё <по мете>', array( array( '/meta/?a=1&b=2', 'Мета <1>' ), array( 'javascript:alert(1)', 'Чужой адрес' ) ) );
check( 1 === preg_match( '~^<nav class="hs-links" aria-labelledby="(hs-links-[0-9a-f]{6})"><div class="hs-sec"><h2 id="\\1">Ещё &lt;по мете&gt;</h2></div><ul><li><a href="/meta/\\?a=1&amp;b=2">Мета &lt;1&gt;</a></li>~u', $links ), 'Related links: a named list under the common title' );
check( ! str_contains( $links, 'javascript:' ) && '' === HS_Section_Links::html( 'Пусто', array() ) && array() === HS_Section_Links::category( 'none', 'Нет' ), 'No unsafe address, no empty block' );
if ( '--catalog' === ( $argv[1] ?? '' ) ) {
	// No public route. Render the real controls and tile with local assets only.
	$mu    = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/';
	$css   = file_get_contents( $mu . 'hs-soft-nav/tools.css' );
	$sheet = 'data:image/webp;base64,' . base64_encode( file_get_contents( $mu . 'hs-soft-nav/modes.webp' ) );
	require_once $mu . 'hs-card-tile/tile.php';
	require_once $mu . 'hs-card-tile/deck.php';
	?>
<!doctype html>
<html lang="ru">
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Manacost · Игровые компоненты</title>
<style>
<?php
	echo str_replace( 'url("modes.webp")', 'url("' . $sheet . '")', $css );
	echo file_get_contents( $mu . 'hs-card-tile/tile.css' );
	$feed = file_get_contents( $mu . '../plugins/wp-manacost-decks_old/assets/css/hs-decks-front.css' );
	// Keep the catalogue offline, without unrelated theme assets or viewport rules.
	echo explode( '.hs-decks-container-server.hs-view-list .hs-decks-grid {', strstr( $feed, ':is(.hs-decks-view-switch, .hs-view-toggle) {' ), 2 )[0];
?>
body { margin: 0; font: 16px/1.5 Arial, sans-serif; color: var(--hs-tool-text); }
html[data-hs-theme=dark] { background: #102430; }
main { margin: auto; max-width: 760px; padding: 16px; background: #fff; }
html[data-hs-theme=dark] main { background: #102430; }
h1 { margin: 0; font-size: clamp(16px, 4vw, 22px); }
h2 { font-size: 16px; margin: 20px 0 6px; }
header { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; }
header button { font: inherit; background: var(--hs-filter-panel); color: var(--hs-filter-text); border: 1px solid var(--hs-filter-border); padding: 8px; border-radius: var(--hs-tool-radius); cursor: pointer; }
</style>
<main class="hs-tools">
<header><h1>Игровые компоненты</h1><button type="button" aria-pressed="false">Тёмная тема</button></header>
<h2>Формат</h2>
<div class="hs-mode-strip"><nav aria-label="Формат" data-hs-modes>
<?php echo HS_Tool_Controls::modes( array( 'standard' => '/s/', 'wild' => '/w/', 'bg' => '/b/' ), 'standard', true ); ?>
</nav></div>
<h2>Выборка</h2>
<?php
	echo HS_Tool_Controls::filter( 'rank', 'Ранг', array( 'legend' => array( 'Легенда', '/l/' ), 'diamond' => array( 'Алмаз', '/d/' ) ), 'legend' );
	echo HS_Tool_Controls::filter( 'period', 'Период', array( 'day' => array( 'Сутки', '/1/' ), 'week' => array( '7 дней', '/7/' ), 'month' => array( '30 дней', '/30/' ) ), 'week' );
?>
<h2>Вид колод</h2>
<?php echo hs_deck_view_switch(); ?>
<h2>Панель витрины</h2>
<?php
	$crest = static fn( string $key ): string => 'data:image/webp;base64,' . base64_encode( file_get_contents( $mu . 'hs-manacost-category-archive/crests/' . $key . '.webp' ) );
	echo HS_Tool_Controls::bar( HS_Tool_Controls::filter( 'kind', 'Раздел', array( 'a' => array( 'Облики', '/a/' ), 'b' => array( 'Монеты', '/b/' ) ), 'a' ), '/a/', '<label><span>Поиск</span><input type="search" name="q" placeholder="Герой"></label><label><span>Редкость</span><select name="r"><option value="">Любая редкость</option><option value="1">Легендарная</option></select></label>', str_replace( array( 'src="/mage"', 'src="/druid"' ), array( 'src="' . $crest( 'mage' ) . '"', 'src="' . $crest( 'druid' ) . '"' ), HS_Tool_Controls::crests( array( '' => array( 'Все', '/a/', '' ), 'mage' => array( 'Маг', '/m/', '/mage' ), 'druid' => array( 'Друид', '/d/', '/druid', 'Друид — нет колод', true ) ), '' ) ) );
	$list = static fn( string $label, string ...$options ): string => '<label><span>' . $label . '</span><select name="' . md5( $label ) . '"><option value="">' . implode( '</option><option>', $options ) . '</option></select></label>';
	echo HS_Tool_Controls::bar( HS_Tool_Controls::nav( 'format', 'Формат', HS_Tool_Controls::modes( array( 'standard' => '/s/', 'wild' => '/w/' ), 'wild' ) ), '/a/', $list( 'Ранг', 'Все ранги', 'Легенда' ) . $list( 'Период', 'Неделя', '3 дня' ) . HS_Tool_Controls::more( $list( 'Противник', 'Против всех', 'Против мага' ) . $list( 'Монетка', 'Любой ход', 'Первый ход' ) . $list( 'Регион', 'Все регионы', 'Европа' ), false ) );
	echo HS_Tool_Controls::section( 'Декабрь 2026', '9 обликов' );
	echo HS_Section_Links::html( 'Ещё по мете', array( array( '/meta/', 'Мета' ), array( '/archetypes/', 'Архетипы' ), array( '/matchups/', 'Матчапы' ) ) );
	echo '<div style="height:180px;max-width:240px;display:grid">' . HS_Tool_Controls::cover( '', '<strong>Арт не пришёл</strong><small>Маг</small>' ) . '</div>';
?>
<h2>Плитки без иллюстрации</h2>
<ul class="hs-alg-tiles">
<?php
	foreach ( array( array( 'Огненный шар', 4, 'common', 2 ), array( 'Сильвана Ветрокрылая', 6, 'legendary', 1 ), array( 'Неизвестная стоимость', null, 'rare', 1 ) ) as $i => $card ) {
		echo '<li>' . HS_Card_Tile::html( 'demo-' . $i, $card[0], $card[1], $card[2], $card[3], array( 'href' => '/card/', 'lightbox' => false, 'art' => '' ) ) . '</li>';
	}
?>
</ul>
<p role="status">Нажмите на режим или фильтр, чтобы проверить состояние выбора.</p>
</main>
<script>
const statusLine = document.querySelector('[role=status]');
document.querySelector('button').onclick = event => {
	const dark = document.documentElement.dataset.hsTheme !== 'dark';
	document.documentElement.dataset.hsTheme = dark ? 'dark' : 'light';
	event.currentTarget.setAttribute('aria-pressed', String(dark));
};
document.addEventListener('click', event => {
	const view = event.target.closest('.hs-view-btn');
	if (view) {
		view.parentNode.querySelectorAll('button').forEach(button => button.setAttribute('aria-pressed', String(button === view)));
		statusLine.textContent = view.textContent;
		return;
	}
	const link = event.target.closest('a');
	if (!link) return;
	event.preventDefault();
	const nav = link.closest('nav');
	if (nav) {
		nav.querySelector('[aria-current]')?.removeAttribute('aria-current');
		link.setAttribute('aria-current', 'page');
	}
	statusLine.textContent = link.querySelector('.hs-alg-tile__name')?.textContent || link.textContent;
});
</script>
</html>
	<?php
	exit;
}
echo "PASS\n";
