<?php
/**
 * Keep broken legacy thumbnails out of the browser's image selection.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Adjust only the rendered article, never stored HTML or attachment metadata. */
final class HS_Manacost_Archive_Media {
	/** Match site uploads only, retaining the current host and relative URL form. */
	private const UPLOAD = '~^((?:https?://(?:hs-manacost\.(?:ru|com)|test\.hs-manacost\.ru))?/wp-content/uploads/)(201[5-9]/[0-9]{2}/[^/?#\s]+)$~D';

	/**
	 * Run after WordPress has generated responsive images.
	 *
	 * @param string $html Filtered post content.
	 */
	public static function content( string $html ): string {
		if ( ! in_the_loop() || ! is_main_query() || doing_filter( 'get_the_excerpt' )
			|| get_the_ID() !== get_queried_object_id() || null === HS_Manacost_SEO_Archives::article() ) {
			return $html;
		}

		return self::repair( $html, get_queried_object_id() );
	}

	/**
	 * Apply the exact, article-specific exceptions. Keep unaffected variants.
	 *
	 * @param string $html Filtered post content.
	 * @param int    $id   Article ID.
	 */
	public static function repair( string $html, int $id ): string {
		static $files = null;
		if ( null === $files ) {
			$files = require __DIR__ . '/archive-files.php';
		}
		if ( ! isset( $files[ $id ] ) ) {
			return $html;
		}

		$missing = $files[ $id ];
		$tags    = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag() ) {
			$tag = $tags->get_tag();
			if ( 'IMG' === $tag ) {
				self::filter_sizes( $tags, $missing, '' );
				self::filter_sizes( $tags, $missing, 'data-lazy-' );
				$attributes = array( 'src', 'data-lazy-src', 'data-src' );
			} elseif ( 'A' === $tag ) {
				$attributes = array( 'href' );
			} else {
				continue;
			}
			foreach ( $attributes as $attribute ) {
				$url = $tags->get_attribute( $attribute );
				if ( is_string( $url ) && preg_match( self::UPLOAD, $url, $parts ) ) {
					$target = $missing[ rawurldecode( $parts[2] ) ] ?? '';
					if ( false === $target && 'href' === $attribute ) {
						$tags->remove_attribute( $attribute );
					} elseif ( is_string( $target ) && '' !== $target ) {
						$tags->set_attribute( $attribute, $parts[1] . $target );
					}
				}
			}
		}
		return $tags->get_updated_html();
	}

	/**
	 * WordPress writes comma-separated width descriptors. Leave custom lists
	 * untouched when their syntax is ambiguous (e.g. data URLs with commas).
	 *
	 * @param WP_HTML_Tag_Processor      $tags    Current image.
	 * @param array<string,string|false> $missing Paths relative to uploads.
	 * @param string                     $prefix  Native or lazy attribute prefix.
	 */
	private static function filter_sizes( WP_HTML_Tag_Processor $tags, array $missing, string $prefix ): void {
		$name  = $prefix . 'srcset';
		$value = $tags->get_attribute( $name );
		if ( ! is_string( $value ) ) {
			return;
		}

		$items = explode( ',', $value );
		$keep  = array();
		foreach ( $items as $item ) {
			if ( ! preg_match( '/^(\S+)\s+\d+w$/D', trim( $item ), $entry ) ) {
				return;
			}
			if ( ! preg_match( self::UPLOAD, $entry[1], $parts ) || ! isset( $missing[ rawurldecode( $parts[2] ) ] ) ) {
				$keep[] = trim( $item );
			}
		}
		if ( count( $keep ) === count( $items ) ) {
			return;
		}
		if ( $keep ) {
			$tags->set_attribute( $name, implode( ', ', $keep ) );
		} else {
			$tags->remove_attribute( $name );
			$tags->remove_attribute( $prefix . 'sizes' );
		}
	}
}
