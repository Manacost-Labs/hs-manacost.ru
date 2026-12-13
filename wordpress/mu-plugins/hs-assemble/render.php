<?php
/**
 * Server-rendered navigation, initial list and accessible selection controls.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** No network reads during page rendering. */
final class HS_Assemble_Render {
	private const ART     = 'https://api.kolodahearthstone.com/uploads/constructed-related/';
	private const FORMATS = array(
		'standard' => 'Стандарт',
		'wild'     => 'Вольный',
	);

	/** Whether the default selection is populated on the primary host. */
	public static function indexable(): bool {
		return 'hs-manacost.ru' === wp_parse_url( home_url(), PHP_URL_HOST )
			&& '' === self::param( 'format' ) && '' === self::param( 'card' ) && (bool) self::cards( 'standard' );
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

	/**
	 * Prefer the neutral card when no card is selected.
	 *
	 * @param array<string, array<string, mixed>> $cards Available cards.
	 * @param string                              $id    Requested id.
	 */
	private static function selected( array $cards, string $id ): string {
		return isset( $cards[ $id ] ) ? $id : ( isset( $cards['BE_044'] ) ? 'BE_044' : (string) array_key_first( $cards ) );
	}

	/** Reuse the section banner and breadcrumbs of the other statistics tools. */
	private static function heading(): string {
		$trail = array(
			array( 'Главная', home_url( '/' ) ),
			array( 'Колоды', home_url( '/hearthstone-top-decks/' ) ),
			array( 'Сборка', HS_Assemble_Page::url() ),
		);
		$art   = plugin_dir_url( dirname( __DIR__ ) . '/hs-assemble.php' ) . 'hs-page-promos/art/hero-lineup-';
		return HS_Category_Archive_View::tier_list_head(
			'Сборка',
			$trail,
			array(
				820  => $art . '820.webp',
				1640 => $art . '1640.webp',
			),
			array( 'Hearthstone', 'Статистика за 7 дней', 'HSReplay' )
		);
	}

	/**
	 * Keep real links to both formats. JavaScript enhances them in place.
	 *
	 * @param string $format Active format.
	 * @param string $id     Active card.
	 * @param string $text   Printed ability.
	 */
	private static function navigation( string $format, string $id, string $text ): string {
		$links = '';
		$lists = '';
		foreach ( self::FORMATS as $key => $label ) {
			$cards = self::cards( $key );
			if ( ! $cards ) {
				continue;
			}
			$active = $key === $format;
			$card   = self::selected( $cards, $id );
			$url    = add_query_arg( 'format', $key, HS_Assemble_Page::url() );
			$links .= '<a data-format="' . esc_attr( $key ) . '" href="' . esc_url( add_query_arg( 'card', $card, $url ) ) . '"'
				. ( $active ? ' aria-current="page"' : '' ) . '>' . esc_html( $label ) . '</a>';
			$lists .= '<div class="hsa-cards" data-list="' . esc_attr( $key ) . '"' . ( $active ? '' : ' hidden' ) . '>';
			foreach ( $cards as $ref => $item ) {
				$art    = self::ART . $ref . '.png';
				$lists .= '<a data-card="' . esc_attr( $ref ) . '" href="' . esc_url( add_query_arg( 'card', $ref, $url ) ) . '"'
					. ( $active && $ref === $id ? ' aria-current="page"' : '' ) . '>'
					. '<img src="' . esc_url( $art ) . '" alt="" width="404" height="558" referrerpolicy="no-referrer" loading="lazy">'
					. '<span><span class="hsa-name">' . esc_html( $item['name'] ) . '</span><small>' . esc_html( HS_Assemble_Data::CLASSES[ $item['class'] ] ) . '</small></span></a>';
			}
			$lists .= '</div>';
		}
		$name = self::cards( $format )[ $id ]['name'];
		return '<nav class="hsa-tabs" aria-label="Формат">' . $links . '</nav>'
			. '<div class="hsa-start"><div id="hsa-source-art"></div><details id="hsa-catalog"><summary>'
			. '<span id="hsa-source"><small>Вы разыграли</small><strong>' . esc_html( $name ) . '</strong><span>' . esc_html( $text ) . '</span></span>'
			. '<span class="hsa-change">Сменить карту</span></summary>' . $lists . '</details></div>';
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
		$id   = self::selected( $cards, self::param( 'card' ) );
		$tree = $id ? HS_Assemble_Sync::stored( $format, $id ) : null;
		$html = self::heading() . '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content">'
			. '<main id="hs-assemble" data-art="' . esc_url( self::ART ) . '" data-url="' . esc_url( rest_url( 'hs-assemble/v1/cards/' ) ) . '">';
		if ( null === $tree ) {
			$html .= '<p>Статистика сборок пока недоступна. Загляните позже.</p>';
		} else {
			$date    = wp_date( 'd.m.Y', $tree['time'] );
			$archive = $tree['stale'] || $tree['time'] < time() - 2 * DAY_IN_SECONDS;
			$html   .= self::navigation( $format, $id, $tree['sourceText'] ?? '' )
				. '<p id="hsa-date">' . ( $archive ? 'Архивная выборка' : 'Данные' ) . ' на ' . esc_html( false === $date ? '' : $date ) . '</p>'
				. '<div id="hsa-initial" data-tree="' . esc_attr( (string) wp_json_encode( $tree, JSON_UNESCAPED_UNICODE ) ) . '">' . self::initial( $tree ) . '</div>'
				. self::controls();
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
			<div role="status" id="hsa-status"></div>
			<section id="hsa-choose">
				<h2>Какое существо выпало в центре?</h2>
				<p>Найдите его по картинке или названию. Затем укажите две карты по бокам, чтобы сравнить их способности.</p>
				<div class="hsa-filters">
					<label id="hsa-hero">Ваш класс<select id="hsa-class"><option value="">Все классы</option>' . $classes . '</select></label>
					<label>Поиск по названию<input type="search" placeholder="Начните вводить название" id="hsa-search" autocomplete="off"></label>
				</div>
				<div id="hsa-bases" class="hsa-gallery"></div>
				<button type="button" id="hsa-next" hidden>Показать ещё</button>
			</section>
			<section id="hsa-board" hidden>
				<div class="hsa-prompt"><h2 id="hsa-step" tabindex="-1"></h2>
					<button type="button" id="hsa-clear" hidden>Сбросить</button></div>
				<div class="hsa-slots">
					<div><b>Слева</b><div id="hsa-left"></div><button type="button" aria-haspopup="dialog" id="hsa-first"></button></div>
					<div><b>В центре</b><div id="hsa-current"></div><button type="button" id="hsa-change">Сменить</button></div>
					<div><b>Справа</b><div id="hsa-right"></div><button type="button" aria-haspopup="dialog" id="hsa-second"></button></div>
				</div>
				<div id="hsa-advice" role="status"></div>
				<details id="hsa-alternatives" hidden>
					<summary>Сравнить все 4 варианта</summary>
					<div id="hsa-groups"></div>
				</details>
				<details id="hsa-all">
					<summary id="hsa-overview"></summary>
					<div id="hsa-hint"><p id="hsa-stats"></p>
						<label>Сортировка<select id="hsa-order"><option value="pick">По частоте выбора</option><option value="win">По винрейту</option></select></label></div>
					<div id="hsa-results"></div>
					<button type="button" id="hsa-more" hidden>Показать ещё</button>
				</details>
			</section>
			<dialog id="hsa-picker" aria-labelledby="hsa-title">
				<div class="hsa-prompt"><h2 id="hsa-title"></h2><button type="button" id="hsa-close">Закрыть</button></div>
				<label>Поиск по названию<input type="search" id="hsa-find" placeholder="Начните вводить название" autocomplete="off"></label>
				<div class="hsa-gallery" id="hsa-matches"></div>
			</dialog>
			<dialog id="hsa-preview" aria-labelledby="hsa-caption">
				<div class="hsa-prompt"><h2 id="hsa-caption"></h2><button type="button" id="hsa-dismiss">Закрыть</button></div>
				<div id="hsa-full"></div>
			</dialog>
		</div>';
	}
}
