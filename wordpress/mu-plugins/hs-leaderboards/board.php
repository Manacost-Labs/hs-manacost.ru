<?php
/**
 * Leaderboard toolbar, ranked rows and the overview of the three regions.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../hs-archetypes/render-parts.php';
require_once __DIR__ . '/../hs-card-library/render.php';
require_once __DIR__ . '/../hs-soft-nav/controls.php';
require_once __DIR__ . '/decks.php';
require_once __DIR__ . '/places.php';

/** The same row stands in the overview and in the full table. */
final class HS_Leaderboards_Board {
	public const OVERVIEW = 25;
	/** Rows a phone shows of each region. */
	private const SHORT  = 10;
	private const MONTHS = array( 'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь' );
	/** Months of year 0 before the first ladder season: season 158 is December 2026. */
	private const FIRST_SEASON = 24165;

	/**
	 * Compact shareable link. A selection with a region is always one table; without it, the overview.
	 *
	 * @param array<string,int|string> $args Selection.
	 */
	public static function url( array $args ): string {
		if ( ! empty( $args['rank'] ) ) {
			unset( $args['page'] );
		}
		$values = array_diff_assoc( $args, HS_Leaderboards_Data::selection( array() ) );
		if ( isset( $args['region'] ) ) {
			$values = array( 'region' => $args['region'] ) + $values;
		}
		return HS_Leaderboards_Page::PATH . ( $values ? '?' . http_build_query( $values, '', '&', PHP_QUERY_RFC3986 ) : '' );
	}

	/**
	 * Accessible link; tables switch without a reload.
	 *
	 * @param array<string,int|string> $args  Selection.
	 * @param string                   $text  Label.
	 * @param string                   $attrs Optional pre-escaped attributes.
	 */
	public static function link( array $args, string $text, string $attrs = '' ): string {
		// A player page loads the deck styles and scripts of its own: a normal visit.
		return '<a' . ( empty( $args['player'] ) ? ' data-hs-soft' : '' ) . ( '' !== $attrs ? ' ' . $attrs : '' ) . ' href="' . esc_url( self::url( $args ) ) . '">' . esc_html( $text ) . '</a>';
	}

	/**
	 * Mode, region, nickname, season and rank.
	 *
	 * @param array<string,int|string> $args     Selection.
	 * @param array<int,int>           $seasons  Available seasons.
	 * @param bool                     $overview Whether all regions are shown.
	 */
	public static function controls( array $args, array $seasons, bool $overview ): string {
		$keep   = '' !== $args['q'] ? array( 'q' => $args['q'] ) : array();
		$region = $overview ? array() : array( 'region' => $args['region'] );
		$mode   = array( 'mode' => $args['mode'] );
		$modes  = array();
		$tabs   = in_array( $args['mode'], HS_Leaderboards_Decks::MODES, true ) ? self::tabs( $mode + $region, (string) $args['view'] ) : '';
		foreach ( HS_Leaderboards_Data::MODES as $key => $label ) {
			$view          = in_array( $key, HS_Leaderboards_Decks::MODES, true ) ? array( 'view' => $args['view'] ) : array();
			$modes[ $key ] = array( $label, self::url( array( 'mode' => $key ) + $view + $region + $keep ) );
		}
		$mode['view'] = $args['view'];
		$regions      = array( '' => array( 'Все регионы', self::url( $mode + $keep ) ) );
		foreach ( HS_Leaderboards_Data::REGIONS as $key => $label ) {
			$regions[ $key ] = array( $label, self::url( $mode + array( 'region' => $key ) + $keep ) );
		}
		$fields = '';
		if ( $seasons ) {
			$fields = HS_Card_Library_Render::hidden(
				array(
					'mode'   => 'standard' === $args['mode'] ? '' : (string) $args['mode'],
					'region' => $overview ? '' : (string) $args['region'],
				)
			) . '<label><span>Ник игрока</span><input type="search" maxlength="32" name="q" placeholder="Найти игрока" autocomplete="off" enterkeyhint="search" value="' . esc_attr( (string) $args['q'] ) . '"></label>';
			if ( ! $overview && '' === $args['view'] ) {
				$fields .= self::table_fields( $args, $seasons );
			}
		}
		return HS_Tool_Controls::bar(
			$tabs . HS_Tool_Controls::filter( 'mode', 'Режим', $modes, (string) $args['mode'] ) . HS_Tool_Controls::filter( 'region', 'Регион', $regions, $overview ? '' : (string) $args['region'] ),
			HS_Leaderboards_Page::PATH,
			$fields
		);
	}

