<?php
/**
 * Card library: the constructed card page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Page of one constructed card: art, facts, statistics by rank, similar cards and links.
 */
final class HS_Card_Library_Render_Card {


	/**
	 * Page of one constructed card.
	 *
	 * @param int                  $dbf       Card dbf id.
	 * @param array<string, mixed> $selection Selection (rank).
	 */
	public static function card_page( int $dbf, array $selection ): string {
		$card = HS_Card_Library_Snapshot::card( $dbf );
		if ( null === $card ) {
			return '';
		}
		$texts  = HS_Card_Library_Snapshot::texts( $dbf );
		$set    = HS_Card_Library_Data::SETS[ $card['set'] ] ?? array( HS_Card_Library_Data::set_name( (string) $card['set'] ), '' );
		$facts  = array(
			HS_Card_Library_Render_List::class_name( (string) $card['class'] ),
			HS_Card_Library_Data::TYPES[ HS_Card_Library_Data::slug_of( HS_Card_Library_Data::TYPES, (string) $card['type'] ) ][1] ?? '',
			$set[0],
		);
		$header = HS_Card_Library_Render::banner( HS_Card_Library_Meta::card_heading( $card ), HS_Card_Library_Meta::trail(), HS_Card_Library_Render::band( $set[1] ), $facts );
		$html   = HS_Card_Library_Render::modes( $card['std'] ? 'standard' : 'wild' );
		$hq     = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( (string) $card['id'], 512 ) : '';
		$big    = 1 === preg_match( '/^[A-Za-z0-9_]{2,40}$/D', (string) $card['id'] ) ? HS_Card_Library_Art::big( (string) $card['id'] ) : '';
		$html  .= HS_Card_Library_Controls::neighbours( $card );
		$pair   = HS_Card_Library_Art::card( $card );
		$html  .= '<article class="hscl-detail hscl-detail--card"><figure class="hscl-detail__card" data-render-id="' . esc_attr( $card['id'] ) . '"><a class="hscl-card__zoom"' . HS_Card_Library_Render::zoom_backups( (string) $card['id'], $pair[1] ) . ' href="' . esc_url( HS_Card_Library_Art::full( $card ) ) . '" rel="nofollow" data-hs-lightbox data-caption="' . esc_attr( $card['name'] ) . '">'
			. HS_Card_Library_Render::image( (string) $card['img'], (string) $card['name'], 256, 388, true, $hq ? $hq : $big, $pair ) . '</a></figure><div class="hscl-detail__info">';
		if ( '' !== $texts['text'] ) {
			$html .= '<p class="hscl-detail__text">' . wp_kses(
				$texts['text'],
				array(
					'b' => array(),
					'i' => array(),
				)
			) . '</p>';
		}
		$columns = self::stats_columns( $card, (string) $selection['rank'] );
		if ( $columns ) {
			$main  = reset( $columns );
			$label = isset( $columns['standard'] ) ? 'Стандарт' : 'Вольный';
			$html .= '<dl class="hscl-key-stats" aria-label="' . esc_attr( $label ) . '">';
			foreach ( array(
				'pop'    => 'В колодах',
				'deck'   => 'Винрейт',
				'played' => 'Сыграна',
			) as $key => $title ) {
				if ( isset( $main[ $key ] ) ) {
					$value = 'played' === $key ? HS_Card_Library_Render::count( (int) $main[ $key ] ) : HS_Card_Library_Render::percent( $main[ $key ] );
					$html .= '<div><dt>' . esc_html( $title ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
				}
			}
			$html .= '</dl>';
		}
		$facts_rows  = self::facts_rows( $card, $texts, $set );
		$facts_class = self::facts_class( count( $facts_rows ), (bool) $columns, $texts );
		$html       .= '<details class="hscl-extra" open><summary>Подробности карты</summary>' . self::facts_list( $facts_rows, $facts_class );
		if ( '' !== $texts['flavor'] && ! preg_match( '/»\s*\)?\s*\/\s*\d+\s*\+.*«/u', $texts['flavor'] ) ) {
			$html .= '<blockquote class="hscl-detail__flavor"><p>' . esc_html( $texts['flavor'] ) . '</p></blockquote>';
		}
		$html .= '</details></div></article>';
		$html .= self::card_stats( $card, $selection, $columns );
		$html .= self::gallery( $card, $texts['media'] );
		$html .= self::builds( $dbf );
		$html .= self::similar( $card );
		return $header . HS_Card_Library_Render::frame( $html . HS_Card_Library_Render::related( 'Ещё по карте', self::card_links( $card, $set ) ), 'hscl--detail' );
	}

	/**
	 * Description list of the card's properties; empty values are left out.
	 *
	 * @param array<string, mixed>        $card  Card.
	 * @param array<string, string>       $texts Long texts.
	 * @param array{0: string, 1: string} $set  Set name and expansion slug.
	 * @return array<string, mixed>
	 */
	private static function facts_rows( array $card, array $texts, array $set ): array {
		$type    = HS_Card_Library_Data::slug_of( HS_Card_Library_Data::TYPES, (string) $card['type'] );
		$rarity  = HS_Card_Library_Data::slug_of( HS_Card_Library_Data::RARITIES, (string) $card['rarity'] );
		$classes = array_map( array( HS_Card_Library_Render_List::class, 'class_name' ), array() === $card['classes'] ? array( (string) $card['class'] ) : $card['classes'] );
		$rows    = array(
			'Класс'     => implode( ', ', $classes ),
			'Тип'       => '' === $type ? '' : HS_Card_Library_Data::TYPES[ $type ][1],
			'Редкость'  => '' === $rarity ? '' : HS_Card_Library_Data::RARITIES[ $rarity ][1],
			'Набор'     => $set[0],
			'Стоимость' => null === $card['cost'] ? '' : $card['cost'] . ' ' . HS_Card_Library_Render::plural( (int) $card['cost'], 'кристалл', 'кристалла', 'кристаллов' ) . ' маны',
		);
		$rows   += self::body_facts( $card );
		$rows   += array(
			'Тип существа'  => HS_Card_Library_Data::RACES[ $card['race'] ] ?? '',
			'Школа магии'   => HS_Card_Library_Data::SCHOOLS[ $card['school'] ] ?? '',
			'Формат'        => $card['std'] ? 'Стандартный и Вольный' : 'Только Вольный',
			'На английском' => $card['en'] ?? '',
			'Художник'      => $texts['artist'],
			'Механики'      => HS_Card_Library_Parse::mechanics( (string) ( json_decode( $texts['media'], true )['terms'] ?? '' ) ),
		);
		return array_filter( $rows, static fn( $value ) => '' !== (string) $value );
	}

	/**
	 * Extra CSS class for the facts list when 3 columns balance the height better.
	 *
	 * @param int                   $fact_count    Number of rendered fact rows.
	 * @param bool                  $has_key_stats Whether key stats block is shown.
	 * @param array<string, string> $texts         Long texts.
	 * @return string
	 */
	private static function facts_class( int $fact_count, bool $has_key_stats, array $texts ): string {
		$flavor_shown = '' !== $texts['flavor'] && ! preg_match( '/»\s*\)?\s*\/\s*\d+\s*\+.*«/u', $texts['flavor'] );
		$text_len     = '' === $texts['text'] ? 0 : mb_strlen( wp_strip_all_tags( $texts['text'] ) );
		$flavor_len   = $flavor_shown ? mb_strlen( $texts['flavor'] ) : 0;
		return 3 === self::facts_columns( $fact_count, $has_key_stats, $text_len, $flavor_len ) ? 'hscl-facts--3' : '';
	}

	/**
	 * Choose 2 or 3 columns for facts at >=1200px to balance right column height with the card.
	 *
	 * @param int  $fact_count    Number of rendered fact rows.
	 * @param bool $has_key_stats Whether key stats block is shown.
	 * @param int  $text_len      Plain card text length in characters.
	 * @param int  $flavor_len    Flavor text length in characters.
	 * @return int
	 */
	public static function facts_columns( int $fact_count, bool $has_key_stats, int $text_len, int $flavor_len ): int {
		// Оценка для контейнера при >=1200 px, 1 строка факта ≈ 54 px.
		$base_offset      = -388;
		$fact_row_height  = 54;
		$key_stats_height = 73;
		$text_line_height = 27;
		$text_line_chars  = 90;
		$flavor_gap       = 13;
		$flavor_line_h    = 22;
		$flavor_chars     = 75;

		$text_lines   = $text_len > 0 ? (int) ceil( $text_len / $text_line_chars ) : 0;
		$flavor_lines = $flavor_len > 0 ? (int) ceil( $flavor_len / $flavor_chars ) : 0;
		$rows_2       = (int) ceil( $fact_count / 2 );
		$rows_3       = (int) ceil( $fact_count / 3 );

		$d2 = $base_offset
			+ $fact_row_height * $rows_2
			+ ( $has_key_stats ? $key_stats_height : 0 )
			+ $text_line_height * max( 0, $text_lines - 1 )
			+ ( $flavor_lines > 0 ? $flavor_gap + $flavor_line_h * $flavor_lines : 0 );
		$d3 = $d2 - $fact_row_height * ( $rows_2 - $rows_3 );

		return abs( $d3 ) < abs( $d2 ) ? 3 : 2;
	}

	/**
	 * Attack, health or durability and armor of a card.
	 *
	 * @param array<string, mixed> $card Card.
	 * @return array<string, string>
	 */
	private static function body_facts( array $card ): array {
		$rows = array();
		if ( null !== $card['atk'] || null !== $card['hp'] ) {
			$rows[ 'WEAPON' === $card['type'] ? 'Атака / прочность' : 'Атака / здоровье' ] = ( $card['atk'] ?? '—' ) . ' / ' . ( $card['hp'] ?? '—' );
		}
		if ( null !== ( $card['armor'] ?? null ) ) {
			$rows['Броня'] = (string) $card['armor'];
		}
		return $rows;
	}

	/**
	 * Description list of facts; empty values are left out.
	 *
	 * @param array<string, mixed> $rows        Label => value.
	 * @param string               $extra_class Optional extra CSS class.
	 */
	public static function facts_list( array $rows, string $extra_class = '' ): string {
		$class = 'hscl-facts' . ( '' !== $extra_class ? ' ' . $extra_class : '' );
		$html  = '';
		foreach ( $rows as $label => $value ) {
			if ( '' !== (string) $value ) {
				$html .= '<div><dt>' . esc_html( (string) $label ) . '</dt><dd>' . esc_html( (string) $value ) . '</dd></div>';
			}
		}
		return '' === $html ? '' : '<dl class="' . esc_attr( $class ) . '">' . $html . '</dl>';
	}

	/**
	 * Statistics rows of a card by format for one rank group; formats without games are left out.
	 *
	 * @param array<string, mixed> $card Card.
	 * @param string               $rank Rank group.
	 * @return array<string, array<string, mixed>>
	 */
	private static function stats_columns( array $card, string $rank ): array {
		$columns = array();
		foreach ( $card['std'] ? array( 'standard', 'wild' ) : array( 'wild' ) as $format ) {
			$row = HS_Card_Library_Snapshot::stat( $format, $rank, (int) $card['dbf'] );
			if ( is_array( $row ) && $row['played'] > 0 ) {
				$columns[ $format ] = $row;
			}
		}
		return $columns;
	}

	/**
	 * Links between the rank groups that have statistics.
	 *
	 * @param array<string, mixed> $card Card.
	 * @param string               $rank Current rank group.
	 */
	private static function rank_switch( array $card, string $rank ): string {
		$ranks = '';
		foreach ( HS_Card_Library_Data::RANKS as $key => $info ) {
			if ( null === HS_Card_Library_Snapshot::stats_info( 'wild', $key ) && null === HS_Card_Library_Snapshot::stats_info( 'standard', $key ) ) {
				continue;
			}
			$url    = home_url( HS_Card_Library_Page::card_path( $card ) ) . ( HS_Card_Library_Data::DEFAULT_RANK === $key ? '' : '?rank=' . $key );
			$ranks .= '<li><a href="' . esc_url( $url ) . '"' . ( $key === $rank ? ' aria-current="true"' : '' ) . '>' . esc_html( $info[0] ) . '</a></li>';
		}
		return '' === $ranks ? '' : '<div class="hscl-links"><span class="hscl-links__label" id="hscl-rank">Ранг игроков</span><ul aria-labelledby="hscl-rank">' . $ranks . '</ul></div>';
	}

	/**
	 * Statistics of the card in each format of the chosen rank group; left out without data.
	 *
	 * @param array<string, mixed>              $card      Card.
	 * @param array<string, mixed>              $selection Selection.
	 * @param array<string,array<string,mixed>> $columns Statistics by format.
	 */
	private static function card_stats( array $card, array $selection, array $columns ): string {
		$rank   = (string) $selection['rank'];
		$switch = self::rank_switch( $card, $rank );
		if ( array() === $columns ) {
			return '' === $switch || HS_Card_Library_Data::DEFAULT_RANK === $rank ? '' : '<section class="hscl-section">' . HS_Card_Library_Render::heading( 'Статистика в колодах', 'stats' ) . $switch . '<p class="hscl-empty">В этой выборке карту почти не играют.</p></section>';
		}
		$rows = array(
			'pop'    => array( 'Доля колод с картой', static fn( $v ) => HS_Card_Library_Render::percent( $v ) ),
			'copies' => array( 'Копий в колоде', static fn( $v ) => HS_Card_Library_Render::decimal( $v, 2 ) ),
			'deck'   => array( 'Винрейт колод', static fn( $v ) => HS_Card_Library_Render::percent( $v ) ),
			'played' => array( 'Сыграна раз', static fn( $v ) => HS_Card_Library_Render::count( (int) $v ) ),
			'play'   => array( 'Винрейт, когда карту разыграли', static fn( $v ) => HS_Card_Library_Render::percent( $v ) ),
			'drawn'  => array( 'Винрейт, когда карту взяли', static fn( $v ) => HS_Card_Library_Render::percent( $v ) ),
			'keep'   => array( 'Оставляют при замене карт', static fn( $v ) => HS_Card_Library_Render::percent( $v ) ),
			'hand'   => array( 'Винрейт со стартовой руки', static fn( $v ) => HS_Card_Library_Render::percent( $v ) ),
			'turn'   => array( 'Средний ход розыгрыша', static fn( $v ) => HS_Card_Library_Render::decimal( $v, 1 ) ),
		);
		$html = '<section class="hscl-section">' . HS_Card_Library_Render::heading( 'Статистика в колодах', 'stats' ) . $switch;
		foreach ( $columns as $format => $column ) {
			$values = array();
			$meters = array();
			foreach ( $rows as $key => list( $label, $format_value ) ) {
				if ( isset( $column[ $key ] ) ) {
					$values[ $label ] = $format_value( $column[ $key ] );
					if ( str_ends_with( $values[ $label ], '%' ) ) {
						$meters[ $label ] = $column[ $key ];
					}
				}
			}
			if ( $values ) {
				$date  = (int) ( HS_Card_Library_Snapshot::stats_info( $format, $rank )['fetched'] ?? 0 );
				$html .= '<h3>' . esc_html( HS_Card_Library_Data::FORMATS[ $format ][0] ) . '</h3>';
				$html .= self::metrics( 'Рейтинговые игры, ' . mb_strtolower( HS_Card_Library_Data::RANKS[ $rank ][0] ) . ', ' . HS_Card_Library_Snapshot::default_period_label( $format, $rank ) . ', обновлено ' . HS_Card_Library_Render::date( $date ), $values, $meters );
			}
		}
		return $html . '</section>';
	}

	/**
	 * Scales repeat the visible values, so assistive technology only needs the text.
	 *
	 * @param string                    $caption Sample and date.
	 * @param array<string, string>     $values  Formatted figures.
	 * @param array<string, float|null> $meters  Percentages by label.
	 */
	public static function metrics( string $caption, array $values, array $meters ): string {
		$html = '<p class="hscl-sample">' . esc_html( $caption ) . '</p><dl class="hscl-metrics">';
		foreach ( $values as $label => $value ) {
			$html .= '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $value );
			if ( isset( $meters[ $label ] ) ) {
				$html .= '<meter aria-hidden="true" min="0" max="100" value="' . esc_attr( (string) $meters[ $label ] ) . '"></meter>';
			}
			$html .= '</dd></div>';
		}
		return $html . '</dl>';
	}

	/**
	 * Card variants and related renders come from the same snapshot as the main card.
	 *
	 * @param array<string, mixed> $card Card.
	 * @param string               $json Compact media fields.
	 */
	public static function gallery( array $card, string $json ): string {
		$data    = (array) json_decode( $json, true );
		$bg      = isset( $card['kind'] );
		$id      = (string) $card['id'];
		$gold    = self::golden_fallback( $card['kind'] ?? '', $data );
		$html    = self::variants( $id, $data );
		$details = array();
		$tokens  = '';
		$known   = ! $bg && ( ! empty( $data['related'] ) || ! empty( $data['generated'] ) ) ? HS_Card_Library_Sync::related( $id ) : array();
		foreach ( array(
			'related'   => 'Связанная карта',
			'generated' => 'Создаваемая карта',
		) as $key => $title ) {
			foreach ( $data[ $key ] ?? array() as $related ) {
				if ( ! is_string( $related ) || ! preg_match( '/^[A-Za-z0-9_]{2,40}$/D', $related ) ) {
					continue;
				}
				list( $slot, $effect ) = self::related_media( $related, $bg, $title, $known[ $related ] ?? array() );
				$tokens               .= $slot;
				$details[]             = $effect;
			}
		}
		if ( '' !== $html || '' !== $tokens ) {
			$title = '' === $tokens ? 'Иллюстрация и варианты' : 'Иллюстрации, токены и связанные карты';
			$html  = '<section class="hscl-section hscl-media">' . HS_Card_Library_Render::heading( $title ) . '<div class="hscl-gallery">' . $html . $tokens . '</div></section>';
		}
		$html   .= $gold;
		$extras  = '';
		$details = array_filter( $details );
		if ( $details ) {
			$extras .= '<details class="hscl-extra"><summary>Эффекты и иллюстрации связанных карт</summary><dl class="hscl-effects">' . implode( '', $details ) . '</dl></details>';
		}
		$extras .= self::sounds( $data['clips'] ?? array() );
		if ( ! empty( $data['patches'] ) ) {
			$changes = array();
			foreach ( $data['patches'] as $patch => $date ) {
				$changes[ 'Патч ' . $patch ] = $date;
			}
			$extras .= '<details class="hscl-extra"><summary>История обновлений карты</summary>' . self::facts_list( $changes ) . '</details>';
		}
		return '' === $extras ? $html : $html . '<div class="hscl-extras">' . $extras . '</div>';
	}

	/**
	 * Playback is opt-in. The browser need not load a single clip to show a card.
	 *
	 * @param array<string, string> $clips Validated audio filenames and cue types.
	 */
	private static function sounds( array $clips ): string {
		if ( ! $clips ) {
			return '';
		}
		$labels = array(
			'Play'    => 'Розыгрыш',
			'Attack'  => 'Атака',
			'Death'   => 'Гибель',
			'Trigger' => 'Срабатывание',
		);
		$html   = '';
		$count  = array();
		foreach ( $clips as $file => $group ) {
			$name           = $labels[ $group ] ?? 'Звук';
			$count[ $name ] = 1 + ( $count[ $name ] ?? 0 );
			$label          = $name . ' ' . $count[ $name ];
			$html          .= '<div>' . esc_html( $label ) . '<audio controls preload="none" aria-label="' . esc_attr( $label ) . '" src="' . esc_url( 'https://hearthstone.wiki.gg/images/' . $file ) . '"></audio></div>';
		}
		return '<details class="hscl-extra"><summary>Звуки карты · ' . count( $clips ) . '</summary><div class="hscl-audio">' . $html . '</div></details>';
	}

	/**
	 * Keep text and full art available without overlaying the card.
	 *
	 * @param string                $label Localized name.
	 * @param array<string, string> $token Related card data.
	 */
	private static function effect( string $label, array $token ): string {
		$art  = HS_Card_Library_Parse::image( $token['art'] ?? null );
		$text = $token['text'] ?? '';
		if ( '' === $text && '' === $art ) {
			return '';
		}
		$extra = '' === $art ? '' : '<details data-hs-lightbox><summary>Арт — ' . esc_html( $label ) . '</summary>' . HS_Card_Library_Render::image( $art, $label, 256, 256 ) . '</details>';
		return '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $text ) . $extra . '</dd></div>';
	}

	/**
	 * Keep the minion's only gold image accessible until the switch can show it.
	 *
	 * @param string               $kind Battlegrounds card type.
	 * @param array<string, mixed> $data Media for the gallery.
	 */
	private static function golden_fallback( string $kind, array &$data ): string {
		if ( ! in_array( $kind, array( 'minion', 'timewarped' ), true ) ) {
			return '';
		}
		$url = HS_Card_Library_Parse::image( $data['golden'] ?? null );
		unset( $data['golden'] );
		return '' === $url ? '' : '<details class="hscl-gold-fallback" data-hs-lightbox><summary>Золотая карта</summary>' . HS_Card_Library_Render::image( $url, 'Золотая карта', 256, 388 ) . '</details>';
	}

	/**
	 * Primary illustration and collectible variants.
	 *
	 * @param string               $id   Card ID.
	 * @param array<string, mixed> $data Parsed media.
	 */
	private static function variants( string $id, array $data ): string {
		$html   = '';
		$labels = array(
			'art'       => 'Иллюстрация',
			'golden'    => 'Золотая карта',
			'signature' => 'Особая карта',
			'diamond'   => 'Алмазная карта',
		);
		foreach ( $labels as $key => $label ) {
			$url = HS_Card_Library_Parse::image( $data[ $key ] ?? null );
			if ( 'art' === $key && '' === $url && preg_match( '/^[A-Za-z0-9_]{2,40}$/D', $id ) ) {
				$url = 'https://art.hearthstonejson.com/v1/512x/' . $id . '.jpg';
			}
			$own = 'art' !== $key && class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id, 512, $key ) : '';
			if ( '' !== $own || '' !== $url ) {
				$html .= self::picture( '' !== $own ? $own : $url, $label, $key, '' !== $own ? $url : '' );
			}
		}
		if ( ! empty( $data['special'] ) ) {
			$html .= self::picture( 'https://hearthstone.wiki.gg/images/' . $data['special'], 'Особая иллюстрация', 'art' );
		}
		return $html;
	}

