<?php
/**
 * Archetypes: sections of an archetype page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every section is printed only when it has data: no empty headings.
 */
abstract class HS_Archetypes_Render_Detail extends HS_Archetypes_Render_Parts {

	// --- Archetype page -------------------------------------------------------------

	/**
	 * Page of one archetype.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 */
	public static function detail( string $format, string $slug ): string {
		$item   = HS_Archetypes_Data::item( $format, $slug );
		$meta   = HS_Archetypes_Data::format_meta( $format );
		$detail = HS_Archetypes_Data::detail( $format, $slug );
		if ( null === $item ) {
			return '';
		}
		$item += HS_Archetypes_Data::extra( $format, $slug );
		$name  = (string) $item['name'];
		$class = (string) $item['class'];
		// Format and class are in the subtitle line already.
		$facts = array();
		if ( '' !== $meta['patch'] ) {
			$facts[] = 'патч ' . self::patch( $meta['patch'] );
		}
		if ( $meta['fetched'] > 0 ) {
			$facts[] = 'обновлено ' . self::date( $meta['fetched'] );
		}
		$head = self::masthead( $name, HS_Archetypes_Seo::trail( $format, $item ), self::class_art( $class, $format ), $class, self::detail_desc( $format, $item ), $facts );

		$analysis = $detail['analysis'];
		$stats    = array();
		foreach ( (array) ( $analysis['cards'] ?? array() ) as $card ) {
			$stats[ (int) $card['dbf'] ] = $card;
		}
		$html  = self::toc( $format, $item, $detail );
		$html .= self::summary( $item );
		$html .= self::ranks( $format, $slug );
		$html .= self::decks( $item, $stats );
		$html .= self::mulligan( $analysis, $item );
		$html .= self::matchups( $analysis );
		$html .= self::history( $detail['history'] );
		$html .= self::detail_links( $format, $item );
		return $head . self::frame( $html, 'detail' );
	}

	/**
	 * Masthead description of an archetype page.
	 *
	 * @param string               $format Public format value.
	 * @param array<string, mixed> $item   Archetype.
	 */
	public static function detail_desc( string $format, array $item ): string {
		$class = '' !== $item['class'] ? HS_Archetypes_Data::CLASSES[ $item['class'] ] . ' · ' : '';
		return $class . ( 'wild' === $format ? 'Вольный формат' : 'Стандарт' );
	}

	/**
	 * Links to the sections present on the page.
	 *
	 * @param string               $format Public format value.
	 * @param array<string, mixed> $item   Archetype.
	 * @param array<string, mixed> $detail Stored detail.
	 */
	protected static function toc( string $format, array $item, array $detail ): string {
		$parts = array();
		if ( count( HS_Archetypes_Data::by_rank( $format, (string) $item['slug'], 'patch' ) ) > 1 ) {
			$parts['hs-arch-ranks'] = 'По рангам';
		}
		if ( array() !== $item['decks'] ) {
			$parts['hs-arch-decks'] = 'Колоды';
		}
		if ( ! empty( $detail['analysis']['cards'] ) ) {
			$parts['hs-arch-mulligan'] = 'Муллиган';
		}
		if ( ! empty( $detail['analysis']['classes'] ) ) {
			$parts['hs-arch-matchups'] = 'Матчапы';
		}
		if ( count( $detail['history'] ) >= 3 ) {
			$parts['hs-arch-history'] = 'Динамика';
		}
		if ( count( $parts ) < 2 ) {
			return '';
		}
		$html = '<nav class="hs-arch-toc" aria-label="Разделы страницы"><ul>';
		foreach ( $parts as $id => $label ) {
			$html .= '<li><a href="#' . esc_attr( $id ) . '">' . esc_html( $label ) . '</a></li>';
		}
		return $html . '</ul></nav>';
	}

