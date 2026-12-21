<?php
/**
 * Image delivery for listing pages processed by WP Rocket.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Coordinate the visible banner, deck previews and hidden views with Rocket LazyLoad. */
final class Manacost_Listing_Images {

	/** Register only on the public deck feed after the guest checks. */
	public static function register_deck_feed(): void {
		if ( ! is_page( 'hearthstone-top-decks' ) ) {
			return;
		}
		// Rocket registers its hints at 17 before template_redirect, then LazyLoad at 18.
		add_filter( 'rocket_buffer', array( __CLASS__, 'prioritize_deck_banner' ), 17 );
		// Skip Rocket's placeholder and noscript copy for each hidden card strip.
		add_filter(
			'rocket_lazyload_excluded_attributes',
			static function ( array $excluded ): array {
				$excluded[] = 'class="hs-alg-tile__art"';
				return $excluded;
			}
		);
	}

	/**
	 * Rocket remembers a deck screenshot per URL even after that deck rotates
	 * out of the feed. On pages with the full banner, previews start below
	 * the filters. Let Rocket handle the first one like the remaining cards.
	 *
	 * @param string $html Guest feed after Rocket's hints and before LazyLoad.
	 */
	public static function prioritize_deck_banner( string $html ): string {
		if ( ! str_contains( $html, 'hs-decks-head__art' ) ) {
			return $html;
		}
		$tags   = new WP_HTML_Tag_Processor( $html );
		$banner = false;
		while ( $tags->next_tag() ) {
			if ( 'LINK' === $tags->get_tag() && 'preload' === $tags->get_attribute( 'rel' )
				&& 'image' === $tags->get_attribute( 'as' ) && null !== $tags->get_attribute( 'data-rocket-preload' ) ) {
				$href = $tags->get_attribute( 'href' );
				if ( is_string( $href ) && preg_match( '~/uploads/\d{4}/\d{2}/deck-[a-f0-9]+\.jpg(?:\.webp)?$~', $href ) ) {
					$tags->set_attribute( 'media', 'not all' );
				}
			}
			if ( 'IMG' !== $tags->get_tag() ) {
				continue;
			}
			if ( $tags->has_class( 'hs-decks-head__art' ) ) {
				$banner = true;
			}
			if ( $tags->has_class( 'deck-img-clickable' ) ) {
				if ( 'high' === $tags->get_attribute( 'fetchpriority' ) ) {
					$tags->remove_attribute( 'fetchpriority' );
					$tags->set_attribute( 'loading', 'lazy' );
				}
				break;
			}
		}
		return $banner ? $tags->get_updated_html() : $html;
	}

	/**
	 * WP Rocket strips native lazy loading from excluded thumbnails and moves
	 * deck sizes to JS. Without native lazy loading, "auto" can mean 100vw.
	 * Deck list portraits are hidden until the reader picks the list view;
	 * without loading="lazy" phones download hundreds of them for nothing.
	 *
	 * @param string $html      Public page after Rocket LazyLoad.
	 * @param bool   $deck_feed Restore native loading on excluded card strips.
	 */
	public static function restore_image_sizes( string $html, bool $deck_feed = false ): string {
		if ( ! $deck_feed && ! str_contains( $html, 'hs-cat-row__img' ) && ! str_contains( $html, 'manacost-native-thumbnail ' ) && ! str_contains( $html, 'deck-img-clickable' ) && ! str_contains( $html, 'deck-list-card-img' ) ) {
			return $html;
		}

		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			if ( null !== $tags->get_attribute( 'loading' ) || 'high' === $tags->get_attribute( 'fetchpriority' ) ) {
				continue;
			}
			if ( $tags->has_class( 'deck-img-clickable' ) && null !== $tags->get_attribute( 'data-lazy-srcset' ) ) {
				$sizes = $tags->get_attribute( 'data-lazy-sizes' );
				if ( is_string( $sizes ) && str_starts_with( $sizes, 'auto, ' ) ) {
					$tags->set_attribute( 'data-lazy-sizes', substr( $sizes, 6 ) );
				}
			} elseif ( $deck_feed && null === $tags->get_attribute( 'data-lazy-src' ) && ( $tags->has_class( 'hs-alg-tile__art' ) || $tags->has_class( 'deck-img-clickable' ) ) ) {
				$tags->set_attribute( 'loading', 'lazy' );
			} elseif ( '1' === $tags->get_attribute( 'data-no-lazy' ) && ( $tags->has_class( 'hs-cat-row__img' ) || $tags->has_class( 'manacost-native-thumbnail' ) || $tags->has_class( 'deck-list-card-img' ) ) ) {
				$tags->set_attribute( 'loading', 'lazy' );
			}
		}

		return $tags->get_updated_html();
	}
}
