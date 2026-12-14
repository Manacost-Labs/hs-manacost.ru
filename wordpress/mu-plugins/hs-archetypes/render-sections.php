<?php
/**
 * Archetypes: archetype page sections built from shared site components (deck feed rows, card portraits).
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Matchups, mulligan cards, builds and the related blocks of an archetype page. Deck rows, card portraits,
 * their tooltip and lightbox are the deck feed's own (filter hs_decks_embed); without the decks plugin the
 * sections fall back to plain lists.
 */
abstract class HS_Archetypes_Render_Sections extends HS_Archetypes_Render_Parts {

	/** Opponent archetypes shown before «Все матчапы». */
	protected const MATCHUPS_SHOWN = 12;

	/** Site decks of the archetype shown on its page. */
	protected const SITE_DECKS = 4;

	/** Other archetypes of the class shown on a page. */
	protected const SIBLINGS = 8;

	// --- Matchups -----------------------------------------------------------------------

	/**
	 * Matchups: a heat grid against classes and a table against archetypes.
	 *
	 * @param string                    $format   Public format value.
	 * @param array<string, mixed>      $item     Archetype.
	 * @param array<string, mixed>|null $analysis Stored analysis.
	 */
	protected static function matchups( string $format, array $item, ?array $analysis ): string {
		$classes = self::class_heat( array_values( array_filter( (array) ( $analysis['classes'] ?? array() ), 'is_array' ) ) );
		$table   = self::archetype_matchups( $format, $item );
		if ( '' === $classes && '' === $table ) {
			return '';
		}
		return '<section class="hs-arch-section" id="hs-arch-matchups" aria-labelledby="hs-arch-matchups-h"><h2 class="hs-arch-h2" id="hs-arch-matchups-h">Матчапы</h2>'
			. ( '' !== $classes ? '<h3 class="hs-arch-h3">Против классов</h3>' . self::sample_note( $analysis ) . $classes : '' )
			. $table . '</section>';
	}

