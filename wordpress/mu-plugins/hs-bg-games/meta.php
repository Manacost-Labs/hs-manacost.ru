<?php
/**
 * Battlegrounds games: what the stored final boards say about current builds and heroes.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Builds, heroes and chronomal picks counted over the stored games: visible content for the feed,
 * minion-type pages (?type=beast) and hero pages (?hero=BG37_HERO_300), which answer «какие сборки
 * сейчас сильны» and «как играть за героя» from real final boards, not from opinion.
 *
 * @phpstan-type Landing array{kind: string, key: string}
 * @phpstan-type LandingEntry array{kind: string, key: string, url: string, lastmod: int, count: int}
 */
final class HS_BG_Games_Meta {

	/** Games a minion type needs before its selection is a landing page. */
	public const MIN_TRIBE = 3;

	/** Games a named hero needs before its selection is a landing page. */
	public const MIN_HERO = 3;

	/** «Сборка через …» of each minion type. */
	public const THROUGH = array(
		'BEAST'      => 'Зверей',
		'DEMON'      => 'Демонов',
		'DRAGON'     => 'Драконов',
		'ELEMENTAL'  => 'Элементалей',
		'MECH'       => 'Механизмы',
		'MURLOC'     => 'Мурлоков',
		'NAGA'       => 'Наг',
		'PIRATE'     => 'Пиратов',
		'QUILBOAR'   => 'Свинобразов',
		'UNDEAD'     => 'Нежить',
		'ABERRATION' => 'Аберраций',
	);

	/** Editorial hero guide paths mapped by base hero card id. */
	public const HERO_GUIDES = array(
		'BG37_HERO_301' => array(
			'path'  => '/gajd-po-vechnosu-na-polyah-srazhenij/',
			'label' => 'гайд по Вечносу на Полях сражений',
		),
	);

	/**
	 * Editorial guide link for a base hero id, if one exists.
	 *
	 * @param string $hero Base hero card id.
	 * @return array{url: string, label: string}|null
	 */
	public static function hero_guide_link( string $hero ): ?array {
		$entry = self::HERO_GUIDES[ $hero ] ?? null;
		if ( null === $entry ) {
			return null;
		}
		return array(
			'url'   => home_url( $entry['path'] ),
			'label' => $entry['label'],
		);
	}

	/**
	 * Landing page of a request: feed, qualifying minion type, qualifying named hero, or null.
	 *
	 * @param list<array<string, mixed>> $games  Stored games.
	 * @param array<string, mixed>       $filter Request filter.
	 * @param int                        $page   Feed page.
	 * @phpstan-return Landing|null
	 * @return array{kind: string, key: string}|null
	 */
	public static function landing( array $games, array $filter, int $page ): ?array {
		if ( 1 !== $page || $filter['rating'] > 0 ) {
			return null;
		}
		$type = (string) $filter['type'];
		$hero = (string) $filter['hero'];
		if ( '' !== $type && '' !== $hero ) {
			return null;
		}
		if ( '' === $type && '' === $hero ) {
			return array(
				'kind' => 'feed',
				'key'  => '',
			);
		}
		if ( '' !== $type ) {
			$count = count( array_filter( $games, static fn( array $game ): bool => $game['tribe'] === $type ) );
			return isset( self::THROUGH[ $type ] ) && $count >= self::MIN_TRIBE
				? array(
					'kind' => 'type',
					'key'  => $type,
				)
				: null;
		}
		if ( '' === HS_BG_Games_Catalog::name( $hero ) ) {
			return null;
		}
		$count = count( HS_BG_Games_Sync::games_for_hero( $hero, $games ) );
		return $count >= self::MIN_HERO
			? array(
				'kind' => 'hero',
				'key'  => $hero,
			)
			: null;
	}

