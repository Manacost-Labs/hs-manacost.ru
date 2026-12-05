<?php
/**
 * Battlegrounds videos: markup of the page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure HTML builders. Every value is escaped where it is printed. Without JavaScript each
 * cover and playlist entry is a plain link to the video on YouTube; video.js turns them into
 * an inline player that loads YouTube only after a click.
 */
final class HS_BG_Video_Render {

	private const WATCH = 'https://www.youtube.com/watch?v=';
	/** Videos younger than this carry the «Новое» mark. */
	public const FRESH = 3 * DAY_IN_SECONDS;

	/** Stand-in while a cover is not copied yet: never an image from YouTube. */
	private const EMPTY_COVER = '<span class="hs-bgv-cover--empty" aria-hidden="true"></span>';
	private const PLAY        = '<svg viewBox="0 0 72 72" width="72" height="72" aria-hidden="true" focusable="false"><circle class="hs-bgv-play__bg" cx="36" cy="36" r="36"/><path class="hs-bgv-play__arrow" d="M29 22.5v27L51 36z"/></svg>';
	private const YOUTUBE     = '<svg class="hs-bgv-yt" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false"><path fill="currentColor" d="M23.5 6.5a3 3 0 0 0-2.1-2.1C19.5 4 12 4 12 4s-7.5 0-9.4.4A3 3 0 0 0 .5 6.5 31 31 0 0 0 0 12a31 31 0 0 0 .5 5.5 3 3 0 0 0 2.1 2.1c1.9.4 9.4.4 9.4.4s7.5 0 9.4-.4a3 3 0 0 0 2.1-2.1A31 31 0 0 0 24 12a31 31 0 0 0-.5-5.5zM9.6 15.6V8.4l6.2 3.6z"/></svg>';
	private const NEW_TAB     = '<span class="screen-reader-text"> (откроется в новой вкладке)</span>';

	/**
	 * The page inside the Newspaper content frame.
	 *
	 * @param list<array<string, mixed>> $videos  Stored videos, newest first.
	 * @param int                        $updated Last time the list changed (unused by the markup).
	 */
	public static function page( array $videos, int $updated ): string {
		unset( $updated );
		$html = self::head();
		if ( array() === $videos ) {
			$html .= '<p class="hs-bgv-empty">Первые ролики появятся здесь в течение получаса. Пока их можно посмотреть <a href="' . esc_url( HS_BG_Video_Feed::CHANNEL . '/videos' ) . '" target="_blank" rel="noopener">на YouTube-канале' . self::NEW_TAB . '</a>.</p>';
			return self::frame( $html );
		}
		$stage = '';
		$list  = '';
		foreach ( $videos as $index => $video ) {
			$stage .= self::video( $video, 0 === $index );
			$list  .= '<li>' . self::item( $video, 0 === $index ) . '</li>';
		}
		$html .= '<div class="hs-bgv-theater">'
			. '<div class="hs-bgv-stage">' . $stage . '</div>'
			. '<aside class="hs-bgv-playlist" aria-labelledby="hs-bgv-playlist-title">'
			. '<h2 class="hs-bgv-playlist__title" id="hs-bgv-playlist-title">Все ролики <span class="hs-bgv-playlist__count">' . count( $videos ) . '</span></h2>'
			. '<ol class="hs-bgv-list">' . $list . '</ol></aside></div>';
		return self::frame( $html );
	}

	/** Page heading with the subscribe button and the way to the games feed. */
	private static function head(): string {
		$games = '';
		if ( class_exists( 'HS_BG_Games_Page' ) && ! HS_BG_Games_Page::disabled() ) {
			$games = '<a class="hs-bgv-head__link" href="' . esc_url( HS_BG_Games_Page::url() ) . '">Игры на Полях сражений</a>';
		}
		return '<header class="hs-bgv-head">'
			. '<div class="hs-bgv-head__text"><h1 class="hs-bgv__title">Видео по Полям сражений</h1>'
			. '<p class="hs-bgv__lead">Партии сильных игроков с русским дубляжом и переведёнными картами. Новые ролики с нашего YouTube-канала появляются здесь сами.</p></div>'
			. '<p class="hs-bgv-head__actions"><a class="hs-bgv-button" href="' . esc_url( HS_BG_Video_Feed::CHANNEL . '?sub_confirmation=1' ) . '" target="_blank" rel="noopener">'
			. self::YOUTUBE . 'Подписаться на канал' . self::NEW_TAB . '</a>' . $games . '</p>'
			. '</header>';
	}

