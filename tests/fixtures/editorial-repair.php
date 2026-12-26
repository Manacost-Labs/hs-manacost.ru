<?php
define( 'ABSPATH', __DIR__ . '/' );
require __DIR__ . '/../../ops/seo/editorial-repair.php';

function check_repair( $ok, $what ) {
	if ( ! $ok ) {
		throw new RuntimeException( $what );
	}
}

function refused( $callback ) {
	try {
		$callback();
	} catch ( RuntimeException $error ) {
		return;
	}
	throw new RuntimeException( 'Unsafe operation accepted' );
}

$image = '<strong><img alt="" src="img.png"></strong>';
$bad   = '<a href="http://hs-manacost.ru/dryzheglot-shaman-na-boevyx-klichax/" target="_blank">' . $image . '</a>';
$good  = '<a target="_blank" href="http://hs-manacost.ru/7-fishek-polej-srazhenij/">guide</a>';
$other = '<a href="https://example.org/7-fishek-polej-srazhenij/">guide</a>';
check_repair( HS_Editorial_Repair::content( 81921, $bad ) === $image, 'Preserve image and markup' );
check_repair( HS_Editorial_Repair::content( 134681, $good . $other ) === '<a target="_blank" href="https://hs-manacost.ru/fishki-polej-srazhenij/">guide</a>' . $other, 'Only replace approved href' );
check_repair( HS_Editorial_Repair::content( 733, $bad ) === $bad, 'Scope by source ID' );
$news = '<meta charset="UTF-8"/><meta name="description" content="Яркая статичная копия Hearthstone News с эффектными фонами, анимациями и фильтрами."/><meta name="description" content="custom"/>';
check_repair( HS_Editorial_Repair::content( 299979, $news ) === '<meta charset="UTF-8"/><meta name="description" content="custom"/>', 'Remove only known description' );

function home_url( $path ) { return 'https://test.hs-manacost.ru/'; }
function current_user_can( ...$args ) { return true; }
function clean_post_cache( $id ) {}
function is_wp_error( $value ) { return false; }
function get_post( $id ) {
	return (object) array(
		'post_type'     => 299979 === $id ? 'page' : 'post',
		'post_status'   => 'publish',
		'post_password' => '',
		'post_content'  => $GLOBALS['body'] ?? 'Edited content',
	);
}
function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $id ] ?? array(); }
function update_post_meta( $id, $key, $to, $from ) {
	if ( ( $GLOBALS['fail'] && 7601 === $id ) || array( $from ) !== get_post_meta( $id, $key, false ) ) {
		return false;
	}
	$GLOBALS['meta'][ $id ] = array( $to );
	return true;
}
function add_post_meta( $id, $key, $to, $unique ) {
	if ( ! $unique || isset( $GLOBALS['meta'][ $id ] ) ) {
		return false;
	}
	$GLOBALS['meta'][ $id ] = array( $to );
	return true;
}
function delete_post_meta( $id, $key, $from ) {
	if ( array( $from ) !== get_post_meta( $id, $key, false ) ) {
		return false;
	}
	unset( $GLOBALS['meta'][ $id ] );
	return true;
}

$meta = array( 7593 => array( 'Черная гора' ), 7601 => array( 'Черная гора' ) );
$initial = $meta;
$backup = $argv[1] . '/snapshot.json';
$apply = array( 'mode=apply', "backup=$backup" );
$rollback = array( 'mode=rollback', "backup=$backup" );
$preview = HS_Editorial_Repair::run( array() );
check_repair( 3 === $preview['count'] && 24 === count( $preview['skipped'] ) && $initial === $meta, 'Default read-only and skip changed articles' );
refused( fn() => HS_Editorial_Repair::run( array( 'mode=apply' ) ) );
refused( fn() => HS_Editorial_Repair::run( array( 'mode=typo' ) ) );
$fail = true;
refused( fn() => HS_Editorial_Repair::run( $apply ) );
check_repair( is_file( $backup ) && $meta[7593] !== $initial[7593], 'Backup precedes partial failure' );
$fail = false;
refused( fn() => HS_Editorial_Repair::run( $apply ) );
HS_Editorial_Repair::run( $rollback );
check_repair( $initial === $meta, 'Recover partial failure and remove previously absent key' );
$backup .= '.new';
HS_Editorial_Repair::run( array( 'mode=apply', "backup=$backup" ) );
check_repair( $meta[7593] !== $meta[7601] && 0 === HS_Editorial_Repair::run( array() )['count'], 'Unique titles and idempotence' );
$rollback = array( 'mode=rollback', "backup=$backup" );
$meta[7593] = array( 'Редактор' );
$report = HS_Editorial_Repair::run( $rollback );
check_repair( 2 === $report['count'] && array( '7593:_indexpilot_title' ) === $report['skipped'] && array( 'Редактор' ) === $meta[7593], 'Protect manual change' );
check_repair( 0 === HS_Editorial_Repair::run( $rollback )['count'], 'Repeated rollback' );
$data = json_decode( file_get_contents( $backup ), true );
$data['editorial_v1'][7593]['_indexpilot_title'] = 'Injected';
file_put_contents( $backup, json_encode( $data ) );
refused( fn() => HS_Editorial_Repair::run( $rollback ) );

