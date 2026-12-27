<?php
/**
 * Pieces shared by the streamer directory and profiles.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Cards, pictures and short facts. */
final class HS_Streamers_Parts extends HS_Archetypes_Render_Parts {

	/**
	 * Directory card: the streamer over the art of the favourite class and the latest decks.
	 *
	 * @param array<string,mixed> $player Public channel.
	 * @param bool                $eager  Above the fold.
	 */
	public static function card( array $player, bool $eager ): string {
		$url  = home_url( HS_Streamers_Page::path( $player['slug'] ) );
		$hero = self::favourite( $player['decks'] );
		$text = self::avatar( $player, 56 ) . '<div class="hs-stream-name"><h2>' . esc_html( $player['name'] ) . '</h2>'
			. ( null !== ( $player['followers'] ?? null ) ? '<small>' . esc_html( self::followers( (int) $player['followers'] ) ) . '</small>' : '' ) . '</div>'
			. ( ! empty( $player['best'] ) ? '<strong>#' . esc_html( self::number( (int) $player['best'] ) ) . '<small>легенда</small></strong>' : '' );
		$html = '<article class="hs-stream-card">' . HS_Tool_Controls::cover( self::hero_art( $hero, $player['slug'] ), $text, $url, self::class_file( $hero ), $eager ) . '<ul>';
		if ( ! empty( $player['live'] ) ) {
			$html .= '<li data-stream-live>' . self::live_link( $player ) . '</li>';
		}
		foreach ( array_slice( $player['decks'], 0, 3 ) as $deck ) {
			$link  = add_query_arg(
				array(
					'format' => $deck['format'],
					'class'  => $deck['class'],
				),
				$url
			);
			$html .= '<li>' . self::crest( $deck['class'], 24 ) . '<a href="' . esc_url( $link . '#hs-stream-decks' ) . '">' . esc_html( self::label( $deck ) ) . '</a>'
				. self::result( $deck, HS_Streamers_Charts::MIN_GAMES ) . self::ago( (int) $deck['played'] ) . '</li>';
		}
		return $html . '</ul></article>';
	}

