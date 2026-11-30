<?php
// Server-side checks after the browser run: stored rows, privacy tools, retention and the deadline cache refresh.
function jobs_verify( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
global $wpdb;
$fixture = json_decode( (string) file_get_contents( '/var/www/html/.integration/jobs-fixture.json' ), true );
$table   = HS_Jobs_Applications::table();
// phpcs:disable WordPress.DB.DirectDatabaseQuery
$telegrams = $wpdb->get_col( $wpdb->prepare( 'SELECT telegram FROM %i ORDER BY id', $table ) );
jobs_verify( array( 'xss_row', 'test_user', 'bot_user', 'fast_user', 'rate_user_1', 'admin_check' ) === $telegrams, 'Stored exactly the accepted applications: ' . implode( ',', $telegrams ) );
jobs_verify( array( 'spam', 'spam' ) === $wpdb->get_col( $wpdb->prepare( 'SELECT status FROM %i WHERE telegram IN (%s, %s)', $table, 'bot_user', 'fast_user' ) ), 'Honeypot and instant submissions are kept as spam' );
$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE telegram = %s', $table, 'test_user' ), ARRAY_A );
jobs_verify( (int) $row['vacancy_id'] === (int) $fixture['ids']['guides'] && 'Автор гайдов по Полям сражений' === $row['vacancy_title'], 'Application keeps its vacancy and a title snapshot' );
jobs_verify( 'test' === $row['status'] && 'Дали тестовое: гайд по Рено' === $row['note'] && HS_Jobs_Applications::CONSENT === $row['consent'], 'Status, note and consent version are stored' );
jobs_verify( "Пишу гайды по Полям сражений.\nРейтинг 9 000." === $row['about'], 'Line breaks in «О себе» survive' );
jobs_verify( 'team@example.test' === get_option( HS_Jobs_Applications::NOTIFY_OPTION ), 'Alert address is stored' );

// Privacy tools work by e-mail.
$export = HS_Jobs_Applications::export( 'Candidate@Example.test' );
jobs_verify( 1 === count( $export['data'] ) && in_array( 'test_user', array_column( $export['data'][0]['data'], 'value' ), true ), 'Personal data export finds the application' );
$erase = HS_Jobs_Applications::erase( 'candidate@example.test' );
jobs_verify( $erase['items_removed'] && null === $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE telegram = %s', $table, 'test_user' ) ), 'Personal data eraser deletes it' );

// Retention: a year for everything, a month for spam.
$now = time();
foreach ( array( array( 'old_user', 'review', 400 ), array( 'old_spam', 'spam', 40 ), array( 'new_spam', 'spam', 5 ) ) as $r ) {
	$at = gmdate( 'Y-m-d H:i:s', $now - $r[2] * DAY_IN_SECONDS );
	$wpdb->insert( $table, array( 'vacancy_id' => 0, 'name' => 'x', 'telegram' => $r[0], 'about' => '', 'note' => '', 'status' => $r[1], 'created_at' => $at, 'updated_at' => $at ) );
}
jobs_verify( 2 === HS_Jobs_Applications::expire(), 'Retention removes the year-old application and month-old spam' );
jobs_verify( '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE telegram = %s', $table, 'new_spam' ) ), 'Recent spam is kept for review' );

// A passed deadline refreshes page caches once, without an edit.
delete_option( HS_Jobs_Applications::CLOSED_OPTION );
$initial = get_option( 'manacost_cache_purge_last_results' );
HS_Jobs_Applications::hourly();
$before = get_option( 'manacost_cache_purge_last_results' );
jobs_verify( $initial === $before, 'First run does not purge' );
jobs_verify( false !== get_option( HS_Jobs_Applications::CLOSED_OPTION ), 'First run records the closed set' );
$data          = HS_Jobs_Model::fields( (int) $fixture['ids']['wp'] );
$data['until'] = gmdate( 'Y-m-d', $now - 2 * DAY_IN_SECONDS );
$wpdb->update( $wpdb->postmeta, array( 'meta_value' => maybe_serialize( HS_Jobs_Model::sanitize( $data ) ) ), array( 'post_id' => (int) $fixture['ids']['wp'], 'meta_key' => HS_Jobs_Model::META ) );
wp_cache_delete( (int) $fixture['ids']['wp'], 'post_meta' );
HS_Jobs_Applications::hourly();
$after = get_option( 'manacost_cache_purge_last_results' );
jobs_verify( $before !== $after && str_contains( wp_json_encode( $after ), 'jobs_deadline' ), 'Deadline change triggers a cache purge' );
// phpcs:enable

echo "jobs verify: ok\n";
