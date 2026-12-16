<?php
/**
 * Battlegrounds games: feed filters by hero, minion type and rating.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Filters are plain links (?hero=…&type=…&rating=…), so they work without JavaScript and
 * every state has a URL. Values are accepted only from allowlists built from stored games.
 *
 * @phpstan-type Filter array{hero: string, type: string, rating: int}
 */
final class HS_BG_Games_Filters {

	/** Rating thresholds offered as «N+». */
	public const RATINGS = array( 5000, 6000, 7000, 8000 );

	/**
	 * Validated filter values of a request.
	 *
	 * @param array<mixed>               $query Query arguments.
	 * @param list<array<string, mixed>> $games Stored games.
	 * @phpstan-return Filter
	 * @return array<string, mixed>
	 */
	public static function parse( array $query, array $games ): array {
		$hero   = is_string( $query['hero'] ?? null ) ? $query['hero'] : '';
		$type   = is_string( $query['type'] ?? null ) ? strtoupper( $query['type'] ) : '';
		$rating = is_string( $query['rating'] ?? null ) && ctype_digit( $query['rating'] ) ? (int) $query['rating'] : 0;
		// A hero can disappear from the rolling window while links to their selection or archived games remain.
		$known = isset( self::heroes( $games )[ $hero ] )
			|| isset( HS_BG_Games_Sync::hero_archive()[ $hero ] )
			|| ( 1 === preg_match( '/^[A-Za-z0-9_]+_HERO_[0-9]+$/D', $hero ) && HS_BG_Games_Replay::valid_id( $hero ) && '' !== HS_BG_Games_Catalog::name( $hero ) );
		return array(
			'hero'   => $known ? $hero : '',
			'type'   => isset( HS_BG_Games_Render::TRIBES[ $type ] ) ? $type : '',
			'rating' => in_array( $rating, self::RATINGS, true ) ? $rating : 0,
		);
	}

	/**
	 * Whether any filter is set.
	 *
	 * @param array<string, mixed> $filter Filter.
	 */
	public static function active( array $filter ): bool {
		return '' !== $filter['hero'] || '' !== $filter['type'] || $filter['rating'] > 0;
	}

	/**
	 * Games matching the filter, optionally ignoring one facet (for its option counts).
	 *
	 * @param list<array<string, mixed>> $games  Stored games.
	 * @param array<string, mixed>       $filter Filter.
	 * @param string                     $skip   hero|type|rating|''.
	 * @return list<array<string, mixed>>
	 */
	public static function apply( array $games, array $filter, string $skip = '' ): array {
		return array_values(
			array_filter(
				$games,
				static fn( array $game ): bool => ( 'hero' === $skip || '' === $filter['hero'] || self::hero_of( $game ) === $filter['hero'] )
					&& ( 'type' === $skip || '' === $filter['type'] || $game['tribe'] === $filter['type'] )
					&& ( 'rating' === $skip || 0 === $filter['rating'] || (int) $game['rating'] >= $filter['rating'] )
			)
		);
	}

	/**
	 * Feed URL of a filter and page.
	 *
	 * @param array<string, mixed> $filter Filter.
	 * @param int                  $page   Page.
	 */
	public static function url( array $filter, int $page = 1 ): string {
		$args = array_filter(
			array(
				'hero'   => $filter['hero'],
				'type'   => strtolower( (string) $filter['type'] ),
				'rating' => $filter['rating'] > 0 ? (string) $filter['rating'] : '',
			)
		);
		return array() === $args ? HS_BG_Games_Page::url( $page ) : add_query_arg( $args, HS_BG_Games_Page::url( $page ) );
	}

