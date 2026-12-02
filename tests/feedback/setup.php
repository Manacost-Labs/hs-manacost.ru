<?php
// Disposable feedback fixture for the integration WordPress (never production).
function feedback_check( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
wp_set_current_user( 1 );
feedback_check( current_user_can( HS_Feedback::CAP ), 'Administrators read feedback' );
feedback_check( '/tmp/hs-feedback' === HS_Feedback_Files::dir(), 'Integration store is outside the web root' );
HS_Feedback::install();
feedback_check( HS_Feedback::SCHEMA === get_option( HS_Feedback::SCHEMA_OPTION ), 'Feedback table is installed' );
feedback_check( (bool) wp_next_scheduled( HS_Feedback::CRON ), 'Daily retention is scheduled' );

// A raw row that skipped input sanitizing guards the admin screens' output escaping.
global $wpdb;
$now = gmdate( 'Y-m-d H:i:s' );
$wpdb->insert(
	HS_Feedback::table(),
	array(
		'kind'       => 'idea',
		'title'      => '<img src=x onerror="window.__hsFbXss=1">Идея',
		'body'       => '<script>window.__hsFbXss=2</script>',
		'page_url'   => 'javascript:window.__hsFbXss=3',
		'telegram'   => 'xss_row',
		'client'     => '"><svg onload="window.__hsFbXss=4">',
		'files'      => '[{"key":"../../etc/passwd","name":"<b>x</b>","mime":"text/html","kind":"image","size":1}]',
		'note'       => '"><svg onload="window.__hsFbXss=5">',
		'status'     => 'declined',
		'created_at' => $now,
		'updated_at' => $now,
	)
);
$xss_id = (int) $wpdb->insert_id;
feedback_check( $xss_id > 0, 'Raw row inserted' );
$page = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Обратная связь',
		'post_name'    => 'feedback',
		'post_status'  => 'publish',
		'post_content' => '[hs_feedback]',
	),
	true
);
feedback_check( ! is_wp_error( $page ), 'Feedback page created' );
update_post_meta( $page, 'td_page', array( 'td_sidebar_position' => 'no_sidebar' ) );
$article = wp_insert_post(
	array(
		'post_title'   => 'Статья для перехода',
		'post_name'    => 'statya-dlya-perehoda',
		'post_status'  => 'publish',
		'post_content' => '<p><a id="to-feedback" href="/feedback/">Сообщить об ошибке</a></p>',
	),
	true
);
feedback_check( ! is_wp_error( $article ), 'Article created' );
wp_set_current_user( 0 );
feedback_check( ! current_user_can( HS_Feedback::CAP ), 'Visitors cannot read feedback' );

echo wp_json_encode(
	array(
		'page'    => $page,
		'article' => get_permalink( $article ),
		'xss_id'  => $xss_id,
	)
) . "\n";
