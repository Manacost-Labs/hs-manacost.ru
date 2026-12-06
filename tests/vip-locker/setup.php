<?php
/**
 * Integration fixture: one published article per lock theme (current and retired values), a lock with a
 * teaser and a popular code, and an article with two locks. Each locked part holds a unique marker that
 * must never reach an anonymous response.
 *
 * Run through `wp eval-file`; prints the fixture JSON consumed by browser.mjs.
 *
 * @package Manacost
 */

$svl_fixture_posts = array();
$svl_fixture_lead  = '<p>Открытая часть статьи: вступление, которое видят все читатели. В закрытой части — разбор колоды и таблица замен.</p>';

/**
 * Publishes one article; returns its id and URL with the extra fixture data.
 *
 * `wp eval-file` runs this file inside a function, so the fixture list is returned, not global.
 *
 * @param string $title   Post title.
 * @param string $content Post content.
 * @param array  $meta    Extra fixture data (code, locked marker, expected theme).
 * @return array
 */
function svl_fixture_post( $title, $content, $meta ) {
	$admin = get_user_by( 'login', getenv( 'WP_TEST_ADMIN_USER' ) ?: 'integration-admin' );
	$id    = wp_insert_post(
		array(
			'post_title'   => $title,
			'post_content' => $content,
			'post_status'  => 'publish',
			'post_author'  => $admin ? $admin->ID : 1,
		),
		true
	);
	if ( is_wp_error( $id ) ) {
		fwrite( STDERR, $id->get_error_message() );
		exit( 1 );
	}
	return array_merge(
		array(
			'id'  => $id,
			'url' => get_permalink( $id ),
		),
		$meta
	);
}

// Every value the `theme` attribute has had: the current three, the retired two and none at all.
foreach ( array( '', 'cream', 'dark', 'minimal', 'gaming', 'sunset' ) as $svl_theme ) {
	$svl_key    = '' === $svl_theme ? 'default' : $svl_theme;
	$svl_secret = 'SVL-SECRET-' . strtoupper( $svl_key );
	$svl_attrs  = 'code="code-' . $svl_key . '"' . ( '' === $svl_theme ? '' : ' theme="' . $svl_theme . '"' );
	$svl_fixture_posts[ $svl_key ] = svl_fixture_post(
		'VIP-замок: ' . $svl_key,
		$svl_fixture_lead . "\n\n[vip_locker {$svl_attrs}]\n\n<p>{$svl_secret} — закрытый абзац с <strong>разбором</strong>.</p>\n\n[/vip_locker]\n\n<p>Текст после замка.</p>",
		array(
			'code'   => 'code-' . $svl_key,
			'secret' => $svl_secret,
			'theme'  => array(
				'default' => 'cream',
				'gaming'  => 'dark',
				'sunset'  => 'cream',
			)[ $svl_key ] ?? $svl_key,
		)
	);
}

// A teaser above the lock and a code that many readers already used (social proof from 5 unlocks).
$svl_fixture_posts['teaser'] = svl_fixture_post(
	'VIP-замок с тизером',
	$svl_fixture_lead . "\n\n[vip_locker code=\"teaser-code-28\" teaser=\"Внутри — пошаговый разбор мулигана и три запасные карты.\" garland=\"0\" message=\"Старый текст\"]\n\n<p>SVL-SECRET-TEASER</p>\n\n[/vip_locker]",
	array(
		'code'   => 'teaser-code-28',
		'secret' => 'SVL-SECRET-TEASER',
		'theme'  => 'cream',
	)
);
update_option( 'svl_locker_stats', array( 'teaser-code-28' => 28 ) );

// Two locks in one article: each opens with its own code.
$svl_fixture_posts['double'] = svl_fixture_post(
	'Два VIP-замка',
	$svl_fixture_lead . "\n\n[vip_locker code=\"first-code\"]\n\n<p>SVL-SECRET-FIRST</p>\n\n[/vip_locker]\n\n<p>Между замками.</p>\n\n[vip_locker code=\"second-code\"]\n\n<p>SVL-SECRET-SECOND</p>\n\n[/vip_locker]",
	array(
		'code'   => 'first-code',
		'secret' => 'SVL-SECRET-FIRST',
		'second' => array(
			'code'   => 'second-code',
			'secret' => 'SVL-SECRET-SECOND',
		),
		'theme'  => 'cream',
	)
);

update_option( 'svl_theme', 'cream' );
echo wp_json_encode( array( 'posts' => $svl_fixture_posts ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
