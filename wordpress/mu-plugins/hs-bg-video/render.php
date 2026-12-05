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
	private const PLAY        = '<svg viewBox="0 0 68 48" width="68" height="48" aria-hidden="true" focusable="false"><path class="hs-bgv-play__bg" d="M66.5 7.7a8.5 8.5 0 0 0-6-6C55.2.3 34 .3 34 .3s-21.2 0-26.5 1.4a8.5 8.5 0 0 0-6 6C.1 13 .1 24 .1 24s0 11 1.4 16.3a8.5 8.5 0 0 0 6 6C12.8 47.7 34 47.7 34 47.7s21.2 0 26.5-1.4a8.5 8.5 0 0 0 6-6C67.9 35 67.9 24 67.9 24s0-11-1.4-16.3z"/><path class="hs-bgv-play__arrow" d="M45 24 27 14v20z"/></svg>';

	/**
	 * The page inside the Newspaper content frame.
	 *
	 * @param list<array<string, mixed>> $videos  Stored videos, newest first.
	 * @param int                        $updated Last time the list changed.
	 */
	public static function page( array $videos, int $updated ): string {
		$html = self::masthead( $videos, $updated );
		if ( array() === $videos ) {
			$html .= '<p class="hs-bgv-empty">Ролики скоро появятся: страница сама проверяет канал каждые полчаса. А пока — <a href="' . esc_url( HS_BG_Video_Feed::CHANNEL . '/videos' ) . '" target="_blank" rel="noopener">все видео на YouTube<span class="screen-reader-text"> (откроется в новой вкладке)</span></a>.</p>';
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
			. '<ol class="hs-bgv-list">' . $list . '</ol></aside></div>'
			. '<p class="hs-bgv-note">Плеер YouTube загружается только после нажатия на видео.</p>';
		return self::frame( $html );
	}

	/**
	 * Heading over Battlegrounds art, with the channel link and the size of the list.
	 *
	 * @param list<array<string, mixed>> $videos  Stored videos.
	 * @param int                        $updated Last time the list changed.
	 */
	private static function masthead( array $videos, int $updated ): string {
		$stats = '';
		if ( array() !== $videos ) {
			$stats .= '<div><dt>' . esc_html( self::plural( count( $videos ), 'ролик', 'ролика', 'роликов' ) ) . '</dt><dd>' . count( $videos ) . '</dd></div>';
			$stats .= '<div><dt>последний ролик</dt><dd>' . esc_html( self::date( (int) $videos[0]['published'], 'j F' ) ) . '</dd></div>';
		} elseif ( $updated > 0 ) {
			$stats .= '<div><dt>обновлено</dt><dd>' . esc_html( self::date( $updated, 'j F' ) ) . '</dd></div>';
		}
		$art   = '';
		$games = '';
		if ( class_exists( 'HS_BG_Games_Page' ) ) {
			$small = HS_BG_Games_Page::asset( 'masthead-820.webp' );
			$art   = '<img class="hs-bgv-masthead__art" src="' . esc_url( $small ) . '" srcset="' . esc_attr( esc_url( $small ) . ' 820w, ' . esc_url( HS_BG_Games_Page::asset( 'masthead-1640.webp' ) ) . ' 1640w' ) . '" sizes="(max-width: 1040px) 100vw, 1040px" alt="" width="820" height="315" decoding="async">';
			if ( ! HS_BG_Games_Page::disabled() ) {
				$games = '<a class="hs-bgv-masthead__link" href="' . esc_url( HS_BG_Games_Page::url() ) . '">Игры на Полях сражений <span aria-hidden="true">→</span></a>';
			}
		}
		return '<header class="hs-bgv-masthead">' . $art
			. '<div class="hs-bgv-masthead__text"><p class="hs-bgv-masthead__eyebrow">Hearthstone · Поля сражений</p>'
			. '<h1 class="hs-bgv__title">Видео по Полям сражений</h1>'
			. '<p class="hs-bgv__lead">Партии и разборы сильных игроков на русском: с дубляжом и переведёнными картами. Новые ролики с YouTube-канала Манакоста появляются здесь сами.</p>'
			. ( '' !== $stats ? '<dl class="hs-bgv-masthead__stats">' . $stats . '</dl>' : '' )
			. '<p class="hs-bgv-masthead__actions"><a class="hs-bgv-button" href="' . esc_url( HS_BG_Video_Feed::CHANNEL . '?sub_confirmation=1' ) . '" target="_blank" rel="noopener">'
			. '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" focusable="false"><path fill="currentColor" d="M23.5 6.5a3 3 0 0 0-2.1-2.1C19.5 4 12 4 12 4s-7.5 0-9.4.4A3 3 0 0 0 .5 6.5 31 31 0 0 0 0 12a31 31 0 0 0 .5 5.5 3 3 0 0 0 2.1 2.1c1.9.4 9.4.4 9.4.4s7.5 0 9.4-.4a3 3 0 0 0 2.1-2.1A31 31 0 0 0 24 12a31 31 0 0 0-.5-5.5zM9.6 15.6V8.4l6.2 3.6z"/></svg>'
			. 'Подписаться на канал<span class="screen-reader-text"> (откроется в новой вкладке)</span></a>' . $games . '</p>'
			. '</div></header>';
	}

	/**
	 * One video on the stage: cover that becomes the player, title, meta, summary, credits and chapters.
	 *
	 * @param array<string, mixed> $video  Stored video.
	 * @param bool                 $active Whether it is shown first.
	 */
	public static function video( array $video, bool $active ): string {
		$id       = (string) $video['id'];
		$title    = (string) $video['title'];
		$watch    = self::WATCH . rawurlencode( $id );
		$src      = HS_BG_Video_Thumbs::url( $video, 1280 );
		$srcset   = HS_BG_Video_Thumbs::srcset( $video );
		$cover    = '' === $src ? self::EMPTY_COVER : '<img class="hs-bgv-poster__img" src="' . esc_url( $src ) . '"'
			. ( '' === $srcset ? '' : ' srcset="' . esc_attr( $srcset ) . '" sizes="(max-width: 960px) calc(100vw - 32px), 680px"' )
			. ' alt="" width="1280" height="720" decoding="async"' . ( $active ? ' fetchpriority="high"' : ' loading="lazy"' ) . '>';
		$summary  = (string) ( $video['summary'] ?? '' );
		$original = is_array( $video['original'] ?? null ) ? $video['original'] : array();
		$credits  = '';
		if ( '' !== (string) ( $original['author'] ?? '' ) ) {
			$author  = esc_html( (string) $original['author'] );
			$credits = '<p class="hs-bgv-video__credits">Оригинал — ' . ( '' !== (string) ( $original['url'] ?? '' )
				? '<a href="' . esc_url( (string) $original['url'] ) . '" target="_blank" rel="nofollow noopener">' . $author . '<span class="screen-reader-text"> (откроется в новой вкладке)</span></a>'
				: $author ) . '</p>';
		}
		return '<article class="hs-bgv-video" id="video-' . esc_attr( $id ) . '" data-video="' . esc_attr( $id ) . '" aria-labelledby="hs-bgv-title-' . esc_attr( $id ) . '"' . ( $active ? '' : ' hidden' ) . '>'
			. '<div class="hs-bgv-player">'
			. '<a class="hs-bgv-poster" href="' . esc_url( $watch ) . '" data-play>' . $cover
			. '<span class="hs-bgv-play">' . self::PLAY . '</span><span class="screen-reader-text">Смотреть видео «' . esc_html( $title ) . '»</span></a>'
			. '</div>'
			. '<div class="hs-bgv-video__body">'
			. '<p class="hs-bgv-video__meta">' . self::meta( $video ) . '</p>'
			. '<h2 class="hs-bgv-video__title" id="hs-bgv-title-' . esc_attr( $id ) . '">' . esc_html( $title ) . '</h2>'
			. ( '' === $summary ? '' : '<p class="hs-bgv-video__summary">' . esc_html( $summary ) . '</p>' )
			. $credits
			. self::chapters( $video )
			. '<p class="hs-bgv-video__actions"><a class="hs-bgv-youtube" href="' . esc_url( $watch ) . '" target="_blank" rel="noopener">Смотреть на YouTube<span class="screen-reader-text"> (откроется в новой вкладке)</span> <span aria-hidden="true">↗</span></a></p>'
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
			. '<span class="hs-bgv-item__thumb">' . ( '' === $src ? self::EMPTY_COVER : '<img src="' . esc_url( $src ) . '" alt="" width="320" height="180" loading="lazy" decoding="async">' )
			. '<span class="hs-bgv-item__now" aria-hidden="true">Сейчас</span></span>'
			. '<span class="hs-bgv-item__text"><span class="hs-bgv-item__title">' . esc_html( (string) $video['title'] ) . '</span>'
			. '<span class="hs-bgv-item__meta">' . esc_html( self::date( (int) $video['published'], 'j F Y' ) ) . '</span></span>'
			. '</a>';
	}

	/**
	 * Date, views and a «new» mark for the first days.
	 *
	 * @param array<string, mixed> $video Stored video.
	 */
	private static function meta( array $video ): string {
		$published = (int) $video['published'];
		$views     = (int) ( $video['views'] ?? 0 );
		$parts     = array( '<time datetime="' . esc_attr( gmdate( 'c', $published ) ) . '">' . esc_html( self::date( $published, 'j F Y' ) ) . '</time>' );
		if ( $views > 0 ) {
			$parts[] = '<span>' . esc_html( number_format( $views, 0, ',', "\u{00A0}" ) . "\u{00A0}" . self::plural( $views, 'просмотр', 'просмотра', 'просмотров' ) ) . '</span>';
		}
		return ( time() - $published < self::FRESH ? '<span class="hs-bgv-new">Новое</span>' : '' ) . implode( '<span class="hs-bgv-dot" aria-hidden="true">·</span>', $parts );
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
