<?php
/**
 * Server-rendered markup, Russian title localization and card/sideboard tiles for /fun-decks/.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../hs-soft-nav/controls.php';

/** Markup builder for the fun decks catalogue. */
final class HS_Fun_Decks_Render extends HS_Archetypes_Render_Parts {

	/**
	 * Fallback Russian names for recurring off-meta archetypes absent from the dictionary.
	 *
	 * @var array<string, string>
	 */
	private const FALLBACK_TITLES = array(
		'beast attack druid'     => 'Друид на зверях и атаке',
		'bfu handbuff dk'        => 'Хэндбафф Рыцарь смерти (КЛН)',
		'boar otk druid'         => 'ОТК Друид на вепрях',
		'deathrattle druid'      => 'Друид на предсмертных хрипах',
		'dmh warrior'            => 'Воин с Рукой мертвеца',
		'end of turnadin'        => 'Паладин конца хода',
		'exodia paladin'         => 'Экзодия Паладин',
		'handbuff paladin'       => 'Хэндбафф Паладин',
		'imbue mage'             => 'Маг на силе героя',
		'imbue paladin'          => 'Паладин на силе героя',
		'infinity paladin'       => 'Паладин Бесконечности',
		'mill paladin'           => 'Милл Паладин',
		'mill rogue'             => 'Милл Разбойник',
		"n'zoth priest"          => "Н'Зот Жрец",
		'questline mage'         => 'Квестлайн Маг',
		'questline shaman'       => 'Квестлайн Шаман',
		'rainbow dk'             => 'Радужный Рыцарь смерти',
		'splendiferous whizbang' => 'Чудесный Чудастер',
		'summoner mage'          => 'Маг-призыватель',
		'tripwire hunter'        => 'Охотник на ловушках',
		'two-bit rogue'          => 'Разбойник на двойках',
		"unholy n'zoth dk"       => "Анхоли Н'Зот Рыцарь смерти",
		'xl highlander hunter'   => 'Ренатал Рено Охотник',
		'xl imbue rogue'         => 'Ренатал Разбойник на силе героя',
		'xl lpg mage'            => 'Ренатал Маг с Микрогалактикой Луны',
	);

	/**
	 * Compose masthead, controls, results toolbar, decks or empty state, and wrap for soft-nav.
	 *
	 * @param array<string,mixed> $view Prepared view state.
	 * @phpstan-param array{
	 *     mode: string, hero: string, sort: string,
	 *     rows: list<array<string,mixed>>,
	 *     counts: array<string,int>, alt_counts: array<string,int>,
	 *     updated: int, total_all: int
	 * } $view
	 */
	public static function page( array $view ): string {
		$mode  = $view['mode'];
		$title = 'wild' === $mode ? 'Фан-колоды Вольного формата' : 'Фан-колоды Hearthstone';
		$desc  = 'Необычные сборки вне меты';
		if ( $view['updated'] > 0 ) {
			$desc .= ' · Обновлено ' . wp_date( 'd.m.Y, H:i', $view['updated'] );
		}

		$html  = self::masthead( $title, HS_Fun_Decks_Page::TRAIL, self::list_art( $mode ), '', $desc, array() );
		$html .= '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">';
		$html .= '<main id="hs-fun-decks" class="hs-fun-page">';
		$html .= self::controls( $mode, $view['hero'], $view['sort'], $view['counts'] );
		$html .= '<div class="screen-reader-text" role="status" aria-live="polite" data-hs-fun-live></div>';
		$html .= self::builds( $mode, $view['hero'], $view['sort'], $view['rows'], $view['counts'], $view['alt_counts'], $view['total_all'] );
		$html .= '<footer class="hs-fun-foot"><a href="/category/gajdy-hearthstone/fun-kolodi/">Статьи и обзоры фан-колод</a></footer>';
		$html .= '</main></div></div></div></div>';

		return class_exists( 'HS_Soft_Nav' ) ? HS_Soft_Nav::region( 'fun-decks', $html ) : $html;
	}