	/**
	 * Every indexable landing page of the feed (feed, qualifying minion types, qualifying named heroes).
	 *
	 * Uses the same hero archive fallback as landing() so the sitemap and page robots never diverge.
	 *
	 * @param list<array<string, mixed>> $games Stored games.
	 * @phpstan-return list<LandingEntry>
	 * @return array<int, array{kind: string, key: string, url: string, lastmod: int, count: int}>
	 */
	public static function landings( array $games ): array {
		if ( array() === $games ) {
			return array();
		}
		$tribes    = array();
		$hero_keys = array();
		$latest    = 0;
		foreach ( $games as $game ) {
			$played = (int) ( $game['played_at'] ?? 0 );
			$latest = max( $latest, $played );
			$tribe  = (string) ( $game['tribe'] ?? '' );
			if ( isset( self::THROUGH[ $tribe ] ) ) {
				$tribes[ $tribe ]['count']   = ( $tribes[ $tribe ]['count'] ?? 0 ) + 1;
				$tribes[ $tribe ]['lastmod'] = max( $tribes[ $tribe ]['lastmod'] ?? 0, $played );
			}
			$hero = HS_BG_Games_Filters::hero_of( $game );
			if ( HS_BG_Games_Replay::valid_id( $hero ) && '' !== HS_BG_Games_Catalog::name( $hero ) ) {
				$hero_keys[ $hero ] = true;
			}
		}
		foreach ( array_keys( HS_BG_Games_Sync::hero_archive() ) as $archived_hero ) {
			if ( HS_BG_Games_Replay::valid_id( $archived_hero ) && '' !== HS_BG_Games_Catalog::name( $archived_hero ) ) {
				$hero_keys[ $archived_hero ] = true;
			}
		}
		$heroes = array();
		foreach ( array_keys( $hero_keys ) as $hero ) {
			$hero_games = HS_BG_Games_Sync::games_for_hero( $hero, $games );
			$lastmod    = 0;
			foreach ( $hero_games as $item ) {
				$lastmod = max( $lastmod, (int) ( $item['played_at'] ?? 0 ) );
			}
			$heroes[ $hero ] = array(
				'count'   => count( $hero_games ),
				'lastmod' => $lastmod,
			);
		}
		$entries = array(
			array(
				'kind'    => 'feed',
				'key'     => '',
				'url'     => HS_BG_Games_Page::url(),
				'lastmod' => $latest,
				'count'   => count( $games ),
			),
		);
		$entries = array_merge( $entries, self::sorted_landings( $tribes, 'type', self::MIN_TRIBE ) );
		return array_merge( $entries, self::sorted_landings( $heroes, 'hero', self::MIN_HERO ) );
	}

	/**
	 * Quick lookup of landing URLs by minion type and base hero id.
	 *
	 * @param list<array<string, mixed>> $games Stored games.
	 * @return array{tribes: array<string, string>, heroes: array<string, string>}
	 */
	public static function landing_links( array $games ): array {
		$links = array(
			'tribes' => array(),
			'heroes' => array(),
		);
		foreach ( self::landings( $games ) as $entry ) {
			if ( 'type' === $entry['kind'] ) {
				$links['tribes'][ $entry['key'] ] = $entry['url'];
			} elseif ( 'hero' === $entry['kind'] ) {
				$links['heroes'][ $entry['key'] ] = $entry['url'];
			}
		}
		return $links;
	}

	/**
	 * Games belonging to a landing page.
	 *
	 * @param list<array<string, mixed>>       $all     Every stored game.
	 * @param array{kind: string, key: string} $landing Landing descriptor.
	 * @return list<array<string, mixed>>
	 */
	public static function games_of( array $all, array $landing ): array {
		if ( 'type' === $landing['kind'] ) {
			return array_values( array_filter( $all, static fn( array $game ): bool => $game['tribe'] === $landing['key'] ) );
		}
		if ( 'hero' === $landing['kind'] ) {
			return HS_BG_Games_Sync::games_for_hero( $landing['key'], $all );
		}
		return $all;
	}

	/**
	 * Patch of the newest game, «37.2», or ''.
	 *
	 * @param list<array<string, mixed>> $games Stored games, newest first.
	 */
	public static function patch( array $games ): string {
		$patch = array() === $games ? '' : (string) ( $games[0]['patch'] ?? '' );
		return 1 === preg_match( '/^\d{1,3}\.\d{1,3}(?:\.\d{1,3})?$/D', $patch ) ? $patch : '';
	}

	/**
	 * «Сборка через Зверей» / «Сборки» for titles.
	 *
	 * @param string $type Minion type key, '' for all.
	 */
	public static function build_name( string $type ): string {
		return isset( self::THROUGH[ $type ] ) ? 'Сборка через ' . self::THROUGH[ $type ] : 'Сборки';
	}