function wp_revisions_enabled( $post ) { return true; }
function wp_save_post_revision( $id ) { $GLOBALS['revisions'][] = get_post( $id )->post_content; return 100; }
function wp_slash( $text ) { return addslashes( $text ); }
function add_action( $hook, $callback, ...$args ) { $GLOBALS['hooks'][ $hook ] = $callback; }
function remove_action( $hook, ...$args ) { unset( $GLOBALS['hooks'][ $hook ] ); }
function wp_update_post( $post, $error ) {
	$next = stripslashes( $post['post_content'] ) . $GLOBALS['filter'];
	$GLOBALS['hooks']['pre_post_update']( $post['ID'], array( 'post_content' => $next ) );
	$GLOBALS['body'] = $next;
	return $post['ID'];
}

// Exercise persistence separately from the production-only article fingerprints.
$write = new ReflectionMethod( HS_Editorial_Repair::class, 'write' );
$body = 'Edited content';
$filter = 'unexpected';
refused( fn() => $write->invoke( null, 733, 'post_content', 'Edited content', 'new' ) );
check_repair( 'Edited content' === $body && empty( $hooks ), 'Abort changed filter output before persistence' );
$filter = '';
$next = 'Literal \\x and "quotes"';
$write->invoke( null, 733, 'post_content', $body, $next );
check_repair( $next === $body && 'Edited content' === end( $revisions ), 'Preserve exact bytes and prior revision' );

$before = '[hs_card id="654"]Карта[/hs_card]' . "\r\n" . '<a href="hs-manacost.ru" target="_blank">hs-manacost.ru</a>';
$after = str_replace( 'href="hs-manacost.ru"', 'href="https://hs-manacost.ru/"', $before );
foreach ( array( 45888, 50198 ) as $id ) {
	check_repair( $after === HS_Editorial_Repair::content( $id, $before ), 'Fix the relative homepage link only' );
	check_repair( $after === HS_Editorial_Repair::content( $id, $after ), 'Do not change a corrected link' );
}
check_repair( $before === HS_Editorial_Repair::content( 45889, $before ), 'Unreviewed article keeps its links' );
$old = '<a href="http://hs-manacost.ru/category/adventure/bolshoj-turnir/" target="_blank" rel="nofollow">Большой Турнир</a>';
$new = HS_Editorial_Repair::content( 14315, $old );
check_repair( str_contains( $new, 'href="https://hs-manacost.ru/tag/bolshoj-turnir/"' ) && str_ends_with( $new, '>Большой Турнир</a>' ), 'Tournament tag with original link text' );
$guide = '<p>Рейтинг составлен с опорой на статистику HSReplay.</p>[su_note]Текст[/su_note]';
$linked = HS_Editorial_Repair::content( 135059, $guide );
check_repair( 1 === substr_count( $linked, 'href="https://hs-manacost.ru/battleground/heroes/"' ) && str_ends_with( $linked, '</p>[su_note]Текст[/su_note]' ) && $linked === HS_Editorial_Repair::content( 135059, $linked ), 'One link in existing guide paragraph' );
$meta = array( 319755 => array( '10 лучших бюджетных колод Темной Империи' ) );
$batch = 'batch=20261226';
$audit = $argv[1] . '/audit.json';
$dry = HS_Editorial_Repair::run( array( $batch ) );
check_repair( array( '319755:_indexpilot_title' ) === $dry['fields'] && count( $dry['skipped'] ) === 14 && ! is_file( $audit ), 'Do not cross batches or overwrite drift' );
refused( fn() => HS_Editorial_Repair::run( array( 'batch=other' ) ) );
refused( fn() => HS_Editorial_Repair::run( array( $batch, $batch ) ) );
HS_Editorial_Repair::run( array( $batch, 'mode=apply', "backup=$audit" ) );
check_repair( str_contains( $meta[319755][0], 'до 5 000 пыли' ) && ! HS_Editorial_Repair::run( array( $batch ) )['count'], 'Budget title and idempotence' );
refused( fn() => HS_Editorial_Repair::run( array( 'mode=rollback', "backup=$audit" ) ) );
HS_Editorial_Repair::run( array( $batch, 'mode=rollback', "backup=$audit" ) );
check_repair( '10 лучших бюджетных колод Темной Империи' === $meta[319755][0], 'Restore the reviewed value' );
echo "PASS\n";
