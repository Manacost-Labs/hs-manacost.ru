<?php
// Disposable authors for the integration WordPress (never production): guests by tag, staff and awkward articles.
function authors_check( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
wp_set_current_user( 1 );
require_once ABSPATH . 'wp-admin/includes/image.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

// A reused stand starts over.
foreach ( array( 'authors-editor', 'authors-ghost' ) as $login ) {
	$user = get_user_by( 'login', $login );
	if ( $user ) {
		wp_delete_user( $user->ID );
	}
}
foreach ( array( 'Гость Один', 'Гость Два', 'Гость Три', 'Гость Третий', 'Обычная метка', 'Ещё одна' ) as $name ) {
	$term = get_term_by( 'name', $name, 'post_tag' );
	if ( $term ) {
		wp_delete_term( $term->term_id, 'post_tag' );
	}
}

function authors_image( $name ) {
	$source = WPMU_PLUGIN_DIR . '/hs-manacost-category-archive/art/' . $name . '.webp';
	$file   = wp_upload_bits( 'authors-' . $name . '.webp', null, file_get_contents( $source ) );
	authors_check( empty( $file['error'] ), 'Image stored' );
	$id = wp_insert_attachment( array( 'post_mime_type' => 'image/webp', 'post_title' => $name, 'post_status' => 'inherit' ), $file['file'] );
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file['file'] ) );
	return $id;
}

function authors_post( $title, $author, $tags, $days, $extra = array() ) {
	$time = time() - $days * DAY_IN_SECONDS;
	$id   = wp_insert_post( $extra + array( 'post_title' => $title, 'post_status' => 'publish', 'post_author' => $author, 'post_date' => wp_date( 'Y-m-d H:i:s', $time ), 'tags_input' => $tags ), true );
	authors_check( ! is_wp_error( $id ), 'Article created: ' . $title );
	set_post_thumbnail( $id, $GLOBALS['authors_cover'] );
	return $id;
}

$GLOBALS['authors_cover'] = authors_image( 'brann-1400' );
$photo  = authors_image( 'class-mage' );
$editor = wp_insert_user( array( 'user_login' => 'authors-editor', 'user_pass' => wp_generate_password(), 'display_name' => 'Редактор <b>Тест</b>', 'role' => 'editor' ) );
$ghost  = wp_insert_user( array( 'user_login' => 'authors-ghost', 'user_pass' => wp_generate_password(), 'display_name' => 'Только чужие гайды', 'role' => 'editor' ) );
authors_check( is_int( $editor ) && is_int( $ghost ), 'Staff created' );

$ids = array(
	'shared' => authors_post( 'Гайд двух авторов & друзей', $ghost, array( 'Гость Один', 'Гость Два' ), 1 ),
	'second' => authors_post( 'Второй гайд первого гостя', $ghost, array( 'Гость Один' ), 4 ),
	'third'  => authors_post( 'Гайд третьего гостя', $ghost, array( 'Гость Три' ), 3 ),
	'own'    => authors_post( 'Статья редактора', $editor, array( 'Обычная метка' ), 5 ),
	'closed' => authors_post( 'Статья под паролем', $editor, array(), 0, array( 'post_password' => 'fixture-only' ) ),
	'draft'  => authors_post( 'Черновик редактора', $editor, array( 'Гость Один' ), 0, array( 'post_status' => 'draft' ) ),
);

$tags = array();
foreach ( array( 'one' => 'Гость Один', 'two' => 'Гость Два', 'three' => 'Гость Три', 'plain' => 'Обычная метка' ) as $key => $name ) {
	$tags[ $key ] = (int) get_term_by( 'name', $name, 'post_tag' )->term_id;
}
$bio = 'Стример, любитель красивых и необычных сборок на высоком рейтинге. Пиковый рейтинг семнадцать тысяч пятьсот. Каждый день разбирает мету и сильные композиции на трансляциях, участвует в турнирах и отвечает зрителям.';
update_term_meta( $tags['one'], HS_Authors_Profile::META, array( 'enabled' => true, 'avatar_id' => $photo, 'title' => 'Стример <script>window.__hsAuthorsXss=1</script>', 'bio' => $bio, 'art' => 'gurubashi', 'links' => array( 'telegram' => 'https://t.me/fixture', 'twitch' => 'https://www.twitch.tv/fixture', 'youtube' => 'https://evil.example/x', 'vk' => 'https://vk.com/fixture' ) ) );
update_term_meta( $tags['two'], HS_Authors_Profile::META, array( 'enabled' => true, 'title' => 'Игрок', 'bio' => 'Коротко о себе.' ) );
update_term_meta( $tags['three'], HS_Authors_Profile::META, array( 'enabled' => false, 'title' => 'Карточка выключена' ) );