	/**
	 * Use the site lightbox on the image itself for full-size variants.
	 *
	 * @param string $url   Source.
	 * @param string $label Accessible caption.
	 * @param string $kind  Unframed art or a finish shared with the version selector.
	 * @param string $spare Provider's picture behind ours.
	 */
	private static function picture( string $url, string $label, string $kind, string $spare = '' ): string {
		$art   = 'art' === $kind;
		$attrs = $art ? ' class="hscl-illustration"' : ' data-hscl-variant="' . esc_attr( $kind ) . '"';
		$image = HS_Card_Library_Render::image( $url, $label, 256, $art ? 256 : 388, false, '', '' === $spare ? null : array( $url, $spare ) );
		return '<figure' . $attrs . ' data-hs-lightbox>' . $image . '<figcaption>' . esc_html( $label ) . '</figcaption></figure>';
	}

	/**
	 * Keep effect text even for a token without artwork.
	 *
	 * @param string                $id    Validated token ID.
	 * @param bool                  $bg    Battlegrounds.
	 * @param string                $title Fallback role.
	 * @param array<string, string> $token Optional detail data.
	 * @return array{string, string}
	 */
	private static function related_media( string $id, bool $bg, string $title, array $token ): array {
		$label = $token['name'] ?? $title;
		if ( 'JAIL_EVENT_100t' === $id ) {
			unset( $token['art'] );
			return array( '', self::effect( $label, $token ) );
		}
		return array( self::token( $id, $bg, $label, $token ), self::effect( $label, $token ) );
	}

