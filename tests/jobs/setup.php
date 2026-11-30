<?php
// Disposable vacancies fixture for the integration WordPress (never production).
function jobs_check( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
wp_set_current_user( 1 );
jobs_check( post_type_exists( HS_Jobs_Model::POST_TYPE ), 'Vacancy post type is registered' );
jobs_check( current_user_can( HS_Jobs_Model::CAP ), 'Administrators manage vacancies' );
flush_rewrite_rules( false );

$categories = array();
foreach ( array( array( 'Редакция', 'edit', 'gold', 'edit', 1 ), array( 'Видео', 'video', 'red', 'video', 2 ), array( 'Разработка', 'dev', 'blue', 'dev', 3 ) ) as $c ) {
	$term = wp_insert_term( $c[0], HS_Jobs_Model::TAXONOMY, array( 'slug' => $c[1] ) );
	jobs_check( ! is_wp_error( $term ), 'Category created' );
	update_term_meta( $term['term_id'], HS_Jobs_Model::TERM_META, array( 'color' => $c[2], 'icon' => $c[3], 'order' => $c[4] ) );
	$categories[ $c[1] ] = (int) $term['term_id'];
}

function jobs_vacancy( $title, $slug, $status, $cat, $fields, $days_ago ) {
	$id = wp_insert_post(
		array(
			'post_type'   => HS_Jobs_Model::POST_TYPE,
			'post_title'  => $title,
			'post_name'   => $slug,
			'post_status' => $status,
			'post_date'   => gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS ),
		),
		true
	);
	jobs_check( ! is_wp_error( $id ), 'Vacancy created: ' . $title );
	wp_set_object_terms( $id, array( $cat ), HS_Jobs_Model::TAXONOMY );
	update_post_meta( $id, HS_Jobs_Model::META, HS_Jobs_Model::sanitize( $fields ) );
	return $id;
}