	/**
	 * Filter controls: format, sort, and class strip with counts.
	 *
	 * @param string             $mode   Active format.
	 * @param string             $hero   Active class key or ''.
	 * @param string             $sort   Active sort key.
	 * @param array<string, int> $counts Deck counts by class in the active format.
	 */
	private static function controls( string $mode, string $hero, string $sort, array $counts ): string {
		$modes = array(
			'standard' => HS_Fun_Decks_Page::url( 'standard', $hero, $sort ),
			'wild'     => HS_Fun_Decks_Page::url( 'wild', $hero, $sort ),
		);
		$sorts = array();
		foreach ( HS_Fun_Decks_Page::SORTS as $key => $label ) {
			$sorts[ $key ] = array( $label, HS_Fun_Decks_Page::url( $mode, $hero, $key ) );
		}
		$items = '';
		foreach ( array( '' => 'Все' ) + HS_Archetypes_Values::CLASSES as $key => $name ) {
			$count   = (int) ( $counts[ $key ] ?? 0 );
			$empty   = '' !== $key && 0 === $count;
			$tooltip = $empty
				? $name . ' — нет колод'
				: $name . ' — ' . $count . ' ' . self::plural( $count, 'колода', 'колоды', 'колод' );
			$attrs   = ' href="' . esc_url( HS_Fun_Decks_Page::url( $mode, $key, $sort ) ) . '"'
				. ' aria-label="' . esc_attr( $name ) . '"'
				. ' title="' . esc_attr( $tooltip ) . '"'
				. ( $key === $hero ? ' aria-current="page"' : '' )
				. ( $empty ? ' class="is-empty" data-empty="1"' : '' );
			$inner   = '' === $key
				? '<span>' . esc_html( $name ) . '</span>'
				: self::crest( $key, 32 ) . '<span class="hs-fun-class-count" aria-hidden="true">' . $count . '</span>';
			$items  .= '<li><a' . $attrs . '>' . $inner . '</a></li>';
		}

		return '<div class="hs-tools">'
			. '<div class="hs-fun-controls-top">'
			. HS_Tool_Controls::nav( 'format', 'Формат', HS_Tool_Controls::modes( $modes, $mode ) )
			. HS_Tool_Controls::filter( 'sort', 'Сортировка', $sorts, $sort )
			. '</div>'
			. HS_Tool_Controls::nav( 'class', 'Класс', $items )
			. '</div>';
	}

	/**
	 * Render toolbar + shared deck feed, or actionable empty state / structured fallback.
	 *
	 * @param string                    $mode       Active format.
	 * @param string                    $hero       Active class key or ''.
	 * @param string                    $sort       Active sort key.
	 * @param list<array<string,mixed>> $rows       Selected builds.
	 * @param array<string, int>        $counts     Counts in active format.
	 * @param array<string, int>        $alt_counts Counts in the other format.
	 * @param int                       $total_all  Total decks stored in snapshot.
	 */
	private static function builds( string $mode, string $hero, string $sort, array $rows, array $counts, array $alt_counts, int $total_all ): string {
		if ( ! $rows ) {
			return self::empty_state( $mode, $hero, $sort, $counts, $alt_counts, $total_all );
		}

		// Resolve duplicate names across the format before rendering the selected class.
		$source   = '' === $hero ? $rows : HS_Fun_Decks_Data::rows( $mode, '', $sort );
		$prepared = self::prepare_rows( $source, $mode, $hero );
		$html     = (string) apply_filters(
			'hs_decks_embed',
			'',
			array(
				'rows' => $prepared,
				'wrap' => 'hs-fun-builds',
			)
		);

		$summary = self::summary_bar( $mode, $hero, $sort, count( $prepared ), '' !== $html );
		if ( '' !== $html ) {
			return $summary . $html;
		}
		return $summary . self::fallback_list( $prepared );
	}