	/**
	 * One video on the stage: cover that becomes the player, title, meta, summary and chapters.
	 *
	 * @param array<string, mixed> $video  Stored video.
	 * @param bool                 $active Whether it is shown first.
	 */
	public static function video( array $video, bool $active ): string {
		$id      = (string) $video['id'];
		$title   = (string) $video['title'];
		$watch   = self::WATCH . rawurlencode( $id );
		$src     = HS_BG_Video_Thumbs::url( $video, 1280 );
		$srcset  = HS_BG_Video_Thumbs::srcset( $video );
		$cover   = '' === $src ? self::EMPTY_COVER : '<img class="hs-bgv-poster__img" src="' . esc_url( $src ) . '"'
			. ( '' === $srcset ? '' : ' srcset="' . esc_attr( $srcset ) . '" sizes="(max-width: 960px) calc(100vw - 32px), 700px"' )
			. ' alt="" width="1280" height="720" decoding="async"' . ( $active ? ' fetchpriority="high"' : ' loading="lazy"' ) . '>';
		$summary = (string) ( $video['summary'] ?? '' );
		return '<article class="hs-bgv-video" id="video-' . esc_attr( $id ) . '" data-video="' . esc_attr( $id ) . '" aria-labelledby="hs-bgv-title-' . esc_attr( $id ) . '"' . ( $active ? '' : ' hidden' ) . '>'
			. '<div class="hs-bgv-player">'
			. '<a class="hs-bgv-poster" href="' . esc_url( $watch ) . '" data-play>' . $cover
			. '<span class="hs-bgv-play">' . self::PLAY . '</span><span class="screen-reader-text">Смотреть видео «' . esc_html( $title ) . '»</span></a>'
			. '</div>'
			. '<div class="hs-bgv-video__body">'
			. '<h2 class="hs-bgv-video__title" id="hs-bgv-title-' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h2>'
			. '<div class="hs-bgv-video__meta">' . self::meta( $video )
			. '<a class="hs-bgv-youtube" href="' . esc_url( $watch ) . '" target="_blank" rel="noopener">' . self::YOUTUBE . 'Смотреть на YouTube' . self::NEW_TAB . '</a></div>'
			. ( '' === $summary ? '' : '<p class="hs-bgv-video__summary">' . esc_html( $summary ) . '</p>' )
			. self::chapters( $video )
			. '</div></article>';
	}

	/**
	 * Playlist entry: a link to the video that video.js turns into a switch.
	 *
	 * @param array<string, mixed> $video  Stored video.
	 * @param bool                 $active Whether it is shown first.
	 */
	public static function item( array $video, bool $active ): string {
		$id  = (string) $video['id'];
		$src = HS_BG_Video_Thumbs::url( $video, 320 );
		return '<a class="hs-bgv-item" href="' . esc_url( self::WATCH . rawurlencode( $id ) ) . '" data-video="' . esc_attr( $id ) . '"' . ( $active ? ' aria-current="true"' : '' ) . '>'
			. '<span class="hs-bgv-item__thumb">' . ( '' === $src ? self::EMPTY_COVER : '<img src="' . esc_url( $src ) . '" alt="" width="320" height="180" loading="lazy" decoding="async">' ) . '</span>'
			. '<span class="hs-bgv-item__text"><span class="hs-bgv-item__title">' . esc_html( (string) $video['title'] ) . '</span>'
			. '<span class="hs-bgv-item__meta"><span class="hs-bgv-item__now">Смотрите сейчас</span><span class="hs-bgv-item__date">' . esc_html( self::day( (int) $video['published'] ) ) . '</span></span></span>'
			. '</a>';
	}

