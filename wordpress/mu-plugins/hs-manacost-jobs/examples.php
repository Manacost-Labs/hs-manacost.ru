<?php
/**
 * Example articles attached to a vacancy.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * The editor pastes links to site articles; we store post IDs so renamed slugs keep working,
 * and show only articles a visitor can open.
 */
final class HS_Jobs_Examples {

	/** At most this many examples per vacancy. */
	public const MAX = 6;

	/**
	 * Post IDs from stored IDs or from site links, one per line.
	 *
	 * @param mixed $value Raw value.
	 * @return list<int>
	 */
	public static function clean( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$ids = array();
		foreach ( $value as $item ) {
			$id = self::to_id( $item );
			if ( $id > 0 ) {
				$ids[] = $id;
			}
		}
		return array_slice( array_values( array_unique( $ids ) ), 0, self::MAX );
	}

	/**
	 * One post ID or a link to a post on this site; 0 when it is neither.
	 *
	 * @param mixed $item Raw item.
	 */
	private static function to_id( $item ): int {
		if ( is_int( $item ) ) {
			return max( 0, $item );
		}
		if ( ! is_string( $item ) || '' === trim( $item ) ) {
			return 0;
		}
		$item = trim( $item );
		return ctype_digit( $item ) ? (int) $item : (int) url_to_postid( esc_url_raw( $item ) );
	}

	/**
	 * Links for the admin field, one per line.
	 *
	 * @param int[] $ids Post IDs.
	 */
	public static function as_text( array $ids ): string {
		$lines = array();
		foreach ( $ids as $id ) {
			$url     = get_permalink( $id );
			$lines[] = is_string( $url ) && '' !== $url ? $url : (string) $id;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Cards of published, unprotected articles; empty when none is left.
	 *
	 * @param int[] $ids Post IDs.
	 */
	public static function html( array $ids ): string {
		$cards = '';
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
				continue;
			}
			$image  = get_the_post_thumbnail_url( $post, 'medium_large' );
			$cards .= '<a class="mcj-ex" href="' . esc_url( (string) get_permalink( $post ) ) . '" target="_blank" rel="noopener">'
				. ( is_string( $image ) && '' !== $image ? '<img src="' . esc_url( $image ) . '" alt="" loading="lazy" decoding="async">' : '<span class="mcj-ex-ph" aria-hidden="true"></span>' )
				. '<b>' . esc_html( $post->post_title ) . '</b></a>';
		}
		if ( '' === $cards ) {
			return '';
		}
		return '<h2>Примеры наших материалов</h2><p class="mcj-ex-note">Так выглядят статьи, которые мы ждём от автора.</p><div class="mcj-exs">' . $cards . '</div>';
	}
}
