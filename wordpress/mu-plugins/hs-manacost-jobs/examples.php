<?php
/**
 * Example articles attached to a vacancy.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * The editor pastes links to articles. Links to this site are stored as post IDs so renamed slugs keep
 * working; links to our partner sites are stored with the title and cover read from the page once, on save.
 */
final class HS_Jobs_Examples {

	/** At most this many examples per vacancy. */
	public const MAX = 6;

	/** Other sites of ours whose articles may serve as examples. */
	public const HOSTS = array( 'kolodahearthstone.com' );

	/**
	 * Post IDs and partner-site entries from stored values or from links, one per line.
	 *
	 * @param mixed $value Raw value.
	 * @return list<int|array{url: string, title: string, image: string}>
	 */
	public static function clean( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$items = array();
		$seen  = array();
		foreach ( $value as $raw ) {
			$item = self::item( $raw );
			$key  = is_array( $item ) ? $item['url'] : (string) $item;
			if ( null !== $item && ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$items[]      = $item;
			}
		}
		return array_slice( $items, 0, self::MAX );
	}

	/**
	 * One example: a post ID, a partner-site entry, or null when the value is neither.
	 *
	 * @param mixed $raw Raw item.
	 * @return int|array{url: string, title: string, image: string}|null
	 */
	private static function item( $raw ) {
		if ( is_int( $raw ) ) {
			return $raw > 0 ? $raw : null;
		}
		if ( is_array( $raw ) ) {
			return self::external( $raw );
		}
		if ( ! is_string( $raw ) || '' === trim( $raw ) ) {
			return null;
		}
		$raw = trim( $raw );
		if ( ctype_digit( $raw ) ) {
			return (int) $raw > 0 ? (int) $raw : null;
		}
		if ( self::partner( $raw ) ) {
			return self::external( self::fetch( $raw ) );
		}
		$id = (int) url_to_postid( esc_url_raw( $raw ) );
		return $id > 0 ? $id : null;
	}

	/**
	 * A stored partner-site entry, revalidated: only https links on our hosts survive.
	 *
	 * @param array<mixed> $raw Entry.
	 * @return array{url: string, title: string, image: string}|null
	 */
	private static function external( array $raw ): ?array {
		$url   = is_string( $raw['url'] ?? null ) ? esc_url_raw( $raw['url'] ) : '';
		$image = is_string( $raw['image'] ?? null ) ? esc_url_raw( $raw['image'] ) : '';
		$title = is_string( $raw['title'] ?? null ) ? mb_substr( sanitize_text_field( $raw['title'] ), 0, 200 ) : '';
		if ( ! self::partner( $url ) ) {
			return null;
		}
		return array(
			'url'   => $url,
			'title' => '' !== $title ? $title : (string) wp_parse_url( $url, PHP_URL_HOST ),
			'image' => self::partner( $image ) ? $image : '',
		);
	}

	/**
	 * Whether a link is https on one of our partner hosts.
	 *
	 * @param string $url Link.
	 */
	private static function partner( string $url ): bool {
		$parts = wp_parse_url( $url );
		$host  = is_array( $parts ) ? strtolower( (string) ( $parts['host'] ?? '' ) ) : '';
		return 'https' === ( is_array( $parts ) ? ( $parts['scheme'] ?? '' ) : '' ) && in_array( preg_replace( '/^www\./', '', $host ), self::HOSTS, true );
	}

	/**
	 * Title and cover from the partner page's Open Graph tags; the link alone when the page is unavailable.
	 *
	 * @param string $url Partner link.
	 * @return array{url: string, title: string, image: string}
	 */
	private static function fetch( string $url ): array {
		$entry    = array(
			'url'   => $url,
			'title' => '',
			'image' => '',
		);
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 5,
				'redirection'         => 2,
				'limit_response_size' => 400000,
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return $entry;
		}
		$html = (string) wp_remote_retrieve_body( $response );
		foreach ( array(
			'title' => 'og:title',
			'image' => 'og:image',
		) as $key => $property ) {
			if ( preg_match( '/<meta[^>]+property=["\']' . preg_quote( $property, '/' ) . '["\'][^>]+content=["\']([^"\']*)["\']/i', $html, $match ) ) {
				$entry[ $key ] = html_entity_decode( $match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			}
		}
		return $entry;
	}

	/**
	 * Links for the admin field, one per line.
	 *
	 * @param array<int|array<string, string>> $items Examples.
	 */
	public static function as_text( array $items ): string {
		$lines = array();
		foreach ( $items as $item ) {
			if ( is_array( $item ) ) {
				$lines[] = (string) $item['url'];
				continue;
			}
			$url     = get_permalink( (int) $item );
			$lines[] = is_string( $url ) && '' !== $url ? $url : (string) $item;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Cards of published, unprotected articles and partner-site entries; empty when none is left.
	 *
	 * @param array<int|array<string, string>> $items Examples.
	 */
	public static function html( array $items ): string {
		$cards = '';
		foreach ( $items as $item ) {
			$card = is_array( $item ) ? self::external( $item ) : self::local( (int) $item );
			if ( null === $card ) {
				continue;
			}
			$cards .= '<a class="mcj-ex" href="' . esc_url( $card['url'] ) . '" target="_blank" rel="noopener">'
				. ( '' !== $card['image'] ? '<img src="' . esc_url( $card['image'] ) . '" alt="" loading="lazy" decoding="async">' : '<span class="mcj-ex-ph" aria-hidden="true"></span>' )
				. '<b>' . esc_html( $card['title'] ) . '</b></a>';
		}
		if ( '' === $cards ) {
			return '';
		}
		return '<h2 class="hs-article-component hs-v-section">Примеры наших материалов</h2><p class="mcj-ex-note">Так выглядят статьи, которые мы ждём от автора.</p><div class="mcj-exs">' . $cards . '</div>';
	}

	/**
	 * Card data of a published, unprotected post of this site.
	 *
	 * @param int $id Post ID.
	 * @return array{url: string, title: string, image: string}|null
	 */
	private static function local( int $id ): ?array {
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return null;
		}
		$image = get_the_post_thumbnail_url( $post, 'medium_large' );
		return array(
			'url'   => (string) get_permalink( $post ),
			'title' => $post->post_title,
			'image' => is_string( $image ) ? $image : '',
		);
	}
}