	/**
	 * Result count, reset link when filtered, and shared view switch.
	 *
	 * @param string $mode       Active format.
	 * @param string $hero       Active class key or ''.
	 * @param string $sort       Active sort key.
	 * @param int    $count      Number of decks shown.
	 * @param bool   $has_switch Whether to print the shared view switcher.
	 */
	private static function summary_bar( string $mode, string $hero, string $sort, int $count, bool $has_switch ): string {
		$parts = array( $count . ' ' . self::plural( $count, 'колода', 'колоды', 'колод' ) );
		if ( '' !== $hero && isset( HS_Archetypes_Values::CLASSES[ $hero ] ) ) {
			$parts[] = HS_Archetypes_Values::CLASSES[ $hero ];
		}
		$filtered = 'standard' !== $mode || '' !== $hero || 'score' !== $sort;
		$reset    = $filtered
			? ' <a class="hs-fun-reset" data-hs-soft href="' . esc_url( HS_Fun_Decks_Page::PATH ) . '">Сбросить фильтры</a>'
			: '';

		$search = class_exists( 'HS_Card_Library_Render' )
			? '<div class="hs-fun-search" hidden data-scope="' . esc_attr( $mode . '-' . $hero ) . '">'
				. HS_Card_Library_Render::search_field( '', 'Колода или карта' )
				. '<button type="button" aria-label="Очистить поиск" hidden>Очистить</button></div>'
			: '';
		return '<div class="hs-fun-bar">' . $search
			. '<p class="hs-fun-summary"><span>' . esc_html( implode( ' · ', $parts ) ) . '</span><span role="status" hidden></span>' . $reset . '</p>'
			. ( $has_switch ? hs_deck_view_switch( true ) : '' )
			. '</div>';
	}

	/**
	 * Helpful Russian empty state with recovery links instead of a dead end.
	 *
	 * @param string             $mode       Active format.
	 * @param string             $hero       Active class key or ''.
	 * @param string             $sort       Active sort key.
	 * @param array<string, int> $counts     Counts in active format.
	 * @param array<string, int> $alt_counts Counts in the other format.
	 * @param int                $total_all  Total decks stored in snapshot.
	 */
	private static function empty_state( string $mode, string $hero, string $sort, array $counts, array $alt_counts, int $total_all ): string {
		if ( 0 === $total_all ) {
			return '<div class="hs-fun-empty" role="status"><p>Подборка фан-колод временно недоступна. Попробуйте обновить страницу позже.</p></div>';
		}
		$format_in  = 'wild' === $mode ? 'Вольном формате' : 'Стандарте';
		$other_mode = 'wild' === $mode ? 'standard' : 'wild';
		$other_in   = 'wild' === $other_mode ? 'Вольном' : 'Стандарте';
		$message    = '' !== $hero && isset( HS_Archetypes_Values::CLASSES[ $hero ] )
			? 'В ' . $format_in . ' для класса «' . HS_Archetypes_Values::CLASSES[ $hero ] . '» сейчас нет фан-колод.'
			: 'В ' . $format_in . ' сейчас нет фан-колод.';

		$actions = '';
		if ( '' !== $hero && ( $counts[''] ?? 0 ) > 0 ) {
			$all_n    = (int) $counts[''];
			$actions .= '<a class="hs-fun-action hs-fun-action--primary" data-hs-soft href="' . esc_url( HS_Fun_Decks_Page::url( $mode, '', $sort ) ) . '">'
				. 'Показать все классы (' . $all_n . ')</a>';
		}
		$other_hero_n = '' !== $hero ? (int) ( $alt_counts[ $hero ] ?? 0 ) : (int) ( $alt_counts[''] ?? 0 );
		if ( $other_hero_n > 0 ) {
			$actions .= '<a class="hs-fun-action" data-hs-soft href="' . esc_url( HS_Fun_Decks_Page::url( $other_mode, $hero, $sort ) ) . '">'
				. 'Смотреть в ' . esc_html( $other_in ) . ' (' . $other_hero_n . ')</a>';
		} elseif ( ( $alt_counts[''] ?? 0 ) > 0 ) {
			$actions .= '<a class="hs-fun-action" data-hs-soft href="' . esc_url( HS_Fun_Decks_Page::url( $other_mode, '', $sort ) ) . '">'
				. 'Смотреть в ' . esc_html( $other_in ) . ' (' . (int) $alt_counts[''] . ')</a>';
		}

		return '<div class="hs-fun-empty" role="status"><p>' . esc_html( $message ) . '</p>'
			. ( '' !== $actions ? '<div class="hs-fun-empty__actions">' . $actions . '</div>' : '' )
			. '</div>';
	}

