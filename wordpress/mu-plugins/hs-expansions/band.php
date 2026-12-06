<?php
/**
 * Hearthstone expansions: wide header art of the pages and of the site tags of every set,
 * mini-set and Battlegrounds season.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * The band files are band/<key>-700.webp and, when the source was large enough, band/<key>-1400.webp,
 * cut to 3:1. Most come from the header of Blizzard's announcement of the set or season; the older
 * sets whose headers carry English logos or «Now Live» text use their card art instead, which is
 * smaller (no -1400 file). The category pages take a tag's art through hs_category_archive_term_art.
 */
final class HS_Expansions_Band {

	/** Layout width of the header art on category, tag and the gallery pages. */
	public const SIZES = '(max-width: 640px) 100vw, 820px';

	/** Band key => small width, small height, large width, large height (0 when there is no large file). */
	public const BANDS = array(
		'across-the-timeways'                => array( 700, 233, 1400, 467 ),
		'ashes-of-outland'                   => array( 527, 175, 0, 0 ),
		'blackrock-mountain'                 => array( 525, 175, 0, 0 ),
		'cataclysm'                          => array( 700, 233, 1400, 467 ),
		'caverns-of-time'                    => array( 700, 233, 1400, 467 ),
		'descent-of-dragons'                 => array( 527, 175, 0, 0 ),
		'escape-from-violet-hold'            => array( 700, 233, 1400, 467 ),
		'festival-of-legends'                => array( 700, 233, 1400, 467 ),
		'forged-in-the-barrens'              => array( 527, 175, 0, 0 ),
		'fractured-in-alterac-valley'        => array( 700, 233, 1400, 467 ),
		'galakronds-awakening'               => array( 700, 233, 1400, 467 ),
		'goblins-vs-gnomes'                  => array( 525, 175, 0, 0 ),
		'into-the-emerald-dream'             => array( 700, 233, 1400, 467 ),
		'journey-to-ungoro'                  => array( 525, 175, 0, 0 ),
		'knights-of-the-frozen-throne'       => array( 523, 174, 0, 0 ),
		'kobolds-and-catacombs'              => array( 523, 174, 0, 0 ),
		'league-of-explorers'                => array( 525, 175, 0, 0 ),
		'madness-at-the-darkmoon-faire'      => array( 527, 175, 0, 0 ),
		'march-of-the-lich-king'             => array( 700, 233, 1400, 467 ),
		'mean-streets-of-gadgetzan'          => array( 525, 175, 0, 0 ),
		'mini-across-the-timeways'           => array( 700, 233, 1400, 467 ),
		'mini-cataclysm'                     => array( 700, 233, 1400, 467 ),
		'mini-escape-from-violet-hold'       => array( 700, 233, 1400, 467 ),
		'mini-festival-of-legends'           => array( 700, 233, 1400, 467 ),
		'mini-forged-in-the-barrens'         => array( 700, 233, 1400, 467 ),
		'mini-fractured-in-alterac-valley'   => array( 700, 233, 1400, 467 ),
		'mini-into-the-emerald-dream'        => array( 700, 233, 1400, 467 ),
		'mini-madness-at-the-darkmoon-faire' => array( 700, 233, 1400, 467 ),
		'mini-march-of-the-lich-king'        => array( 700, 233, 1400, 467 ),
		'mini-murder-at-castle-nathria'      => array( 700, 233, 1400, 467 ),
		'mini-perils-in-paradise'            => array( 700, 233, 1400, 467 ),
		'mini-showdown-in-the-badlands'      => array( 700, 233, 1400, 467 ),
		'mini-the-great-dark-beyond'         => array( 700, 233, 1400, 467 ),
		'mini-the-lost-city-of-ungoro'       => array( 700, 233, 1400, 467 ),
		'mini-titans'                        => array( 700, 233, 1400, 467 ),
		'mini-united-in-stormwind'           => array( 700, 233, 1400, 467 ),
		'mini-voyage-to-the-sunken-city'     => array( 700, 233, 1400, 467 ),
		'mini-whizbangs-workshop'            => array( 700, 233, 1400, 467 ),
		'murder-at-castle-nathria'           => array( 700, 233, 1400, 467 ),
		'naxxramas'                          => array( 525, 175, 0, 0 ),
		'one-night-in-karazhan'              => array( 525, 175, 0, 0 ),
		'perils-in-paradise'                 => array( 700, 233, 1400, 467 ),
		'rastakhans-rumble'                  => array( 523, 174, 0, 0 ),
		'reign-of-the-black-empire'          => array( 700, 233, 1400, 467 ),
		'rise-of-shadows'                    => array( 523, 174, 0, 0 ),
		'saviors-of-uldum'                   => array( 523, 174, 0, 0 ),
		'scholomance-academy'                => array( 527, 175, 0, 0 ),
		'season-0'                           => array( 700, 233, 1400, 467 ),
		'season-1'                           => array( 700, 233, 1400, 467 ),
		'season-10'                          => array( 700, 233, 1400, 467 ),
		'season-11'                          => array( 700, 233, 1400, 467 ),
		'season-12'                          => array( 700, 233, 1400, 467 ),
		'season-13'                          => array( 700, 233, 1400, 467 ),
		'season-14'                          => array( 700, 233, 1400, 467 ),
		'season-15'                          => array( 700, 233, 1400, 467 ),
		'season-2'                           => array( 700, 233, 1400, 467 ),
		'season-3'                           => array( 700, 233, 1400, 467 ),
		'season-4'                           => array( 700, 233, 1400, 467 ),
		'season-5'                           => array( 700, 233, 1400, 467 ),
		'season-6'                           => array( 700, 233, 1400, 467 ),
		'season-7'                           => array( 700, 233, 1400, 467 ),
		'season-8'                           => array( 700, 233, 1400, 467 ),
		'season-9'                           => array( 700, 233, 1400, 467 ),
		'showdown-in-the-badlands'           => array( 700, 233, 1400, 467 ),
		'the-boomsday-project'               => array( 523, 174, 0, 0 ),
		'the-grand-tournament'               => array( 525, 175, 0, 0 ),
		'the-great-dark-beyond'              => array( 700, 233, 1400, 467 ),
		'the-lost-city-of-ungoro'            => array( 700, 233, 1400, 467 ),
		'the-witchwood'                      => array( 523, 174, 0, 0 ),
		'titans'                             => array( 700, 233, 1400, 467 ),
		'united-in-stormwind'                => array( 527, 175, 0, 0 ),
		'voyage-to-the-sunken-city'          => array( 700, 233, 1400, 467 ),
		'whispers-of-the-old-gods'           => array( 525, 175, 0, 0 ),
		'whizbangs-workshop'                 => array( 700, 233, 1400, 467 ),
	);

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'hs_category_archive_term_art', array( self::class, 'term_art' ), 10, 2 );
		// WP Rocket stores a page's main image per URL and preloads it from its buffer (priority 17);
		// on these tag pages the stored image is the old rubric art, so its preloads go right after.
		add_filter( 'rocket_buffer', array( self::class, 'drop_rocket_preloads' ), 18 );
		add_filter( 'rocket_performance_hints_buffer', array( self::class, 'drop_rocket_preloads' ), 18 );
	}

	/**
	 * A tag page of a set, mini-set or season without WP Rocket's stored image preloads (its own
	 * header art carries fetchpriority="high"; font and style preloads stay).
	 *
	 * @param mixed $html Page markup in WP Rocket's buffer.
	 * @return mixed
	 */
	public static function drop_rocket_preloads( $html ) {
		if ( ! is_string( $html ) || ! self::own_tag_page() ) {
			return $html;
		}
		return preg_replace( '/<link(?=[^>]*\bdata-rocket-preload\b)(?=[^>]*\bas=["\']image["\'])[^>]*>\s*/i', '', $html ) ?? $html;
	}

	/** Whether the main query is the tag page of a set, mini-set or season. */
	private static function own_tag_page(): bool {
		if ( ! function_exists( 'is_tag' ) || ! is_tag() ) {
			return false;
		}
		$term = get_queried_object();
		return $term instanceof WP_Term && isset( self::tag_keys()[ $term->slug ] );
	}

	/**
	 * Own header art of a tag of a set, a mini-set or a season; anything else unchanged.
	 *
	 * @param mixed $art  Art given so far (null by default).
	 * @param mixed $term Rubric or tag.
	 * @return mixed
	 */
	public static function term_art( $art, $term ) {
		if ( ! $term instanceof WP_Term || 'post_tag' !== $term->taxonomy ) {
			return $art;
		}
		$key = self::tag_keys()[ $term->slug ] ?? '';
		return '' === $key ? $art : ( self::image( $key ) ?? $art );
	}

	/**
	 * Band key by tag slug: a set's tag shows the set's art, a mini-set's tag the mini-set's, a
	 * season's tag the season's.
	 *
	 * @return array<string, string>
	 */
	public static function tag_keys(): array {
		$keys = array();
		foreach ( HS_Expansions_Data::sets() as $set ) {
			if ( '' !== $set['tag'] ) {
				$keys[ $set['tag'] ] = $set['slug'];
			}
			if ( null !== $set['extra'] ) {
				$keys[ $set['extra']['tag'] ] = 'mini-' . $set['slug'];
			}
		}
		foreach ( HS_Expansions_Seasons::sets() as $season ) {
			$keys[ $season['tag'] ] = $season['slug'];
		}
		return $keys;
	}

	/**
	 * Header image of a band key in the shape the category pages use, or null when it is unknown.
	 *
	 * @param string $key Band key.
	 * @return array{src: string, srcset: string, sizes: string, width: int, height: int, focus: int}|null
	 */
	public static function image( string $key ): ?array {
		if ( ! isset( self::BANDS[ $key ] ) ) {
			return null;
		}
		list( $small_w, $small_h, $large_w, $large_h ) = self::BANDS[ $key ];
		$base   = plugin_dir_url( __FILE__ ) . 'band/' . $key;
		$srcset = $base . '-700.webp ' . $small_w . 'w';
		if ( $large_w > 0 ) {
			$srcset .= ', ' . $base . '-1400.webp ' . $large_w . 'w';
		}
		return array(
			'src'    => $base . '-700.webp',
			'srcset' => $srcset,
			'sizes'  => self::SIZES,
			'width'  => $large_w > 0 ? $large_w : $small_w,
			'height' => $large_w > 0 ? $large_h : $small_h,
			'focus'  => 50,
		);
	}
}
