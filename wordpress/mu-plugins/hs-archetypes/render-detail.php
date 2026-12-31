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
abstract class HS_Archetypes_Render_Detail extends HS_Archetypes_Render_Sections {

	// --- Archetype page -------------------------------------------------------------

	/**
	 * Page of one archetype.
	 *
	 * @param string             $format   Public format value.
	 * @param string             $slug     Archetype slug.
	 * @param array<string, int> $sections Visible sections and the number of builds.
	 */
	public static function detail( string $format, string $slug, array &$sections = array() ): string {
		$sections = array();
		$item     = HS_Archetypes_Data::page_item( $format, $slug );
		$meta     = HS_Archetypes_Data::format_meta( $format );
		$detail   = HS_Archetypes_Data::detail( $format, $slug );
		if ( null === $item ) {
			return '';
		}
		$item         += HS_Archetypes_Data::extra( $format, $slug );
		$item['decks'] = HS_Archetypes_Data::builds( $item, $detail );
		$name          = (string) $item['name'];
		$class         = (string) $item['class'];
		// Format and class are in the subtitle line already.
		$facts   = $item['sample'] ?? array_filter( array( '' === $meta['patch'] ? '' : self::patch( $meta['patch'] ) ) );
		$fetched = (int) ( $item['fetched'] ?? $meta['fetched'] );
		if ( $fetched > 0 ) {
			$facts[] = HS_Section_Masthead::updated( $fetched );
		}
		$head = self::masthead( $name, HS_Archetypes_Seo::trail( $format, $item ), self::archetype_art( $format, (string) $item['slug'], $class ), $class, self::detail_desc( $format, $item ), $facts );

		$analysis = $detail['analysis'];
		$stats    = array();
		foreach ( (array) ( $analysis['cards'] ?? array() ) as $card ) {
			$stats[ (int) $card['dbf'] ] = $card;
		}
		$blocks   = array(
			'decks'    => self::decks( $format, $item, $stats ),
			'ranks'    => self::ranks( $format, $slug ),
			'mulligan' => self::mulligan( $analysis, $item, $detail['mulligans'] ),
			'matchups' => self::matchups( $format, $item, $analysis ),
			'history'  => self::history( $detail['history'] ),
		);
		$labels   = array(
			'decks'    => count( $item['decks'] ) === 1 ? 'Сборка' : 'Сборки',
			'ranks'    => 'По рангам',
			'mulligan' => 'Муллиган',
			'matchups' => 'Матчапы',
			'history'  => 'Динамика',
		);
		$toc      = array_intersect_key( $labels, array_filter( $blocks ) );
		$sections = array_fill_keys( array_keys( $toc ), 1 );
		if ( isset( $sections['decks'] ) ) {
			$sections['decks'] = count( $item['decks'] );
			if ( isset( $item['decks'][0]['added'] ) ) {
				$sections['example'] = 1;
			}
		}
		$html = self::toc( $toc ) . self::summary( $item ) . implode( '', $blocks ) . self::related( $format, $item );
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
	 * @param array<string, string> $parts Labels keyed by section name.
	 */
	protected static function toc( array $parts ): string {
		if ( count( $parts ) < 2 ) {
			return '';
		}
		$html = '<nav class="hs-arch-toc" aria-label="Разделы страницы"><ul>';
		foreach ( $parts as $id => $label ) {
			$html .= '<li><a href="#hs-arch-' . esc_attr( $id ) . '">' . esc_html( $label ) . '</a></li>';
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
			array( 'Игр за период', self::number( (int) $item['games'] ), '', true ),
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
	 * Mulligan guide: cards worth keeping and the full card table.
	 *
	 * @param array<string, mixed>|null $analysis Stored analysis.
	 * @param array<string, mixed>      $item     Archetype.
	 * @param array<mixed>              $reports Imported samples keyed by format, rank and coin.
	 */
	protected static function mulligan( ?array $analysis, array $item, array $reports ): string {
		$heading = '<section class="hs-arch-section" id="hs-arch-mulligan" aria-labelledby="hs-arch-mulligan-h"><h2 class="hs-arch-h2" id="hs-arch-mulligan-h">Муллиган</h2>';
		$tables  = array();
		if ( $analysis && ! empty( $analysis['cards'] ) ) {
			$tables['Статистика по выборке с числом наблюдений'] = $analysis;
		}
		foreach ( $reports as $report ) {
			$rank   = 'all' === $report['rank'] ? 'Все ранги' : 'Алмаз – Легенда';
			$label  = 'brawl' === $report['format'] ? 'Потасовка · ' . $rank : $rank;
			$label .= match ( $report['coin'] ) {
				'on_coin' => ' · С монеткой',
				'going_first' => ' · Первый ход',
				default => '',
			};
			$tables[ $label ] = $report;
		}
		uasort( $tables, static fn( array $a, array $b ): int => self::sample_priority( $b ) <=> self::sample_priority( $a ) );
		$html = '';
		foreach ( $tables as $label => $sample ) {
			$table = self::mulligan_table( $sample, $item );
			if ( '' !== $table ) {
				$html .= '' === $html ? $table : '<details><summary>' . esc_html( $label ) . '</summary>' . $table . '</details>';
			}
		}
		return '' === $html ? '' : $heading . $html . '</section>';
	}

	/**
	 * Prefer general samples, then the most recent date within each group.
	 *
	 * @param array<mixed> $sample Dated report.
	 * @return array<mixed>
	 */
	private static function sample_priority( array $sample ): array {
		$general = 'any_player' === ( $sample['coin'] ?? 'any_player' );
		return array( 'brawl' !== ( $sample['format'] ?? '' ), $general, $sample['updated'] );
	}

	/**
	 * Render a single sample without inventing missing observation counts.
	 *
	 * @param array<mixed> $analysis One dated sample.
	 * @param array<mixed> $item Catalogue entry.
	 */
	protected static function mulligan_table( array $analysis, array $item ): string {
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
		$cards = array_values( array_filter( $cards, static fn( array $card ): bool => null === $card['mn'] || (int) $card['mn'] >= $floor ) );
		if ( ! $cards && ! $keep && ! $drop ) {
			return '';
		}
		usort( $cards, static fn( array $a, array $b ): int => ( $b['mi'] ?? -100 ) <=> ( $a['mi'] ?? -100 ) );

		$html   = self::sample_note( $analysis );
		$counts = ! in_array( null, array_column( $cards, 'mn' ), true );
		if ( array() !== $keep || array() !== $drop ) {
			$html .= '<div class="hs-arch-keep">';
			foreach ( array( array( 'Оставляйте', $keep ), array( 'Лучше заменить', $drop ) ) as list( $title, $list ) ) {
				if ( array() === $list ) {
					continue;
				}
				$html .= '<div class="hs-arch-card"><h3>' . esc_html( $title ) . '</h3><ul class="hs-alg-tiles hs-arch-mull">';
				foreach ( $list as $card ) {
					$html .= '<li>' . self::tile( HS_Archetypes_Names::stat_card( $card ) )
						. '<span class="hs-arch-mull__n ' . self::impact_tone( $card['ki'] ) . '"><span class="screen-reader-text">Винрейт, если оставить: </span>' . esc_html( self::signed( $card['ki'] ) ) . '</span></li>';
				}
				$html .= '</ul></div>';
			}
			$html .= '</div>';
		}
		if ( ! $cards ) {
			return $html;
		}
		$html .= '<div class="hs-arch-scroll" tabindex="0" role="region" aria-label="Статистика карт"><table class="hs-arch-table hs-arch-table--cards" data-hs-arch-sortable><caption class="screen-reader-text">' . esc_html( 'Статистика карт архетипа ' . $item['name'] ) . '</caption><thead><tr>'
			. '<th scope="col" class="hs-arch-table__text"><button type="button" data-hs-arch-sort="text">Карта</button></th>'
			. '<th scope="col" class="hs-arch-table__num" aria-sort="descending"><button type="button" data-hs-arch-sort="num">В стартовой руке</button></th>'
			. '<th scope="col" class="hs-arch-table__num"><button type="button" data-hs-arch-sort="num">Оставили</button></th>'
			. '<th scope="col" class="hs-arch-table__num"><button type="button" data-hs-arch-sort="num">Добор</button></th>'
			. ( $counts ? '<th scope="col" class="hs-arch-table__num"><button type="button" data-hs-arch-sort="num">Раз в руке</button></th>' : '' )
			. '</tr></thead><tbody>';
		foreach ( $cards as $card ) {
			$name  = HS_Archetypes_Data::card_name( $card );
			$html .= '<tr><th scope="row" class="hs-arch-table__text hs-arch-table__card" data-value="' . esc_attr( mb_strtolower( $name ) ) . '">' . self::tile( HS_Archetypes_Names::stat_card( $card ) ) . '</th>'
				. self::impact_cell( $card['mi'] ) . self::impact_cell( $card['ki'] ) . self::impact_cell( $card['di'] )
				. ( $counts ? '<td class="hs-arch-table__num" data-value="' . (int) $card['mn'] . '">' . esc_html( self::number( (int) $card['mn'] ) ) . '</td>' : '' ) . '</tr>';
		}
		return $html . '</tbody></table></div>';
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
}
