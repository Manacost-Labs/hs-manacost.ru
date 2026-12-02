<?php
// Server-side checks after the browser run: stored rows, statuses, retention of messages and attachments.
function feedback_verify( $ok, $message ) {
	if ( ! $ok ) {
		throw new RuntimeException( $message );
	}
}
global $wpdb;
$table = HS_Feedback::table();
// phpcs:disable WordPress.DB.DirectDatabaseQuery
$rows   = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY id', $table ), ARRAY_A );
$titles = array_column( $rows, 'title' );
feedback_verify( array( '<img src=x onerror="window.__hsFbXss=1">Идея', 'Не открывается колода жирная', 'Идея с видео', 'Бот пишет' ) === $titles, 'Stored exactly the accepted messages: ' . implode( ' | ', $titles ) );
list( , $bug, $idea, $bot ) = $rows;
feedback_verify( 'bug' === $bug['kind'] && 'progress' === $bug['status'] && 'Взял в работу, задача #1' === $bug['note'], 'Bug keeps kind, status and note' );
feedback_verify( 'Bug_Reporter' === $bug['telegram'] && HS_Feedback::CONSENT === $bug['consent'] && get_permalink( get_page_by_path( 'statya-dlya-perehoda', OBJECT, 'post' ) ) === $bug['page_url'], 'Contact, consent and page are stored' );
feedback_verify( str_contains( $bug['client'], 'Chrome' ) && str_contains( $bug['client'], 'экран 1440x1000' ), 'Browser and screen are stored for the bug' );
$files = HS_Feedback::files_of( $bug );
feedback_verify( 3 === count( $files ) && array( 'image', 'image', 'text' ) === array_column( $files, 'kind' ), 'Bug has two images and a text file' );
feedback_verify( (int) $bug['files_bytes'] === array_sum( array_column( $files, 'size' ) ), 'Stored bytes are counted for the quota' );
feedback_verify( 'idea' === $idea['kind'] && '' === $idea['client'] && array( 'video/webm', 'text/plain' ) === array_column( HS_Feedback::files_of( $idea ), 'mime' ), 'Idea keeps its video and text, no browser details' );
feedback_verify( 'spam' === $bot['status'] && array() === HS_Feedback::files_of( $bot ), 'Honeypot message is spam and its files were never stored' );
feedback_verify( 'team@example.test' === get_option( HS_Feedback::NOTIFY_OPTION ), 'Alert address is stored' );

// Retention: attachments after 90 days, messages after a year, spam after a month.
$now = time();
foreach ( array( array( 'Старое', 'done', 400, '[]', 0 ), array( 'Старый спам', 'spam', 40, '[]', 0 ), array( 'Свежий спам', 'spam', 5, '[]', 0 ), array( 'Файлы истекли', 'done', 100, '[{"key":"2026/01/' . str_repeat( 'a', 32 ) . '","name":"a.png","mime":"image/png","kind":"image","size":10}]', 10 ) ) as $r ) {
	$at = gmdate( 'Y-m-d H:i:s', $now - $r[2] * DAY_IN_SECONDS );
	$wpdb->insert(
		$table,
		array(
			'kind'        => 'bug',
			'title'       => $r[0],
			'body'        => 'x',
			'files'       => $r[3],
			'files_bytes' => $r[4],
			'note'        => '',
			'status'      => $r[1],
			'created_at'  => $at,
			'updated_at'  => $at,
		)
	);
}
feedback_verify( 2 === HS_Feedback::expire(), 'Retention removes the year-old message and month-old spam' );
$expired = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE title = %s', $table, 'Файлы истекли' ), ARRAY_A );
feedback_verify( '0' === (string) $expired['files_bytes'] && true === HS_Feedback::files_of( $expired )[0]['expired'], 'Old attachments are removed and marked, the message stays' );
feedback_verify( '1' === (string) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE title = %s', $table, 'Свежий спам' ) ), 'Recent spam is kept for review' );
// phpcs:enable

echo "feedback verify: ok\n";
