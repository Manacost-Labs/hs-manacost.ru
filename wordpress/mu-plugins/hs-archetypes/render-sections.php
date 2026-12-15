<?php
/**
 * Archetypes: archetype page sections built from shared site components (deck feed cards and rows, card tiles).
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Matchups, mulligan cards, builds and the related blocks of an archetype page. Decks are the deck feed's
 * own cards and rows with its view switch (filter hs_decks_embed); cards are the site's card tiles, opened in
 * the site lightbox. Without the decks plugin the builds use the compact fallback.
 */
abstract class HS_Archetypes_Render_Sections extends HS_Archetypes_Render_Parts {

	/** Opponent archetypes shown before «Все матчапы». */
	protected const MATCHUPS_SHOWN = 12;

	/** Builds per page in each deck section. */
	protected const PER_PAGE = 6;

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
		$html = '<ul class="hs-arch-heat" id="hs-arch-heat-list">';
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
		$matrix = HS_Archetypes_Matchups::get( $format );
		$own    = null !== $matrix ? HS_Archetypes_Matchups::row( $format, (string) $item['slug'], (string) ( $item['en'] ?? '' ) ) : array();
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

	// --- Cards and decks -------------------------------------------------------------------

	/**
	 * A card as the site's card tile (HS_Card_Tile): cost in a rarity gem, name over the tile art,
	 * copies; a tap opens the full card in the site lightbox.
	 *
	 * @param array<string, mixed> $card  Card: id, name, cost, rarity.
	 * @param int                  $count Copies.
	 */
	protected static function tile( array $card, int $count = 1 ): string {
		return HS_Card_Tile::html(
			(string) $card['id'],
			(string) $card['name'],
			null === $card['cost'] ? null : (int) $card['cost'],
			(string) $card['rarity'],
			$count
		);
	}

	/**
	 * The deck feed's view switch («Картинки» and «Список»), shared by the deck blocks of the page; the
	 * choice is the feed's remembered one.
	 */
	protected static function view_switch(): string {
		return '<div class="hs-arch-view-toggle hs-decks-view-switch" role="group" aria-label="Вид колод">'
			. '<button type="button" class="hs-view-btn" data-view="cards" data-hs-arch-view="cards" aria-pressed="true"><svg aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 16 16"><rect x="2" y="2" width="5" height="5" rx="1" fill="none" stroke="currentColor" stroke-width="1.6"/><rect x="9" y="2" width="5" height="5" rx="1" fill="none" stroke="currentColor" stroke-width="1.6"/><rect x="2" y="9" width="5" height="5" rx="1" fill="none" stroke="currentColor" stroke-width="1.6"/><rect x="9" y="9" width="5" height="5" rx="1" fill="none" stroke="currentColor" stroke-width="1.6"/></svg><span>Картинки</span></button>'
			. '<button type="button" class="hs-view-btn" data-view="list" data-hs-arch-view="list" aria-pressed="false"><svg aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 16 16"><path d="M2 4h12M2 8h12M2 12h12" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg><span>Список</span></button>'
			. '</div>';
	}

