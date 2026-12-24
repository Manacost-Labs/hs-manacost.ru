<?php
/** In-memory WordPress for the search link runner. */
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../../ops/seo/search-links-20261225.php';

function check( $ok, $what ) {
	if ( ! $ok ) {
		throw new RuntimeException( $what );
	}
}
function refused( $callback, $what ) {
	try {
		$callback();
	} catch ( RuntimeException $error ) {
		return;
	}
	throw new RuntimeException( "Accepted: $what" );
}

$filters   = array();
$revisions = array();
$fail_at   = 0;
$rewrite   = '';
$allowed   = true;
$purged    = array();
$on_save   = null;
$wpdb      = new class() {
	public string $posts = 'wp_posts';
	public function prepare( $sql, $id ) { return $id; }
	public function get_var( $id ) { return $GLOBALS['posts'][ $id ]->post_content; }
};
final class Manacost_Cache_Purge {
	public static function run_async_purge( $source ) { $GLOBALS['purged'][] = array( $source, $GLOBALS['title'], $GLOBALS['posts'][322567]->post_content ); return array( array( 'name' => 'Edge', 'status' => 'error', 'message' => '' ) ); }
}
function home_url( $path ) { return 'https://example.test/'; }
function current_user_can( $cap ) { return $GLOBALS['allowed']; }
function clean_post_cache( $id ) { throw new RuntimeException( 'WP Rocket purges pages on clean_post_cache()' ); }
function wp_cache_delete( $id, $group ) { return true; }
function is_wp_error( $value ) { return false; }
function wp_revisions_enabled( $post ) { return true; }
function wp_slash( $value ) { return addslashes( $value ); }
function wp_unslash( $value ) { return stripslashes( $value ); }
function get_option( $key ) { return 'page_on_front' === $key ? 168224 : null; }
function get_post( $id ) { return isset( $GLOBALS['posts'][ $id ] ) ? clone $GLOBALS['posts'][ $id ] : null; }
function get_post_meta( $id, $key, $single ) { return $GLOBALS['title']; }
function update_post_meta( $id, $key, $to, $from ) {
	check( $from === $GLOBALS['title'], 'compare the previous title' );
	$GLOBALS['title'] = stripslashes( $to );
	return true;
}
function wp_save_post_revision( $id ) { $GLOBALS['revisions'][ $id ] = $GLOBALS['posts'][ $id ]->post_content; }
function add_filter( $hook, $callback ) { $GLOBALS['filters'][ $hook ] = $callback; }
function remove_filter( $hook ) { unset( $GLOBALS['filters'][ $hook ] ); }
function wp_update_post( $post, $error ) {
	if ( $post['ID'] === $GLOBALS['fail_at'] ) {
		throw new RuntimeException( 'database is gone' );
	}
	if ( $GLOBALS['on_save'] ) {
		$GLOBALS['on_save']( $post['ID'] );
	}
	$data = array(
		'post_type'         => 'post',
		'post_content'      => $post['post_content'] . $GLOBALS['rewrite'],
		'post_modified'     => 'now',
		'post_modified_gmt' => 'now',
	);
	$data = $GLOBALS['filters']['wp_insert_post_data']( $data );
	foreach ( array( 'post_content', 'post_modified', 'post_modified_gmt' ) as $field ) {
		$GLOBALS['posts'][ $post['ID'] ]->$field = stripslashes( $data[ $field ] );
	}
	return $post['ID'];
}

$row = static fn( $id, $content, $type = 'post' ) => (object) array(
	'ID'                => $id,
	'post_type'         => $type,
	'post_status'       => 'publish',
	'post_password'     => '',
	'post_content'      => $content,
	'post_modified'     => '2017-02-01 10:00:00',
	'post_modified_gmt' => '2017-02-01 07:00:00',
);
$link  = static fn( $page ) => '<a href="http://hs-manacost.ru/top-kolody/' . $page . '/" target="_blank">топ \\ "колоды"</a>';
$old   = $link( 'top-kolody-maga' );
$other = '<a href="http://hs-manacost.ru/top-kolody/top-kolody-maga/maj-2015/">архив</a><a href="https://example.org/top-kolody/top-kolody-maga/">чужой</a>';
$title = 'Манакост - гайды, колоды и мета Hearthstone';
$posts = array(
	168224 => $row( 168224, '', 'page' ),
	52971  => $row( 52971, $link( 'top-kolody-razbojnika' ) . $old . $link( 'top-kolody-voina' ) . $other ),
	316861 => $row( 316861, "Обновление <strong>22 сентября</strong>.\r\n\r\nДальше" ),
	317788 => $row( 317788, "Введение: какие карты задают направление и почему одинаковая расстановка не подходит двум разным божествам.\nДальше" ),
	322567 => $row( 322567, "<strong>[hs_bg id=\"135981\"]Безликий некромант[/hs_bg]</strong> перед боем будет сбрасывать карту и давать Перерождение Заразителю из Подгнилья.\r\n\r\n[caption]" ),
);
foreach ( array( 33825, 50887, 53391, 54541, 55061, 55915, 60302, 60559 ) as $id ) {
	$posts[ $id ] = $row( $id, $old );
}
$state   = static fn() => array( $GLOBALS['title'], array_map( 'get_object_vars', $GLOBALS['posts'] ) );
$initial = $state();
$file    = static fn( $name ) => "backup={$GLOBALS['argv'][1]}/$name.json";
$run     = static fn( ...$args ) => HS_Search_Links_20261225::run( $args );