	/**
	 * Date, views, the original author of a dub and a «new» mark for the first days.
	 *
	 * @param array<string, mixed> $video Stored video.
	 */
	private static function meta( array $video ): string {
		$published = (int) $video['published'];
		$views     = (int) ( $video['views'] ?? 0 );
		$original  = is_array( $video['original'] ?? null ) ? $video['original'] : array();
		$author    = (string) ( $original['author'] ?? '' );
		$html      = time() - $published < self::FRESH ? '<span class="hs-bgv-new">Новое</span>' : '';
		$html     .= '<time datetime="' . esc_attr( gmdate( 'c', $published ) ) . '">' . esc_html( self::date( $published, 'j F Y' ) ) . '</time>';
		if ( $views > 0 ) {
			$html .= '<span>' . esc_html( number_format( $views, 0, ',', "\u{00A0}" ) . "\u{00A0}" . self::plural( $views, 'просмотр', 'просмотра', 'просмотров' ) ) . '</span>';
		}
		if ( '' !== $author ) {
			$url   = (string) ( $original['url'] ?? '' );
			$html .= '<span class="hs-bgv-video__credits">Оригинал: ' . ( '' !== $url
				? '<a href="' . esc_url( $url ) . '" target="_blank" rel="nofollow noopener">' . esc_html( $author ) . self::NEW_TAB . '</a>'
				: esc_html( $author ) ) . '</span>';
		}
		return $html;
	}

	/**
	 * Chapters from the description; each starts the player at its moment.
	 *
	 * @param array<string, mixed> $video Stored video.
	 */
	private static function chapters( array $video ): string {
		$chapters = is_array( $video['chapters'] ?? null ) ? $video['chapters'] : array();
		if ( array() === $chapters ) {
			return '';
		}
		$items = '';
		foreach ( $chapters as $chapter ) {
			$at     = (int) $chapter['at'];
			$items .= '<li><a href="' . esc_url( self::WATCH . rawurlencode( (string) $video['id'] ) . '&t=' . $at . 's' ) . '" data-at="' . $at . '">'
				. '<span class="hs-bgv-chapters__at">' . esc_html( self::clock( $at ) ) . '</span>'
				. '<span class="hs-bgv-chapters__label">' . esc_html( (string) $chapter['label'] ) . '</span></a></li>';
		}
		return '<details class="hs-bgv-chapters"><summary>Таймкоды <span class="hs-bgv-chapters__count">' . count( $chapters ) . '</span></summary><ol>' . $items . '</ol></details>';
	}

	/**
	 * «5 декабря», with the year only for earlier years.
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function day( int $timestamp ): string {
		return self::date( $timestamp, self::date( $timestamp, 'Y' ) === self::date( time(), 'Y' ) ? 'j F' : 'j F Y' );
	}

	/**
	 * 75 → «01:15», 3725 → «1:02:05».
	 *
	 * @param int $seconds Seconds from the start.
	 */
	public static function clock( int $seconds ): string {
		$hours = intdiv( $seconds, 3600 );
		$rest  = sprintf( '%02d:%02d', intdiv( $seconds % 3600, 60 ), $seconds % 60 );
		return $hours > 0 ? $hours . ':' . $rest : $rest;
	}

	/**
	 * Russian plural form.
	 *
	 * @param int    $count Number.
	 * @param string $one   Form for 1, 21.
	 * @param string $few   Form for 2–4, 22–24.
	 * @param string $many  Form for 0, 5–20.
	 */
	public static function plural( int $count, string $one, string $few, string $many ): string {
		$mod100 = $count % 100;
		$mod10  = $count % 10;
		if ( $mod100 >= 11 && $mod100 <= 14 ) {
			return $many;
		}
		if ( 1 === $mod10 ) {
			return $one;
		}
		return $mod10 >= 2 && $mod10 <= 4 ? $few : $many;
	}

	/**
	 * Local date in the site language.
	 *
	 * @param int    $timestamp Unix time.
	 * @param string $format    Date format.
	 */
	private static function date( int $timestamp, string $format ): string {
		$text = wp_date( $format, $timestamp );
		return false === $text ? '' : $text;
	}

	/**
	 * Newspaper content frame around the page.
	 *
	 * @param string $body Page markup.
	 */
	private static function frame( string $body ): string {
		return '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-bg-video" class="hs-bgv">' . $body . '</main></div></div></div></div>';
	}
}
