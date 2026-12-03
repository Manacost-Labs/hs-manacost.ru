<?php
/**
 * Pure content rewrite for Koloda articles moved to hs-manacost.ru.
 *
 * Has no WordPress dependency so it can be unit-tested with plain PHP.
 *
 * @package Manacost
 */

/**
 * Rewrites deck ids, attachment ids, upload URLs and article links.
 */
final class Koloda_Migration_Transform {
	/**
	 * @param array<int, int>       $decks       Koloda hs_deck id => hs-manacost hs_deck id.
	 * @param array<int, int>       $attachments Koloda attachment id => hs-manacost attachment id.
	 * @param array<string, string> $urls        Koloda upload URL => hs-manacost URL.
	 * @param array<string, string> $links       Koloda article slug => hs-manacost permalink.
	 */
	public function __construct(
		private array $decks,
		private array $attachments,
		private array $urls,
		private array $links
	) {
	}

	/**
	 * Unmapped ids and URLs are left untouched and reported by {@see self::leftovers()}.
	 */
	public function apply( string $content ): string {
		$content = (string) preg_replace_callback(
			'/(\[hs_deck\s+id=)(["\']?)(\d+)\2/i',
			fn( array $m ): string => $m[1] . $m[2] . ( $this->decks[ (int) $m[3] ] ?? $m[3] ) . $m[2],
			$content
		);
		$content = (string) preg_replace_callback(
			'/(\[hs_deck_link\s[^\]]*?image_id=)(["\']?)(\d+)\2/i',
			fn( array $m ): string => $m[1] . $m[2] . ( $this->attachments[ (int) $m[3] ] ?? $m[3] ) . $m[2],
			$content
		);
		$content = (string) preg_replace_callback(
			'/\b(wp-image-|attachment_)(\d+)\b/',
			fn( array $m ): string => $m[1] . ( $this->attachments[ (int) $m[2] ] ?? $m[2] ),
			$content
		);
		$content = (string) preg_replace_callback(
			'/(\[gallery[^\]]*?ids=)(["\'])([\d,\s]+)\2/i',
			fn( array $m ): string => $m[1] . $m[2] . implode(
				',',
				array_map(
					fn( string $id ): string => (string) ( $this->attachments[ (int) $id ] ?? (int) $id ),
					array_filter( array_map( 'trim', explode( ',', $m[3] ) ), 'strlen' )
				)
			) . $m[2],
			$content
		);
		if ( array() !== $this->urls ) {
			$content = strtr( $content, $this->urls );
		}

		return (string) preg_replace_callback(
			'~https?://(?:www\.)?kolodahearthstone\.(?:com|ru)/([^/\s"\'<>?#]+)/?(?=[\s"\'<>?#]|$)~i',
			fn( array $m ): string => $this->links[ strtolower( $m[1] ) ] ?? $this->links[ strtolower( rawurlencode( rawurldecode( $m[1] ) ) ) ] ?? $this->links[ rawurldecode( $m[1] ) ] ?? $m[0],
			$content
		);
	}

	/**
	 * Koloda references that survived the rewrite (should be empty after a full import).
	 *
	 * @return array<int, string>
	 */
	public static function leftovers( string $content ): array {
		preg_match_all( '~https?://(?:www\.)?kolodahearthstone\.(?:com|ru)/wp-content/uploads/[^\s"\'<>\]\)]+~i', $content, $m );

		return array_values( array_unique( $m[0] ) );
	}
}
