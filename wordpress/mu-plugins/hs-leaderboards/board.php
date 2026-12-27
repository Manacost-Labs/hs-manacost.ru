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

/** The same row stands in the overview and in the full table. */
final class HS_Leaderboards_Board {
	private const OVERVIEW = 25;
	private const MONTHS   = array( 'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь' );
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
	 * Accessible link with soft navigation.
	 *
	 * @param array<string,int|string> $args  Selection.
	 * @param string                   $text  Label.
	 * @param string                   $attrs Optional pre-escaped attributes.
	 */
	public static function link( array $args, string $text, string $attrs = '' ): string {
		return '<a data-hs-soft' . ( '' !== $attrs ? ' ' . $attrs : '' ) . ' href="' . esc_url( self::url( $args ) ) . '">' . esc_html( $text ) . '</a>';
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
		foreach ( HS_Leaderboards_Data::MODES as $key => $label ) {
			$modes[ $key ] = array( $label, self::url( array( 'mode' => $key ) + $region + $keep ) );
		}
		$regions = array( '' => array( 'Все регионы', self::url( $mode ) ) );
		foreach ( HS_Leaderboards_Data::REGIONS as $key => $label ) {
			$regions[ $key ] = array( $label, self::url( $mode + array( 'region' => $key ) + $keep ) );
		}
		$fields = '';
		if ( $seasons ) {
			$fields = HS_Card_Library_Render::hidden(
				array(
					'mode'   => 'standard' === $args['mode'] ? '' : (string) $args['mode'],
					'region' => (string) $args['region'],
				)
			) . '<label><span>Ник игрока</span><input type="search" maxlength="32" name="q" placeholder="Найти игрока" autocomplete="off" enterkeyhint="search" value="' . esc_attr( (string) $args['q'] ) . '"></label>';
			if ( ! $overview ) {
				$fields .= self::table_fields( $args, $seasons );
			}
		}
		return HS_Tool_Controls::bar(
			HS_Tool_Controls::filter( 'mode', 'Режим', $modes, (string) $args['mode'] ) . HS_Tool_Controls::filter( 'region', 'Регион', $regions, $overview ? '' : (string) $args['region'] ),
			HS_Leaderboards_Page::PATH,
			$fields
		);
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
				. self::rows( $target + HS_Leaderboards_Data::selection( array() ), array( 'rows' => array_slice( $view['rows'], 0, self::OVERVIEW ) ) + $view )
				. self::link( $target, 'Вся таблица', 'class="lb-more" aria-label="' . esc_attr( 'Вся таблица: ' . $label ) . '"' ) . '</section>';
		}
		return '' === $html ? '<p role="status">Для этого режима пока нет данных.</p>' : '<div class="lb-boards">' . $html . '</div>';
	}

	/**
	 * Ranked players of a validated table.
	 *
	 * @param array<string,int|string> $args Selection the player links keep.
	 * @param array<string,mixed>      $view Validated table.
	 */
	public static function rows( array $args, array $view ): string {
		$rated    = ! empty( $view['board']['rated'] );
		$final    = ! empty( $view['board']['final'] );
		$has_days = ! isset( $view['days'] ) || ! is_array( $view['days'] ) || count( $view['days'] ) >= 2;
		$faces    = in_array( $args['mode'], array( 'standard', 'wild' ), true ) ? (array) apply_filters( 'hs_leaderboards_faces', array() ) : array();
		$html     = '';
		foreach ( $view['rows'] as $row ) {
			$rank   = (int) $row['rank'];
			$active = $args['rank'] === $rank || $args['player'] === $row['name'];
			$html  .= '<li' . ( $rank <= 3 ? ' class="lb-top lb-top--' . $rank . '"' : '' ) . ( $active ? ' aria-current="true"' : '' ) . '><b>' . $rank . '</b>'
				. self::face( $faces, (string) $row['name'], $rank ) . self::link( array( 'player' => $row['name'] ) + $args, $row['name'] )
				. ( $rated ? '<span class="lb-rating">' . esc_html( self::rating( $row['rating'] ?? null ) ) . '</span>' : '' )
				. ( $final ? '' : self::delta( $row, $has_days ) ) . '</li>';
		}
		return '<ol class="lb-list">' . $html . '</ol>';
	}

	/**
	 * Picture of a known streamer. A namesake is ruled out when they never stood this high.
	 *
	 * @param array<mixed> $faces Best place and picture by nickname.
	 * @param string       $name  Player.
	 * @param int          $rank  Place in this table.
	 */
	private static function face( array $faces, string $name, int $rank ): string {
		$face = $faces[ self::nick( $name ) ] ?? null;
		if ( ! is_array( $face ) || empty( $face['avatar'] ) || empty( $face['best'] ) || $face['best'] > $rank ) {
			return '';
		}
		return '<img src="' . esc_url( $face['avatar'] ) . '" width="28" height="28" alt="" loading="lazy" decoding="async" referrerpolicy="no-referrer">';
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