	/**
	 * Key numbers of the archetype.
	 *
	 * @param array<string, mixed> $item Archetype.
	 */
	protected static function summary( array $item ): string {
		$facts = array(
			array( 'Винрейт', self::pct( $item['wr'] ), self::tone( $item['wr'] ), null !== $item['wr'] ),
			array( 'Популярность', self::pct( $item['pop'] ), '', null !== $item['pop'] ),
			array( 'Игр за патч', self::number( (int) $item['games'] ), '', true ),
			array( 'Ходов в партии', self::decimal( $item['turns'] ), '', null !== $item['turns'] ),
			array( 'Длительность', self::decimal( $item['mins'] ) . ' мин', '', null !== $item['mins'] ),
			array( 'Подъём по рангам', self::decimal( $item['climb'] ) . ' зв./ч', '', null !== $item['climb'] && $item['climb'] > 0 ),
		);
		$html  = '<section class="hs-arch-card hs-arch-summary" aria-label="Главное"><dl>';
		foreach ( $facts as list( $label, $value, $tone, $shown ) ) {
			if ( $shown ) {
				$html .= '<div><dt>' . esc_html( $label ) . '</dt><dd class="' . esc_attr( $tone ) . '">' . esc_html( $value ) . '</dd></div>';
			}
		}
		return $html . '</dl></section>';
	}

	/**
	 * Winrate and games in every rank bracket and period that has data.
	 *
	 * @param string $format Public format value.
	 * @param string $slug   Archetype slug.
	 */
	protected static function ranks( string $format, string $slug ): string {
		$periods = array();
		foreach ( array_keys( HS_Archetypes_Data::PERIODS ) as $period ) {
			$rows = HS_Archetypes_Data::by_rank( $format, $slug, $period );
			if ( array() !== $rows ) {
				$periods[ $period ] = $rows;
			}
		}
		$ranks = array();
		foreach ( $periods as $rows ) {
			$ranks += $rows;
		}
		if ( count( $ranks ) < 2 && count( $periods ) < 2 ) {
			return '';
		}
		$html = '<section class="hs-arch-section" id="hs-arch-ranks" aria-labelledby="hs-arch-ranks-h"><h2 class="hs-arch-h2" id="hs-arch-ranks-h">Винрейт по рангам и периодам</h2>'
			. '<div class="hs-arch-scroll" tabindex="0" role="region" aria-label="Винрейт по рангам"><table class="hs-arch-table hs-arch-table--ranks"><caption class="screen-reader-text">Винрейт и число игр по рангам и периодам</caption><thead><tr><th scope="col">Ранг</th>';
		foreach ( array_keys( $periods ) as $period ) {
			$html .= '<th scope="col" class="hs-arch-table__num">' . esc_html( HS_Archetypes_Data::PERIODS[ $period ][1] ) . '</th>';
		}
		$html .= '</tr></thead><tbody>';
		foreach ( HS_Archetypes_Data::RANKS as $rank => $option ) {
			if ( ! isset( $ranks[ $rank ] ) ) {
				continue;
			}
			$html .= '<tr><th scope="row">' . esc_html( $option[1] ) . '</th>';
			foreach ( $periods as $rows ) {
				$row   = $rows[ $rank ] ?? null;
				$html .= null === $row
					? '<td class="hs-arch-table__num">—</td>'
					: '<td class="hs-arch-table__num"><span class="' . self::tone( $row['wr'] ) . '">' . esc_html( self::pct( $row['wr'] ) ) . '</span><span class="hs-arch-sub">' . esc_html( self::number( (int) $row['games'] ) . ' ' . self::plural( (int) $row['games'], 'игра', 'игры', 'игр' ) ) . '</span></td>';
			}
			$html .= '</tr>';
		}
		return $html . '</tbody></table></div></section>';
	}

