<?php
/**
 * Integration fixture: production TinyMCE Advanced rows, two published articles and an icon image.
 *
 * Run through `wp eval-file`; prints the fixture JSON consumed by browser.mjs.
 *
 * @package Manacost
 */

// Toolbar configuration copied from production (2026-11-30); it holds no secrets.
update_option(
	'tadv_settings',
	array(
		'toolbar_1' => 'bold,italic,underline,blockquote,bullist,numlist,alignleft,aligncenter,alignright,link,unlink,fullscreen,undo,redo,wp_adv,hr,wp_page',
		'toolbar_2' => 'formatselect,alignjustify,strikethrough,outdent,indent,pastetext,removeformat,charmap,wp_more,emoticons,forecolor,wp_help,backcolor,image,code,wp_code',
		'toolbar_3' => 'fontselect,fontsizeselect,copy,paste,cut,styleselect,media,nonbreaking,table,anchor,searchreplace,tadv_mark',
		'toolbar_4' => '',
		'options'   => 'menubar_block,menubar,merge_toolbars,advlist,contextmenu,advlink,fontsize_formats',
		'plugins'   => 'anchor,nonbreaking,emoticons,table,searchreplace,code,advlist,link,contextmenu',
	)
);
update_option( 'tadv_version', 5900 );

$hs_toolbar_admin = get_user_by( 'login', getenv( 'WP_TEST_ADMIN_USER' ) ?: 'integration-admin' );
$hs_toolbar_post  = wp_insert_post(
	array(
		'post_title'   => 'Панель редактора',
		'post_content' => "Первый абзац с <strong>жирным</strong> текстом.\n\n[su_note]Заметка[/su_note]\n\nВторой абзац.",
		'post_status'  => 'publish',
		'post_author'  => $hs_toolbar_admin ? $hs_toolbar_admin->ID : 1,
	),
	true
);
if ( is_wp_error( $hs_toolbar_post ) ) {
	fwrite( STDERR, $hs_toolbar_post->get_error_message() );
	exit( 1 );
}

// A second article for the selection toolbar, which changes the markup on purpose.
$hs_toolbar_format = wp_insert_post(
	array(
		'post_title'   => 'Оформление выделения',
		'post_content' => "Первый абзац для значка.\n\nВторой абзац для цвета.",
		'post_status'  => 'publish',
		'post_author'  => $hs_toolbar_admin ? $hs_toolbar_admin->ID : 1,
	),
	true
);
// A third article for the card tooltip buttons over selected text (card-tips.js), and the chronum
// prices hs-bg-timewarp writes with its snapshot.
update_option( 'hs_bg_timewarp_costs', array( 'BG37_Giant_524' => 2, 'BG37_Giant_526' => 2 ), false );
// Its last paragraph holds ready-made tooltips. An author gets this HTML by copying from the site, a script by
// rendering the article in WP-CLI, where Cyr2Lat of the live site lowercases sanitized file names.
add_filter( 'sanitize_file_name', 'strtolower', 99 );
$hs_toolbar_ready = do_shortcode( '[hs_card id="CS2_029"]Готовая карта[/hs_card], [hs_bg id="BG19_010"]готовая крыса[/hs_bg] и [hs_bg id="BG19_010" kind="companion"]готовый спутник[/hs_bg].' );
remove_filter( 'sanitize_file_name', 'strtolower', 99 );
$hs_toolbar_tips = wp_insert_post(
	array(
		'post_title'   => 'Подсказки к картам',
		'post_content' => "Играем Сточной крысой, героем Вандар и через аксессуар Дарнасский пирог.\n\nПотом Хрономальная гниль, Сакральный дар, [hs_card id=\"CS2_029\" /] и Лирой.\n\nЕщё Черепашонок<br />и всё.\n\nУже готово: [hs_bg id=\"BG19_010\"]Сточная крыса[/hs_bg] в тексте.\n\nСсылка: <a href=\"https://example.test/\">Лирой Дженкинс</a> и значок.\n\nЕщё [hs_card id=\"EX1_116\"] и [hs_card id=\"CS2_029\" /] Сточная крыса после незакрытого тега.\n\nДальше Лирой Дженкинс снова.\n\nПример: [[hs_bg id=\"BG19_010\"]] пишется так, и Мурлок тут.\n\n" . $hs_toolbar_ready,
		'post_status'  => 'publish',
		'post_author'  => $hs_toolbar_admin ? $hs_toolbar_admin->ID : 1,
	),
	true
);
if ( is_wp_error( $hs_toolbar_tips ) ) {
	fwrite( STDERR, $hs_toolbar_tips->get_error_message() );
	exit( 1 );
}
// One image in the media library to pick as the icon.
require_once ABSPATH . 'wp-admin/includes/image.php';
$hs_toolbar_upload = wp_upload_bits( 'hs-toolbar-icon.png', null, (string) file_get_contents( ABSPATH . 'wp-includes/images/w-logo-blue.png' ) );
$hs_toolbar_icon   = empty( $hs_toolbar_upload['error'] ) ? wp_insert_attachment(
	array(
		'post_mime_type' => 'image/png',
		'post_title'     => 'Значок для строки',
		'post_status'    => 'inherit',
	),
	$hs_toolbar_upload['file'],
	0,
	true
) : new WP_Error( 'upload', (string) $hs_toolbar_upload['error'] );
if ( is_wp_error( $hs_toolbar_format ) || is_wp_error( $hs_toolbar_icon ) ) {
	fwrite( STDERR, is_wp_error( $hs_toolbar_format ) ? $hs_toolbar_format->get_error_message() : $hs_toolbar_icon->get_error_message() );
	exit( 1 );
}
wp_update_attachment_metadata( $hs_toolbar_icon, wp_generate_attachment_metadata( $hs_toolbar_icon, $hs_toolbar_upload['file'] ) );

echo wp_json_encode(
	array(
		'post'    => $hs_toolbar_post,
		'content' => get_post_field( 'post_content', $hs_toolbar_post, 'raw' ),
		'format'  => $hs_toolbar_format,
		'tips'    => $hs_toolbar_tips,
		'icon'    => $hs_toolbar_icon,
	)
);
