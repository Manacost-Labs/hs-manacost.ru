<?php
/**
 * Paged administrator directory and published articles in one Reader report.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Keep private identifiers and unavailable article metadata out of the browser. */
final class HS_Reader_Report_Lists {
	/** Classes of the reader profile, in the order of the filter. */
	public const HEROES = array(
		'warrior'      => 'Воин',
		'druid'        => 'Друид',
		'priest'       => 'Жрец',
		'mage'         => 'Маг',
		'hunter'       => 'Охотник',
		'demon-hunter' => 'Охотник на демонов',
		'paladin'      => 'Паладин',
		'rogue'        => 'Разбойник',
		'death-knight' => 'Рыцарь смерти',
		'warlock'      => 'Чернокнижник',
		'shaman'       => 'Шаман',
	);

	/** Age of the latest read. Totals always cover 45 days. */
	public const DAYS = array(
		45 => 'Читали за 45 дней',
		30 => 'Читали за 30 дней',
		7  => 'Читали за 7 дней',
		1  => 'Читали за сутки',
	);

	/** Every order is descending. The column headers offer the same choices on a wide screen. */
	public const SORTS = array(
		'recent'   => 'Сначала недавние',
		'time'     => 'Больше времени на сайте',
		'articles' => 'Больше статей',
		'saved'    => 'Больше закладок',
		'days'     => 'Больше дней чтения',
	);

	/**
	 * Check the controls of the list.
	 *
	 * @param array<string,string> $fields Page, class, latest read, order and search text.
	 * @return array<string,mixed>
	 */
	public static function selector( array $fields ): array {
		if ( ! preg_match( '/^[1-9][0-9]{0,8}$/D', $fields['page'] ) || ! isset( self::DAYS[ $fields['days'] ], self::SORTS[ $fields['sort'] ] )
			|| ( '' !== $fields['hero'] && ! isset( self::HEROES[ $fields['hero'] ] ) ) ) {
			return array();
		}
		return array(
			'directory' => array(
				'page'   => (int) $fields['page'],
				'hero'   => $fields['hero'],
				'days'   => (int) $fields['days'],
				'sort'   => $fields['sort'],
				'search' => $fields['search'],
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
		$sums = $data['sums'] ?? null;
		if ( ! is_array( $rows ) || ! array_is_list( $rows ) || count( $rows ) > 20 || ! is_int( $data['total'] ?? null ) || ! is_array( $sums ) ) {
			wp_send_json_error( null, 503 );
		}
		$keys = array_flip( array( 'number', 'nickname', 'avatarVersion', 'favoriteClass', 'articles', 'days', 'saved', 'lastDate', 'activeSeconds' ) );
		foreach ( $rows as $index => $row ) {
			if ( ! is_array( $row ) || array_diff_key( $keys, $row ) || ! is_int( $row['number'] ) || ! is_string( $row['nickname'] ) ) {
				wp_send_json_error( null, 503 );
			}
			$rows[ $index ] = array_intersect_key( $row, $keys );
		}
		return array(
			'readers' => $rows,
			'total'   => $data['total'],
			'sums'    => array_intersect_key( $sums, array_flip( array( 'articles', 'saved', 'activeSeconds' ) ) ),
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
