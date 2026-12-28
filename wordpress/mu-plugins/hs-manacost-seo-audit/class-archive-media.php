<?php
/**
 * Keep broken legacy thumbnails out of the browser's image selection.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Adjust only the rendered article, never stored HTML or attachment metadata. */
final class HS_Manacost_Archive_Media {
	/** Article with class galleries from the original adventure. */
	public const KARAZHAN_POST_ID = 39357;

	/** Match site uploads only, retaining the current host and relative URL form. */
	private const UPLOAD = '~^((?:https?://(?:hs-manacost\.(?:ru|com)|test\.hs-manacost\.ru))?/wp-content/uploads/)(201[5-9]/[0-9]{2}/[^/?#\s]+)$~D';

	/** Missing decorations, indexed by exact upload and attachment. Remove on restoration. */
	private const DECORATIONS = array(
		'2015/08/nav-swirl-small.png'        => array( 15367, '198x6|300x9|696x20' ),
		'2015/08/card-background-top.png'    => array( 15418, '198x9|300x14|696x31|1068x48' ),
		'2015/08/card-background-bottom.png' => array( 15445, '198x9|300x14|696x31|1068x48' ),
		'2016/07/karazhan1.jpg'              => array( 38494, '198x70|300x107|696x247' ),
	);

	/** Match the original slide IDs, so a reordered section or a new editorial gallery is safe. */
	private const KARAZHAN = array(
		'39403,39375,39395' => 'WARLOCK',
		'39391,39386,39384' => 'MAGE',
		'39399,39392,39378' => 'DRUID',
		'39393,39402,39394' => 'PALADIN',
		'39397,39389,39383' => 'WARRIOR',
		'39404,39373,39370' => 'SHAMAN',
		'39407,39369,39366' => 'ROGUE',
		'39396,39377,39380' => 'PRIEST',
		'39405,39368,39398' => 'HUNTER',
		'39406,39401,39400,39390,39381,39382,39385,39387,39388,39379,39376,39374,39372,39363,39364,39365,39367,39371' => 'NEUTRAL',
	);

	/**
	 * The old slides referenced lost uploads. Use the same local snapshot and
	 * lightbox as the card library, without importing media or editing the post.
	 *
	 * @param mixed                     $previous Earlier shortcode filter result.
	 * @param string                    $tag      Shortcode name.
	 * @param array<int|string, string> $attrs    Named and positional shortcode attributes.
	 * @return mixed
	 */
	public static function karazhan_gallery( $previous, string $tag, array $attrs ) {
		if ( false !== $previous || 'gallery' !== $tag || 'slide' !== ( $attrs['td_select_gallery_slide'] ?? '' )
			|| self::KARAZHAN_POST_ID !== get_the_ID() || self::KARAZHAN_POST_ID !== get_queried_object_id() || ! in_the_loop() || ! is_main_query()
			|| doing_filter( 'get_the_excerpt' ) || null === HS_Manacost_SEO_Archives::article() ) {
			return $previous;
		}
		$ids = $attrs['ids'] ?? '';
		if ( ! isset( self::KARAZHAN[ $ids ] ) ) {
			return $previous;
		}
		$class = self::KARAZHAN[ $ids ];
		$cards = array_filter(
			HS_Card_Library_Snapshot::class_cards( $class, false ),
			static fn( array $row ): bool => 'KARA' === $row['set'] && $class === $row['class']
		);
		if ( count( $cards ) !== ( 'NEUTRAL' === $class ? 18 : 3 ) ) {
			return '<a href="' . esc_url( home_url( '/library/wild/?set=kara' ) ) . '">Карты Вечеринки в Каражане в библиотеке</a>';
		}
		$html = '<div class="hscl-gallery hs-kara">';
		foreach ( $cards as $card ) {
			// These two IDs also exist in Battlegrounds. Its star-tier renders are not the original mana cards.
			$shared = in_array( $card['id'], array( 'KAR_702', 'KAR_095' ), true );
			$full   = $shared ? $card['img'] : HS_Card_Library_Art::full( $card );
			$art    = $shared ? array( $full, '' ) : HS_Card_Library_Art::card( $card );
			$image  = HS_Card_Library_Render::image( $card['img'], $card['name'], 256, 388, false, '', $art );
			$html  .= '<a href="' . esc_url( $full ) . '" data-hs-lightbox>' . $image
				. '<span>' . esc_html( $card['name'] ) . '</span></a>';
		}
		return $html . '</div>';
	}