	/**
	 * Heat grid of the class matchups: colour around 50 %, games de-emphasised, ordered in place.
	 *
	 * @param list<array<string, mixed>> $classes Class rows.
	 */
	private static function class_heat( array $classes ): string {
		if ( array() === $classes ) {
			return '';
		}
		usort( $classes, static fn( array $a, array $b ): int => $b['wr'] <=> $a['wr'] );
		$html = self::order_bar(
			'hs-arch-heat-list',
			array(
				'wr'    => 'Винрейт',
				'games' => 'Игры',
				'name'  => 'Класс',
			)
		)
			. '<ul class="hs-arch-heat" id="hs-arch-heat-list">';
		foreach ( $classes as $row ) {
			$name  = HS_Archetypes_Data::CLASSES[ $row['class'] ];
			$html .= '<li class="hs-arch-heat__cell ' . self::tone( $row['wr'] ) . '" style="--hs-heat:' . esc_attr( (string) self::heat( (float) $row['wr'] ) ) . '" data-wr="' . esc_attr( (string) $row['wr'] ) . '" data-games="' . (int) $row['games'] . '" data-name="' . esc_attr( $name ) . '">'
				. self::crest( (string) $row['class'], 32 )
				. '<span class="hs-arch-heat__name">' . esc_html( $name ) . '</span>'
				. '<span class="hs-arch-heat__wr">' . esc_html( self::pct( $row['wr'] ) ) . '</span>'
				. '<span class="hs-arch-heat__games">' . esc_html( self::number( (int) $row['games'] ) . ' ' . self::plural( (int) $row['games'], 'игра', 'игры', 'игр' ) ) . '</span></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Table of the matchups against archetypes (legend, current patch), opponents with a page only.
	 *
	 * @param string               $format Public format value.
	 * @param array<string, mixed> $item   Archetype.
	 */
	private static function archetype_matchups( string $format, array $item ): string {
		$matrix = HS_Archetypes_Assets::matchups( $format );
		$own    = null !== $matrix ? (array) ( $matrix['rows'][ (string) ( $item['en'] ?? '' ) ] ?? array() ) : array();
		$known  = array();
		foreach ( HS_Archetypes_Data::items( $format ) as $slug => $other ) {
			$known[ (string) $other['en'] ] = array( (string) $slug, $other );
		}
		$rows = array();
		foreach ( $own as $opponent => $wr ) {
			if ( isset( $known[ $opponent ] ) && $known[ $opponent ][0] !== $item['slug'] ) {
				$rows[] = array( $known[ $opponent ][0], $known[ $opponent ][1], (float) $wr, (float) ( $matrix['pop'][ $opponent ] ?? 0 ) );
			}
		}
		if ( count( $rows ) < 3 ) {
			return '';
		}
		usort( $rows, static fn( array $a, array $b ): int => $b[3] <=> $a[3] );
		$tally = array( 0, 0, 0 );
		foreach ( $rows as $row ) {
			++$tally[ $row[2] >= 52 ? 0 : ( $row[2] < 48 ? 2 : 1 ) ];
		}
		$html = '<h3 class="hs-arch-h3">Против архетипов</h3><p class="hs-arch-sample">Легенда · текущий патч</p>'
			. '<dl class="hs-arch-tally"><div><dt>Выгодных</dt><dd class="is-up">' . $tally[0] . '</dd></div><div><dt>Ровных</dt><dd>' . $tally[1] . '</dd></div><div><dt>Сложных</dt><dd class="is-down">' . $tally[2] . '</dd></div></dl>'
			. '<div class="hs-arch-scroll" tabindex="0" role="region" aria-label="Матчапы против архетипов"><table class="hs-arch-table hs-arch-table--versus" data-hs-arch-sortable data-hs-arch-folded><caption class="screen-reader-text">' . esc_html( 'Винрейт архетипа ' . $item['name'] . ' против других архетипов, Легенда, текущий патч' ) . '</caption><thead><tr>'
			. '<th scope="col" class="hs-arch-table__text"><button type="button" data-hs-arch-sort="text">Противник</button></th>'
			. '<th scope="col" class="hs-arch-table__num"><button type="button" data-hs-arch-sort="num">Винрейт</button></th>'
			. '<th scope="col" class="hs-arch-table__num" aria-sort="descending"><button type="button" data-hs-arch-sort="num">Встречается</button></th>'
			. '</tr></thead><tbody>';
		foreach ( $rows as $index => list( $slug, $other, $wr, $pop ) ) {
			$html .= '<tr' . ( $index >= self::MATCHUPS_SHOWN ? ' class="is-folded"' : '' ) . '><th scope="row" class="hs-arch-table__text" data-value="' . esc_attr( mb_strtolower( (string) $other['name'] ) ) . '"><a class="hs-arch-name" href="' . esc_url( HS_Archetypes_Page::detail_url( $format, $slug ) ) . '">'
				. self::thumb( $format, $slug, (string) $other['class'] ) . '<span>' . esc_html( (string) $other['name'] ) . '</span></a></th>'
				. '<td class="hs-arch-table__num" data-value="' . esc_attr( (string) $wr ) . '"><span class="hs-arch-rate ' . self::tone( $wr ) . '" style="--hs-heat:' . esc_attr( (string) self::heat( $wr ) ) . '">' . esc_html( self::pct( $wr ) ) . '</span></td>'
				. '<td class="hs-arch-table__num hs-arch-muted" data-value="' . esc_attr( (string) $pop ) . '">' . esc_html( self::pct( $pop ) ) . '</td></tr>';
		}
		$html .= '</tbody></table></div>';
		if ( count( $rows ) > self::MATCHUPS_SHOWN ) {
			$html .= '<p class="hs-arch-unfold"><button type="button" class="hs-arch-more" data-hs-arch-unfold aria-expanded="false">Все матчапы (' . count( $rows ) . ')</button></p>';
		}
		return $html;
	}

	/**
	 * Colour strength of a winrate: 0 at 50 %, 1 from 15 points away.
	 *
	 * @param float $wr Percent.
	 */
	protected static function heat( float $wr ): float {
		return round( min( 1.0, abs( $wr - 50 ) / 15 ), 2 );
	}

	/**
	 * Order buttons of a list, shown by the script.
	 *
	 * @param string                $target  Id of the list.
	 * @param array<string, string> $options Key => label; the first is the server order.
	 */
	private static function order_bar( string $target, array $options ): string {
		$html  = '<div class="hs-arch-order" role="group" aria-label="Порядок">';
		$first = true;
		foreach ( $options as $key => $label ) {
			$html .= '<button type="button" data-hs-arch-order="' . esc_attr( $key ) . '" aria-controls="' . esc_attr( $target ) . '" aria-pressed="' . ( $first ? 'true' : 'false' ) . '">' . esc_html( $label ) . '</button>';
			$first = false;
		}
		return $html . '</div>';
	}

	// --- Cards and decks -------------------------------------------------------------------

	/**
	 * Card portrait of the deck feed: art in a rarity ring, tooltip on hover, lightbox on tap.
	 *
	 * @param int $dbf Card dbf id.
	 */
	protected static function portrait( int $dbf ): string {
		$html = (string) apply_filters( 'hs_decks_embed', '', array( 'card' => $dbf ) );
		return '' !== $html ? '<span class="hs-arch-portrait">' . $html . '</span>' : '';
	}

	/**
	 * Builds as deck feed rows, switchable to the full card images.
	 *
	 * @param array<string, mixed>             $item  Archetype.
	 * @param array<int, array<string, mixed>> $stats Mulligan rows keyed by dbf.
	 */
	protected static function decks( array $item, array $stats ): string {
		if ( array() === $item['decks'] ) {
			return '';
		}
		$lists = array();
		foreach ( $item['decks'] as $index => $deck ) {
			$lists[ $index ] = HS_Archetypes_Data::deck_cards( $deck, $stats );
		}
		$html = '';
		foreach ( $item['decks'] as $index => $deck ) {
			$title = self::build_name( $index, $lists[ $index ], $lists[0] ?? null );
			$row   = (string) apply_filters(
				'hs_decks_embed',
				'',
				array(
					'rows' => array(
						array(
							'title'      => $title,
							'code'       => (string) $deck['code'],
							'class'      => (string) $item['class'],
							'class_name' => HS_Archetypes_Data::CLASSES[ $item['class'] ] ?? '',
							'games'      => (int) $deck['games'],
							'winrate'    => $deck['wr'],
							'permalink'  => ! empty( $deck['url'] ) ? home_url( (string) $deck['url'] ) : '',
						),
					),
				)
			);
			$html .= '<div class="deck-card hs-arch-build">' . self::build_images( $title, $deck, $lists[ $index ] ) . $row . '</div>';
		}
		return '<section class="hs-arch-section" id="hs-arch-decks" aria-labelledby="hs-arch-decks-h"><div class="hs-arch-section__head"><h2 class="hs-arch-h2" id="hs-arch-decks-h">Лучшие колоды</h2>'
			. '<div class="hs-arch-view-toggle" role="group" aria-label="Вид колод"><button type="button" data-hs-arch-view="list" aria-pressed="true">Строкой</button><button type="button" data-hs-arch-view="cards" aria-pressed="false">Картинками</button></div></div>'
			. '<div class="hs-decks-container-server hs-view-list hs-arch-builds"><div class="hs-decks-grid">' . $html . '</div></div></section>';
	}

	/**
	 * Name of a build: the most popular one, else by the cards it has and the most popular one lacks.
	 *
	 * @param int                             $index Position.
	 * @param list<array<string, mixed>>|null $cards Cards of the build.
	 * @param list<array<string, mixed>>|null $top   Cards of the most popular build.
	 */
	protected static function build_name( int $index, ?array $cards, ?array $top ): string {
		if ( 0 === $index ) {
			return 'Самая популярная сборка';
		}
		if ( null === $cards || null === $top ) {
			return 'Сборка ' . ( $index + 1 );
		}
		$have = array_column( $top, 'n', 'dbf' );
		$own  = array_values( array_filter( $cards, static fn( array $card ): bool => ! isset( $have[ $card['dbf'] ] ) ) );
		usort( $own, static fn( array $a, array $b ): int => array( 'legendary' === $b['rarity'], $b['cost'] ?? 0 ) <=> array( 'legendary' === $a['rarity'], $a['cost'] ?? 0 ) );
		$names = array_slice( array_column( $own, 'name' ), 0, 2 );
		if ( array() === $names ) {
			return 'Сборка ' . ( $index + 1 );
		}
		return 'С картой «' . implode( '» и «', $names ) . '»';
	}

	/**
	 * Card images of a build (view «Картинками»), with its copy button and numbers.
	 *
	 * @param string                          $title Build name.
	 * @param array<string, mixed>            $deck  Deck.
	 * @param list<array<string, mixed>>|null $cards Cards in display order.
	 */
	private static function build_images( string $title, array $deck, ?array $cards ): string {
		$html = '<div class="hs-arch-build__head"><h3>' . esc_html( $title ) . '</h3><p class="hs-arch-deck__meta">'
			. esc_html( self::number( (int) $deck['games'] ) . ' ' . self::plural( (int) $deck['games'], 'игра', 'игры', 'игр' ) )
			. ( null !== $deck['wr'] ? ' · <span class="' . self::tone( $deck['wr'] ) . '">' . esc_html( self::pct( $deck['wr'] ) ) . ' побед</span>' : '' ) . '</p>'
			. '<button type="button" class="copy-code-btn" data-code="' . esc_attr( (string) $deck['code'] ) . '"><span class="copy-code-label">Скопировать код</span></button></div>';
		if ( null === $cards ) {
			return '<div class="hs-arch-build__images">' . $html . '</div>';
		}
		$html .= '<ul class="hs-arch-build__grid">';
		foreach ( $cards as $card ) {
			$id    = rawurlencode( (string) $card['id'] );
			$html .= '<li><img src="https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/' . esc_attr( $id ) . '.png" width="256" height="388" alt="' . esc_attr( (string) $card['name'] ) . '" loading="lazy" decoding="async"'
				. ' data-hs-arch-zoom="https://art.hearthstonejson.com/v1/render/latest/ruRU/512x/' . esc_attr( $id ) . '.png" tabindex="0" role="button">'
				. ( $card['n'] > 1 ? '<span class="hs-arch-build__n">×' . (int) $card['n'] . '</span>' : '' ) . '</li>';
		}
		return '<div class="hs-arch-build__images">' . $html . '</ul></div>';
	}

	// --- Related ---------------------------------------------------------------------------

	/**
	 * Other archetypes of the class as rows, by popularity; the site's decks of the archetype.
	 *
	 * @param string               $format Public format value.
	 * @param array<string, mixed> $item   Archetype.
	 */
	protected static function related( string $format, array $item ): string {
		$html = '';
		if ( '' !== $item['class'] ) {
			$siblings = array_filter( HS_Archetypes_Data::items( $format ), static fn( array $other ): bool => $other['class'] === $item['class'] && $other['slug'] !== $item['slug'] );
			uasort( $siblings, static fn( array $a, array $b ): int => ( $b['pop'] ?? 0 ) <=> ( $a['pop'] ?? 0 ) );
			if ( array() !== $siblings ) {
				$html .= '<section class="hs-arch-section" id="hs-arch-siblings" aria-labelledby="hs-arch-siblings-h"><h2 class="hs-arch-h2" id="hs-arch-siblings-h">' . esc_html( 'Другие архетипы: ' . HS_Archetypes_Data::CLASSES[ $item['class'] ] ) . '</h2><ul class="hs-arch-rows">';
				foreach ( array_slice( $siblings, 0, self::SIBLINGS, true ) as $slug => $other ) {
					$html .= '<li><a class="hs-arch-name" href="' . esc_url( HS_Archetypes_Page::detail_url( $format, (string) $slug ) ) . '">' . self::thumb( $format, (string) $slug, (string) $other['class'] ) . '<span>' . esc_html( (string) $other['name'] ) . '</span></a>'
						. '<span class="hs-arch-rows__wr ' . self::tone( $other['wr'] ) . '"><span class="screen-reader-text">Винрейт </span>' . esc_html( self::pct( $other['wr'] ) ) . '</span>'
						. '<span class="hs-arch-rows__pop"><span class="screen-reader-text">Популярность </span>' . esc_html( self::pct( $other['pop'] ) ) . '</span></li>';
				}
				$html .= '</ul></section>';
			}
		}
		return $html . self::site_decks( $item );
	}

	/**
	 * Newest decks of the archetype on the site, as the deck feed shows them, and the link to all of them.
	 *
	 * @param array<string, mixed> $item Archetype.
	 */
	private static function site_decks( array $item ): string {
		$term = (int) ( $item['term']['id'] ?? 0 );
		if ( $term < 1 ) {
			return '';
		}
		$ids = get_posts(
			array(
				'post_type'        => 'hs_deck',
				'post_status'      => 'publish',
				'numberposts'      => self::SITE_DECKS * 2,
				'fields'           => 'ids',
				'no_found_rows'    => true,
				'suppress_filters' => true,
				'orderby'          => 'date',
				'order'            => 'DESC',
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- four IDs of one term on a page-cached view.
				'tax_query'        => array(
					array(
						'taxonomy' => 'deck_archetype',
						'terms'    => array( $term ),
					),
				),
			)
		);
		// Archived decks stay off the page, as in the feed.
		$ids   = array_slice( array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => '1' !== get_post_meta( $id, '_hs_deck_archived', true ) ) ), 0, self::SITE_DECKS );
		$cards = array() !== $ids ? (string) apply_filters( 'hs_decks_embed', '', array( 'posts' => $ids ) ) : '';
		return '<section class="hs-arch-section" id="hs-arch-site" aria-labelledby="hs-arch-site-h"><h2 class="hs-arch-h2" id="hs-arch-site-h">Колоды на сайте</h2>'
			. ( '' !== $cards ? '<div class="hs-decks-container-server hs-view-list hs-arch-site-decks"><div class="hs-decks-grid">' . $cards . '</div></div>' : '' )
			. '<p class="hs-arch-all"><a class="hs-arch-btn" href="' . esc_url( home_url( (string) $item['term']['url'] ) ) . '">' . esc_html( 'Все колоды архетипа (' . (int) $item['term']['n'] . ')' ) . '</a></p></section>';
	}
}