$base  = array(
	'summary'      => 'Тир-листы героев, разборы стратегий и патчей.',
	'pay'          => 'от 1 500 ₽',
	'pay_unit'     => 'за статью',
	'load'         => '1–2 статьи в неделю',
	'tags'         => 'Удалённо, Частичная занятость, Сдельно',
	'tasks'        => "Писать гайды по героям\nОбновлять тир-листы после патчей",
	'requirements' => "Рейтинг 8 000+\nГрамотный русский язык",
	'bonus'        => 'Свой канал или стримы',
	'offer'        => "Оплата за каждый материал\nVIP-доступ",
);
$ids   = array(
	'guides'   => jobs_vacancy( 'Автор гайдов по Полям сражений', 'avtor-gajdov', 'publish', $categories['edit'], $base, 2 ),
	'montage'  => jobs_vacancy( 'Монтажёр YouTube и Shorts', 'montazher', 'publish', $categories['video'], array_merge( $base, array( 'summary' => 'Монтаж обзоров колод и коротких роликов.', 'pay' => 'от 2 000 ₽', 'pay_unit' => 'за ролик', 'tags' => 'Удалённо, Premiere', 'hot' => '1' ) ), 1 ),
	'wp'       => jobs_vacancy( 'WordPress-разработчик', 'wordpress-razrabotchik', 'publish', $categories['dev'], array_merge( $base, array( 'summary' => 'Доработка темы и плагинов.', 'pay' => '', 'pay_unit' => 'оплата по этапам', 'tags' => 'PHP, JavaScript', 'bonus' => '' ) ), 9 ),
	'closed'   => jobs_vacancy( 'Редактор-корректор', 'redaktor', 'publish', $categories['edit'], array_merge( $base, array( 'closed' => '1' ) ), 20 ),
	'expired'  => jobs_vacancy( 'Автор новостей', 'avtor-novostej', 'publish', $categories['edit'], array_merge( $base, array( 'until' => gmdate( 'Y-m-d', time() - 3 * DAY_IN_SECONDS ) ) ), 30 ),
	'private'  => jobs_vacancy( 'Модератор Discord', 'moderator', 'private', $categories['edit'], $base, 1 ),
	'xss'      => jobs_vacancy( 'Дизайнер <script>window.__hsJobsXss=1</script>', 'dizajner', 'publish', $categories['dev'], array_merge( $base, array( 'summary' => '"><img src=x onerror="window.__hsJobsXss=2">' ) ), 5 ),
	'editable' => jobs_vacancy( 'Вакансия для правки', 'dlya-pravki', 'draft', $categories['edit'], array(), 0 ),
	'password' => jobs_vacancy( 'Закрытая паролем', 'parol', 'publish', $categories['edit'], array_merge( $base, array( 'summary' => 'Секретное описание' ) ), 4 ),
);
wp_update_post( array( 'ID' => $ids['password'], 'post_password' => 'fixture-only' ) );
update_post_meta( $ids['guides'], HS_Jobs_Model::VIEWS_META, 42 );
update_post_meta( $ids['montage'], HS_Jobs_Model::META, HS_Jobs_Model::sanitize( array_merge( HS_Jobs_Model::fields( $ids['montage'] ), array( 'until' => gmdate( 'Y-m-d', time() + 30 * DAY_IN_SECONDS ) ) ) ) );
HS_Jobs_Applications::install();
jobs_check( HS_Jobs_Applications::SCHEMA === get_option( HS_Jobs_Applications::SCHEMA_OPTION ), 'Applications table is installed' );
jobs_check( (bool) wp_next_scheduled( HS_Jobs_Applications::CRON ), 'Hourly job is scheduled' );
// A raw row that skipped input sanitizing guards the admin screens' output escaping.
global $wpdb;
$jobs_now = gmdate( 'Y-m-d H:i:s' );
$wpdb->insert( HS_Jobs_Applications::table(), array( 'vacancy_id' => $ids['wp'], 'vacancy_title' => '<img src=x onerror="window.__hsJobsXss=5">', 'name' => '<img src=x onerror="window.__hsJobsXss=6">Икс', 'telegram' => 'xss_row', 'email' => '', 'portfolio' => 'javascript:window.__hsJobsXss=7', 'about' => '<script>window.__hsJobsXss=8</script>', 'note' => '"><svg onload="window.__hsJobsXss=9">', 'status' => 'rejected', 'created_at' => $jobs_now, 'updated_at' => $jobs_now ) );
$page  = wp_insert_post(
	array(
		'post_type'    => 'page',
		'post_title'   => 'Вакансии',
		'post_name'    => 'jobs',
		'post_status'  => 'publish',
		'post_content' => '[hs_jobs]',
	),
	true
);
jobs_check( ! is_wp_error( $page ), 'List page created' );
update_post_meta( $page, 'td_page', array( 'td_sidebar_position' => 'no_sidebar' ) );

// Server-side contract checks.
$open = array_column( HS_Jobs_Model::open_vacancies(), 'id' );
jobs_check( $open[0] === $ids['montage'], 'Urgent vacancy comes first' );
jobs_check( ! in_array( $ids['closed'], $open, true ) && ! in_array( $ids['expired'], $open, true ), 'Closed and expired vacancies are hidden' );
jobs_check( in_array( $ids['private'], $open, true ), 'Administrators see private vacancies' );
jobs_check( ! in_array( $ids['password'], $open, true ), 'Password-protected vacancies are not listed' );
jobs_check( in_array( $ids['closed'], HS_Jobs_Model::closed_ids(), true ) && in_array( $ids['expired'], HS_Jobs_Model::closed_ids(), true ) && ! in_array( $ids['guides'], HS_Jobs_Model::closed_ids(), true ), 'Closed and expired vacancies are excluded from sitemaps' );
jobs_check( get_post_type_object( HS_Jobs_Model::POST_TYPE )->exclude_from_search, 'Vacancies stay out of site search' );
wp_set_current_user( 0 );
jobs_check( ! in_array( $ids['private'], array_column( HS_Jobs_Model::open_vacancies(), 'id' ), true ), 'Visitors never see private vacancies' );
jobs_check( ! current_user_can( HS_Jobs_Model::CAP ), 'Visitors cannot manage vacancies' );
jobs_check( get_permalink( $ids['guides'] ) === home_url( '/jobs/avtor-gajdov/' ), 'Vacancy URL lives under /jobs/' );

echo wp_json_encode(
	array(
		'ids'  => $ids,
		'page' => $page,
	)
) . "\n";
