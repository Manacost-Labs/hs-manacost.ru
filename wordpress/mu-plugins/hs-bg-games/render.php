<?php
/**
 * Battlegrounds games: markup of the feed, a game page, a board and a minion.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-card-data/image.php';

/**
 * Pure HTML builders of the feed, game pages and tiers. Every value is escaped where
 * it is printed. Elements with data-card show the rendered card on hover, focus or
 * tap (games.js); minion tokens live in HS_BG_Games_Token.
 */
final class HS_BG_Games_Render {
	/**
	 * Preserve the replay ID without changing stats grouping.
	 *
	 * @param string $id Replay ID.
	 */
	public static function preview( string $id ): string {
		return class_exists( 'HS_Card_Renders' ) && HS_Card_Renders::url( $id ) ? $id : HS_BG_Games_Catalog::preview_id( $id );
	}

	/**
	 * Optional hover picture.
	 *
	 * @param string $id Preview ID.
	 */
	public static function hq( string $id ): string {
		$url = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id ) : '';
		return $url ? ' data-hq="' . esc_url( $url ) . '" data-preview-legacy="' . esc_url( self::card_image( HS_BG_Games_Catalog::preview_id( $id ), 256 ) ) . '"' : '';
	}

	/**
	 * Zoom and thumbnail with independent backups.
	 *
	 * @param string $id   Preview ID.
	 * @param int    $size Target width.
	 */
	public static function source( string $id, int $size ): string {
		$legacy = self::card_image( HS_BG_Games_Catalog::preview_id( $id ), $size );
		$url    = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id, $size ) : '';
		if ( 512 === $size ) {
			return $url ? 'href="' . esc_url( $url ) . '" data-zoom-legacy="' . esc_url( $legacy ) . '"' : 'href="' . esc_url( $legacy ) . '"';
		}
		return $url ? 'src="' . esc_url( $url ) . '"' . HS_Card_Image::attributes( $legacy ) : 'src="' . esc_url( $legacy ) . '"';
	}


	private const ART_BASE      = 'https://art.hearthstonejson.com/v1/256x/';
	private const HERO_ART      = 'https://art.hearthstonejson.com/v1/512x/';
	private const CARD_BASE     = 'https://art.hearthstonejson.com/v1/bgs/latest/ruRU/';
	private const REPLAY_BASE   = 'https://replays.firestoneapp.com/?reviewId=';
	private const ICON_GAMES    = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M2 2h12v12H2V2zm1.5 1.5v9h9v-9h-9zM5 5h6v1.5H5V5zm0 3h6v1.5H5V8zm0 3h4v1.5H5V11z"/></svg>';
	private const ICON_COPY     = '<svg class="hs-bgg-icon" viewBox="0 0 16 16" aria-hidden="true"><path d="M5 1h9v11H5V1zm1.5 1.5v8h6v-8h-6zM2 4h1.5v10.5H11V16H2V4z"/></svg>';
	private const ICON_EXTERNAL = '<svg class="hs-bgg-icon" viewBox="0 0 16 16" aria-hidden="true"><path d="M9 1h6v6h-1.5V3.56L7.53 9.53 6.47 8.47l5.97-5.97H9V1zM2 3h5v1.5H3.5v8h8V9H13v5H2V3z"/></svg>';
	private const ICON_DOWNLOAD = '<svg class="hs-bgg-icon" viewBox="0 0 16 16" aria-hidden="true"><path d="M7.25 1h1.5v8.2l2.7-2.7 1.05 1.05L8 12.06 3.5 7.55 4.55 6.5l2.7 2.7V1zM2 13.5h12V15H2v-1.5z"/></svg>';
	private const ICON_TIME     = '<svg viewBox="0 0 16 16" aria-hidden="true"><path d="M8 0a8 8 0 1 1 0 16A8 8 0 0 1 8 0zm0 1.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13zM7.25 3.5h1.5v4.2l2.9 1.7-.75 1.3-3.65-2.1V3.5z"/></svg>';

	/**
	 * Minion types: Russian label and the minion whose portrait stands for the type
	 * (the same reference minions the Firestone tracker uses for its type icons).
	 */
	public const TRIBES = array(
		'BEAST'      => array( 'Звери', 'BGS_018' ),
		'DEMON'      => array( 'Демоны', 'BG21_006' ),
		'DRAGON'     => array( 'Драконы', 'BG29_813' ),
		'ELEMENTAL'  => array( 'Элементали', 'BGS_115' ),
		'MECH'       => array( 'Механизмы', 'BGS_071' ),
		'MURLOC'     => array( 'Мурлоки', 'BGS_020' ),
		'NAGA'       => array( 'Наги', 'BG23_002' ),
		'PIRATE'     => array( 'Пираты', 'BG26_135' ),
		'QUILBOAR'   => array( 'Свинобразы', 'BG20_301' ),
		'UNDEAD'     => array( 'Нежить', 'BG25_001' ),
		'ABERRATION' => array( 'Аберрации', 'BG36_098' ),
		'ALL'        => array( 'Все типы', 'BG_TSC_069' ),
	);

	/**
	 * Feed page inside the Newspaper content frame.
	 *
	 * @param list<array<string, mixed>> $games   Games of this page.
	 * @param int                        $page    Current page number.
	 * @param int                        $pages   Page count.
	 * @param int                        $updated Last import time.
	 * @param list<array<string, mixed>> $all     Every stored game.
	 * @param array<string, mixed>       $filter  Active filter.
	 * @param int                        $found   Games matching the filter.
	 */
	public static function page( array $games, int $page, int $pages, int $updated, array $all, array $filter, int $found ): string {
		$landing = HS_BG_Games_Meta::landing( $all, $filter, $page );
		$links   = HS_BG_Games_Meta::landing_links( $all );
		$html    = HS_BG_Games_Filters::render( $all, $filter, $found );
		if ( array() === $all ) {
			$html .= '<p class="hs-bgg__empty">Партии загружаются. Загляните через несколько минут.</p>';
		} elseif ( array() === $games ) {
			$html .= '<p class="hs-bgg__empty">Таких партий пока нет. <a href="' . esc_url( HS_BG_Games_Page::url() ) . '">Показать все</a></p>';
		} else {
			$has_archived = false;
			foreach ( $games as $item ) {
				if ( ! empty( $item['archived'] ) ) {
					$has_archived = true;
					break;
				}
			}
			if ( $has_archived ) {
				$html .= '<p class="hs-bgg-archive-note">Часть финальных столов взята из архива предыдущих игр — дата каждой партии указана на карточке.</p>';
			}
			$html .= '<ol class="hs-bgg__list">';
			foreach ( $games as $game ) {
				$html .= '<li>' . self::card( $game, 'feed', $links ) . '</li>';
			}
			$html .= '</ol>' . self::pager( $page, $pages, $filter );
		}
		// Builds counted from the final boards: on the feed, build pages and hero pages, the indexed pages.
		$html .= null === $landing ? '' : HS_BG_Games_Meta::section( $all, $landing );
		return self::frame( $html, self::masthead( $all, $updated, $landing ) );
	}

	/**
	 * Feed heading in the style of the site's category pages: art band, crumbs, title, one line and two counters.
	 *
	 * @param list<array<string, mixed>>            $all     Every stored game.
	 * @param int                                   $updated Last import time.
	 * @param array{kind: string, key: string}|null $landing Landing descriptor, or null for non-landing selections.
	 */
	private static function masthead( array $all, int $updated, ?array $landing ): string {
		$stats = '';
		if ( array() !== $all ) {
			$stats .= '<li>' . self::ICON_GAMES . '<b>' . count( $all ) . '</b> ' . esc_html( HS_BG_Games_Figures::plural( count( $all ), 'партия', 'партии', 'партий' ) ) . ' в ленте</li>';
		}
		if ( $updated > 0 ) {
			$stats .= '<li>' . self::ICON_TIME . 'обновлено <b>' . esc_html( self::date( $updated ) ) . '</b></li>';
		}
		$copy  = self::masthead_copy( $landing );
		$guide = '';
		if ( null !== $landing && 'hero' === $landing['kind'] ) {
			$hero_guide = HS_BG_Games_Meta::hero_guide_link( $landing['key'] );
			if ( null !== $hero_guide ) {
				$guide = '<p class="hs-bgg-head__guide">Подробный разбор: <a href="' . esc_url( $hero_guide['url'] ) . '">' . esc_html( $hero_guide['label'] ) . '</a></p>';
			}
		}
		return '<header class="' . esc_attr( $copy['class'] ) . '">' . $copy['art']
			. '<div class="td-container hs-bgg-head__in"><div class="hs-bgg-head__text">'
			. self::crumbs( $copy['crumb'] )
			. '<h1 class="hs-bgg-head__title">' . esc_html( $copy['title'] ) . '</h1>'
			. '<p class="hs-bgg-head__desc">' . esc_html( $copy['desc'] ) . '</p>'
			. ( '' !== $stats ? '<ul class="hs-bgg-head__stats">' . $stats . '</ul>' : '' )
			. $guide
			. '</div></div></header>';
	}

	/**
	 * Heading copy, crumb and art for the feed, build pages and hero pages.
	 *
	 * @param array{kind: string, key: string}|null $landing Landing descriptor.
	 * @return array{class: string, art: string, crumb: string, title: string, desc: string}
	 */
	private static function masthead_copy( ?array $landing ): array {
		$kind = $landing['kind'] ?? 'feed';
		$key  = $landing['key'] ?? '';
		if ( 'type' === $kind && isset( self::TRIBES[ $key ], HS_BG_Games_Meta::THROUGH[ $key ] ) ) {
			return array(
				'class' => 'hs-bgg-head',
				'art'   => self::band_art(),
				'crumb' => self::TRIBES[ $key ][0],
				'title' => HS_BG_Games_Meta::build_name( $key ) . ': финальные столы',
				'desc'  => 'Финальные столы сильных игроков со сборкой через ' . HS_BG_Games_Meta::THROUGH[ $key ] . ': ключевые существа, герои и хрономальные карты.',
			);
		}
		if ( 'hero' === $kind && '' !== $key ) {
			$hero = self::hero_name( array( 'hero' => $key ) );
			return array(
				'class' => 'hs-bgg-head hs-bgg-head--hero',
				'art'   => '<img class="hs-bgg-head__art hs-bgg-head__art--hero" src="' . esc_url( self::hero_art( array( 'hero' => $key ) ) ) . '" alt="" width="512" height="512" fetchpriority="high" decoding="async" data-no-lazy="1">',
				'crumb' => $hero,
				'title' => $hero . ': сборки и финальные столы',
				'desc'  => 'Финальные столы сильных игроков за героя ' . $hero . ': типы существ, ключевые карты, хрономальные карты и путь к столу.',
			);
		}
		return array(
			'class' => 'hs-bgg-head',
			'art'   => self::band_art(),
			'crumb' => '',
			'title' => 'Сборки и финальные столы Полей сражений',
			'desc'  => 'Сборки сильных игроков: финальные столы, герои, хрономальные карты и путь к столу по уровням таверны.',
		);
	}

	/**
	 * Game page heading band: portrait, crumbs, title, badges and the picture, replay and shortcode actions.
	 *
	 * @param array<string, mixed>                                                  $game  Stored game record.
	 * @param array{tribes?: array<string, string>, heroes?: array<string, string>} $links Qualifying landing URLs.
	 */
	private static function game_head( array $game, array $links = array() ): string {
		$name = self::hero_name( $game );
		// The game's own hero fills the band, like the class art on the site's class pages.
		$art = '<img class="hs-bgg-head__art hs-bgg-head__art--hero" src="' . esc_url( self::hero_art( $game ) ) . '" alt="" width="512" height="512" fetchpriority="high" decoding="async" data-no-lazy="1">';
		return '<header class="hs-bgg-head hs-bgg-head--game">' . $art
			. '<div class="td-container hs-bgg-head__in"><div class="hs-bgg-head__game">' . self::hero_image( $game, 96 )
			. '<div class="hs-bgg-head__text">' . self::crumbs( $name )
			. '<h1 class="hs-bgg-head__title">' . esc_html( $name ) . ': путь к итоговому столу</h1>'
			. self::badges( $game, $links, true )
			. '<p class="hs-bgg-actions">' . self::download( $game )
			. '<a class="hs-bgg-button hs-bgg-button--ghost" href="' . esc_url( self::REPLAY_BASE . rawurlencode( (string) $game['id'] ) ) . '" rel="nofollow noopener" target="_blank">'
			. self::ICON_EXTERNAL . 'Смотреть реплей в Firestone<span class="screen-reader-text"> (откроется в новой вкладке)</span></a>'
			. self::copy( $game, 'hs-bgg-copy--inline' ) . '</p>'
			. '</div></div></div></header>';
	}

	/**
	 * Band art of a game page: the base hero's 512px art.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 */
	public static function hero_art( array $game ): string {
		return self::HERO_ART . rawurlencode( HS_BG_Games_Filters::hero_of( $game ) ) . '.webp';
	}

	/**
	 * Breadcrumbs of the heading band: Главная › Поля сражений › Игры (› hero on a game page).
	 *
	 * @param string $current Hero name on a game page, minion type on its page, '' on the feed.
	 */
	private static function crumbs( string $current ): string {
		$crumbs   = array( '<a href="' . esc_url( home_url( '/' ) ) . '">Главная</a>' );
		$category = get_category_by_slug( 'polya-srazhenij' );
		if ( $category instanceof WP_Term ) {
			$crumbs[] = '<a href="' . esc_url( (string) get_category_link( $category ) ) . '">' . esc_html( $category->name ) . '</a>';
		}
		$crumbs[] = '' === $current ? '<span aria-current="page">Финальные столы</span>' : '<a href="' . esc_url( HS_BG_Games_Page::url() ) . '">Финальные столы</a>';
		if ( '' !== $current ) {
			$crumbs[] = '<span aria-current="page">' . esc_html( $current ) . '</span>';
		}
		return '<nav class="hs-bgg-head__crumbs" aria-label="Вы здесь">' . implode( '<span class="hs-bgg-head__sep" aria-hidden="true">›</span>', $crumbs ) . '</nav>';
	}

	/** Battlegrounds art behind the heading band. */
	private static function band_art(): string {
		$art = HS_BG_Games_Page::asset( 'masthead-820.webp' );
		return '<picture><source media="(max-width: 767px)" srcset="' . esc_url( $art ) . '">'
			. '<source media="(min-width: 768px)" srcset="' . esc_attr( HS_BG_Games_Page::band_set() ) . '" sizes="900px">'
			. '<img class="hs-bgg-head__art" src="' . esc_url( $art ) . '" alt="" width="820" height="315" fetchpriority="high" decoding="async" data-no-lazy="1"></picture>';
	}

	/**
	 * One feed item: hero with badges, final board, chronomal cards, the picture download and the way to the
	 * game page. In an article (embed) the name is a level-3 heading and there is no shortcode button.
	 *
	 * @param array<string, mixed>                                                  $game    Stored game record.
	 * @param string                                                                $context feed|embed.
	 * @param array{tribes?: array<string, string>, heroes?: array<string, string>} $links   Qualifying landing URLs.
	 */
	public static function card( array $game, string $context = 'feed', array $links = array() ): string {
		$url   = HS_BG_Games_Page::game_url( (string) $game['id'] );
		$level = 'embed' === $context ? 'h3' : 'h2';
		$sub   = 'embed' === $context ? 'h4' : 'h3';
		return '<article class="hs-bgg-card">'
			. ( 'embed' === $context ? '' : self::copy( $game, 'hs-bgg-copy--corner' ) )
			. '<div class="hs-bgg-who">' . self::hero_image( $game, 64 )
			. '<div class="hs-bgg-who__text"><' . $level . ' class="hs-bgg-card__name"><a href="' . esc_url( $url ) . '">' . esc_html( self::hero_name( $game ) ) . '</a></' . $level . '>'
			. self::badges( $game, $links ) . '</div></div>'
			. '<div class="hs-bgg-card__body">'
			. '<div class="hs-bgg-card__board"><' . $sub . ' class="screen-reader-text">Итоговый стол</' . $sub . '>' . HS_BG_Games_Token::table( is_array( $game['final'] ) ? $game['final'] : array(), 'final' ) . '</div>'
			. '<div class="hs-bgg-card__chrono"><' . $sub . ' class="hs-bgg-label">Хрономальные карты</' . $sub . '>' . self::tiles( self::picks( $game ), $context . '-' . substr( (string) $game['id'], 0, 8 ) ) . '</div>'
			. '</div>'
			. '<p class="hs-bgg-card__foot">' . self::download( $game )
			. '<a class="hs-bgg-button" href="' . esc_url( $url ) . '" target="_blank" rel="noopener"><span>Путь к столу<span class="hs-bgg-button__more"> по уровням таверны</span></span>'
			. '<span class="screen-reader-text">: ' . esc_html( self::hero_name( $game ) ) . ' (откроется в новой вкладке)</span> <span aria-hidden="true">→</span></a></p>'
			. '</article>';
	}

	/**
	 * Hidden «copy shortcode» button; editor.js shows it after the signed-in AJAX permission check.
	 *
	 * @param array<string, mixed> $game     Stored game record.
	 * @param string               $modifier Extra class.
	 */
	public static function copy( array $game, string $modifier ): string {
		$code = '[' . HS_BG_Games_Embed::TAG . ' id="' . substr( (string) $game['id'], 0, 8 ) . '"]';
		return '<button type="button" class="hs-bgg-copy ' . esc_attr( $modifier ) . '" data-shortcode="' . esc_attr( $code ) . '" title="' . esc_attr( 'Вставьте в статью: ' . $code ) . '" hidden>'
			. self::ICON_COPY . '<span class="hs-bgg-copy__text" aria-live="polite">Скопировать шорткод</span></button>';
	}

	/**
	 * Link to the share picture of a game.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 */
	private static function download( array $game ): string {
		if ( ! HS_BG_Games_Share::enabled() ) {
			return '';
		}
		return '<a class="hs-bgg-button hs-bgg-button--quiet" href="' . esc_url( HS_BG_Games_Share::url( $game ) ) . '" download="' . esc_attr( HS_BG_Games_Share::filename( $game ) ) . '">'
			. self::ICON_DOWNLOAD . '<span class="hs-bgg-button__text">Скачать картинку</span><span class="screen-reader-text">: ' . esc_html( self::hero_name( $game ) ) . '</span></a>';
	}

	/**
	 * Game page: hero, jump links, final board, chronomal cards, statistics and the path by tavern tier.
	 *
	 * @param array<string, mixed>                                                  $game  Stored game record.
	 * @param array{tribes?: array<string, string>, heroes?: array<string, string>} $links Qualifying landing URLs.
	 */
	public static function game( array $game, array $links = array() ): string {
		$picks  = self::picks( $game );
		$tiers  = is_array( $game['tiers'] ) ? $game['tiers'] : array();
		$charts = HS_BG_Games_Charts::section( $game );
		$jumps  = array(
			'board'  => 'Итоговый стол',
			'chrono' => 'Хрономальные карты',
			'stats'  => '' === $charts ? '' : 'Статистика',
			'path'   => array() === $tiers ? '' : 'Путь по тавернам',
		);
		$nav    = '';
		foreach ( array_filter( $jumps ) as $anchor => $label ) {
			$nav .= '<li><a href="#' . esc_attr( $anchor ) . '">' . esc_html( $label ) . '</a></li>';
		}
		$html = '<nav class="hs-bgg-jump" aria-label="Разделы партии"><ul>' . $nav . '</ul></nav>';

		$html .= '<section class="hs-bgg-section hs-bgg-section--board" id="board"><h2 class="hs-bgg-section__title">Итоговый стол</h2>'
			. HS_BG_Games_Token::table( is_array( $game['final'] ) ? $game['final'] : array(), 'final' ) . '</section>';
		$html .= '<section class="hs-bgg-section hs-bgg-section--chrono" id="chrono"><h2 class="hs-bgg-section__title">Хрономальные карты</h2>'
			. ( array() === $picks ? '<p class="hs-bgg-none">В этой игре хрономальные карты не выбирались.</p>' : self::cards( $picks ) ) . '</section>';
		$html .= $charts;
		if ( array() !== $tiers ) {
			$html .= '<section class="hs-bgg-section" id="path"><h2 class="hs-bgg-section__title">Путь к столу по уровням таверны</h2>' . HS_BG_Games_Path::steps( $tiers ) . '<ol class="hs-bgg-tiers">';
			foreach ( $tiers as $tier ) {
				$html .= HS_BG_Games_Path::tier( $tier, $picks );
			}
			$html .= '</ol></section>';
		}
		return self::frame( $html, self::game_head( $game, $links ) );
	}

	/**
	 * Chronomal picks as art tiles: cropped art and name; a click opens the card in the lightbox.
	 *
	 * @param list<array{tier: int, id: string}> $picks Picks.
	 * @param string                             $group Gallery group of the lightbox.
	 */
	public static function tiles( array $picks, string $group ): string {
		if ( array() === $picks ) {
			return '<p class="hs-bgg-none">Не выбирались</p>';
		}
		$html = '<ul class="hs-bgg-tiles gallery" data-group="' . esc_attr( $group ) . '">';
		foreach ( $picks as $pick ) {
			$name    = self::chrono_name( $pick['id'] );
			$preview = self::preview( $pick['id'] );
			$html   .= '<li><a class="hs-bgg-tile" ' . self::source( $preview, 512 ) . ' data-hs-lightbox data-card="' . esc_attr( $preview ) . '"' . self::hq( $preview ) . ' data-caption="' . esc_attr( $name . ' · таверна ' . $pick['tier'] ) . '">'
				. self::crop( $pick['id'], 'hs-bgg-tile__art' )
				. '<span class="hs-bgg-tile__name">' . esc_html( $name ) . '</span></a></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Chronomal picks as full rendered cards (game page).
	 *
	 * @param list<array{tier: int, id: string}> $picks Picks.
	 */
	private static function cards( array $picks ): string {
		$html = '<ul class="hs-bgg-cards gallery">';
		foreach ( $picks as $pick ) {
			$name    = self::chrono_name( $pick['id'] );
			$preview = self::preview( $pick['id'] );
			$html   .= '<li class="hs-bgg-cards__item"><a ' . self::source( $preview, 512 ) . ' data-hs-lightbox data-caption="' . esc_attr( $name . ' · таверна ' . $pick['tier'] ) . '">'
				. '<img ' . self::source( $preview, 256 ) . ' alt="' . esc_attr( $name ) . '" width="256" height="388" loading="lazy" decoding="async"></a>'
				. '<span class="hs-bgg-cards__tier">' . self::tier_icon( $pick['tier'], 20 ) . 'Таверна ' . $pick['tier'] . '</span></li>';
		}
		return $html . '</ul>';
	}

	/**
	 * Rating and minion type badges with game icons, optional landing links, then date, turns and patch.
	 *
	 * @param array<string, mixed>                                                  $game      Stored game record.
	 * @param array{tribes?: array<string, string>, heroes?: array<string, string>} $links     Qualifying landing URLs.
	 * @param bool                                                                  $hero_link Whether to add the hero landing pill.
	 */
	private static function badges( array $game, array $links = array(), bool $hero_link = false ): string {
		$badges = '';
		if ( (int) $game['rating'] > 0 ) {
			$badges .= '<li class="hs-bgg-badge hs-bgg-badge--rating"><span class="hs-bgg-badge__crown" aria-hidden="true"></span>'
				. '<span class="screen-reader-text">Рейтинг </span>' . esc_html( number_format( (int) $game['rating'], 0, ',', "\u{00A0}" ) ) . '</li>';
		}
		$tribe_key = (string) $game['tribe'];
		$tribe     = self::TRIBES[ $tribe_key ] ?? null;
		if ( null !== $tribe ) {
			$inner   = self::crop( $tribe[1], 'hs-bgg-badge__art' ) . '<span class="screen-reader-text">Основной тип существ: </span>' . esc_html( $tribe[0] );
			$url     = $links['tribes'][ $tribe_key ] ?? '';
			$badges .= '' !== $url
				? '<li class="hs-bgg-badge hs-bgg-badge--tribe hs-bgg-badge--link"><a href="' . esc_url( $url ) . '">' . $inner . '</a></li>'
				: '<li class="hs-bgg-badge hs-bgg-badge--tribe">' . $inner . '</li>';
		}
		if ( $hero_link ) {
			$hero_url = $links['heroes'][ HS_BG_Games_Filters::hero_of( $game ) ] ?? '';
			if ( '' !== $hero_url ) {
				$badges .= '<li class="hs-bgg-badge hs-bgg-badge--hero hs-bgg-badge--link"><a href="' . esc_url( $hero_url ) . '">Все столы героя<span class="screen-reader-text">: ' . esc_html( self::hero_name( $game ) ) . '</span></a></li>';
			}
		}
		if ( ! empty( $game['archived'] ) ) {
			$badges .= '<li class="hs-bgg-badge hs-bgg-badge--archive">Архив</li>';
		}
		$meta = array( '<time datetime="' . esc_attr( gmdate( 'c', (int) $game['played_at'] ) ) . '">' . esc_html( self::date( (int) $game['played_at'] ) ) . '</time>', esc_html( self::turns( (int) $game['turns'] ) ) );
		if ( '' !== $game['patch'] ) {
			$meta[] = 'патч ' . esc_html( (string) $game['patch'] );
		}
		return '<div class="hs-bgg-badges">' . ( '' !== $badges ? '<ul>' . $badges . '</ul>' : '' )
			. '<p class="hs-bgg-meta">' . implode( ' · ', $meta ) . '</p></div>';
	}

	/**
	 * Square art cropped past the white margins some HearthstoneJSON art has.
	 *
	 * @param string $card   Card id.
	 * @param string $styles Wrapper class.
	 */
	public static function crop( string $card, string $styles ): string {
		return '<span class="hs-bgg-crop ' . esc_attr( $styles ) . '"><img src="' . esc_url( self::art( $card ) ) . '" alt="" width="256" height="256" loading="lazy" decoding="async"></span>';
	}

	/**
	 * Tavern tier shield from the game.
	 *
	 * @param int $tier Tier 1–7.
	 * @param int $size Display height.
	 */
	public static function tier_icon( int $tier, int $size ): string {
		$tier = max( 1, min( 7, $tier ) );
		return '<img class="hs-bgg-tier-icon" src="' . esc_url( HS_BG_Games_Page::asset( 'tier' . $tier . '.webp' ) ) . '" alt="" width="' . (int) round( $size * 129 / 134 ) . '" height="' . $size . '" decoding="async">';
	}

	/**
	 * Valid chronomal picks of a stored game.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 * @return list<array{tier: int, id: string}>
	 */
	private static function picks( array $game ): array {
		$picks = array();
		foreach ( is_array( $game['timewarp'] ?? null ) ? $game['timewarp'] : array() as $pick ) {
			if ( is_array( $pick ) && is_string( $pick['id'] ?? null ) && is_int( $pick['tier'] ?? null ) ) {
				$picks[] = array(
					'tier' => $pick['tier'],
					'id'   => $pick['id'],
				);
			}
		}
		return $picks;
	}

	/**
	 * Hero portrait; skins use the base hero art, like the name.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 * @param int                  $size Display size.
	 */
	private static function hero_image( array $game, int $size ): string {
		$hero = (string) preg_replace( '/_SKIN_[A-Za-z0-9]+$/D', '', (string) $game['hero'] );
		// The 96px portrait opens the game page band: above the fold, so it is never lazy-loaded.
		return '<span class="hs-bgg-crop hs-bgg-hero hs-bgg-hero--' . $size . '"><img src="' . esc_url( self::art( $hero ) ) . '" alt="" width="' . $size . '" height="' . $size . '" decoding="async"' . ( 96 === $size ? ' data-no-lazy="1"' : '' ) . '></span>';
	}

	/**
	 * Hero name or a neutral fallback.
	 *
	 * @param array<string, mixed> $game Stored game record.
	 */
	public static function hero_name( array $game ): string {
		$name = HS_BG_Games_Catalog::name( (string) $game['hero'] );
		return '' === $name ? 'Герой' : $name;
	}

	/**
	 * Keep both ends of the archive and the pages next to the current one.
	 *
	 * @param int                  $page   Current page.
	 * @param int                  $pages  Page count.
	 * @param array<string, mixed> $filter Active filter.
	 */
	private static function pager( int $page, int $pages, array $filter ): string {
		if ( $pages < 2 ) {
			return '';
		}
		$start    = max( 2, min( $page - 1, $pages - 3 ) );
		$numbers  = $pages <= 5 ? range( 1, $pages ) : array_merge( array( 1 ), range( $start, $start + 2 ), array( $pages ) );
		$previous = 0;
		$html     = '<nav class="hs-bgg-pager" aria-label="Страницы ленты"><ul>';
		foreach ( $numbers as $number ) {
			if ( $number > $previous + 1 ) {
				$html .= '<li aria-hidden="true">…</li>';
			}
			$previous = $number;
			$html    .= $number === $page
				? '<li><span aria-current="page">' . $number . '</span></li>'
				: '<li><a href="' . esc_url( HS_BG_Games_Filters::url( $filter, $number ) ) . '">' . $number . '</a></li>';
		}
		return $html . '</ul></nav>';
	}

	/**
	 * Newspaper content frame around a page body, with a full-width heading band above it.
	 * The root tells the script where rendered cards live.
	 *
	 * @param string $body Escaped page body.
	 * @param string $head Escaped heading band, or ''.
	 */
	private static function frame( string $body, string $head = '' ): string {
		return '<main id="hs-bg-games" class="hs-bgg" data-card-base="' . esc_url( self::card_base() ) . '">'
			. ( '' !== $head ? '<div class="td-container-wrap hs-bgg-headwrap">' . $head . '</div>' : '' )
			. '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content"><div class="hs-bgg-body">'
			. $body . '</div></div></div></div></div></main>';
	}

	/**
	 * Local date and time, «5 декабря, 21:52».
	 *
	 * @param int $timestamp Unix time.
	 */
	private static function date( int $timestamp ): string {
		$text = wp_date( 'j F, H:i', $timestamp );
		return false === $text ? '' : $text;
	}

	/**
	 * Name of a chronomal pick; a pick the libraries do not know yet gets a descriptive label.
	 *
	 * @param string $card Card id.
	 */
	public static function chrono_name( string $card ): string {
		$name = HS_BG_Games_Catalog::name( $card );
		if ( '' !== $name ) {
			return $name;
		}
		return false !== strpos( $card, 'HeroPower' ) ? 'Хрономальная сила героя' : 'Хрономальная карта';
	}

	/** Folder of the rendered cards the preview script loads. */
	public static function card_base(): string {
		return self::CARD_BASE . '256x/';
	}

	/**
	 * Rendered Battlegrounds card in Russian.
	 *
	 * @param string $card Card id.
	 * @param int    $size 256 or 512.
	 */
	public static function card_image( string $card, int $size ): string {
		return self::CARD_BASE . ( 512 === $size ? '512x/' : '256x/' ) . rawurlencode( $card ) . '.png';
	}

	/**
	 * Square card art.
	 *
	 * @param string $card Card id.
	 */
	public static function art( string $card ): string {
		return self::ART_BASE . rawurlencode( $card ) . '.webp';
	}

	/**
	 * «14 ходов».
	 *
	 * @param int $turns Turn count.
	 */
	private static function turns( int $turns ): string {
		$last = $turns % 10;
		$teen = $turns % 100 >= 11 && $turns % 100 <= 14;
		if ( 1 === $last && ! $teen ) {
			return $turns . ' ход';
		}
		return $turns . ( $last >= 2 && $last <= 4 && ! $teen ? ' хода' : ' ходов' );
	}
}
