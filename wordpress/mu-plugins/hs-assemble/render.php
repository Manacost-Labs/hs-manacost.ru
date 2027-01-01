<?php
/**
 * Server-rendered navigation, initial list and accessible selection controls.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/links.php';
require_once __DIR__ . '/../hs-soft-nav/controls.php';

/** No network reads during page rendering. */
final class HS_Assemble_Render {
	/** Original Blizzard announcement illustration already shipped with the expansion gallery. */
	public const BANNER = 'hs-expansions/band/reign-of-the-black-empire-';

	/** Picture of a card our server does not have, and the spare one when ours does not load. */
	private const ART = 'https://api.kolodahearthstone.com/uploads/constructed-related/';

	/**
	 * Add our picture to a selection and to every card of it, on the way out: stored selections do not keep addresses.
	 *
	 * @param array<string, mixed> $tree Selection.
	 * @return array<string, mixed>
	 */
	public static function pictures( array $tree ): array {
		foreach ( array( 'bases', 'donors' ) as $list ) {
			foreach ( $tree[ $list ] ?? array() as $at => $card ) {
				$tree[ $list ][ $at ]['img'] = self::image( (string) $card['id'] );
			}
		}
		if ( isset( $tree['id'] ) ) {
			$tree['img'] = self::image( (string) $tree['id'] );
		}
		return $tree;
	}