	/**
	 * Best decks with codes, card lists and links to the same deck on the site.
	 *
	 * @param array<string, mixed>             $item  Archetype.
	 * @param array<int, array<string, mixed>> $stats Mulligan rows keyed by dbf.
	 */
	protected static function decks( array $item, array $stats ): string {
		if ( array() === $item['decks'] ) {
			return '';
		}
		$html = '<section class="hs-arch-section" id="hs-arch-decks" aria-labelledby="hs-arch-decks-h"><h2 class="hs-arch-h2" id="hs-arch-decks-h">Лучшие колоды</h2>'
			. '<ol class="hs-arch-decks">';
		foreach ( $item['decks'] as $index => $deck ) {
			$cards = HS_Archetypes_Data::deck_cards( $deck, $stats );
			$label = 0 === $index ? 'Самая популярная сборка' : 'Сборка ' . ( $index + 1 );
			$html .= '<li class="hs-arch-card hs-arch-deck"><div class="hs-arch-deck__head"><h3>' . esc_html( $label ) . '</h3><p class="hs-arch-deck__meta">'
				. esc_html( self::number( (int) $deck['games'] ) . ' ' . self::plural( (int) $deck['games'], 'игра', 'игры', 'игр' ) )
				. ( null !== $deck['wr'] ? ' · <span class="' . self::tone( $deck['wr'] ) . '">' . esc_html( self::pct( $deck['wr'] ) ) . ' побед</span>' : '' ) . '</p></div>'
				. '<p class="hs-arch-deck__actions"><button type="button" class="hs-arch-btn" data-hs-arch-copy="' . esc_attr( (string) $deck['code'] ) . '">Скопировать код</button>'
				. ( ! empty( $deck['url'] ) ? '<a class="hs-arch-more" href="' . esc_url( home_url( (string) $deck['url'] ) ) . '">Колода на сайте</a>' : '' )
				. '<span class="hs-arch-copied" role="status" aria-live="polite"></span></p>';
			if ( null !== $cards ) {
				$list  = self::card_list( $cards );
				$html .= 0 === $index ? $list : '<details class="hs-arch-deck__cards"><summary>Состав колоды</summary>' . $list . '</details>';
			}
			$html .= '<input class="hs-arch-code" type="text" readonly value="' . esc_attr( (string) $deck['code'] ) . '" aria-label="' . esc_attr( 'Код колоды: ' . $label ) . '"></li>';
		}
		return $html . '</ol></section>';
	}