	/**
	 * Table or decks. The decks load the assets of the feed, so this is a normal visit and not a soft swap.
	 *
	 * @param array<string,int|string> $board Mode, and the region unless all are shown.
	 * @param string                   $view  Current view.
	 */
	private static function tabs( array $board, string $view ): string {
		$items = '';
		foreach ( array(
			''      => 'Места',
			'decks' => 'Колоды лидеров',
		) as $key => $label ) {
			$items .= '<li><a href="' . esc_url( self::url( array( 'view' => $key ) + $board ) ) . '"' . ( $key === $view ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a></li>';
		}
		return '<nav aria-label="Раздел"><ul>' . $items . '</ul></nav>';
	}

	/**
	 * Season and rank belong to one table.
	 *
	 * @param array<string,int|string> $args    Selection.
	 * @param non-empty-array<int,int> $seasons Available seasons.
	 */
	private static function table_fields( array $args, array $seasons ): string {
		$latest  = max( $seasons );
		$options = array();
		foreach ( $seasons as $id ) {
			$options[ $id === $latest ? '' : (string) $id ] = self::season( (string) $args['mode'], $id );
		}
		return HS_Card_Library_Render::select( 'season', 'Сезон', $options, $args['season'] && $args['season'] !== $latest ? (string) $args['season'] : '' )
			. '<label class="lb-place"><span>Место</span><input type="number" min="1" max="50000" name="rank" placeholder="Место" value="' . esc_attr( (string) ( $args['rank'] ? $args['rank'] : '' ) ) . '"></label>';
	}

	/**
	 * Ladder seasons are months; the other modes count theirs.
	 *
	 * @param string $mode Mode slug.
	 * @param int    $id   Season number.
	 */
	public static function season( string $mode, int $id ): string {
		if ( ! in_array( $mode, array( 'standard', 'wild' ), true ) ) {
			return 'Сезон ' . $id;
		}
		$month = $id + self::FIRST_SEASON;
		return self::MONTHS[ $month % 12 ] . ' ' . intdiv( $month, 12 );
	}

	/**
	 * Leaders of every region side by side.
	 *
	 * @param array<string,int|string> $args Selection.
	 */
	public static function overview( array $args ): string {
		$html = '';
		foreach ( HS_Leaderboards_Data::REGIONS as $region => $label ) {
			$view = HS_Leaderboards_Data::local( array( 'region' => $region ) + $args );
			if ( empty( $view['rows'] ) ) {
				continue;
			}
			$target = array(
				'mode'   => $args['mode'],
				'region' => $region,
			);
			$html  .= '<section class="lb-board">' . HS_Tool_Controls::section( $label, self::players( (int) $view['total'] ) )
				. self::rows( $target + HS_Leaderboards_Data::selection( array() ), array( 'rows' => array_slice( $view['rows'], 0, self::OVERVIEW ) ) + $view, true )
				. self::link( $target, 'Вся таблица', 'class="lb-more" aria-label="' . esc_attr( 'Вся таблица: ' . $label ) . '"' ) . '</section>';
		}
		return '' === $html ? '<p role="status">Для этого режима пока нет данных.</p>' : '<div class="lb-boards">' . $html . '</div>';
	}

	/**
	 * Players found by nickname in every region side by side.
	 *
	 * @param array<string,int|string>          $args  Selection with the search.
	 * @param array<string,array<string,mixed>> $views Validated tables by region; an empty one was not answered.
	 */
	public static function found( array $args, array $views ): string {
		$html = '';
		foreach ( $views as $region => $view ) {
			$label  = HS_Leaderboards_Data::REGIONS[ $region ];
			$total  = (int) ( $view['total'] ?? 0 );
			$target = array( 'region' => $region ) + $args;
			$html  .= '<section class="lb-board">' . HS_Tool_Controls::section( $label, $total ? self::players( $total ) : '' );
			if ( $total ) {
				$html .= self::rows( $target, $view, true )
					. ( $total > self::SHORT ? self::link( $target, 'Все найденные', 'class="lb-more' . ( $total > self::OVERVIEW ? '' : ' lb-more--phone' ) . '" aria-label="' . esc_attr( 'Все найденные: ' . $label ) . '"' ) : '' );
			} else {
				$html .= '<p>' . ( $view ? 'Никого не нашли.' : 'Не удалось загрузить.' ) . '</p>';
			}
			$html .= '</section>';
		}
		return '<div class="lb-boards">' . $html . '</div>';
	}

	/**
	 * Ranked players of a validated table.
	 *
	 * @param array<string,int|string> $args Selection the player links keep.
	 * @param array<string,mixed>      $view Validated table.
	 * @param bool                     $narrow Whether the names of the decks have no room.
	 */
	public static function rows( array $args, array $view, bool $narrow = false ): string {
		$rated    = ! empty( $view['board']['rated'] );
		$final    = ! empty( $view['board']['final'] );
		$has_days = ! isset( $view['days'] ) || ! is_array( $view['days'] ) || count( $view['days'] ) >= 2;
		$ladder   = in_array( $args['mode'], HS_Leaderboards_Decks::MODES, true );
		$faces    = $ladder ? self::faces() : array();
		$decks    = $ladder ? HS_Leaderboards_Decks::index() : array();
		$html     = '';
		foreach ( $view['rows'] as $row ) {
			$rank   = (int) $row['rank'];
			$active = $args['rank'] === $rank || $args['player'] === $row['name'];
			$face   = self::streamer( $faces, (string) $row['name'], $rank );
			$known  = $ladder && ( ! empty( $face['url'] ) || isset( $decks[ HS_Leaderboards_Decks::key( (string) $row['name'] ) ] ) );
			$html  .= '<li' . ( $rank <= 3 ? ' class="lb-top lb-top--' . $rank . '"' : '' ) . ( $active ? ' aria-current="true"' : '' ) . '><b>' . $rank . '</b>'
				. ( ! empty( $face['avatar'] ) ? HS_Card_Image::avatar( (string) $face['avatar'], (string) $row['name'], 28 ) : '' ) . self::link( array( 'player' => $row['name'] ) + $args, $row['name'] )
				. ( $known ? self::deck( array( 'player' => $row['name'] ) + $args, $narrow ) : '' )
				. ( $rated ? '<span class="lb-rating">' . esc_html( self::rating( $row['rating'] ?? null ) ) . '</span>' : '' )
				. ( $final ? '' : self::delta( $row, $has_days ) ) . '</li>';
		}
		return '<ol class="lb-list">' . $html . '</ol>';
	}

	/**
	 * Latest deck of a player as a link to all of them.
	 *
	 * @param array<string,int|string> $args   Selection with the player.
	 * @param bool                     $narrow Whether the name of the deck has no room.
	 */
	private static function deck( array $args, bool $narrow ): string {
		$deck = HS_Leaderboards_Places::deck( (string) $args['mode'], (string) $args['region'], (string) $args['player'] );
		if ( ! empty( $deck['name'] ) && class_exists( HS_Archetypes_Morph::class ) ) {
			$translated = HS_Archetypes_Morph::label( HS_Archetypes_Data::slug( $deck['name'] ) );
			if ( '' !== $translated ) {
				$deck['label'] = $translated;
			}
		}
		$label = $deck && ! $narrow ? (string) $deck['label'] : 'Колоды';
		$crest = $deck ? '<img src="' . esc_url( HS_Archetypes_Render_Parts::crest_url( (string) $deck['class'] ) ) . '" width="22" height="22" alt="" loading="lazy" decoding="async">' : '';
		return '<a class="lb-deck" href="' . esc_url( self::url( $args ) ) . '#lb-decks" title="' . esc_attr( $deck ? 'Последняя колода: ' . $deck['label'] : 'Колоды игрока' ) . '">'
			. $crest . '<span>' . esc_html( $label ) . '</span><span class="screen-reader-text">' . ( 'Колоды' === $label ? ' игрока ' : ', последняя колода игрока ' ) . esc_html( (string) $args['player'] ) . '</span></a>';
	}

	/**
	 * Known streamers by nickname.
	 *
	 * @return array<mixed>
	 */
	public static function faces(): array {
		return (array) apply_filters( 'hs_leaderboards_faces', array() );
	}

	/**
	 * Channel of a known streamer. A namesake is ruled out when they never stood this high.
	 *
	 * @param array<mixed> $faces Known streamers.
	 * @param string       $name  Player.
	 * @param int          $rank  Place in the table, 0 when unknown.
	 * @return array<string,mixed> Picture, best place, slug and page of the streamer, or nothing.
	 */
	public static function streamer( array $faces, string $name, int $rank ): array {
		$face = $faces[ HS_Leaderboards_Decks::key( $name ) ] ?? null;
		return is_array( $face ) && ! empty( $face['best'] ) && ( ! $rank || $face['best'] <= $rank ) ? $face : array();
	}

	/**
	 * Nickname without case, spaces and underscores.
	 *
	 * @param string $name Any spelling.
	 */
	public static function nick( string $name ): string {
		return str_replace( array( '_', ' ' ), '', mb_strtolower( $name ) );
	}

	/**
	 * Rating with a thin group space and a decimal comma.
	 *
	 * @param int|float|null $value Published rating.
	 */
	private static function rating( $value ): string {
		if ( null === $value ) {
			return '—';
		}
		return is_int( $value ) ? HS_Archetypes_Render_Parts::number( $value ) : str_replace( '.', ',', (string) $value );
	}

	/**
	 * Number of players in words.
	 *
	 * @param int $total Row count.
	 */
	public static function players( int $total ): string {
		return HS_Archetypes_Render_Parts::number( $total ) . ' ' . HS_Archetypes_Render_Parts::plural( $total, 'игрок', 'игрока', 'игроков' );
	}

	/**
	 * Distinguish unavailable previous-day data from genuine zero movement.
	 *
	 * @param array<string,mixed> $row      Leaderboard row.
	 * @param bool                $has_days Whether a prior snapshot day exists.
	 */
	private static function delta( array $row, bool $has_days ): string {
		$delta = $has_days && isset( $row['previous_rank'] ) ? (int) $row['previous_rank'] - (int) $row['rank'] : null;
		if ( ! $delta ) {
			$title = null === $delta ? 'Нет данных за прошлые сутки' : 'Без изменений за сутки';
			return '<span class="lb-delta lb-delta--' . ( null === $delta ? 'na' : 'same' ) . '" title="' . $title . '"></span>';
		}
		return '<span class="lb-delta lb-delta--' . ( $delta > 0 ? 'up' : 'down' ) . '" title="За сутки">' . ( $delta > 0 ? '+' : '−' ) . abs( $delta ) . '<span class="screen-reader-text"> за сутки</span></span>';
	}
}