	/**
	 * Our picture of a card or ''.
	 *
	 * @param string $id Card id.
	 */
	private static function image( string $id ): string {
		return class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id, 512 ) : '';
	}

	/** Whether the default selection is populated on the primary host. */
	public static function indexable(): bool {
		return 'hs-manacost.ru' === wp_parse_url( home_url(), PHP_URL_HOST )
			&& '0' !== (string) get_option( 'blog_public', '1' )
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence of read-only filters, including invalid values.
			&& ! isset( $_GET['format'] ) && ! isset( $_GET['card'] ) && ! isset( $_GET['base'] )
			&& (bool) self::cards( 'standard' );
	}

	/**
	 * Read a public selection. Both values are matched against the local catalogue.
	 *
	 * @param string $key Filter name.
	 */
	private static function param( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Public read-only links.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/**
	 * Only advertise cards whose default selection is available.
	 *
	 * @param string $format Game format.
	 * @return array<string, array<string, mixed>>
	 */
	public static function cards( string $format ): array {
		return array_filter( HS_Assemble_Sync::catalog( $format ), static fn( array $card ): bool => $card['count'] > 0 );
	}

	/** Reuse the section banner and breadcrumbs of the other statistics tools. */
	private static function heading(): string {
		$trail = array();
		foreach ( HS_Assemble_Seo::TRAIL as $path => $name ) {
			$trail[] = array( $name, home_url( $path ) );
		}
		$art = plugin_dir_url( dirname( __DIR__ ) . '/hs-assemble.php' ) . self::BANNER;
		return HS_Section_Masthead::tier_list_head(
			'Сборка в Hearthstone',
			$trail,
			array(
				700  => $art . '700.webp',
				1400 => $art . '1400.webp',
			),
			self::facts(),
			233
		);
	}

	/**
	 * Line under the title: how many cards there are and when the statistics were collected. The format
	 * is switched in place, so both facts hold for either format.
	 *
	 * @return array<int, string|array{text: string, before?: string, url?: string, time?: int}>
	 */
	private static function facts(): array {
		$cards = array_filter(
			array(
				'в Стандарте' => self::cards( 'standard' ),
				'в Вольном'   => self::cards( 'wild' ),
			)
		);
		$facts = array();
		$times = array();
		foreach ( $cards as $where => $list ) {
			$count           = count( $list );
			$facts[ $where ] = $count . ' ' . HS_Category_Archive_View::plural( $count, 'карта', 'карты', 'карт' ) . ' ' . $where;
			$times[]         = max( array_map( static fn( array $card ): int => (int) ( $card['time'] ?? 0 ), $list ) );
		}
		// The formats are collected minutes apart: the older time is true for both.
		$time = array() === $times ? 0 : min( $times );
		if ( $time > 0 ) {
			$facts[] = HS_Section_Masthead::updated( $time, self::outdated( $time ) );
		}
		return array_values( $facts );
	}

	/**
	 * Statistics older than two days are called an archive, on the page of a card and under the title.
	 *
	 * @param int $time When they were collected.
	 */
	private static function outdated( int $time ): bool {
		return $time < time() - 2 * DAY_IN_SECONDS;
	}

	/**
	 * A long word gets places where it may be carried over with a hyphen: three cards in a row on a phone
	 * leave no room for «Размораживание», and not every browser hyphenates Russian. The script does the
	 * same (`carried`).
	 *
	 * @param string $name Card name.
	 */
	private static function carried( string $name ): string {
		return (string) preg_replace_callback(
			'/[а-яё]{11,}/iu',
			static fn( array $word ): string => (string) preg_replace( '/([а-яё]{2}[аеёиоуыэюя][бвгджзйклмнпрстфхцчшщ]?[ьъ]?)(?=[бвгджзйклмнпрстфхцчшщ][аеёиоуыэюя][а-яё])/iu', "$1\u{AD}", $word[0] ),
			$name
		);
	}

	/**
	 * Number of possible middle cards.
	 *
	 * @param int $count Pool size.
	 */
	private static function count_label( int $count ): string {
		if ( $count % 100 >= 11 && $count % 100 <= 14 ) {
			return $count . ' существ';
		}
		$last = $count % 10;
		return $count . ( 1 === $last ? ' существо' : ( $last >= 2 && $last <= 4 ? ' существа' : ' существ' ) );
	}

	/**
	 * Show the available Assemble cards first. All links work without JavaScript.
	 *
	 * @param string $format Active format.
	 * @param string $date   Date of the local snapshot.
	 */
	private static function navigation( string $format, string $date ): string {
		$links = array();
		$lists = '';
		foreach ( array( 'standard', 'wild' ) as $key ) {
			$cards = self::cards( $key );
			if ( ! $cards ) {
				continue;
			}
			$active        = $key === $format;
			$url           = 'standard' === $key ? HS_Assemble_Page::url() : add_query_arg( 'format', $key, HS_Assemble_Page::url() );
			$links[ $key ] = $url;
			$lists        .= '<div class="hsa-gallery" data-list="' . esc_attr( $key ) . '"' . ( $active ? '' : ' hidden' ) . '>';
			$index         = 0;
			foreach ( $cards as $ref => $item ) {
				// Only the first mobile row loads immediately. Other rows keep their space until near the viewport.
				$first = $active && '' === $date && $index < 3;
				$own   = self::image( (string) $ref );
				$spare = self::ART . $ref . '.png';
				$image = '<img src="' . esc_url( '' !== $own ? $own : $spare ) . '"' . ( '' !== $own ? ' data-spare="' . esc_url( $spare ) . '"' : '' ) . ' alt="" width="256" height="388" data-hs-skeleton="card" referrerpolicy="no-referrer" loading="' . ( $first ? 'eager' : 'lazy' ) . '">';
				++$index;
				$lists .= '<a data-card="' . esc_attr( $ref ) . '" href="' . esc_url( add_query_arg( 'card', $ref, $url ) ) . '">'
					. ( $first ? $image : '<span class="hsa-cover" data-img="' . esc_url( $own ) . '"><noscript>' . $image . '</noscript></span>' )
					. '<span class="hsa-name">' . esc_html( self::carried( $item['name'] ) ) . '</span><small>' . esc_html( self::count_label( (int) $item['count'] ) ) . '</small></a>';
			}
			$lists .= '</div>';
		}
		return '<div class="hsa-bar"><nav class="hsa-tabs" data-hs-modes aria-label="Формат">' . HS_Tool_Controls::modes( $links, $format, true ) . '</nav>'
			. '<button type="button" id="hsa-back" hidden></button><small id="hsa-date">' . esc_html( $date ) . '</small></div>'
			. '<section id="hsa-catalog">' . HS_Tool_Controls::section( 'Выберите карту с механикой «Собирает»' ) . $lists . '</section>';
	}

	/**
	 * The initial base and most frequently picked options also work without scripting.
	 *
	 * @param array<string, mixed> $tree Initial selection.
	 */
	private static function initial( array $tree ): string {
		$choices = array();
		foreach ( $tree['donors'] as $donor ) {
			foreach ( $donor['options'] as $choice ) {
				if ( $choice['picks'] ) {
					$choices[] = $choice + array( 'name' => $donor['name'] );
				}
			}
		}
		usort( $choices, static fn( array $a, array $b ): int => $b['pick'] <=> $a['pick'] );
		$html = '<h2>' . esc_html( $tree['bases'][0]['name'] ) . '</h2><ol>';
		foreach ( array_slice( $choices, 0, 6 ) as $choice ) {
			$html .= '<li><strong>' . esc_html( $choice['name'] ) . '</strong> — ' . esc_html( $choice['trigger'] . ' ' . $choice['effect'] )
				. ' Винрейт ' . esc_html( number_format( $choice['win'], 1, ',', '' ) ) . '%' . ( $choice['low'] ? ' (мало данных)' : '' ) . '</li>';
		}
		return $html . '</ol>';
	}

	/** Render the page, including a dated snapshot before the first interaction. */
	public static function page(): string {
		$format = 'wild' === self::param( 'format' ) ? 'wild' : 'standard';
		$cards  = self::cards( $format );
		if ( ! $cards ) {
			$format = 'standard' === $format ? 'wild' : 'standard';
			$cards  = self::cards( $format );
		}
		$id   = self::param( 'card' );
		$tree = isset( $cards[ $id ] ) ? HS_Assemble_Sync::stored( $format, $id ) : null;
		$html = self::heading() . '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-assemble" data-art="' . esc_url( self::ART ) . '" data-url="' . esc_url( rest_url( 'hs-assemble/v1/cards/' ) ) . '">';
		if ( ! $cards ) {
			$html .= '<p>Статистика сборок пока недоступна. Загляните позже.</p>';
		} else {
			$date    = '';
			$initial = '';
			if ( null !== $tree ) {
				$archive = $tree['stale'] || self::outdated( $tree['time'] );
				$date    = $archive ? 'Архив за ' . wp_date( 'd.m.Y', $tree['time'] ) : 'Данные на ' . wp_date( 'j F', $tree['time'] );
				$initial = '<div id="hsa-initial" data-tree="' . esc_attr( (string) wp_json_encode( self::pictures( $tree ), JSON_UNESCAPED_UNICODE ) ) . '"><noscript>' . self::initial( $tree ) . '</noscript></div>';
			}
			$html .= '<div role="status" id="hsa-status"></div>' . self::navigation( $format, $date ) . $initial . self::controls();
		}
		$html .= HS_Section_Links::html( 'Ещё по мете', array( array( '/meta/', 'Мета' ), array( '/archetypes/', 'Архетипы' ), array( '/matchups/', 'Матчапы' ), array( '/library/', 'Библиотека карт' ) ) );
		return $html . '</main></div></div></div></div>';
	}

	/** Static labelled controls keep keyboard focus as the results change. */
	private static function controls(): string {
		$classes = '';
		foreach ( HS_Assemble_Data::CLASSES as $code => $label ) {
			if ( 'NEUTRAL' !== $code ) {
				$classes .= '<option value="' . esc_attr( $code ) . '">' . esc_html( $label ) . '</option>';
			}
		}
		return '<div id="hsa-tool" hidden>
			<div id="hsa-path"></div>
			<div class="hsa-filters">
				<label id="hsa-hero"><select aria-label="Ваш класс" id="hsa-class"><option value="">Все классы</option>' . $classes . '</select></label>
				<input type="search" aria-label="Поиск по названию" placeholder="Поиск по названию" id="hsa-search" autocomplete="off">
				<select aria-label="Сортировка" id="hsa-order" hidden>
					<option value="offer">Чаще выпадают</option>
					<option value="pick">Чаще выбирают</option>
					<option value="win">Выше винрейт</option>
				</select>
			</div>
			<div id="hsa-bases" class="hsa-gallery"></div>
			<section id="hsa-results" aria-label="Боковые карты" hidden></section>
			<button type="button" id="hsa-more" hidden>Показать ещё</button>
			<dialog id="hsa-preview">
				<button type="button" id="hsa-dismiss" aria-label="Закрыть">×</button>
				<div id="hsa-full"></div>
			</dialog>
		</div>';
	}
}