	/**
	 * Counted builds, heroes, chronomal picks and overall board averages.
	 *
	 * @param list<array<string, mixed>> $games Games to count.
	 * @return array{games: int, tribes: array<string, array{count: int, rating: int, power: int, minions: list<string>}>, heroes: array<string, int>, picks: array<string, int>, rating: array{0: int, 1: int}, overall: array{count: int, rating: int, power: int, minions: list<string>}}
	 */
	public static function stats( array $games ): array {
		$tribes  = array();
		$heroes  = array();
		$picks   = array();
		$ratings = array();
		foreach ( $games as $game ) {
			$tribe                       = (string) $game['tribe'];
			$tribes[ $tribe ]['games'][] = $game;
			$hero                        = HS_BG_Games_Filters::hero_of( $game );
			$heroes[ $hero ]             = ( $heroes[ $hero ] ?? 0 ) + 1;
			foreach ( is_array( $game['timewarp'] ?? null ) ? $game['timewarp'] : array() as $pick ) {
				$card           = HS_BG_Games_Catalog::preview_id( (string) ( $pick['id'] ?? '' ) );
				$picks[ $card ] = ( $picks[ $card ] ?? 0 ) + 1;
			}
			if ( (int) $game['rating'] > 0 ) {
				$ratings[] = (int) $game['rating'];
			}
		}
		$summary = array();
		foreach ( $tribes as $tribe => $group ) {
			$summary[ $tribe ] = self::group_stats( $group['games'] );
		}
		uasort( $summary, static fn( array $left, array $right ): int => $right['count'] <=> $left['count'] );
		arsort( $heroes );
		arsort( $picks );
		return array(
			'games'   => count( $games ),
			'tribes'  => $summary,
			'heroes'  => $heroes,
			'picks'   => $picks,
			'rating'  => array() === $ratings ? array( 0, 0 ) : array( min( $ratings ), max( $ratings ) ),
			'overall' => self::group_stats( $games, 5 ),
		);
	}

	/**
	 * Visible summary under the feed, a minion-type page or a hero page.
	 *
	 * @param list<array<string, mixed>>       $all     Every stored game.
	 * @param array{kind: string, key: string} $landing Landing descriptor.
	 */
	public static function section( array $all, array $landing ): string {
		$games = self::games_of( $all, $landing );
		$min   = 'hero' === $landing['kind'] ? self::MIN_HERO : self::MIN_TRIBE;
		if ( count( $games ) < $min ) {
			return '';
		}
		$stats = self::stats( $games );
		$links = self::landing_links( $all );
		$patch = self::patch( $all );
		$grid  = self::section_grid( $landing, $stats, $links );
		return '<section class="hs-bgg-section hs-bgg-builds" id="meta"><h2 class="hs-bgg-section__title">' . esc_html( self::section_title( $landing, $patch ) ) . '</h2>'
			. '<p class="hs-bgg-builds__lead">' . esc_html( self::lead( $stats, $landing ) ) . '</p>'
			. ( 'feed' === $landing['kind'] ? '<p>Доли рассчитаны по финальным столам сильных игроков. По ним нельзя судить о шансе победы во всех партиях.</p>' : '' )
			. '<div class="hs-bgg-builds__grid">' . $grid . '</div>' . self::guides( $landing ) . '</section>';
	}

	/**
	 * Filter and sort qualifying type or hero landing entries.
	 *
	 * @param array<string, array{count: int, lastmod: int}> $bucket Count and lastmod per key.
	 * @param string                                         $kind   type|hero.
	 * @param int                                            $min    Minimum games.
	 * @phpstan-return list<LandingEntry>
	 * @return array<int, array{kind: string, key: string, url: string, lastmod: int, count: int}>
	 */
	private static function sorted_landings( array $bucket, string $kind, int $min ): array {
		$items = array();
		foreach ( $bucket as $key => $row ) {
			if ( $row['count'] < $min ) {
				continue;
			}
			$items[] = array(
				'kind'    => $kind,
				'key'     => (string) $key,
				'url'     => HS_BG_Games_Filters::url(
					array(
						'hero'   => 'hero' === $kind ? (string) $key : '',
						'type'   => 'type' === $kind ? (string) $key : '',
						'rating' => 0,
					)
				),
				'lastmod' => $row['lastmod'],
				'count'   => $row['count'],
			);
		}
		usort(
			$items,
			static function ( array $left, array $right ): int {
				$by_count = $right['count'] <=> $left['count'];
				return 0 !== $by_count ? $by_count : strcmp( $left['key'], $right['key'] );
			}
		);
		return $items;
	}

