<?php
/**
 * Server-rendered navigation, initial list and accessible selection controls.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** No network reads during page rendering. */
final class HS_Assemble_Render {
	/** Original Blizzard announcement illustration already shipped with the expansion gallery. */
	public const BANNER = 'hs-expansions/band/reign-of-the-black-empire-';

	private const ART     = 'https://api.kolodahearthstone.com/uploads/constructed-related/';
	private const FORMATS = array(
		'standard' => 'Стандарт',
		'wild'     => 'Вольный',
	);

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
	private static function cards( string $format ): array {
		return array_filter( HS_Assemble_Sync::catalog( $format ), static fn( array $card ): bool => $card['count'] > 0 );
	}

	/** Reuse the section banner and breadcrumbs of the other statistics tools. */
	private static function heading(): string {
		$trail = array(
			array( 'Главная', home_url( '/' ) ),
			array( 'Колоды', home_url( '/hearthstone-top-decks/' ) ),
			array( 'Сборка', HS_Assemble_Page::url() ),
		);
		$art   = plugin_dir_url( dirname( __DIR__ ) . '/hs-assemble.php' ) . self::BANNER;
		return HS_Category_Archive_View::tier_list_head(
			'Сборка в Hearthstone',
			$trail,
			array(
				700  => $art . '700.webp',
				1400 => $art . '1400.webp',
			),
			array( 'Статистика за 7 дней', 'HSReplay' ),
			233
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
		$links = '';
		$lists = '';
		foreach ( self::FORMATS as $key => $label ) {
			$cards = self::cards( $key );
			if ( ! $cards ) {
				continue;
			}
			$active = $key === $format;
			$url    = 'standard' === $key ? HS_Assemble_Page::url() : add_query_arg( 'format', $key, HS_Assemble_Page::url() );
			$links .= '<a data-format="' . esc_attr( $key ) . '" href="' . esc_url( $url ) . '"'
				. ( $active ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
			$lists .= '<div class="hsa-gallery" data-list="' . esc_attr( $key ) . '"' . ( $active ? '' : ' hidden' ) . '>';
			$index  = 0;
			foreach ( $cards as $ref => $item ) {
				// Only the first mobile row loads immediately. Other rows keep their space until near the viewport.
				$first = $active && '' === $date && $index < 2;
				$image = '<img src="' . esc_url( self::ART . $ref . '.png' ) . '" alt="" width="404" height="558" referrerpolicy="no-referrer" loading="' . ( $first ? 'eager' : 'lazy' ) . '">';
				++$index;
				$lists .= '<a data-card="' . esc_attr( $ref ) . '" href="' . esc_url( add_query_arg( 'card', $ref, $url ) ) . '">'
					. ( $first ? $image : '<span class="hsa-cover"><noscript>' . $image . '</noscript></span>' )
					. '<span class="hsa-name">' . esc_html( $item['name'] ) . '</span><small>' . esc_html( self::count_label( (int) $item['count'] ) ) . '</small></a>';
			}
			$lists .= '</div>';
		}
		return '<div class="hsa-bar"><nav class="hsa-tabs" aria-label="Формат">' . $links . '</nav>'
			. '<button type="button" id="hsa-back" hidden></button><small id="hsa-date">' . esc_html( $date ) . '</small></div>'
			. '<section id="hsa-catalog"><h2>Выберите карту с механикой «Собирает»</h2>' . $lists
			. '<details><summary>Как выбрать способность при сборке?</summary>'
			. '<p>Найдите карту с механикой «Собирает», затем выберите существо в центре. От боковой карты можно взять условие или эффект. Золотом выделена часть, которая изменится.</p>'
			. '<p>«Выбор» показывает, как часто игроки брали вариант, а «Винрейт» — долю побед с ним. Если рядом стоит «Мало данных», даже высокий винрейт может быть случайностью.</p></details></section>';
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
				$archive = $tree['stale'] || $tree['time'] < time() - 2 * DAY_IN_SECONDS;
				$date    = ( $archive ? 'Архив за ' : 'Данные на ' ) . wp_date( 'd.m.Y', $tree['time'] );
				$initial = '<div id="hsa-initial" data-tree="' . esc_attr( (string) wp_json_encode( $tree, JSON_UNESCAPED_UNICODE ) ) . '"><noscript>' . self::initial( $tree ) . '</noscript></div>';
			}
			$html .= '<div role="status" id="hsa-status"></div>' . self::navigation( $format, $date ) . $initial . self::controls();
		}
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