	/**
	 * Row of the «Кратко» view: class, deck, date, place, result. The feed adds the copy button.
	 *
	 * @param array<string,mixed> $deck Deck record.
	 * @param string              $name Russian name.
	 * @param string              $url  Archetype page or ''.
	 */
	public static function deck_row( array $deck, string $name, string $url ): string {
		$games = (int) $deck['wins'] + (int) $deck['losses'];
		$place = (int) ( $deck['latest'] ?? $deck['peak'] ?? 0 );
		$vod   = '' === (string) ( $deck['vod'] ?? '' ) ? '' : ' · <a rel="nofollow noopener noreferrer" href="' . esc_url( (string) $deck['vod'] ) . '" title="' . esc_attr( (string) ( $deck['vod_title'] ?? '' ) ) . '">Запись</a>';
		return self::crest( $deck['class'], 36 ) . '<div class="hs-stream-deck"><h3>' . ( '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $name ) . '</a>' : esc_html( $name ) ) . '</h3>'
			. '<small>' . self::ago( (int) $deck['played'] ) . ' · ' . esc_html( HS_Streamers_Data::FORMATS[ $deck['format'] ] ) . $vod . '</small></div>'
			. '<span class="hs-stream-place">' . ( $place > 0 ? '<b>#' . esc_html( self::number( $place ) ) . '</b><small>место</small>' : '' ) . '</span>'
			. '<span class="hs-stream-games">' . ( $games > 0 ? self::result( $deck, 1 ) . '<small>' . esc_html( self::number( $games ) . ' ' . self::plural( $games, 'игра', 'игры', 'игр' ) ) . '</small>' : '' ) . '</span>';
	}

	/**
	 * Winrate in the colour of the result, or nothing for a small sample.
	 *
	 * @param array<string,mixed> $row   Wins and losses.
	 * @param int                 $least Fewest games to show.
	 */
	public static function result( array $row, int $least ): string {
		$games = (int) ( $row['wins'] ?? 0 ) + (int) ( $row['losses'] ?? 0 );
		if ( $games < $least ) {
			return '';
		}
		$winrate = (int) round( 100 * (int) $row['wins'] / $games );
		return '<em class="' . ( $winrate >= 50 ? 'is-up' : 'is-down' ) . '">' . $winrate . '%</em>';
	}

	/**
	 * «3 дн. назад» with the exact date in the tooltip; older games show the date.
	 *
	 * @param int $time Timestamp.
	 */
	public static function ago( int $time ): string {
		$days = (int) round( ( (int) strtotime( (string) wp_date( 'Y-m-d' ) ) - (int) strtotime( (string) wp_date( 'Y-m-d', $time ) ) ) / DAY_IN_SECONDS );
		$date = (string) wp_date( 'd.m.Y', $time );
		$text = array( 'сегодня', 'вчера' )[ max( 0, $days ) ] ?? ( $days < 31 ? $days . ' дн. назад' : $date );
		return '<time datetime="' . esc_attr( gmdate( 'c', $time ) ) . '" title="' . esc_attr( $date ) . '">' . esc_html( $text ) . '</time>';
	}

	/**
	 * Class of most of the decks.
	 *
	 * @param array<array-key,array<string,mixed>> $decks Decks, newest first.
	 */
	public static function favourite( array $decks ): string {
		$count = array_count_values( array_column( $decks, 'class' ) );
		arsort( $count );
		return (string) array_key_first( $count );
	}

	/**
	 * Hero picture of the class, constant for one channel.
	 *
	 * @param string $hero Class key.
	 * @param string $slug Channel.
	 */
	public static function hero_art( string $hero, string $slug ): string {
		return (string) apply_filters( 'hs_class_hero_art', self::class_file( $hero ), $hero, $slug );
	}

	/**
	 * Local class picture.
	 *
	 * @param string $hero Class key.
	 */
	private static function class_file( string $hero ): string {
		return self::category_base() . 'art/class-' . $hero . '.webp';
	}

	/**
	 * «1 262 подписчика».
	 *
	 * @param int $count Followers.
	 */
	public static function followers( int $count ): string {
		return self::number( $count ) . ' ' . self::plural( $count, 'подписчик', 'подписчика', 'подписчиков' );
	}

	/**
	 * Link to the running broadcast.
	 *
	 * @param array<string,mixed> $player Channel with its live state.
	 */
	public static function live_link( array $player ): string {
		$twitch = HS_Streamers_Data::social_links( $player )['twitch'] ?? ( 'https://www.twitch.tv/' . $player['slug'] );
		$parts  = array( 'В эфире' );
		if ( null !== ( $player['live']['viewers'] ?? null ) ) {
			$viewers = (int) $player['live']['viewers'];
			$parts[] = self::number( $viewers ) . ' ' . self::plural( $viewers, 'зритель', 'зрителя', 'зрителей' );
		}
		$parts[] = (string) ( $player['live']['title'] ?? '' );
		return '<a class="hs-stream-live" rel="nofollow noopener noreferrer" href="' . esc_url( $twitch ) . '">' . esc_html( implode( ' · ', array_filter( $parts ) ) ) . '</a>';
	}

	/**
	 * Twitch avatar or the first letter of the name.
	 *
	 * @param array<string,mixed> $player Channel.
	 * @param int                 $size   Width and height in px.
	 */
	public static function avatar( array $player, int $size ): string {
		if ( ! empty( $player['avatar'] ) ) {
			return '<img class="hs-stream-avatar" width="' . $size . '" height="' . $size . '" loading="lazy" decoding="async" referrerpolicy="no-referrer" alt="" src="' . esc_url( (string) $player['avatar'] ) . '">';
		}
		return '<span class="hs-stream-avatar" style="width:' . $size . 'px;height:' . $size . 'px" aria-hidden="true">' . esc_html( mb_strtoupper( mb_substr( (string) ( $player['name'] ?? '' ), 0, 1 ) ) ) . '</span>';
	}

	/**
	 * Russian archetype name, or the class when the deck has none.
	 *
	 * @param array<string,mixed> $deck Deck.
	 */
	public static function label( array $deck ): string {
		$name = $deck['name'];
		return '' !== $name ? (string) apply_filters( 'hs_archetypes_russian_name', $name, $name ) : HS_Archetypes_Data::CLASSES[ $deck['class'] ];
	}
}