	/**
	 * Games count, average rating and final strength, and most frequent final minions of a group.
	 *
	 * @param list<array<string, mixed>> $games Games of the group.
	 * @param int                        $limit Number of top minions to keep.
	 * @return array{count: int, rating: int, power: int, minions: list<string>}
	 */
	private static function group_stats( array $games, int $limit = 3 ): array {
		$ratings = array();
		$powers  = array();
		$minions = array();
		foreach ( $games as $game ) {
			if ( (int) $game['rating'] > 0 ) {
				$ratings[] = (int) $game['rating'];
			}
			$power = 0;
			foreach ( is_array( $game['final'] ?? null ) ? $game['final'] : array() as $minion ) {
				$power += (int) ( $minion['a'] ?? 0 ) + (int) ( $minion['h'] ?? 0 );
				$card   = HS_BG_Games_Catalog::preview_id( (string) ( $minion['id'] ?? '' ) );
				// A card counts once per board: «in how many final boards», not how many copies.
				$minions[ $card ][ (string) $game['id'] ] = true;
			}
			$powers[] = $power;
		}
		$minions = array_map( 'count', $minions );
		arsort( $minions );
		return array(
			'count'   => count( $games ),
			'rating'  => (int) round( array_sum( $ratings ) / max( 1, count( $ratings ) ) ),
			'power'   => (int) round( array_sum( $powers ) / max( 1, count( $powers ) ) ),
			'minions' => array_slice( array_map( 'strval', array_keys( $minions ) ), 0, $limit ),
		);
	}

	/**
	 * Section heading for feed, build or hero landing page.
	 *
	 * @param array{kind: string, key: string} $landing Landing descriptor.
	 * @param string                           $patch   Patch string or ''.
	 */
	private static function section_title( array $landing, string $patch ): string {
		if ( 'type' === $landing['kind'] ) {
			return self::build_name( $landing['key'] ) . ': что стоит в финальных столах';
		}
		if ( 'hero' === $landing['kind'] ) {
			return HS_BG_Games_Render::hero_name( array( 'hero' => $landing['key'] ) ) . ': сборки в финальных столах';
		}
		return 'Сборки' . ( '' !== $patch ? ' патча ' . $patch : '' ) . ' по финальным столам';
	}

	/**
	 * Blocks inside the #meta grid for each landing kind.
	 *
	 * @param array{kind: string, key: string}                                    $landing Landing descriptor.
	 * @param array<string, mixed>                                                $stats   Counted stats.
	 * @param array{tribes: array<string, string>, heroes: array<string, string>} $links   Landing links of the whole feed.
	 */
	private static function section_grid( array $landing, array $stats, array $links ): string {
		if ( 'type' === $landing['kind'] ) {
			$row = $stats['tribes'][ $landing['key'] ] ?? null;
			return self::minions_list( is_array( $row ) ? $row['minions'] : array(), $row )
				. self::ranked( 'Чаще всего герои', $stats['heroes'], $links['heroes'], 'hero' )
				. self::ranked( 'Чаще всего хрономальные карты', $stats['picks'], array(), 'pick' );
		}
		if ( 'hero' === $landing['kind'] ) {
			return self::tribes_table( $stats, $links['tribes'], 'Через какие типы существ играют' )
				. self::minions_list( $stats['overall']['minions'], $stats['overall'] )
				. self::ranked( 'Чаще всего хрономальные карты', $stats['picks'], array(), 'pick' );
		}
		return self::tribes_table( $stats, $links['tribes'], 'Типы существ в финальных столах' )
			. self::ranked( 'Чаще всего герои', $stats['heroes'], $links['heroes'], 'hero' )
			. self::ranked( 'Чаще всего хрономальные карты', $stats['picks'], array(), 'pick' );
	}