	/** A single article, with the original class navigation and a separate lightbox group per class. */
	public static function karazhan_style(): void {
		?>
		<style>
		.hs-kara-index{container-type:inline-size;display:grid;grid-template-columns:repeat(10,minmax(0,1fr));gap:4px;margin-block:12px}
		.hs-kara-index>a{display:flex;flex-direction:column;align-items:center;justify-content:center;grid-column:span 5;gap:4px;min-height:44px;padding-block:6px;color:#213854;font:600 14px/1.35 Roboto,sans-serif;text-align:center;overflow-wrap:anywhere}
		.hs-kara-index>a>img{width:36px;height:36px;object-fit:contain;margin:0}
		.hs-kara-index>a:focus-visible{outline:2px solid currentColor}
		.hs-kara-class,.hs-kara-index{scroll-margin-top:96px}
		.hs-kara-class{text-align:center;overflow-wrap:anywhere}
		@container (min-width:560px){.hs-kara-index>a{grid-column:span 2}}
		.hs-kara{display:flex;flex-wrap:wrap;justify-content:center;gap:8px;margin-block:12px}
		.hs-kara>a{flex:0 0 calc((100% - 16px)/3);min-width:0;max-width:256px}
		.hs-kara>a:focus-visible{outline:3px solid currentColor;outline-offset:2px}
		.hs-kara>a>img{display:block;width:100%;height:auto;aspect-ratio:256/388;object-fit:contain;margin:0}
		/* Keep one accessible link name and the card ratio even after Lost Images hides a 404. */
		.hs-kara>a>span,.hs-kara>a>img.is-broken{display:none}
		.hs-kara>a>img:is(.is-broken,.hs-lost)~span{display:grid;place-items:center;box-sizing:border-box;aspect-ratio:256/388;padding:8px;color:#213854;background:#f4ead8;border-radius:8px;font:600 16px/1.35 Roboto,sans-serif;text-align:center;overflow-wrap:anywhere}
		@media(max-width:600px){.hs-kara>a{flex-basis:calc((100% - 8px)/2)}}
		</style>
		<?php
	}

	/**
	 * The old index consisted of two picture-only tables. Lost icons hide links
	 * and even their targets when the whole paragraph disappears. Bind the
	 * original fragment IDs to the matching class titles instead.
	 *
	 * @param string $html Published article.
	 */
	private static function karazhan_index( string $html ): string {
		$image = '<img\b[^>]*>(?:<noscript><img\b[^>]*></noscript>)?';
		$cell  = '<td><a href="#\d+" rel="nofollow">' . $image . '</a></td>\s*';
		$table = '<div class="hs-table-scroll"><table>\s*<tbody>\s*<tr>\s*(?:' . $cell . '){5}</tr>\s*</tbody>\s*</table></div>';
		if ( ! preg_match( '~' . $table . '\s*' . $table . '~', $html, $tables )
			|| 10 !== preg_match_all( '~<h5\b[^>]*>.*?</h5>~s', $html, $headings ) ) {
			return $html;
		}

		$top     = str_contains( $html, 'id="100"' ) ? '' : ' id="100"';
		$nav     = '<nav class="hs-kara-index"' . $top . ' aria-label="Карты по классам">';
		$replace = array();
		foreach ( array_values( self::KARAZHAN ) as $index => $class ) {
			$id      = $index + 1;
			$anchor  = '<a id="' . $id . '"></a>';
			$heading = $headings[0][ $index ];
			$label   = 'NEUTRAL' === $class ? 'Нейтральные' : HS_Card_Library_Render_List::class_name( $class );
			if ( ! str_contains( $html, $anchor ) || ! str_contains( $tables[0], 'href="#' . $id . '"' )
				|| mb_strtoupper( $label ) !== trim( wp_strip_all_tags( $heading ) ) ) {
				return $html;
			}
			$crest = HS_Card_Library_Render_List::crest_url( HS_Card_Library_Data::class_slug( $class ) );
			$icon  = '' === $crest ? '' : '<img src="' . esc_url( $crest ) . '" width="36" height="36" alt="">';
			$nav  .= '<a href="#' . $id . '">' . $icon . esc_html( $label ) . '</a>';

			$replace[ $anchor ]  = '';
			$replace[ $heading ] = '<h2 class="hs-kara-class" id="' . $id . '" tabindex="-1">' . esc_html( $label ) . '</h2>';
		}
		$replace[ $tables[0] ] = $nav . '</nav>';
		$html                  = strtr( $html, $replace );

		// The old badges sat in their own paragraphs, sometimes linked back to themselves.
		$badge = '<img\b[^>]*\bwp-image-(?:10611|10613|10614|10615|10782|10783|10784|10785|15367|15374)\b[^>]*>(?:<noscript><img\b[^>]*></noscript>)?';
		$intro = '~<p>(?:' . $badge . '|<a href="#\d+">|</a>|\s)+</p>\s*(?=<h2 class="hs-kara-class")~';
		return preg_replace( $intro, '', $html ) ?? $html;
	}

	/**
	 * Retain links into the article while restoring the missing return anchor and the reviews link.
	 *
	 * @param string $html Published article.
	 */
	public static function karazhan_links( string $html ): string {
		if ( ! str_contains( $html, 'hs-kara' ) ) {
			return $html;
		}
		$html = self::karazhan_index( $html );
		$html = str_replace( '/category/adventure/karazan/', '/tag/vecherinka-v-karazhane/', $html );
		if ( 2 === substr_count( $html, '<a id="10"></a>' ) ) {
			$html = substr_replace( $html, '', (int) strrpos( $html, '<a id="10"></a>' ), strlen( '<a id="10"></a>' ) );
		}
		return str_contains( $html, 'href="#100"' ) && ! str_contains( $html, 'id="100"' ) ? '<span id="100"></span>' . $html : $html;
	}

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
		$missing = $files[ $id ] ?? array();
		$links   = array();
		// During deployment the previous root loader can still include this file.
		if ( class_exists( HS_Manacost_Archive_Cards::class ) ) {
			$missing += HS_Manacost_Archive_Cards::MISSING[ $id ] ?? array();
			$links    = HS_Manacost_Archive_Cards::LINKS[ $id ] ?? array();
		}
		// Many guides reuse the same back-to-top button (attachment 32996).
		if ( str_contains( $html, '/2016/04/UP-1' ) ) {
			$missing['2016/04/UP-1.png']        = '2016/04/UP-1-198x66.png';
			$missing['2016/04/UP-1-300x99.png'] = '2016/04/UP-1-198x66.png';
		}
		foreach ( array_keys( self::DECORATIONS ) as $path ) {
			if ( str_contains( $html, $path ) ) {
				return self::repair_files( $html, $missing, $links );
			}
		}
		return $missing || $links ? self::repair_files( $html, $missing, $links ) : $html;
	}

	/**
	 * Only suppress a known original when every responsive choice is also gone.
	 * Keep the node for the same caption and empty-wrapper handling as a live 404.
	 *
	 * @param WP_HTML_Tag_Processor $tags Active image before Rocket LazyLoad.
	 */
	private static function hide_lost_decoration( WP_HTML_Tag_Processor $tags ): void {
		$source = $tags->get_attribute( 'src' );
		if ( ! is_string( $source ) || ! preg_match( self::UPLOAD, $source, $parts ) || ! isset( self::DECORATIONS[ $parts[2] ] )
			|| null !== $tags->get_attribute( 'data-lazy-src' ) || null !== $tags->get_attribute( 'data-src' )
			|| null !== $tags->get_attribute( 'data-lazy-srcset' ) || null !== $tags->get_attribute( 'data-srcset' ) ) {
			return;
		}
		list( $id, $sizes ) = self::DECORATIONS[ $parts[2] ];
		if ( ! $tags->has_class( 'wp-image-' . $id ) ) {
			return;
		}
		$pattern = '~^' . preg_quote( substr( $source, 0, -4 ), '~' ) . '(?:-(?:' . $sizes . '))?' . preg_quote( substr( $source, -4 ), '~' ) . '\s+\d+w$~D';
		foreach ( explode( ',', (string) $tags->get_attribute( 'srcset' ) ) as $candidate ) {
			if ( '' !== $candidate && ! preg_match( $pattern, trim( $candidate ) ) ) {
				return;
			}
		}
		$tags->remove_attribute( 'src' );
		$tags->remove_attribute( 'srcset' );
		$tags->remove_attribute( 'sizes' );
		$tags->add_class( 'hs-lost' );
	}

	/**
	 * Process both lists in a single pass so responsive and lazy images agree.
	 *
	 * @param string                     $html    Filtered post content.
	 * @param array<string,string|false> $missing Paths relative to uploads.
	 * @param array<string,int>          $links   Linked proxy images and their attachment IDs.
	 */
	private static function repair_files( string $html, array $missing, array $links ): string {
		$tags    = new WP_HTML_Tag_Processor( $html );
		$linked  = array();
		$picture = false;
		while ( $tags->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $tags->get_tag();
			if ( 'PICTURE' === $tag ) {
				$picture = ! $tags->is_tag_closer();
				continue;
			}
			if ( $tags->is_tag_closer() ) {
				continue;
			}
			if ( 'IMG' === $tag ) {
				if ( ! $picture ) {
					self::hide_lost_decoration( $tags );
				}
				$sizes = $missing + $linked;
				self::filter_sizes( $tags, $sizes, '' );
				self::filter_sizes( $tags, $sizes, 'data-lazy-' );
				$linked     = array();
				$attributes = array( 'src', 'data-lazy-src', 'data-src' );
			} elseif ( 'A' === $tag ) {
				if ( $links ) {
					$linked = HS_Manacost_Archive_Cards::repair_link( $tags, $links );
				}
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
