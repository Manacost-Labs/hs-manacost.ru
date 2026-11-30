<?php
/**
 * Integration fixture: production TinyMCE Advanced rows and a published article.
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

echo wp_json_encode(
	array(
		'post'    => $hs_toolbar_post,
		'content' => get_post_field( 'post_content', $hs_toolbar_post, 'raw' ),
	)
);
