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
echo "PASS\n";
