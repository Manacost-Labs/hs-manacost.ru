<?php
// SEO audit rules unit test fixture with WordPress stubs.
define( 'ABSPATH', '/' );
define( 'DAY_IN_SECONDS', 86400 );
define( 'HOUR_IN_SECONDS', 3600 );

function check( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
function home_url( $path = '' ) {
	return ( $GLOBALS['site'] ?? 'https://hs-manacost.ru' ) . $path;
}
function wp_parse_url( $url, $part = -1 ) {
	return parse_url( $url, $part );
}
function sanitize_title( $v ) {
	return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', (string) $v ) );
}
function wp_strip_all_tags( $text ) {
	return trim( strip_tags( (string) $text ) );
}
if ( ! function_exists( 'wp_unslash' ) ) {
	function wp_unslash( $s ) {
		return $s;
	}
}

require __DIR__ . '/../../wordpress/mu-plugins/hs-manacost-seo-audit.php';

$S = 'HS_Manacost_SEO_Audit';

// The page sitemap already has the root. Only virtual class pages need our map.
if ( isset( $argv[1] ) && 'sitemap' === $argv[1] ) {
	function get_option( $key ) { return $GLOBALS['public']; }
	function wp_get_environment_type() { return $GLOBALS['environment']; }
	function status_header( $n ) { check( 200 === $n, 'expected HTTP 200' ); }
	function esc_xml( $s ) { return htmlspecialchars( $s, ENT_XML1 | ENT_QUOTES, 'UTF-8' ); }
	$map = 'HS_Manacost_SEO_Decks_Sitemap';
	check( class_exists( $map ), 'missing virtual class sitemap' );
	$site = $argv[2];
	$public = $argv[3];
	$environment = $argv[4];
	$_SERVER['REQUEST_URI'] = $argv[5];
	$robots = $map::robots( "User-agent: *\nSitemap: https://hs-manacost.ru/sitemap.xml\n", $public );
	check( $robots === $map::robots( $robots, $public ), 'duplicate Sitemap directive' );
	fwrite( STDERR, $robots );
	$map::serve();
	exit;
}

// 1. Clean class slug extraction.
check( 11 === count( $S::CLASSES ), 'eleven classes configured' );
check( 'mag' === $S::class_slug_from_path( '/hearthstone-top-decks/mag/' ), 'mag clean slug' );
check( 'death-knight' === $S::class_slug_from_path( '/hearthstone-top-decks/death-knight' ), 'death-knight clean slug' );
check( '' === $S::class_slug_from_path( '/hearthstone-top-decks/unknown/' ), 'unknown class rejected' );
check( '' === $S::class_slug_from_path( '/hearthstone-top-decks/' ), 'root feed has no class slug' );

// 2. Legacy single-hop 301 targets.
$redirects = array(
	array( '/top-kolody/', array(), '/hearthstone-top-decks/' ),
	array( '/top-kolody/top-kolody-maga/', array(), '/hearthstone-top-decks/mag/' ),
	array( '/top-kolody/top-kolody-rycarya-smerti/', array(), '/hearthstone-top-decks/death-knight/' ),
	array( '/top-kolody/top-kolody-oxotnika-na-demonov/', array(), '/hearthstone-top-decks/oxotnik-na-demonov/' ),
	array( '/top-kolody/top-kolody-druida/', array(), '/hearthstone-top-decks/druid/' ),
	array( '/top-kolody-rycarya-smerti/', array(), '/hearthstone-top-decks/death-knight/' ),
	array( '/hearthstone-top-decks/rycar-smerti/', array(), '/hearthstone-top-decks/death-knight/' ),
	array( '/hearthstone-top-decks/dk/', array(), '/hearthstone-top-decks/death-knight/' ),
	array( '/hearthstone-top-decks/dh/', array(), '/hearthstone-top-decks/oxotnik-na-demonov/' ),
	array( '/hearthstone-top-decks/ohotnik/', array(), '/hearthstone-top-decks/oxotnik/' ),
	array( '/hearthstone-top-decks/ohotnik-na-demonov/', array(), '/hearthstone-top-decks/oxotnik-na-demonov/' ),
	array( '/arena-tir-list/', array(), '/arena/class-tier-list/' ),
	array( '/arena-tir-list', array(), '/arena/class-tier-list/' ),
	array( '/shaman-decks/', array(), '/hearthstone-top-decks/shaman/' ),
	array( '/shaman-decks', array(), '/hearthstone-top-decks/shaman/' ),
	array( '/battlegrounds/', array(), '/battleground-meta/' ),
	array( '/battlegrounds', array(), '/battleground-meta/' ),
	array( '/battlegrounds/child/', array(), '' ),
	array( '/battleground-meta/', array(), '' ),
	array( '/battleground/heroes/', array(), '' ),
	array( '/strategii-bg/', array(), '/battleground/strategies/' ),
	array( '/archetypes/', array(), '/hearthstone-top-decks/' ),
	array( '/top-kolody/top-koloda-druida/', array(), '/hearthstone-top-decks/druid/' ),
	array( '/top-kolody/top-kolody-maga/maga-za-fevral-2015/', array(), '' ),
	array( '/rejting-top-kolod/', array(), '/hearthstone-top-decks/' ),
	array( '/rejting-top-kolod/vse/', array(), '/hearthstone-top-decks/' ),
	array( '/rejting-top-kolod/maga/', array(), '/hearthstone-top-decks/mag/' ),
	array( '/deck_class/mag/', array(), '/hearthstone-top-decks/mag/' ),
	array( '/deck_class/death-knight/', array(), '/hearthstone-top-decks/death-knight/' ),
	array( '/deck_class/unknown/', array(), '' ),
	array( '/hearthstone-top-decks/', array( 'hs_class' => 'mag' ), '/hearthstone-top-decks/mag/' ),
	array( '/hearthstone-top-decks/', array( 'hs_class' => 'mag', 'utm_source' => 'tg' ), '/hearthstone-top-decks/mag/' ),
	array( '/hearthstone-top-decks/', array( 'hs_class' => 'mag', 'hs_mode' => 'volnyj' ), '' ),
	array( '/hearthstone-top-decks/mag/', array(), '' ),
);
foreach ( $redirects as $case ) {
	$got = $S::legacy_redirect_target( $case[0], $case[1] );
	check( $case[2] === $got, "redirect {$case[0]} got {$got}, want {$case[2]}" );
}

// All old paths in the migration manifest, independently of the plugin's lookup table.
foreach ( array(
	'top-kolody-zhreca' => 'zhrec', 'top-kolody-maga' => 'mag', 'top-koloda-druida' => 'druid',
	'top-kolody-razbojnika' => 'razbojnik', 'top-kolody-voina' => 'voin', 'top-kolody-oxotnika' => 'oxotnik',
	'top-kolody-oxotnik-na-demonov' => 'oxotnik-na-demonov', 'top-kolody-paladina' => 'paladin',
	'top-kolody-shamana' => 'shaman', 'top-kolody-chernoknizhnika' => 'chernoknizhnik',
) as $old => $new ) {
	check( "/hearthstone-top-decks/$new/" === $S::legacy_redirect_target( "/top-kolody/$old/" ), $old );
}
check( '' === $S::legacy_redirect_target( '/hearthstone-top-decks/', array( 'hs_class' => 'mag', 'hs_mode' => 'standart' ) ), 'preserve standard filter' );
check( '' === $S::legacy_redirect_target( '/hearthstone-top-decks/', array( 'hs_class' => array('mag') ) ), 'reject arrays' );
// The archetype statistics section takes /archetypes/ over while it is on; switched off, the old redirect returns.
// Declared at run time: a top-level class would be hoisted and change the table above.
eval( 'final class HS_Archetypes_Page { public static bool $off = false; public static function disabled(): bool { return self::$off; } }' );
check( '' === $S::legacy_redirect_target( '/archetypes/' ), 'archetype section owns /archetypes/' );
HS_Archetypes_Page::$off = true;
check( '/hearthstone-top-decks/' === $S::legacy_redirect_target( '/archetypes/' ), 'disabled archetype section restores the redirect' );

// 3. Class metadata.
check( 'Колоды Мага в Hearthstone — коды и винрейт | Манакост' === $S::class_title( 'mag' ), 'mag SEO title' );
check( str_contains( $S::class_description( 'mag' ), 'Колоды Мага для Стандарта и Вольного' ), 'mag SEO description' );

// 4. Short title enrichment (< 40 UTF-8 chars without Hearthstone/Манакост).
check( 'Новая карта Жреца — Hearthstone | Манакост' === $S::enrich_short_title( 'Новая карта Жреца' ), 'short title gets suffix' );
check( 'Гайд по Hearthstone' === $S::enrich_short_title( 'Гайд по Hearthstone' ), 'title with Hearthstone unchanged' );
check( 'Колоды на Манакост' === $S::enrich_short_title( 'Колоды на Манакост' ), 'title with Манакост unchanged' );
$long = 'Очень длинный заголовок гайда по колоде без бренда и названия игры';
check( $long === $S::enrich_short_title( $long ), 'title >= 40 chars unchanged' );

// 5. NewsArticle age downgrade (> 30 days).
$now = strtotime( '2026-12-03 12:00:00 UTC' );
check( false === $S::should_downgrade_news_article( $now - 5 * DAY_IN_SECONDS, $now ), '5-day news stays NewsArticle' );
check( false === $S::should_downgrade_news_article( $now - 30 * DAY_IN_SECONDS, $now ), '30-day news stays NewsArticle' );
check( true === $S::should_downgrade_news_article( $now - 31 * DAY_IN_SECONDS, $now ), '31-day news downgrades to Article' );

// Mock Graph to test filter_schema_graph().
$graph = new class() {
	public array $nodes = array();
	public function first( string $type ): ?array {
		foreach ( $this->nodes as $n ) {
			if ( ( $n['@type'] ?? '' ) === $type ) {
				return $n;
			}
		}
		return null;
	}
	public function add( array $node ): void {
		$this->nodes[ $node['@id'] ] = $node;
	}
};
$graph->add(
	array(
		'@id'           => 'https://hs-manacost.ru/#website',
		'@type'         => 'WebSite',
		'url'           => 'https://hs-manacost.ru/',
		'name'          => 'Манакост Hearthstone',
	)
);
$graph->add(
	array(
		'@id'           => 'https://hs-manacost.ru/#organization',
		'@type'         => 'Organization',
		'url'           => 'https://hs-manacost.ru/',
		'name'          => 'Манакост',
		'sameAs'        => array( 'https://t.me/manacost_ru' ),
	)
);
$graph->add(
	array(
		'@id'           => 'https://hs-manacost.ru/old-news/#article',
		'@type'         => 'NewsArticle',
		'datePublished' => '2018-06-15T12:00:00+03:00',
	)
);
$S::filter_schema_graph( $graph, (object) array( 'object_id' => 1 ) );
check( 'Article' === $graph->nodes['https://hs-manacost.ru/old-news/#article']['@type'], 'old NewsArticle downgraded to Article' );
check( in_array( 'Манакост', $graph->nodes['https://hs-manacost.ru/#website']['alternateName'] ?? array(), true ), 'WebSite enriched with brand alternateName' );
check( 'SearchAction' === ( $graph->nodes['https://hs-manacost.ru/#website']['potentialAction']['@type'] ?? '' ), 'WebSite enriched with SearchAction' );
check( in_array( 'Manacost', $graph->nodes['https://hs-manacost.ru/#organization']['alternateName'] ?? array(), true ), 'Organization enriched with brand alternateName' );
$org_same_as = $graph->nodes['https://hs-manacost.ru/#organization']['sameAs'] ?? array();
check( array( 'https://t.me/manacost_ru', 'https://vk.com/manacost' ) === $org_same_as, 'Organization sameAs merges VK without duplicating Telegram' );

// 5b. Virtual class route own URL, breadcrumbs and schema graph alignment.
$_SERVER['REQUEST_URI'] = '/hearthstone-top-decks/mag/';
check( 'https://hs-manacost.ru/hearthstone-top-decks/mag/' === HS_Manacost_SEO_Decks_Schema::filter_indexpilot_own_url( 'https://hs-manacost.ru/hearthstone-top-decks/' ), 'class own_url matches class path' );
$class_crumbs = HS_Manacost_SEO_Decks_Schema::filter_indexpilot_breadcrumbs( array() );
check( 3 === count( $class_crumbs ) && 'https://hs-manacost.ru/hearthstone-top-decks/mag/' === $class_crumbs[2]['url'], 'class breadcrumbs have 3 levels ending at class URL' );
$class_graph = clone $graph;
$class_graph->nodes = array(
	'https://hs-manacost.ru/hearthstone-top-decks/#webpage' => array(
		'@id'   => 'https://hs-manacost.ru/hearthstone-top-decks/#webpage',
		'@type' => 'WebPage',
		'url'   => 'https://hs-manacost.ru/hearthstone-top-decks/',
		'name'  => 'Топ колоды Hearthstone',
	),
	'https://hs-manacost.ru/hearthstone-top-decks/#breadcrumb' => array(
		'@id'             => 'https://hs-manacost.ru/hearthstone-top-decks/#breadcrumb',
		'@type'           => 'BreadcrumbList',
		'itemListElement' => array(),
	),
);
HS_Manacost_SEO_Decks_Schema::filter_class_schema_graph( $class_graph, null );
check( 'https://hs-manacost.ru/hearthstone-top-decks/mag/' === $class_graph->nodes['https://hs-manacost.ru/hearthstone-top-decks/#webpage']['url'], 'class WebPage.url updated to class path' );
check( 3 === count( $class_graph->nodes['https://hs-manacost.ru/hearthstone-top-decks/#breadcrumb']['itemListElement'] ), 'class BreadcrumbList updated to 3 levels' );
unset( $_SERVER['REQUEST_URI'] );

// 6. Card image alt resolution.
$cards = array(
	'NEW1_021' => 'Вестник рока',
	'EX1_298'  => 'Рагнарос Повелитель Огня',
);
check( 'Вестник рока' === $S::resolve_card_alt_from_src( 'https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/NEW1_021.png', $cards ), 'card alt from hearthstonejson' );
check( 'Рагнарос Повелитель Огня' === $S::resolve_card_alt_from_src( 'https://hs-manacost.ru/?hs_tooltip_img=https%3A%2F%2Fart.hearthstonejson.com%2Fv1%2Frender%2Flatest%2FruRU%2F256x%2FEX1_298.png', $cards ), 'card alt from tooltip proxy url' );
check( '' === $S::resolve_card_alt_from_src( 'https://hs-manacost.ru/wp-content/uploads/2026/12/banner.png', $cards ), 'non-card image returns empty' );

// 7. RSS Discover enrichment: description fallback without VIP leak + Media RSS tag.
check(
	'Готовое SEO-описание статьи.' === HS_Manacost_SEO_Content::build_rss_description( '  <b>Готовое</b> SEO-описание статьи.  ', '<p>Текст</p>', 'Заголовок' ),
	'RSS prefers explicit IndexPilot description'
);
$vip_rss = HS_Manacost_SEO_Content::build_rss_description(
	'',
	'<p>Публичный лид.</p>[panelVIP]Секрет 1[/panelVIP][vip_locker]Секрет 2[/vip_locker][paywall]Секрет 3',
	'VIP-гайд'
);
check( 'Публичный лид.' === $vip_rss && ! str_contains( $vip_rss, 'Секрет' ), 'RSS strips paired and unclosed VIP blocks' );
$nested_vip = HS_Manacost_SEO_Content::build_rss_description(
	'',
	'Начало [vip_locker]Внутри 1 [vip_locker]Внутри 2[/vip_locker] УТЕЧКА[/vip_locker] Финал',
	'Вложенный VIP'
);
check( 'Начало Финал' === $nested_vip && ! str_contains( $nested_vip, 'УТЕЧКА' ), 'RSS strips nested same-tag VIP lockers without leaking outer content' );
$attr_vip = HS_Manacost_SEO_Content::build_rss_description(
	'',
	'Лид [vip_locker=123]Секрет A[/vip_locker] [panelVIP=1]Секрет B[/panelVIP] [private]Секрет C[/private] [onp-sl]Секрет D[/onp-sl] [vip_locker /] Хвост [unreg=5]',
	'Атрибутный VIP'
);
check( 'Лид Хвост' === $attr_vip && ! str_contains( $attr_vip, 'Секрет' ) && ! str_contains( $attr_vip, 'unreg' ), 'RSS strips [tag=val], private, onp-sl, self-closing lockers and unregistered [tag=val]' );
$xml_unsafe = HS_Manacost_SEO_Content::build_rss_description( "Тест ]]&gt; <tag> & \x1F конец", '', 'Заголовок' );
check( ! str_contains( $xml_unsafe, "\x1F" ), 'RSS strips illegal XML 1.0 control characters' );
$xml_encoded = HS_Manacost_SEO_Content::encode_rss_text( $xml_unsafe );
check( ! str_contains( $xml_encoded, ']]>' ) && str_contains( $xml_encoded, ']]&gt;' ) && str_contains( $xml_encoded, '&amp;' ), 'RSS XML encoding prevents CDATA breakout and escapes XML entities' );
$block_rss = HS_Manacost_SEO_Content::build_rss_description(
	'',
	'[quote_block]Важная цитата.[/quote_block] [hs_deck id=1]',
	'Гайд'
);
check( 'Важная цитата.' === $block_rss, 'RSS keeps non-paywall *block* shortcodes text and strips unknown shortcodes' );
$long_lead = str_repeat( 'Слово ', 60 );
$clipped   = HS_Manacost_SEO_Content::build_rss_description( '', '<p>' . $long_lead . '</p>', 'Длинная статья' );
check( mb_strlen( $clipped, 'UTF-8' ) <= 220 && str_ends_with( $clipped, '…' ), 'RSS clips long body lead cleanly' );
$fallback_rss = HS_Manacost_SEO_Content::build_rss_description( '', '[vip_locker]Только VIP[/vip_locker]', 'Зи Шаман' );
check( str_contains( $fallback_rss, 'Зи Шаман' ) && ! str_contains( $fallback_rss, 'Только VIP' ), 'RSS falls back to title when body is fully locked' );
$media_tag = HS_Manacost_SEO_Content::format_rss_media_tag( 'https://hs-manacost.ru/wp-content/uploads/2026/12/cover.jpg#frag', 'image/jpeg', 1200, 630 );
check(
	"\t\t<media:content url=\"https://hs-manacost.ru/wp-content/uploads/2026/12/cover.jpg\" medium=\"image\" type=\"image/jpeg\" width=\"1200\" height=\"630\" />" === $media_tag,
	'RSS media:content strips fragment and includes dimensions/mime'
);
check( '' === HS_Manacost_SEO_Content::format_rss_media_tag( 'javascript:alert(1)', 'image/jpeg', 1200, 630 ), 'RSS media:content rejects non-HTTP URLs' );
check( '' === HS_Manacost_SEO_Content::format_rss_media_tag( "https://hs-manacost.ru/a b.jpg", 'image/jpeg', 1200, 630 ), 'RSS media:content rejects URLs with whitespace' );

// 8. Organization.sameAs string coercion & trailing-slash deduplication.
$org_str_graph        = clone $graph;
$org_str_graph->nodes = array(
	'https://hs-manacost.ru/#organization' => array(
		'@id'    => 'https://hs-manacost.ru/#organization',
		'@type'  => 'Organization',
		'name'   => 'Manacost',
		'sameAs' => 'https://t.me/manacost_ru/',
	),
);
HS_Manacost_SEO_Content::filter_schema_graph( $org_str_graph, null );
$str_same_as = $org_str_graph->nodes['https://hs-manacost.ru/#organization']['sameAs'] ?? array();
check(
	2 === count( $str_same_as ) && in_array( 'https://t.me/manacost_ru/', $str_same_as, true ) && in_array( 'https://vk.com/manacost', $str_same_as, true ),
	'Organization.sameAs preserves string value and deduplicates trailing-slash variants'
);

echo "PASS\n";