	/**
	 * Localize titles, resolve archetype permalinks, disambiguate identical titles and render card/sideboard tiles.
	 *
	 * @param list<array<string,mixed>> $rows Builds in the format.
	 * @param string                    $mode Active format.
	 * @param string                    $selected Optional class.
	 * @return list<array<string,mixed>>
	 */
	private static function prepare_rows( array $rows, string $mode, string $selected ): array {
		$resolved    = array();
		$title_class = array();
		foreach ( $rows as $row ) {
			$raw                           = (string) ( $row['title'] ?? '' );
			$hero                          = (string) ( $row['class'] ?? '' );
			list( $name, $url )            = self::localize_title( $raw, $mode, $hero );
			$resolved[]                    = array( $row, $name, $url, $hero );
			$title_class[ $name ][ $hero ] = true;
		}

		$out = array();
		foreach ( $resolved as list( $row, $name, $url, $hero ) ) {
			if ( '' !== $selected && $selected !== $hero ) {
				continue;
			}
			if ( count( $title_class[ $name ] ?? array() ) > 1 && isset( HS_Archetypes_Values::CLASSES[ $hero ] ) ) {
				$name .= ' — ' . HS_Archetypes_Values::CLASSES[ $hero ];
			}
			$streamer          = (string) ( $row['streamer'] ?? '' );
			$display           = '' !== $streamer ? $name . ' · ' . $streamer : $name;
			$row['title']      = $display;
			$row['permalink']  = $url;
			$row['cards_html'] = self::deck_cards_html( (string) $row['code'], $name );
			$out[]             = $row;
		}
		return $out;
	}

	/**
	 * Resolve a Russian display title and optional local archetype permalink.
	 *
	 * @param string $raw  Raw provider title.
	 * @param string $mode Format.
	 * @param string $hero Normalized class key.
	 * @return array{0: string, 1: string}
	 */
	private static function localize_title( string $raw, string $mode, string $hero ): array {
		$slug      = HS_Archetypes_Values::slug( $raw );
		$permalink = '';
		if ( class_exists( 'HS_Archetypes_Data' ) ) {
			$item = HS_Archetypes_Data::item( $mode, $slug );
			if ( is_array( $item ) && ( '' === (string) ( $item['class'] ?? '' ) || $hero === (string) $item['class'] ) ) {
				if ( class_exists( 'HS_Archetypes_Page' ) && ! HS_Archetypes_Page::disabled() ) {
					$permalink = HS_Archetypes_Page::detail_url( $mode, $slug );
				}
				$cat_name = trim( (string) ( $item['name'] ?? '' ) );
				if ( '' !== $cat_name && self::has_cyrillic( $cat_name ) ) {
					return array( $cat_name, $permalink );
				}
			}
		}

		if ( class_exists( 'HS_Archetypes_Labels' ) ) {
			$labelled = HS_Archetypes_Labels::heading( $raw );
			if ( '' !== $labelled && $labelled !== $raw && self::has_cyrillic( $labelled ) ) {
				return array( $labelled, $permalink );
			}
		}

		$filtered = trim( wp_strip_all_tags( (string) apply_filters( 'hs_archetypes_russian_name', '', $raw ) ) );
		if ( '' !== $filtered && self::has_cyrillic( $filtered ) ) {
			return array( $filtered, $permalink );
		}

		$normalized = str_replace( array( '’', '‘', '`', 'ʼ' ), "'", strtolower( trim( $raw ) ) );
		if ( isset( self::FALLBACK_TITLES[ $normalized ] ) ) {
			return array( self::FALLBACK_TITLES[ $normalized ], $permalink );
		}

		return array( '' !== $raw ? $raw : ( HS_Archetypes_Values::CLASSES[ $hero ] ?? 'Колода' ), $permalink );
	}

