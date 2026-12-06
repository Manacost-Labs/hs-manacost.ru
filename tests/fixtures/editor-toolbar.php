<?php
// Classic Editor arrangement: prints JSON with the TinyMCE layout and the rendered media-row order.
define( 'ABSPATH', '/' );

final class WP_Screen {
	public string $base      = 'post';
	public string $post_type = 'post';
}

// Minimal WP_Hook: priority => id => callback, run in ascending priority.
final class WP_Hook {
	/** @var array<int, array<string, array{function: callable, accepted_args: int}>> */
	public array $callbacks = array();
}

$wp_filter = array();
$screen    = new WP_Screen();

function hook_id( $callback ): string {
	if ( $callback instanceof Closure ) {
		return spl_object_hash( $callback );
	}
	return is_array( $callback ) ? ( is_object( $callback[0] ) ? spl_object_hash( $callback[0] ) : $callback[0] ) . '::' . $callback[1] : (string) $callback;
}
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['wp_filter'][ $hook ] ??= new WP_Hook();
	$GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ hook_id( $callback ) ] = array( 'function' => $callback, 'accepted_args' => $accepted_args );
	return true;
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_action( $hook, $callback, $priority, $accepted_args );
}
function remove_action( $hook, $callback, $priority = 10 ) {
	unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ hook_id( $callback ) ] );
	return true;
}
function do_action( $hook, ...$args ) {
	$callbacks = $GLOBALS['wp_filter'][ $hook ]->callbacks ?? array();
	ksort( $callbacks );
	foreach ( $callbacks as $list ) {
		foreach ( $list as $callback ) {
			call_user_func_array( $callback['function'], array_slice( $args, 0, $callback['accepted_args'] ) );
		}
	}
}
function get_current_screen() {
	return $GLOBALS['screen'];
}
function __( $text, $domain = null ) {
	return $text;
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}
function wp_json_encode( $data ) {
	return json_encode( $data, JSON_UNESCAPED_UNICODE );
}
function plugins_url( $path, $plugin ) {
	return 'https://example.test/wp-content/mu-plugins/' . $path;
}
function wp_getimagesize( $file ) {
	return getimagesize( $file );
}
function add_query_arg( $key, $value, $url ) {
	return $url . '?' . $key . '=' . $value;
}

// Media-row callbacks as production registers them (core, MU-plugins, then regular plugins).
function media_buttons( $editor_id = 'content' ) {
	echo '[Добавить медиафайл]';
}
final class HS_Article_Cards_Admin {
	public static function button( string $editor_id = 'content' ): void {
		echo '[Вставить статью][Компонент Manacost][Картинка в строке]';
	}
}
final class Download_Monitor_Media_Insert {
	public function media_buttons( $editor_id = 'content' ) {
		echo '[Вставить загрузку]';
	}
}
final class Api_Gallery_Admin {
	public static function button( string $editor_id = 'content' ): void {
		echo '[Создать галерею из API]';
	}
}
final class Editor_Ai_Admin {
	public static function buttons( string $editor_id = 'content' ): void {
		echo '[Заполнить карты][Редактура EditorTeam][Пунктуация и опечатки]';
	}
}
final class Su_Generator {
	public static function button_classic_editor( $target ) {
		echo '[Вставить шорткод]';
	}
}

add_action( 'media_buttons', 'media_buttons' );
add_action( 'media_buttons', array( 'Api_Gallery_Admin', 'button' ), 20 );
add_action( 'media_buttons', array( 'HS_Article_Cards_Admin', 'button' ) );
add_action( 'media_buttons', array( 'Editor_Ai_Admin', 'buttons' ), 25 );
add_action( 'media_buttons', array( new Download_Monitor_Media_Insert(), 'media_buttons' ), 20 );
add_action( 'media_buttons', array( 'Su_Generator', 'button_classic_editor' ), 1000 );

require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-editor-toolbar.php';

$render = static function (): string {
	ob_start();
	do_action( 'media_buttons', 'content' );
	return (string) ob_get_clean();
};

$render_other = static function (): string {
	ob_start();
	do_action( 'media_buttons', 'excerpt' );
	return (string) ob_get_clean();
};

$untouched = $render();
$screen->post_type = 'attachment';
HS_Editor_Toolbar::arrange_media_buttons();
$other_type = $render();
$selection_other_type = HS_Editor_Toolbar::editor_plugins( array(), 'content' );
$screen->post_type = 'post';
HS_Editor_Toolbar::arrange_media_buttons();
$arranged = $render();

// Production toolbars: TinyMCE Advanced rows plus every plugin button in registration order.
$production = array(
	'toolbar1' => 'bold,italic,underline,blockquote,bullist,numlist,alignleft,aligncenter,alignright,link,unlink,fullscreen,undo,redo,wp_adv,hr,wp_page,manacost_rsya,spqi_picker,mtp_banner,mtp_spoiler,svl_vip_btn,khs_poll,td_button_key,dfw',
	'toolbar2' => 'formatselect,alignjustify,strikethrough,outdent,indent,pastetext,removeformat,charmap,wp_more,emoticons,forecolor,wp_help,backcolor,image,code,wp_code,mtp_banner,hs_manacost_inline_deck',
	'toolbar3' => 'fontselect,fontsizeselect,copy,paste,cut,styleselect,media,nonbreaking,table,anchor,searchreplace,tadv_mark',
	'toolbar4' => '',
	'menubar'  => true,
);
// WordPress defaults without TinyMCE Advanced, plus a button this layout does not know.
$core = array(
	'toolbar1' => 'formatselect,bold,italic,bullist,numlist,blockquote,alignleft,aligncenter,alignright,link,wp_more,spellchecker,fullscreen,wp_adv',
	'toolbar2' => 'strikethrough,hr,forecolor,pastetext,removeformat,charmap,outdent,indent,undo,redo,wp_help,future_plugin_button',
	'toolbar3' => '',
	'toolbar4' => '',
);

echo json_encode(
	array(
		'hooks'      => array_keys( $wp_filter ),
		'untouched'  => $untouched,
		'other_type' => $other_type,
		'arranged'   => $arranged,
		'excerpt'    => $render_other(),
		'production' => HS_Editor_Toolbar::arrange_tinymce( $production, 'content' ),
		'core'       => HS_Editor_Toolbar::arrange_tinymce( $core, 'content' ),
		'other'      => HS_Editor_Toolbar::arrange_tinymce( $production, 'excerpt' ),
		'empty'      => HS_Editor_Toolbar::arrange_tinymce( array( 'toolbar1' => '', 'toolbar2' => '' ), 'content' ),
		'styled'     => HS_Editor_Toolbar::arrange_tinymce( $production + array( 'content_style' => 'body{margin:0}' ), 'content' ),
		'game_icons' => HS_Editor_Toolbar::game_icons(),
		'own_colors' => HS_Editor_Toolbar::arrange_tinymce( $production + array( 'textcolor_map' => '["000000","Black"]' ), 'content' ),
		'selection'  => array(
			'content'    => HS_Editor_Toolbar::editor_plugins( array( 'table' => 'table.js' ), 'content' ),
			'excerpt'    => HS_Editor_Toolbar::editor_plugins( array(), 'excerpt' ),
			'attachment' => $selection_other_type,
		),
	),
	JSON_UNESCAPED_UNICODE
);