	/**
	 * One factual sentence about the counted games.
	 *
	 * @param array<string, mixed>             $stats   Counted stats.
	 * @param array{kind: string, key: string} $landing Landing descriptor.
	 */
	private static function lead( array $stats, array $landing ): string {
		$count = $stats['games'] . ' ' . HS_BG_Games_Figures::plural( $stats['games'], 'финальный стол', 'финальных стола', 'финальных столов' );
		$range = $stats['rating'][0] > 0 ? 'рейтинг игроков от ' . number_format( $stats['rating'][0], 0, ',', "\u{00A0}" ) . ' до ' . number_format( $stats['rating'][1], 0, ',', "\u{00A0}" ) : '';
		if ( 'type' === $landing['kind'] ) {
			return 'В ленте ' . $count . ' со сборкой через ' . self::THROUGH[ $landing['key'] ] . ( '' !== $range ? ', ' . $range : '' ) . '.';
		}
		$top = array();
		foreach ( $stats['tribes'] as $tribe => $row ) {
			if ( isset( self::THROUGH[ $tribe ] ) ) {
				$top[] = self::THROUGH[ $tribe ] . ' (' . self::share( $row['count'], $stats['games'] ) . ')';
				if ( 3 === count( $top ) ) {
					break;
				}
			}
		}
		if ( 'hero' === $landing['kind'] ) {
			$hero = HS_BG_Games_Render::hero_name( array( 'hero' => $landing['key'] ) );
			return 'В ленте ' . $count . ' за героя ' . $hero . ( '' !== $range ? ', ' . $range : '' ) . '.'
				. ( array() !== $top ? ' Чаще всего играют через ' . implode( ', ', $top ) . '.' : '' );
		}
		return 'В ленте ' . $count . ( '' !== $range ? ', ' . $range : '' ) . '.'
			. ( array() !== $top ? ' Чаще всего встречаются сборки через ' . implode( ', ', $top ) . '.' : '' );
	}

	/**
	 * Every minion type with its share, average rating, final strength and key minions; types with a page link to it.
	 *
	 * @param array<string, mixed>  $stats       Counted stats.
	 * @param array<string, string> $tribe_links Qualifying minion type => URL.
	 * @param string                $heading     Table heading.
	 */
	private static function tribes_table( array $stats, array $tribe_links, string $heading ): string {
		$rows = '';
		foreach ( $stats['tribes'] as $tribe => $row ) {
			$label = HS_BG_Games_Render::TRIBES[ $tribe ][0] ?? '';
			if ( '' === $label ) {
				continue;
			}
			$url   = $tribe_links[ $tribe ] ?? '';
			$name  = '' !== $url ? '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>' : esc_html( $label );
			$rows .= '<tr><th scope="row">' . $name . '</th><td>' . esc_html( self::share( $row['count'], $stats['games'] ) ) . '</td>'
				. '<td>' . esc_html( number_format( $row['rating'], 0, ',', "\u{00A0}" ) ) . '</td><td>' . esc_html( number_format( $row['power'], 0, ',', "\u{00A0}" ) ) . '</td>'
				. '<td>' . esc_html( implode( ', ', array_filter( array_map( array( HS_BG_Games_Catalog::class, 'name' ), $row['minions'] ) ) ) ) . '</td></tr>';
		}
		if ( '' === $rows ) {
			return '';
		}
		return '<div class="hs-bgg-builds__block hs-bgg-builds__block--wide"><h3 class="hs-bgg-label">' . esc_html( $heading ) . '</h3>'
			. '<div class="hs-bgg-builds__scroll"><table class="hs-bgg-builds__table"><thead><tr><th scope="col">Тип</th><th scope="col">Доля</th><th scope="col">Средний рейтинг</th><th scope="col">Сила стола</th><th scope="col">Ключевые существа</th></tr></thead><tbody>'
			. $rows . '</tbody></table></div></div>';
	}

	/**
	 * Key minions of one build or hero with art; the card shows on hover.
	 *
	 * @param array<int, string>        $minions Card ids.
	 * @param array<string, mixed>|null $row     Counted row of the group.
	 * @phpstan-param list<string> $minions
	 */
	private static function minions_list( array $minions, ?array $row ): string {
		$items = '';
		foreach ( $minions as $card ) {
			$name = HS_BG_Games_Catalog::name( $card );
			if ( '' !== $name ) {
				$items .= '<li data-card="' . esc_attr( $card ) . '" tabindex="0">' . HS_BG_Games_Render::crop( $card, 'hs-bgg-builds__art' ) . '<span>' . esc_html( $name ) . '</span></li>';
			}
		}
		if ( '' === $items ) {
			return '';
		}
		$parts = array();
		if ( null !== $row && (int) $row['rating'] > 0 ) {
			$parts[] = 'Средний рейтинг ' . number_format( (int) $row['rating'], 0, ',', "\u{00A0}" );
		}
		if ( null !== $row && (int) $row['power'] > 0 ) {
			$parts[] = ( array() === $parts ? 'Сила стола ' : 'сила стола ' ) . number_format( (int) $row['power'], 0, ',', "\u{00A0}" );
		}
		$note = array() === $parts ? '' : '<p class="hs-bgg-builds__note">' . esc_html( implode( ', ', $parts ) . '.' ) . '</p>';
		return '<div class="hs-bgg-builds__block"><h3 class="hs-bgg-label">Ключевые существа</h3><ol class="hs-bgg-builds__list">' . $items . '</ol>' . $note . '</div>';
	}