	/**
	 * Filter bar: hero portraits, minion type portraits and rating thresholds, each with its count.
	 *
	 * @param list<array<string, mixed>> $games  Stored games.
	 * @param array<string, mixed>       $filter Filter.
	 * @param int                        $found  Games matching the filter.
	 */
	public static function render( array $games, array $filter, int $found ): string {
		$heroes  = self::heroes( self::apply( $games, $filter, 'hero' ) );
		$types   = array_count_values( array_column( self::apply( $games, $filter, 'type' ), 'tribe' ) );
		$ratings = array_map( static fn( array $game ): int => (int) $game['rating'], self::apply( $games, $filter, 'rating' ) );

		$hero_options = array( self::option( 'Все герои', '', array( 'hero' => '' ) + $filter, '' === $filter['hero'], array_sum( $heroes ) ) );
		foreach ( $heroes as $hero => $count ) {
			$hero_options[] = self::option( HS_BG_Games_Render::hero_name( array( 'hero' => $hero ) ), $hero, array( 'hero' => $hero ) + $filter, $hero === $filter['hero'], $count );
		}
		$type_options = array( self::option( 'Все типы', '', array( 'type' => '' ) + $filter, '' === $filter['type'], array_sum( $types ) ) );
		foreach ( HS_BG_Games_Render::TRIBES as $type => list( $label, $portrait ) ) {
			if ( ( $types[ $type ] ?? 0 ) > 0 || $type === $filter['type'] ) {
				$type_options[] = self::option( $label, $portrait, array( 'type' => $type ) + $filter, $type === $filter['type'], $types[ $type ] ?? 0 );
			}
		}
		$rating_options = array( self::option( 'Любой', '', array( 'rating' => 0 ) + $filter, 0 === $filter['rating'], count( $ratings ) ) );
		foreach ( self::RATINGS as $threshold ) {
			$count = count( array_filter( $ratings, static fn( int $rating ): bool => $rating >= $threshold ) );
			if ( $count > 0 || $threshold === $filter['rating'] ) {
				$rating_options[] = self::option( number_format( $threshold, 0, ',', "\u{00A0}" ) . '+', 'crown', array( 'rating' => $threshold ) + $filter, $threshold === $filter['rating'], $count );
			}
		}

		$summary = '<p class="hs-bgg-filters__summary">' . esc_html( self::found( $found ) . ' из ' . count( $games ) );
		if ( self::active( $filter ) ) {
			$summary .= ' · <a href="' . esc_url( HS_BG_Games_Page::url() ) . '">Сбросить фильтры</a>';
		}
		$summary  .= '</p>';
		$type_name = HS_BG_Games_Render::TRIBES[ $filter['type'] ][0] ?? 'Все типы';
		$hero      = '' === $filter['hero'] ? array( 'Все герои', '', array_sum( $heroes ) ) : array( HS_BG_Games_Render::hero_name( array( 'hero' => $filter['hero'] ) ), $filter['hero'], $heroes[ $filter['hero'] ] ?? 0 );
		return '<nav class="hs-bgg-filters" aria-label="Фильтры партий" data-found="' . $found . '">'
			. self::dropdown( $hero, $hero_options )
			. '<details class="hs-bgg-types"><summary>Тип существ · ' . esc_html( $type_name ) . '</summary>'
			. self::group( 'type', 'Тип существ', $type_options, '' ) . '</details>'
			. self::group( 'rating', 'Рейтинг', $rating_options, 'hs-bgg-rating' )
			. $summary . '</nav>';
	}

	/**
	 * Hero choice as a dropdown: the current hero, then every hero with a portrait and a count.
	 *
	 * @param array{0: string, 1: string, 2: int} $current Name, portrait card and count of the selection.
	 * @param array<int, string>                  $options Option markup.
	 */
	private static function dropdown( array $current, array $options ): string {
		$icon = '' !== $current[1] ? '<span class="hs-bgg-crop hs-bgg-opt__art"><img src="' . esc_url( HS_BG_Games_Render::art( $current[1] ) ) . '" alt="" width="256" height="256" decoding="async"></span>' : '';
		return '<div class="hs-bgg-filter hs-bgg-filter--hero">'
			. '<span class="hs-bgg-filter__label" id="hs-bgg-filter-hero">Герой</span>'
			. '<details class="hs-bgg-drop"><summary class="hs-bgg-drop__toggle" aria-describedby="hs-bgg-filter-hero">' . $icon
			. '<span class="hs-bgg-drop__name">' . esc_html( $current[0] ) . '</span><span class="hs-bgg-opt__count">' . $current[2] . '</span>'
			. '<span class="hs-bgg-drop__chevron" aria-hidden="true"></span></summary>'
			. '<ul class="hs-bgg-drop__list" aria-labelledby="hs-bgg-filter-hero">' . implode( '', $options ) . '</ul></details></div>';
	}