// Counts and choice of articles, as a visitor sees them.
wp_set_current_user( 0 );
delete_transient( HS_Authors_Data::TRANSIENT );
$view   = HS_Authors_Data::get();
$guests = array_column( $view['guests'], null, 'name' );
$staff  = array_column( $view['staff'], null, 'name' );
authors_check( array( 'Гость Два', 'Гость Один' ) === array_map( 'strval', array_keys( $guests ) ), 'Only enabled tags are guests: ' . implode( ', ', array_keys( $guests ) ) );
authors_check( 2 === $guests['Гость Один']['total'] && 1 === $guests['Гость Два']['total'], 'Drafts are not counted' );
authors_check( $ids['shared'] === $guests['Гость Два']['post']['id'] && $ids['second'] === $guests['Гость Один']['post']['id'], 'Co-authors show different articles' );
authors_check( 'Гайд двух авторов & друзей' === $guests['Гость Два']['post']['title'], 'Titles are stored decoded' );
authors_check( array( 'telegram', 'twitch', 'vk' ) === array_keys( $guests['Гость Один']['links'] ), 'A foreign host is not a YouTube link' );
$own = $staff[ get_userdata( $editor )->display_name ] ?? null;
authors_check( is_array( $own ) && 1 === $own['total'] && $ids['own'] === $own['post']['id'], 'Password and draft articles stay out' );
authors_check( isset( $staff['Только чужие гайды'] ) && 1 === $staff['Только чужие гайды']['total'], 'An editor is credited only with articles without an author tag' );

// The first request after a change may come to the mirror: the shared cache still keeps the primary addresses.
$mirror = static fn( $url ) => str_replace( home_url(), 'https://hs-manacost.com', $url );
$hooks  = array( 'post_link', 'term_link', 'author_link', 'wp_get_attachment_url' );
delete_transient( HS_Authors_Data::TRANSIENT );
foreach ( $hooks as $hook ) {
	add_filter( $hook, $mirror );
}
$cached = wp_json_encode( HS_Authors_Data::get(), JSON_UNESCAPED_SLASHES );
foreach ( $hooks as $hook ) {
	remove_filter( $hook, $mirror );
}
authors_check( ! str_contains( $cached, 'hs-manacost.com' ) && str_contains( $cached, 'https://hs-manacost.ru/' ), 'The shared cache keeps no mirror addresses' );

// Every change that matters drops the numbers and the page.
$GLOBALS['authors_purged'] = array();
if ( ! function_exists( 'rocket_clean_files' ) ) {
	function rocket_clean_files( $urls ) {
		$GLOBALS['authors_purged'] = array_merge( $GLOBALS['authors_purged'], (array) $urls );
	}
}
$gone = authors_post( 'Статья, которую удалят', $editor, array(), 6 );
foreach ( array(
	'publish'  => static fn() => wp_update_post( array( 'ID' => $ids['own'], 'post_title' => 'Статья редактора, новая' ) ),
	'tags'     => static fn() => wp_set_post_terms( $ids['own'], array( 'Обычная метка', 'Ещё одна' ), 'post_tag' ),
	'card'     => static fn() => update_term_meta( $tags['three'], HS_Authors_Profile::META, array( 'enabled' => true, 'title' => 'Третий гость', 'art' => 'class-priest' ) ),
	'tag name' => static fn() => wp_update_term( $tags['three'], 'post_tag', array( 'name' => 'Гость Третий' ) ),
	'profile'  => static fn() => update_user_meta( $editor, HS_Author_Profile_Store::META_DISPLAY_NAME, 'Редактор <i>Тест</i>' ),
	'delete'   => static fn() => wp_delete_post( $gone, true ),
) as $label => $change ) {
	HS_Authors_Data::get();
	authors_check( is_array( get_transient( HS_Authors_Data::TRANSIENT ) ), 'Numbers are cached before: ' . $label );
	$GLOBALS['authors_purged'] = array();
	$change();
	authors_check( false === get_transient( HS_Authors_Data::TRANSIENT ), 'Numbers are dropped after: ' . $label );
	authors_check( in_array( home_url( '/avtory/' ), $GLOBALS['authors_purged'], true ), 'The page is refreshed after: ' . $label );
}
HS_Authors_Data::get();
wp_update_post( array( 'ID' => $ids['draft'], 'post_title' => 'Черновик редактора 2' ) );
authors_check( is_array( get_transient( HS_Authors_Data::TRANSIENT ) ), 'A draft keeps the numbers' );

// WP-CLI sees link-only articles, so the browser checks that visitors do not.
$ids['secret'] = authors_post( 'Статья только по ссылке', $editor, array( 'Гость Третий' ), 0 );
HS_Link_Only_Posts::set( $ids['secret'], true );
delete_transient( HS_Authors_Data::TRANSIENT );

echo wp_json_encode( array( 'ids' => $ids, 'tags' => $tags ) ) . "\n";