	/**
	 * Builds as deck feed cards, the card list in place of the deck image, and as feed rows.
	 *
	 * @param string                           $format Public format value.
	 * @param array<string, mixed>             $item   Archetype.
	 * @param array<int, array<string, mixed>> $stats  Mulligan rows keyed by dbf.
	 */
	protected static function decks( string $format, array $item, array $stats ): string {
		if ( array() === $item['decks'] ) {
			return '';
		}
		$total  = count( $item['decks'] );
		$page   = min( self::page_number( 'builds' ), (int) ceil( $total / self::PER_PAGE ) );
		$offset = ( $page - 1 ) * self::PER_PAGE;
		$top    = HS_Archetypes_Data::deck_cards( $item['decks'][0], $stats );
		$rows   = array();
		foreach ( array_slice( array_values( $item['decks'] ), $offset, self::PER_PAGE ) as $position => $deck ) {
			$index = $offset + $position;
			$list  = 0 === $index ? $top : HS_Archetypes_Data::deck_cards( $deck, $stats );
			$title = self::build_name( $index, $list, $top );
			$tiles = '';
			foreach ( (array) $list as $card ) {
				$tiles .= '<li>' . self::tile( $card, (int) $card['n'] ) . '</li>';
			}
			$rows[] = array(
				'title'      => $title,
				'code'       => (string) $deck['code'],
				'class'      => (string) $item['class'],
				'class_name' => HS_Archetypes_Data::CLASSES[ $item['class'] ] ?? '',
				'games'      => (int) $deck['games'],
				'winrate'    => $deck['wr'],
				'permalink'  => ! empty( $deck['url'] ) ? home_url( (string) $deck['url'] ) : '',
				'mode'       => $format,
				'cards_html' => '' !== $tiles ? '<ul class="hs-alg-tiles hs-arch-tiles" aria-label="' . esc_attr( 'Карты колоды ' . $title ) . '">' . $tiles . '</ul>' : '',
			);
		}
		$html  = (string) apply_filters(
			'hs_decks_embed',
			'',
			array(
				'rows' => $rows,
				'wrap' => 'hs-arch-builds',
			)
		);
		$pager = self::pager( $format, $item, 'builds', $page, $total );
		$head  = '<section class="hs-arch-section" id="hs-arch-decks" aria-labelledby="hs-arch-decks-h"><div class="hs-arch-section__head"><h2 class="hs-arch-h2" id="hs-arch-decks-h">Лучшие колоды</h2>';
		if ( '' !== $html ) {
			return $head . self::view_switch() . '</div>' . $html . $pager . '</section>';
		}
		// Without the decks plugin: each build's name, code and cards.
		foreach ( $rows as $index => $row ) {
			$html .= '<div class="hs-arch-card hs-arch-build"><h3>' . esc_html( $row['title'] ) . '</h3>'
				. '<p class="hs-arch-code-field"><label for="hs-arch-code-' . (int) $index . '">Код колоды</label> <input id="hs-arch-code-' . (int) $index . '" class="hs-arch-code" type="text" value="' . esc_attr( $row['code'] ) . '" readonly spellcheck="false" autocomplete="off"></p>'
				. $row['cards_html'] . '</div>';
		}
		return $head . '</div><div class="hs-arch-keep">' . $html . '</div>' . $pager . '</section>';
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

	// --- Related ---------------------------------------------------------------------------

	/**
	 * Other archetypes of the class as rows, by popularity.
	 *
	 * @param string               $format Public format value.
	 * @param array<string, mixed> $item   Archetype.
	 */
	protected static function related( string $format, array $item ): string {
		$html = '';
		$more = self::more_links( $format, $item );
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
				$html .= '</ul>' . $more . '</section>';
				$more  = '';
			}
		}
		// Without the site's decks or other archetypes of the class the links stand alone.
		if ( '' !== $more ) {
			$html .= '<nav class="hs-arch-section" aria-label="Архетипы">' . $more . '</nav>';
		}
		return $html;
	}

	/**
	 * The archetype in the other format and the format's list, under the related blocks.
	 *
	 * @param string               $format Public format value.
	 * @param array<string, mixed> $item   Archetype.
	 */
	private static function more_links( string $format, array $item ): string {
		$other = 'wild' === $format ? 'standard' : 'wild';
		$links = array();
		if ( null !== HS_Archetypes_Data::item( $other, (string) $item['slug'] ) ) {
			$links[] = '<a href="' . esc_url( HS_Archetypes_Page::detail_url( $other, (string) $item['slug'] ) ) . '">' . esc_html( $item['name'] . ( 'wild' === $other ? ' в Вольном формате' : ' в Стандарте' ) ) . '</a>';
		}
		$links[] = '<a href="' . esc_url( HS_Archetypes_Page::list_url( $format ) ) . '">' . esc_html( 'Все архетипы ' . ( 'wild' === $format ? 'Вольного формата' : 'Стандарта' ) ) . '</a>';
		return '<p class="hs-arch-also">' . implode( '', $links ) . '</p>';
	}

	/**
	 * Bounded, read-only page selection.
	 *
	 * @param string $key Section query parameter.
	 */
	private static function page_number( string $key ): int {
		$value = $_GET[ $key ] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- decimal page number only.
		return is_string( $value ) && preg_match( '/^[1-9][0-9]{0,3}$/D', $value ) ? (int) $value : 1;
	}

	/**
	 * Page through one collection without loading all its card images.
	 *
	 * @param string               $format Format.
	 * @param array<string, mixed> $item   Archetype.
	 * @param string               $key    Section query parameter.
	 * @param int                  $page   Current page.
	 * @param int                  $total  Number of builds.
	 */
	private static function pager( string $format, array $item, string $key, int $page, int $total ): string {
		$pages = (int) ceil( $total / self::PER_PAGE );
		if ( $pages < 2 ) {
			return '';
		}
		$base   = HS_Archetypes_Page::detail_url( $format, (string) $item['slug'] );
		$anchor = 'builds' === $key ? '#hs-arch-decks' : '#hs-arch-site';
		$html   = '<nav class="hs-arch-all" aria-label="' . ( 'builds' === $key ? 'Сборки' : 'Колоды на сайте' ) . '">';
		foreach ( array(
			-1 => '← Назад',
			1  => 'Далее →',
		) as $step => $label ) {
			$next = $page + $step;
			if ( 1 === $step ) {
				$html .= '<span>' . $page . ' из ' . $pages . '</span>';
			}
			if ( $next >= 1 && $next <= $pages ) {
				$url   = 1 === $next ? $base : add_query_arg( array( $key => $next ), $base );
				$html .= '<a class="hs-arch-btn" href="' . esc_url( $url . $anchor ) . '">' . esc_html( $label ) . '</a>';
			}
		}
		return $html . '</nav>';
	}

	/**
	 * Newest published decks of this archetype and format.
	 *
	 * @param string               $format Format.
	 * @param array<string, mixed> $item   Archetype.
	 */
	protected static function site_decks( string $format, array $item ): string {
		$term = (int) ( $item['term']['id'] ?? 0 );
		if ( $term < 1 ) {
			return '';
		}
		$page  = self::page_number( 'site_decks' );
		$query = new WP_Query(
			array(
				'post_type'      => 'hs_deck',
				'post_status'    => 'publish',
				'has_password'   => false,
				'posts_per_page' => self::PER_PAGE,
				'paged'          => $page,
				'orderby'        => array(
					'date' => 'DESC',
					'ID'   => 'DESC',
				),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query -- paged section scoped to two indexed term relationships.
				'tax_query'      => array(
					array(
						'taxonomy' => 'deck_archetype',
						'terms'    => array( $term ),
					),
					array(
						'taxonomy' => 'deck_mode',
						'field'    => 'slug',
						'terms'    => array( 'wild' === $format ? 'volnyj' : 'standart' ),
					),
				),
				// phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- exclude archived decks before paging.
				'meta_query'     => array(
					'relation' => 'OR',
					array(
						'key'     => '_hs_deck_archived',
						'compare' => 'NOT EXISTS',
					),
					array(
						'key'     => '_hs_deck_archived',
						'compare' => '!=',
						'value'   => '1',
					),
				),
			)
		);
		if ( ! $query->posts ) {
			return '';
		}
		$cards = (string) apply_filters(
			'hs_decks_embed',
			'',
			array(
				'posts' => wp_list_pluck( $query->posts, 'ID' ),
				'wrap'  => 'hs-arch-site-decks',
			)
		);
		if ( '' === $cards ) {
			return '';
		}
		return '<section class="hs-arch-section" id="hs-arch-site" aria-labelledby="hs-arch-site-h"><div class="hs-arch-section__head"><h2 class="hs-arch-h2" id="hs-arch-site-h">Колоды на сайте (' . (int) $query->found_posts . ')</h2>' . self::view_switch() . '</div>'
			. $cards . self::pager( $format, $item, 'site_decks', $page, (int) $query->found_posts ) . '</section>';
	}
}