	/**
	 * Check whether a string already contains Cyrillic text.
	 *
	 * @param string $text Candidate label.
	 */
	private static function has_cyrillic( string $text ): bool {
		return 1 === preg_match( '/[А-Яа-яЁё]/u', $text );
	}

	/**
	 * Render main deck card tiles plus any sideboard cards (Zilliax modules, E.T.C. band, etc.).
	 *
	 * @param string $code  Deck code.
	 * @param string $title Localized deck title.
	 */
	private static function deck_cards_html( string $code, string $title ): string {
		$deck = HS_Archetypes_Values::decode( $code );
		if ( null === $deck ) {
			return '';
		}
		$cards = class_exists( 'HS_Archetypes_Data' ) ? HS_Archetypes_Data::deck_cards( $deck ) : null;
		if ( null === $cards ) {
			$cards = self::resolve_partial_cards( $deck['cards'] );
		}
		$html = hs_deck_tiles( $cards, $title );

		$sideboards = self::resolve_sideboards( $code, $cards );
		foreach ( $sideboards as $group ) {
			$tiles = hs_deck_tiles( $group['cards'], $group['label'] );
			if ( '' !== $tiles ) {
				$html .= '<div class="hs-fun-sideboard">'
					. '<span class="hs-fun-sideboard__label">' . esc_html( $group['label'] ) . '</span>'
					. $tiles . '</div>';
			}
		}
		return $html;
	}

	/**
	 * Resolve every card present in the local dictionaries even when one card is missing.
	 *
	 * @param list<array{0: int, 1: int}> $pairs Pairs of [dbf_id, copies].
	 * @return list<array<string, mixed>>
	 */
	private static function resolve_partial_cards( array $pairs ): array {
		$dict  = class_exists( 'HS_Archetypes_Data' ) ? HS_Archetypes_Data::cards() : array();
		$cards = array();
		foreach ( $pairs as list( $dbf, $copies ) ) {
			$card = self::resolve_single_card( (int) $dbf, (int) $copies, $dict );
			if ( null !== $card ) {
				$cards[] = $card;
			}
		}
		usort(
			$cards,
			static function ( array $a, array $b ): int {
				$order = ( $a['cost'] ?? 99 ) <=> ( $b['cost'] ?? 99 );
				return 0 !== $order ? $order : strcmp( (string) $a['name'], (string) $b['name'] );
			}
		);
		return $cards;
	}

	/**
	 * Look up one card across the archetypes dictionary and site card library.
	 *
	 * @param int                           $dbf    Card DBF ID.
	 * @param int                           $copies Copy count.
	 * @param array<int, array<int, mixed>> $dict   Archetypes card dictionary.
	 * @return array<string, mixed>|null
	 */
	private static function resolve_single_card( int $dbf, int $copies, array $dict ): ?array {
		$known = $dict[ $dbf ] ?? null;
		if ( class_exists( 'HS_Archetypes_Names' ) && ( ! is_array( $known ) || ! HS_Archetypes_Names::russian( (string) $known[1] ) ) ) {
			$site = HS_Archetypes_Names::site_card( $dbf, is_array( $known ) ? (string) $known[0] : '' );
			if ( null !== $site ) {
				$known = array(
					$site[0],
					$site[1],
					is_array( $known ) ? $known[2] : null,
					is_array( $known ) && '' !== (string) $known[3] ? $known[3] : $site[3],
				);
			}
		}
		if ( ! is_array( $known ) ) {
			return null;
		}
		return array(
			'dbf'    => $dbf,
			'id'     => (string) $known[0],
			'name'   => (string) $known[1],
			'cost'   => null === $known[2] ? null : (int) $known[2],
			'rarity' => (string) $known[3],
			'n'      => $copies,
		);
	}