	/**
	 * Prefer a stored thumbnail. A localized render can replace a missing file even after
	 * the page runs out of proxy retries. Full-size links never reserve a proxy retry.
	 *
	 * @param string                $id    Validated token ID.
	 * @param bool                  $bg    Battlegrounds.
	 * @param string                $label Russian name or role.
	 * @param array<string, string> $token Optional detail data.
	 */
	private static function token( string $id, bool $bg, string $label, array $token ): string {
		$path   = $bg ? 'bgs' : 'render';
		$url    = 'https://art.hearthstonejson.com/v1/' . $path . '/latest/ruRU/256x/' . $id . '.png';
		$backup = HS_Card_Library_Parse::image( $token['img'] ?? null );
		$pair   = HS_Card_Library_Art::url( $url, '' === $backup );
		if ( '' !== $backup && $backup !== $pair[0] ) {
			$pair[1] = $backup;
		} elseif ( $pair[0] !== $url ) {
			$pair[1] = $url;
		}
		$hq = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id ) : '';
		if ( '' !== $hq ) {
			$pair = array( $hq, $backup ? $backup : $pair[0] );
		}
		$image = HS_Card_Library_Render::image( $url, $label, 256, 388, false, '', $pair );
		$full  = $hq ? HS_Card_Renders::url( $id, 0 ) : HS_Card_Library_Art::url( str_replace( '/ruRU/256x/', '/ruRU/512x/', $url ), false )[0];
		$zoom  = $hq ? HS_Card_Library_Render::zoom_backups( $id, $pair[1] ) : '';
		// The card shows its own name; a caption appears once the name is known.
		$named = isset( $token['name'] ) ? '' : ' hidden';
		$link  = '<a' . $zoom . ' href="' . esc_url( $full ) . '" rel="nofollow" data-hs-lightbox data-caption="' . esc_attr( $label ) . '">' . $image . '<span' . $named . '>' . esc_html( $label ) . '</span></a>';
		return '<div class="hscl-token" data-token-id="' . esc_attr( $id ) . '">' . $link . '</div>';
	}

	/**
	 * Decks whose decoded card list contains this exact DBF.
	 *
	 * @param int $dbf Constructed card.
	 */
	private static function builds( int $dbf ): string {
		$feed = class_exists( 'HS_Archetypes_Render' ) ? HS_Archetypes_Render::card_builds( $dbf ) : '';
		return '' === $feed ? '' : '<section class="hscl-section hscl-builds">' . HS_Card_Library_Render::heading( 'Колоды с этой картой' ) . $feed . '</section>';
	}

	/**
	 * Similar cards: same class and type, nearby cost, from the card's main format.
	 *
	 * @param array<string, mixed> $card Card.
	 */
	private static function similar( array $card ): string {
		$format = $card['std'] ? 'standard' : 'wild';
		$found  = array();
		foreach ( HS_Card_Library_Snapshot::class_cards( (string) $card['class'], $card['std'] ) as $other ) {
			if ( $other['dbf'] === $card['dbf'] || $other['class'] !== $card['class'] || $other['type'] !== $card['type'] || ( 'standard' === $format && ! $other['std'] ) ) {
				continue;
			}
			if ( null === $card['cost'] || null === $other['cost'] || abs( $other['cost'] - $card['cost'] ) > 1 ) {
				continue;
			}
			$other['stats'] = HS_Card_Library_Snapshot::stat( $format, HS_Card_Library_Data::DEFAULT_RANK, (int) $other['dbf'] );
			$found[]        = $other;
		}
		if ( array() === $found ) {
			return '';
		}
		usort(
			$found,
			static fn( array $a, array $b ): int => array( -( $a['stats']['pop'] ?? -1 ), $a['set'] === $card['set'] ? 0 : 1, $a['dbf'] ) <=> array( -( $b['stats']['pop'] ?? -1 ), $b['set'] === $card['set'] ? 0 : 1, $b['dbf'] )
		);
		$title = 'NEUTRAL' === $card['class'] ? 'Похожие нейтральные карты' : 'Похожие карты ' . HS_Card_Library_Data::CLASSES[ HS_Card_Library_Data::class_slug( (string) $card['class'] ) ][2];
		// A list of cards to go to: deck-list tiles leading to each card's page.
		$tiles = '';
		foreach ( array_slice( $found, 0, 12 ) as $other ) {
			$tiles .= '<li' . HS_Card_Library_Render::preview( $other ) . '>' . HS_Card_Tile::html(
				(string) $other['id'],
				(string) $other['name'],
				is_numeric( $other['cost'] ) ? (int) $other['cost'] : null,
				(string) ( $other['rarity'] ?? '' ),
				1,
				array(
					'href'     => home_url( HS_Card_Library_Page::card_path( $other ) ),
					'lightbox' => false,
				)
			) . '</li>';
		}
		return '<section class="hscl-section">' . HS_Card_Library_Render::heading( $title, 'similar' ) . '<ul class="hs-alg-tiles hscl-tiles">' . $tiles . '</ul></section>';
	}

	/**
	 * Links from a card page to related sections of the site.
	 *
	 * @param array<string, mixed>        $card Card.
	 * @param array{0: string, 1: string} $set  Set name and expansion slug.
	 * @return list<array{0: string, 1: string, 2?: string}>
	 */
	private static function card_links( array $card, array $set ): array {
		$slug   = HS_Card_Library_Data::class_slug( (string) $card['class'] );
		$format = $card['std'] ? HS_Card_Library_Page::PATH : HS_Card_Library_Page::WILD_PATH;
		$links  = array();
		if ( isset( HS_Card_Library_Data::CLASS_DECKS[ $slug ] ) ) {
			$links[] = array( '/hearthstone-top-decks/' . HS_Card_Library_Data::CLASS_DECKS[ $slug ] . '/', 'Колоды ' . HS_Card_Library_Data::CLASSES[ $slug ][2] );
			$links[] = array( HS_Card_Library_Filters::url( $format, array(), array( 'class' => $slug ) ), 'Все карты ' . HS_Card_Library_Data::CLASSES[ $slug ][2], HS_Card_Library_Render::related_art( '/standard/assemble/' ) );
		}
		if ( '' !== $card['set'] ) {
			$links[] = array( HS_Card_Library_Filters::url( $format, array(), array( 'set' => strtolower( (string) $card['set'] ) ) ), 'Карты набора «' . $set[0] . '»', HS_Card_Library_Render::band( $set[1] )[700] );
		}
		$tag = self::set_tag( $set[1] );
		if ( '' !== $tag ) {
			$links[] = array( $tag, 'Новости и гайды о наборе «' . $set[0] . '»', HS_Card_Library_Render::related_art( '/category/meta-game/' ) );
		}
		$links[] = array( $format, $card['std'] ? 'Библиотека карт Стандарта' : 'Библиотека карт Вольного' );
		return $links;
	}

	/**
	 * Link to the site tag of a set, when the expansions section knows it and the tag exists.
	 *
	 * @param string $slug Expansion slug.
	 */
	private static function set_tag( string $slug ): string {
		if ( '' === $slug || ! class_exists( 'HS_Expansions_Data' ) || ! function_exists( 'get_term_by' ) ) {
			return '';
		}
		foreach ( HS_Expansions_Data::sets() as $set ) {
			if ( $set['slug'] === $slug && '' !== (string) $set['tag'] ) {
				$term = get_term_by( 'slug', (string) $set['tag'], 'post_tag' );
				$link = $term instanceof WP_Term ? get_term_link( $term ) : '';
				return is_string( $link ) ? $link : '';
			}
		}
		return '';
	}
}