	/**
	 * One labelled group of options.
	 *
	 * @param string             $key      Facet key.
	 * @param string             $label    Visible label.
	 * @param array<int, string> $options  Option markup.
	 * @param string             $modifier Extra class.
	 */
	private static function group( string $key, string $label, array $options, string $modifier ): string {
		return '<div class="hs-bgg-filter' . ( '' !== $modifier ? ' ' . esc_attr( $modifier ) : '' ) . '">'
			. '<span class="hs-bgg-filter__label" id="hs-bgg-filter-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</span>'
			. '<ul class="hs-bgg-filter__options" aria-labelledby="hs-bgg-filter-' . esc_attr( $key ) . '">' . implode( '', $options ) . '</ul></div>';
	}

	/**
	 * One option link: portrait or crown, name and count.
	 *
	 * @param string               $label    Name.
	 * @param string               $portrait Card id of the portrait, «crown» or ''.
	 * @param array<string, mixed> $target   Filter after a click.
	 * @param bool                 $current  Whether selected.
	 * @param int                  $count    Games with this option.
	 */
	private static function option( string $label, string $portrait, array $target, bool $current, int $count ): string {
		$icon = '';
		if ( 'crown' === $portrait ) {
			$icon = '<span class="hs-bgg-opt__crown" aria-hidden="true"></span>';
		} elseif ( '' !== $portrait ) {
			$icon = '<span class="hs-bgg-crop hs-bgg-opt__art"><img src="' . esc_url( HS_BG_Games_Render::art( $portrait ) ) . '" alt="" width="256" height="256" loading="lazy" decoding="async"></span>';
		}
		return '<li><a class="hs-bgg-opt' . ( $current ? ' is-current' : '' ) . '" href="' . esc_url( self::url( $target ) ) . '"' . ( $current ? ' aria-current="true"' : '' ) . '>'
			. $icon . '<span class="hs-bgg-opt__name">' . esc_html( $label ) . '</span><span class="hs-bgg-opt__count">' . $count . '</span></a></li>';
	}

	/**
	 * Base heroes of the games with their counts, most played first.
	 *
	 * @param list<array<string, mixed>> $games Games.
	 * @return array<string, int>
	 */
	public static function heroes( array $games ): array {
		$counts = array();
		foreach ( $games as $game ) {
			$hero = self::hero_of( $game );
			if ( HS_BG_Games_Replay::valid_id( $hero ) ) {
				$counts[ $hero ] = ( $counts[ $hero ] ?? 0 ) + 1;
			}
		}
		arsort( $counts );
		return $counts;
	}

	/**
	 * Hero of a game without its skin.
	 *
	 * @param array<string, mixed> $game Stored game.
	 */
	public static function hero_of( array $game ): string {
		return (string) preg_replace( '/_SKIN_[A-Za-z0-9]+$/D', '', (string) $game['hero'] );
	}

	/**
	 * «Найдено 7 партий».
	 *
	 * @param int $count Count.
	 */
	private static function found( int $count ): string {
		$last = $count % 10;
		$teen = $count % 100 >= 11 && $count % 100 <= 14;
		$word = 1 === $last && ! $teen ? 'партия' : ( $last >= 2 && $last <= 4 && ! $teen ? 'партии' : 'партий' );
		return 'Найдено ' . $count . ' ' . $word;
	}
}