	/**
	 * Decode sideboard groups when the full deckstring decoder is available.
	 *
	 * @param string                     $code       Deck code.
	 * @param list<array<string, mixed>> $main_cards Resolved main deck cards.
	 * @return list<array{label: string, cards: list<array<string, mixed>>}>
	 */
	private static function resolve_sideboards( string $code, array $main_cards ): array {
		$decoded = apply_filters( 'hs_archetypes_decode_deck', null, $code );
		if ( ! is_array( $decoded ) || empty( $decoded['sideboards'] ) || ! is_array( $decoded['sideboards'] ) ) {
			return array();
		}
		$owners = array();
		foreach ( $main_cards as $card ) {
			$owners[ (int) ( $card['dbf'] ?? 0 ) ] = (string) ( $card['name'] ?? '' );
		}
		$dict   = class_exists( 'HS_Archetypes_Data' ) ? HS_Archetypes_Data::cards() : array();
		$groups = array();
		foreach ( $decoded['sideboards'] as $owner_id => $owner_cards ) {
			$owner_dbf = (int) $owner_id;
			if ( ! isset( $owners[ $owner_dbf ] ) || ! is_array( $owner_cards ) ) {
				continue;
			}
			$items = array();
			foreach ( $owner_cards as $dbf => $count ) {
				$card = self::resolve_single_card( (int) $dbf, (int) $count, $dict );
				if ( null !== $card && $card['name'] !== $owners[ $owner_dbf ] ) {
					$items[] = $card;
				}
			}
			if ( $items ) {
				$groups[] = array(
					'label' => self::sideboard_label( $owner_dbf, $owners[ $owner_dbf ] ),
					'cards' => $items,
				);
			}
		}
		return $groups;
	}

	/**
	 * Russian section label for a sideboard owner.
	 *
	 * @param int    $owner_dbf  Owner card DBF ID.
	 * @param string $owner_name Owner card name.
	 */
	private static function sideboard_label( int $owner_dbf, string $owner_name ): string {
		$lower = function_exists( 'mb_strtolower' ) ? mb_strtolower( $owner_name, 'UTF-8' ) : strtolower( $owner_name );
		if ( 102983 === $owner_dbf || str_contains( $lower, 'зиллиакс' ) || str_contains( $lower, 'zilliax' ) ) {
			return 'Модули Зиллиакса';
		}
		if ( 90749 === $owner_dbf || str_contains( $lower, 'e.t.c' ) ) {
			return 'Группа E.T.C.';
		}
		return 'Доп. карты';
	}

	/**
	 * Structured accessible fallback when wp-manacost-decks_old is inactive.
	 *
	 * @param list<array<string,mixed>> $rows Prepared builds.
	 */
	private static function fallback_list( array $rows ): string {
		$html = '<div class="hs-fun-fallback">';
		foreach ( $rows as $index => $row ) {
			$title = (string) $row['title'];
			$code  = (string) $row['code'];
			$url   = (string) ( $row['permalink'] ?? '' );
			$head  = '' !== $url
				? '<a href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a>'
				: esc_html( $title );
			$meta  = array( (string) ( $row['class_name'] ?? '' ) );
			if ( (int) ( $row['games'] ?? 0 ) > 0 ) {
				$meta[] = 'Игр: ' . self::number( (int) $row['games'] );
			}
			if ( isset( $row['winrate'] ) && is_numeric( $row['winrate'] ) ) {
				$meta[] = 'Винрейт: ' . self::pct( (float) $row['winrate'] );
			}
			$input_id = 'hs-fun-code-' . $index;
			$html    .= '<article class="hs-fun-fallback-card">'
				. '<h3>' . $head . '</h3>'
				. '<p class="hs-fun-fallback-meta">' . esc_html( implode( ' · ', array_filter( $meta ) ) ) . '</p>'
				. (string) ( $row['cards_html'] ?? '' )
				. '<div class="hs-fun-fallback-copyrow">'
				. '<button type="button" class="copy-code-btn hs-fun-fallback-copy" data-code="' . esc_attr( $code ) . '">Скопировать код</button>'
				. '<label class="screen-reader-text" for="' . esc_attr( $input_id ) . '">Код колоды ' . esc_html( $title ) . '</label>'
				. '<input id="' . esc_attr( $input_id ) . '" class="hs-fun-code-input" type="text" readonly spellcheck="false" autocomplete="off" value="' . esc_attr( $code ) . '">'
				. '</div></article>';
		}
		return $html . '</div>';
	}
}
