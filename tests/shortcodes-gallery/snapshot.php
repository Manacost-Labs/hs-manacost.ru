<?php
/**
 * Database state the shortcode gallery must not change: every option except transients (by
 * value hash), the number of postmeta rows and the newest post ID.
 *
 * Run through `wp eval-file` before and after the browser suite; prints JSON.
 *
 * @package Manacost
 */

global $wpdb;

$mcs_options = array();
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test snapshot of the whole table.
foreach ( $wpdb->get_results( "SELECT option_name, option_value FROM {$wpdb->options} WHERE option_name NOT LIKE '\\_transient\\_%' AND option_name NOT LIKE '\\_site\\_transient\\_%' ORDER BY option_name" ) as $mcs_row ) {
	$mcs_options[ $mcs_row->option_name ] = md5( (string) $mcs_row->option_value );
}

echo wp_json_encode(
	array(
		'options'     => $mcs_options,
		'postmeta'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->postmeta}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		'newest_post' => (int) $wpdb->get_var( "SELECT MAX(ID) FROM {$wpdb->posts}" ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	)
);
