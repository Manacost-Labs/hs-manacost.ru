<?php
/**
 * Rank a bounded set of public posts without putting reading history into WP queries.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** A preview based on the private summary; the homepage also has browser-local signals. */
final class HS_Reader_Suggestions {
	/**
	 * Combine reading scores with the selected class.
	 *
	 * @param array<string,mixed> $report Reader report.
	 * @return array<string,float>
	 */
	private static function weights( array $report ): array {
		$weights = array();
		foreach ( array_merge( $report['classes'], $report['topics'] ) as $item ) {
			$weights[ $item['tag'] ] = (float) $item['score'];
		}
		$class = $report['favoriteClass'] ?? '';
		if ( $class ) {
			$tag = match ( $class ) {
				'death-knight' => 'deathknight-hearthstone',
				'demon-hunter' => 'oxotnik-na-demonov',
				'priest'       => 'zhrec',
				'warlock'      => 'lock-hearthstone',
				default        => $class . '-hearthstone',
			};
			$weights[ $tag ] = ( $weights[ $tag ] ?? 0 ) + 4.0;
		}
		arsort( $weights );
		return $weights;
	}

	/**
	 * Pick up to four safe unread articles, newest first on ties.
	 *
	 * @param array<string,mixed> $report Reader report.
	 * @return list<array{title:string,path:string,tag:string}>
	 */
	public static function select( array $report ): array {
		$weights = self::weights( $report );
		$posts   = get_posts(
			array(
				'numberposts'      => 48,
				'post_status'      => 'publish',
				'has_password'     => false,
				'suppress_filters' => false,
			)
		);
		$ranked  = array();
		foreach ( $posts as $post ) {
			if ( in_array( $post->ID, $report['readIds'], true ) ) {
				continue;
			}
			$tags = wp_list_pluck( get_the_category( $post->ID ), 'slug' );
			$hits = array_intersect_key( $weights, array_flip( $tags ) );
			if ( ! $hits || in_array( 'vip', $tags, true ) ) {
				continue;
			}
			$ranked[] = array( array_sum( $hits ), $post->ID, (string) array_key_first( $hits ) );
		}
		usort( $ranked, static fn( $a, $b ) => $b[0] <=> $a[0] );
		$items = array();
		foreach ( $ranked as [, $id, $tag] ) {
			$post = hs_reader_favorite_article( $id );
			if ( $post['allowed'] ) {
				$items[] = array(
					'title' => (string) $post['title'],
					'path'  => (string) $post['path'],
					'tag'   => $tag,
				);
			}
			if ( count( $items ) === 4 ) {
				break;
			}
		}
		return $items;
	}
}
