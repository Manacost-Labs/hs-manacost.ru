<?php
/**
 * Paged administrator directory and published articles in one Reader report.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Keep private identifiers and unavailable article metadata out of the browser. */
final class HS_Reader_Report_Lists {
	/**
	 * Decode the four fixed directory controls.
	 *
	 * @param string $query Page, class, activity window and sort order.
	 * @return array<string,mixed>
	 */
	public static function selector( string $query ): array {
		$pattern = '/^([1-9][0-9]{0,8}):(death-knight|demon-hunter|druid|hunter|mage|paladin|priest|rogue|shaman|warlock|warrior)?:(1|7|30|45):(recent|articles|saved|days)$/D';
		if ( ! preg_match( $pattern, $query, $parts ) ) {
			return array();
		}
		return array(
			'directory' => array(
				'page' => (int) $parts[1],
				'hero' => $parts[2],
				'days' => (int) $parts[3],
				'sort' => $parts[4],
			),
		);
	}

	/**
	 * Only send the columns shown on this page.
	 *
	 * @param array<string,mixed> $data Signed service result.
	 * @return array<string,mixed>
	 */
	public static function directory( array $data ): array {
		$rows = $data['readers'] ?? null;
		if ( ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > 20 || ! is_bool( $data['more'] ?? null ) ) {
			wp_send_json_error( null, 503 );
		}
		$keys = array_flip( array( 'number', 'nickname', 'favoriteClass', 'articles', 'days', 'saved', 'lastDate', 'activeSeconds' ) );
		foreach ( $rows as $index => $row ) {
			if ( is_array( $row ) ) {
				$row['activeSeconds'] ??= 0;
			}
			if ( ! is_array( $row ) || array_diff_key( $keys, $row ) || ! is_int( $row['activeSeconds'] ) || ! is_int( $row['number'] ) || ! is_string( $row['nickname'] ) ) {
				wp_send_json_error( null, 503 );
			}
			$rows[ $index ] = array_intersect_key( $row, $keys );
		}
		return array(
			'readers' => $rows,
			'more'    => $data['more'],
		);
	}

	/**
	 * Resolve only qualified reads, with the same publication checks as bookmarks.
	 *
	 * @param list<array<string,mixed>> $rows Qualified reads.
	 * @return list<array<string,mixed>>
	 */
	public static function reading( array $rows ): array {
		$items = array();
		_prime_post_caches( array_column( $rows, 'postId' ), true, false );
		foreach ( $rows as $row ) {
			if ( ! is_int( $row['postId'] ?? null ) || ! in_array( $row['seconds'] ?? null, array( 15, 60 ), true ) ) {
				wp_send_json_error( null, 503 );
			}
			$article = hs_reader_favorite_article( $row['postId'] );
			$allowed = $article['allowed'] && ! in_array( 'vip', wp_list_pluck( get_the_category( $row['postId'] ), 'slug' ), true );
			$items[] = array(
				'title'   => $allowed ? $article['title'] : '',
				'path'    => $allowed ? $article['path'] : '',
				'date'    => $row['date'],
				'seconds' => $row['seconds'],
				'saved'   => true === $row['saved'],
			);
		}
		return $items;
	}
}