	/**
	 * Card list of a deck.
	 *
	 * @param list<array<string, mixed>> $cards Cards in display order.
	 */
	protected static function card_list( array $cards ): string {
		$html = '<ul class="hs-arch-cards">';
		foreach ( $cards as $card ) {
			$html .= '<li class="hs-arch-cards__item is-' . esc_attr( (string) ( '' !== (string) $card['rarity'] ? $card['rarity'] : 'common' ) ) . '"><span class="hs-arch-cost" aria-label="' . esc_attr( 'мана ' . ( $card['cost'] ?? '?' ) ) . '">' . esc_html( (string) ( $card['cost'] ?? '?' ) ) . '</span>'
				. '<span class="hs-arch-cards__name">' . esc_html( (string) $card['name'] ) . '</span>'
				. ( $card['n'] > 1 ? '<span class="hs-arch-cards__n">×' . (int) $card['n'] . '</span>' : ( 'legendary' === $card['rarity'] ? '<span class="hs-arch-cards__n" aria-label="легендарная">★</span>' : '' ) ) . '</li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Mulligan guide: cards worth keeping and the full card table.
	 *
	 * @param array<string, mixed>|null $analysis Stored analysis.
	 * @param array<string, mixed>      $item     Archetype.
	 */
	protected static function mulligan( ?array $analysis, array $item ): string {
		$cards = (array) ( $analysis['cards'] ?? array() );
		if ( array() === $cards ) {
			return '';
		}
		$sample = max( 1, (int) max( array_map( static fn( array $card ): int => (int) ( $card['kn'] ?? 0 ), $cards ) ) );
		$fair   = array_values( array_filter( $cards, static fn( array $card ): bool => null !== $card['ki'] && (int) $card['kn'] >= max( 10, (int) round( $sample / 20 ) ) ) );
		usort( $fair, static fn( array $a, array $b ): int => $b['ki'] <=> $a['ki'] );
		$keep = array_slice( array_filter( $fair, static fn( array $card ): bool => $card['ki'] > 0 ), 0, self::KEEP_CARDS );
		$drop = array_slice( array_reverse( array_filter( $fair, static fn( array $card ): bool => $card['ki'] < 0 ) ), 0, self::KEEP_CARDS );
		// Cards rarely seen in the opening hand (tech cards, misplays) have random impacts: the table leaves them out.
		$top   = max( array_map( static fn( array $card ): int => (int) $card['mn'], $cards ) );
		$floor = max( 20, (int) round( $top / 100 ) );
		$cards = array_values( array_filter( $cards, static fn( array $card ): bool => (int) $card['mn'] >= $floor ) );
		usort( $cards, static fn( array $a, array $b ): int => ( $b['mi'] ?? -100 ) <=> ( $a['mi'] ?? -100 ) );

		$html = '<section class="hs-arch-section" id="hs-arch-mulligan" aria-labelledby="hs-arch-mulligan-h"><h2 class="hs-arch-h2" id="hs-arch-mulligan-h">Муллиган</h2>'
			. self::sample_note( $analysis );
		if ( array() !== $keep || array() !== $drop ) {
			$html .= '<div class="hs-arch-keep">';
			foreach ( array( array( 'Оставляйте', $keep ), array( 'Лучше заменить', $drop ) ) as list( $title, $list ) ) {
				if ( array() === $list ) {
					continue;
				}
				$html .= '<div class="hs-arch-card"><h3>' . esc_html( $title ) . '</h3><ul class="hs-arch-cards">';
				foreach ( $list as $card ) {
					$html .= '<li class="hs-arch-cards__item"><span class="hs-arch-cost">' . esc_html( (string) ( $card['cost'] ?? '?' ) ) . '</span><span class="hs-arch-cards__name">' . esc_html( HS_Archetypes_Data::card_name( $card ) ) . '</span>'
						. '<span class="hs-arch-cards__n ' . self::impact_tone( $card['ki'] ) . '">' . esc_html( self::signed( $card['ki'] ) ) . '</span></li>';
				}
				$html .= '</ul></div>';
			}
			$html .= '</div>';
		}
		$html .= '<div class="hs-arch-scroll" tabindex="0" role="region" aria-label="Статистика карт"><table class="hs-arch-table hs-arch-table--cards" data-hs-arch-sortable><caption class="screen-reader-text">' . esc_html( 'Статистика карт архетипа ' . $item['name'] ) . '</caption><thead><tr>'
			. '<th scope="col" class="hs-arch-table__text"><button type="button" data-hs-arch-sort="text">Карта</button></th>'
			. '<th scope="col" class="hs-arch-table__num" aria-sort="descending"><button type="button" data-hs-arch-sort="num">В стартовой руке</button></th>'
			. '<th scope="col" class="hs-arch-table__num"><button type="button" data-hs-arch-sort="num">Оставили</button></th>'
			. '<th scope="col" class="hs-arch-table__num"><button type="button" data-hs-arch-sort="num">Добор</button></th>'
			. '<th scope="col" class="hs-arch-table__num"><button type="button" data-hs-arch-sort="num">Раз в руке</button></th>'
			. '</tr></thead><tbody>';
		foreach ( $cards as $card ) {
			$name  = HS_Archetypes_Data::card_name( $card );
			$html .= '<tr><th scope="row" class="hs-arch-table__text" data-value="' . esc_attr( mb_strtolower( $name ) ) . '"><span class="hs-arch-cost">' . esc_html( (string) ( $card['cost'] ?? '?' ) ) . '</span> ' . esc_html( $name ) . '</th>'
				. self::impact_cell( $card['mi'] ) . self::impact_cell( $card['ki'] ) . self::impact_cell( $card['di'] )
				. '<td class="hs-arch-table__num" data-value="' . (int) $card['mn'] . '">' . esc_html( self::number( (int) $card['mn'] ) ) . '</td></tr>';
		}
		return $html . '</tbody></table></div></section>';
	}

	/**
	 * Matchups against every class.
	 *
	 * @param array<string, mixed>|null $analysis Stored analysis.
	 */
	protected static function matchups( ?array $analysis ): string {
		$classes = (array) ( $analysis['classes'] ?? array() );
		if ( array() === $classes ) {
			return '';
		}
		usort( $classes, static fn( array $a, array $b ): int => $b['wr'] <=> $a['wr'] );
		$html = '<section class="hs-arch-section" id="hs-arch-matchups" aria-labelledby="hs-arch-matchups-h"><h2 class="hs-arch-h2" id="hs-arch-matchups-h">Матчапы против классов</h2>'
			. self::sample_note( $analysis )
			. '<ul class="hs-arch-matchups">';
		foreach ( $classes as $row ) {
			$offset = max( -50, min( 50, (int) round( ( $row['wr'] - 50 ) * 50 / 20 ) ) );
			$html  .= '<li>' . self::crest( (string) $row['class'], 28 ) . '<span class="hs-arch-matchups__name">' . esc_html( HS_Archetypes_Data::CLASSES[ $row['class'] ] ) . '</span>'
				. '<span class="hs-arch-matchups__bar" aria-hidden="true"><span class="' . ( $offset >= 0 ? 'is-up' : 'is-down' ) . '" style="' . ( $offset >= 0 ? 'left:50%;width:' . $offset . '%' : 'left:' . ( 50 + $offset ) . '%;width:' . ( -$offset ) . '%' ) . '"></span></span>'
				. '<span class="hs-arch-matchups__wr ' . self::tone( $row['wr'] ) . '">' . esc_html( self::pct( $row['wr'] ) ) . '</span>'
				. '<span class="hs-arch-matchups__games">' . esc_html( self::number( (int) $row['games'] ) . ' ' . self::plural( (int) $row['games'], 'игра', 'игры', 'игр' ) ) . '</span></li>';
		}
		return $html . '</ul></section>';
	}

	/**
	 * Daily winrate and popularity charts.
	 *
	 * @param list<array<string, mixed>> $history Points, oldest first.
	 */
	protected static function history( array $history ): string {
		if ( count( $history ) < 3 ) {
			return '';
		}
		$charts = '';
		foreach ( array( array( 'wr', 'Винрейт по дням' ), array( 'pop', 'Популярность по дням' ) ) as list( $key, $title ) ) {
			$charts .= self::chart( $history, $key, $title );
		}
		return '' === $charts ? '' : '<section class="hs-arch-section" id="hs-arch-history" aria-labelledby="hs-arch-history-h"><h2 class="hs-arch-h2" id="hs-arch-history-h">Динамика</h2><div class="hs-arch-charts">' . $charts . '</div></section>';
	}

	/**
	 * One line chart as inline SVG with HTML labels.
	 *
	 * @param list<array<string, mixed>> $history Points, oldest first.
	 * @param string                     $key     wr or pop.
	 * @param string                     $title   Chart title.
	 */
	public static function chart( array $history, string $key, string $title ): string {
		$points = array_values( array_filter( $history, static fn( array $point ): bool => null !== ( $point[ $key ] ?? null ) ) );
		if ( count( $points ) < 3 ) {
			return '';
		}
		$values = array_map( static fn( array $point ): float => (float) $point[ $key ], $points );
		$low    = max( 0.0, floor( min( $values ) - 1 ) );
		$high   = ceil( max( $values ) + 1 );
		$span   = max( 1.0, $high - $low );
		$last   = count( $points ) - 1;
		$coords = array();
		foreach ( $points as $index => $point ) {
			$coords[] = round( 100 * $index / $last, 2 ) . ',' . round( 40 - 40 * ( (float) $point[ $key ] - $low ) / $span, 2 );
		}
		$first_value = $values[0];
		$last_value  = $values[ $last ];
		$summary     = $title . ': с ' . self::pct( $first_value ) . ' ' . self::day( (int) $points[0]['t'] ) . ' до ' . self::pct( $last_value ) . ' ' . self::day( (int) $points[ $last ]['t'] ) . '.';
		$change      = round( $last_value - $first_value, 1 );
		return '<figure class="hs-arch-card hs-arch-chart"><figcaption><span>' . esc_html( $title ) . '</span><b>' . esc_html( self::pct( $last_value ) ) . '</b>'
			. ( 0.0 !== $change ? '<span class="' . ( $change > 0 ? 'is-up' : 'is-down' ) . '">' . esc_html( self::signed( $change ) ) . '</span>' : '' ) . '</figcaption>'
			. '<div class="hs-arch-chart__plot"><span class="hs-arch-chart__y hs-arch-chart__y--top">' . esc_html( self::pct( $high ) ) . '</span><span class="hs-arch-chart__y hs-arch-chart__y--bottom">' . esc_html( self::pct( $low ) ) . '</span>'
			. '<svg viewBox="0 0 100 40" preserveAspectRatio="none" role="img" aria-label="' . esc_attr( $summary ) . '"><polyline points="' . esc_attr( implode( ' ', $coords ) ) . '" fill="none" vector-effect="non-scaling-stroke"/></svg></div>'
			. '<p class="hs-arch-chart__x"><span>' . esc_html( self::day( (int) $points[0]['t'] ) ) . '</span><span>' . esc_html( self::day( (int) $points[ $last ]['t'] ) ) . '</span></p></figure>';
	}

	/**
	 * Same-class archetypes, the deck archetype page and the other format.
	 *
	 * @param string               $format Public format value.
	 * @param array<string, mixed> $item   Archetype.
	 */
	protected static function detail_links( string $format, array $item ): string {
		$html = '';
		if ( '' !== $item['class'] ) {
			$siblings = array_filter( HS_Archetypes_Data::items( $format ), static fn( array $other ): bool => $other['class'] === $item['class'] && $other['slug'] !== $item['slug'] );
			uasort( $siblings, static fn( array $a, array $b ): int => $b['games'] <=> $a['games'] );
			$links = array();
			foreach ( array_slice( $siblings, 0, 8 ) as $other ) {
				$links[] = array( HS_Archetypes_Page::detail_path( $format, (string) $other['slug'] ), (string) $other['name'] );
			}
			if ( array() !== $links ) {
				$html .= self::links( 'Другие архетипы класса ' . HS_Archetypes_Data::CLASSES[ $item['class'] ], $links );
			}
		}
		$links = array();
		if ( ! empty( $item['term'] ) ) {
			$links[] = array( (string) $item['term']['url'], 'Все колоды «' . $item['term']['name'] . '» на сайте (' . (int) $item['term']['n'] . ')' );
		}
		$other = 'wild' === $format ? 'standard' : 'wild';
		if ( null !== HS_Archetypes_Data::item( $other, (string) $item['slug'] ) ) {
			$links[] = array( HS_Archetypes_Page::detail_path( $other, (string) $item['slug'] ), $item['name'] . ' в ' . ( 'wild' === $other ? 'Вольном формате' : 'Стандарте' ) );
		}
		$links[] = array( HS_Archetypes_Page::list_path( $format ), 'Все архетипы ' . ( 'wild' === $format ? 'Вольного формата' : 'Стандарта' ) );
		$links[] = array( '/hearthstone-top-decks/', 'Лента колод' );
		return $html . self::links( 'Колоды и статистика', $links );
	}
}