	/**
	 * Top heroes or chronomal picks with how many final boards they appear in.
	 * Heroes link to their indexable landing page when one exists; thin heroes stay plain text.
	 *
	 * @param string                $label      Heading.
	 * @param array<string, int>    $counts     Card id => games.
	 * @param array<string, string> $hero_links Qualifying hero id => URL.
	 * @param string                $kind       hero|pick.
	 */
	private static function ranked( string $label, array $counts, array $hero_links, string $kind ): string {
		$items = '';
		foreach ( array_slice( $counts, 0, 5, true ) as $card => $count ) {
			$card   = (string) $card;
			$name   = 'hero' === $kind ? HS_BG_Games_Render::hero_name( array( 'hero' => $card ) ) : HS_BG_Games_Render::chrono_name( $card );
			$text   = '<span>' . esc_html( $name ) . '</span><span class="hs-bgg-builds__count">' . (int) $count . '</span>';
			$link   = 'hero' === $kind ? ( $hero_links[ $card ] ?? '' ) : '';
			$items .= '<li data-card="' . esc_attr( $card ) . '"' . ( '' === $link ? ' tabindex="0"' : '' ) . '>' . HS_BG_Games_Render::crop( $card, 'hs-bgg-builds__art' )
				. ( '' === $link ? $text : '<a href="' . esc_url( $link ) . '">' . $text . '</a>' ) . '</li>';
		}
		return '' === $items ? '' : '<div class="hs-bgg-builds__block"><h3 class="hs-bgg-label">' . esc_html( $label ) . '</h3><ol class="hs-bgg-builds__list">' . $items . '</ol></div>';
	}

	/**
	 * Links to the strategy and hero guides and the timewarp tier list of the site.
	 *
	 * @param array{kind: string, key: string}|null $landing Optional landing descriptor.
	 */
	private static function guides( ?array $landing = null ): string {
		$links = array();
		if ( null !== $landing && 'hero' === $landing['kind'] ) {
			$guide = self::hero_guide_link( $landing['key'] );
			if ( null !== $guide ) {
				$links[] = '<a href="' . esc_url( $guide['url'] ) . '">' . esc_html( $guide['label'] ) . '</a>';
			}
		}
		$links[] = '<a href="' . esc_url( home_url( '/battleground/strategies/' ) ) . '">тир-лист сборок Полей сражений</a>';
		foreach ( array(
			'gajdy-po-strategijam-polej-srazhenij' => 'гайды по стратегиям',
			'gajdy-geroi-polej-srazhenij'          => 'гайды по героям',
		) as $slug => $label ) {
			$category = get_category_by_slug( $slug );
			if ( $category instanceof WP_Term ) {
				$links[] = '<a href="' . esc_url( (string) get_category_link( $category ) ) . '">' . esc_html( $label ) . '</a>';
			}
		}
		if ( class_exists( 'HS_BG_Timewarp_Page' ) && ! HS_BG_Timewarp_Page::disabled() ) {
			$links[] = '<a href="' . esc_url( HS_BG_Timewarp_Page::url() ) . '">тир-лист хрономальных карт</a>';
		}
		$last = array_pop( $links );
		$list = array() === $links ? $last : implode( ', ', $links ) . ' и ' . $last;
		return '<p class="hs-bgg-builds__guides">Для следующей партии пригодятся ' . $list . '.</p>';
	}

	/**
	 * «18%».
	 *
	 * @param int $part  Part.
	 * @param int $whole Whole.
	 */
	private static function share( int $part, int $whole ): string {
		return (string) (int) round( $part / max( 1, $whole ) * 100 ) . '%';
	}
}