check( 13 === $run()['count'] && $initial === $state(), 'preview changes nothing' );
refused( fn() => $run( 'mode=apply' ), 'apply without a backup' );
refused( fn() => $run( 'mode=apply', 'backup=' . __DIR__ . '/public.json' ), 'backup inside WordPress' );
mkdir( $argv[1] . '/shared' );
chmod( $argv[1] . '/shared', 0750 );
refused( fn() => $run( 'mode=apply', $file( 'shared/a' ) ), 'backup in a directory open to a group' );
check( $initial === $state() && array() === $purged, 'refusals and previews do not touch data or caches' );
$allowed = false;
refused( fn() => $run( 'mode=apply', $file( 'guest' ) ), 'apply without rights' );
$allowed = true;

// The database fails halfway: the backup covers what was already written.
$fail_at = 54541;
refused( fn() => $run( 'mode=apply', $file( 'broken' ) ), 'a failed write' );
check( $initial !== $state() && array() === $filters, 'part of the rows is written, the filter is gone' );
$fail_at = 0;
$run( 'mode=rollback', $file( 'broken' ) );
check( $initial === $state(), 'undo a partial write' );

$rewrite = 'x';
refused( fn() => $run( 'mode=apply', $file( 'rewrite' ) ), 'text rewritten by a save filter' );
$rewrite = '';
$run( 'mode=rollback', $file( 'rewrite' ) );

// An editor saves the article after it was read.
$on_save = static function ( $id ) {
	$GLOBALS['posts'][ $id ]->post_content = 'Правка редактора';
	$GLOBALS['on_save']                    = null;
};
refused( fn() => $run( 'mode=apply', $file( 'race' ) ), 'an edit saved a moment ago' );
check( 'Правка редактора' === $posts[33825]->post_content, 'the editor wins' );
$posts[33825]->post_content = $old;
$run( 'mode=rollback', $file( 'race' ) );
check( $initial === $state(), 'only the title was written before the race' );

$purged = array();
$report = $run( 'mode=apply', $file( 'full' ) );
check( 13 === $report['count'] && array( 'Edge' => 'error' ) === $report['purge'], 'apply all rows and report a failed purge' );
check( array( array( 'content_post', $title, $posts[322567]->post_content ) ) === $purged, 'one purge after the last write' );
check( 'Манакост — гайды, колоды и мета Hearthstone (Хартстоун)' === $title, 'front page title' );
check( str_replace( 'http://hs-manacost.ru/top-kolody/top-kolody-maga/"', 'https://hs-manacost.ru/hearthstone-top-decks/mag/"', $old ) === $posts[33825]->post_content, 'only the address changes' );
check( str_ends_with( $posts[52971]->post_content, $other ), 'archives and other sites stay' );
foreach ( array( 316861 => "\r\n\r\n", 317788 => "\n\n", 322567 => "\r\n\r\n" ) as $id => $break ) {
	check( 1 === substr_count( $posts[ $id ]->post_content, '.' . $break . '<strong>По аберрациям' ), "own paragraph in $id" );
}
check( '2017-02-01 10:00:00' === $posts[33825]->post_modified && '2017-02-01 07:00:00' === $posts[33825]->post_modified_gmt, 'dates stay' );
check( $old === $revisions[33825], 'the previous text is a revision' );
check( 0 === $run()['count'] && 0 === $run( 'mode=apply', $file( 'again' ) )['count'], 'the second run is empty' );
refused( fn() => $run( 'mode=rollback', 'backup=' . $argv[1] . '/missing.json' ), 'a missing backup' );

$posts[33825]->post_content .= ' Правка редактора';
$report = $run( 'mode=rollback', $file( 'full' ) );
check( array( 33825 ) === $report['skipped'] && 12 === $report['count'], 'keep a later edit' );
check( str_ends_with( $posts[33825]->post_content, 'Правка редактора' ) && $initial[0] === $title, 'undo the rest' );
$posts[33825]->post_content = $old;
check( $initial === $state(), 'everything is back' );

$posts[317788]->post_content = 'Другой текст';
refused( fn() => $run(), 'a changed insertion point' );
$posts[317788]->post_content = $initial[1][317788]['post_content'];
$posts[52971]->post_content = $old . $old;
refused( fn() => $run(), 'a different number of links' );
$posts[52971]->post_content = $initial[1][52971]['post_content'];
$title = 'Заголовок редактора';
refused( fn() => $run(), 'an edited title' );
echo "PASS\n";
