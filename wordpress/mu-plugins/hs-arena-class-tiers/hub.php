<?php
/**
 * Arena overview built from the two validated hourly snapshots.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hub-content.php';
require_once __DIR__ . '/../common-card-data/image.php';

/** Render the leader on the server and keep alternate selections inert until needed. */
final class HS_Arena_Hub extends HS_Archetypes_Render_Parts {
	private const ADVICE = array(
		'deathknight' => 'Проверяйте руны перед выбором карты. Для способностей, которые расходуют трупы, пригодятся дешёвые существа.',
		'demonhunter' => 'Планируйте порядок карт в руке. Оставляйте дешёвые карты по краям, чтобы вовремя активировать «Изгой».',
		'druid'       => 'Проверьте, что сможете разыграть на втором и третьем ходу, прежде чем брать ещё одно большое существо.',
		'hunter'      => 'Занимайте стол с первых ходов. Когда вы впереди, оставляйте две маны на силу героя.',
		'mage'        => 'Сохраняйте прямой урон для добивания. Заморозка может выиграть ход перед зачисткой стола.',
		'paladin'     => 'Старайтесь сохранить на столе хотя бы одно существо. Тогда усиление сразу поможет в размене.',
		'priest'      => 'Выбирайте существ с большим запасом здоровья. После размена их можно вылечить и снова отправить в бой.',
		'rogue'       => 'Приберегите дешёвую карту для серии приёмов. Кинжал поможет убрать мелкое существо без затрат карты.',
		'shaman'      => 'Учитывайте перегрузку при планировании следующего хода и оставляйте на столе место для тотемов.',
		'warlock'     => 'Берите лечение и зачистки. Силой героя удобнее пополнять руку, когда вы уже контролируете стол.',
		'warrior'     => 'Используйте оружие для разменов, чтобы сохранить существ. Учитывайте, сколько здоровья и брони потратите.',
	);

	private const METRICS = array(
		'winrate' => 'Победы',
		'seven'   => '7+ побед',
		'pick'    => 'Выбор',
		'drafts'  => 'Забеги',
	);

	/**
	 * Overview inside the Newspaper frame.
	 *
	 * @param array{history: array<string, array<string, list<float>>>, classes: array<string, list<float>>, fetched_at: int, patches: list<array{version: string, at: int, url: string}>} $stored Tier snapshot.
	 */
	public static function page( array $stored ): string {
		$classes = $stored['classes'];
		$leader  = array_key_first( $classes );
		$groups  = class_exists( HS_Arena_Legendaries_Page::class ) && ! HS_Arena_Legendaries_Page::disabled()
			? HS_Arena_Legendaries_Sync::stored()['groups'] : null;
		$body    = '<p>Статистика классов пока недоступна.</p><a href="' . esc_url( home_url( '/arena-decks/' ) ) . '">Колоды на 12 побед</a>';
		if ( null !== $leader ) {
			$panels = '';
			$decks  = HS_Arena_Hub_Content::decks();
			// Only the dated public metadata is bundled. The sheets remain on the feed's image host.
			$library = wp_json_file_decode( __DIR__ . '/library-20261213.json' );
			foreach ( array_merge( array_keys( $classes ), array( 'all' ) ) as $key ) {
				$panel   = self::panel( $key, $classes[ $key ] ?? null, $groups ) . self::runs( $key, $decks[ $key ] ?? array() );
				$panels .= $leader === $key ? '<div data-current>' . $panel . '</div>' : '<template data-panel="' . esc_attr( $key ) . '">' . $panel . '</template>';
			}
			$body = '<div class="ah-title">' . self::picker( $classes ) . '</div>'
				. '<div class="ah-layout">' . self::ranking( $classes ) . $panels . '</div>'
				. '<div class="ah-lower">' . HS_Arena_Hub_Content::guides() . self::statistics( $classes, $stored['history'] ) . '</div>'
				. self::draft( $groups ?? array() )
				. ( $library ? '<template data-library>' . esc_html( (string) wp_json_encode( $library, JSON_UNESCAPED_UNICODE ) ) . '</template>' : '' );
		}
		$banner = self::masthead(
			'Арена Hearthstone',
			array( array( 'Главная', home_url( '/' ) ), array( 'Арена', '' ) ),
			class_exists( 'HS_Category_Archive' ) ? HS_Category_Archive::art( 'gurubashi', self::category_base() ) : self::no_art(),
			'',
			'Рейтинг классов, легендарные группы и колоды на 12 побед.',
			array()
		);
		return $banner . '<div class="td-main-content-wrap td-main-page-wrap td-container-wrap"><main class="td-container" id="mc-arena">'
			. self::metadata( $stored ) . $body
			. '</main></div>';
	}

	/**
	 * Patch link, number of runs and date of collection.
	 *
	 * @param array{history: array<string, array<string, list<float>>>, classes: array<string, list<float>>, fetched_at: int, patches: list<array{version: string, at: int, url: string}>} $stored Snapshot.
	 */
	private static function metadata( array $stored ): string {
		$patch = $stored['patches'][0] ?? null;
		$meta  = '';
		if ( null !== $patch ) {
			$label = 'Патч ' . esc_html( $patch['version'] );
			$meta  = '' === $patch['url'] ? $label : '<a href="' . esc_url( $patch['url'] ) . '">' . $label . '</a>';
		}
		$runs = (int) array_sum( array_column( $stored['classes'], 3 ) );
		$time = $stored['fetched_at'];
		if ( $runs && $time > 0 ) {
			$count = HS_Arena_Class_Tiers_Format::number( $runs ) . ' ' . HS_Arena_Class_Tiers_Format::plural( $runs, 'забег', 'забега', 'забегов' );
			$meta .= '<span>' . esc_html( $count ) . ' за сутки · <time datetime="' . esc_attr( gmdate( 'c', $time ) ) . '">'
				. esc_html( HS_Arena_Class_Tiers_Format::moment( $time ) ) . ( '+03:00' === wp_date( 'P', $time ) ? ' МСК' : '' ) . '</time></span>';
		}
		return '' === $meta ? '' : '<div class="ah-meta">' . $meta . '</div>';
	}

	/**
	 * The same local hero art as the tier list.
	 *
	 * @param string $key Class slug.
	 */
	public static function art( string $key ): string {
		$file = dirname( __DIR__ ) . '/hs-manacost-category-archive/art/card-' . $key . '.webp';
		return '<img class="ah-art" alt="" width="480" height="240" data-no-lazy="1" src="' . esc_url( plugin_dir_url( $file ) . basename( $file ) ) . '">';
	}

	/**
	 * Round class portrait cut from the same local art as the ranking, so it adds no download.
	 *
	 * @param string $key Class slug.
	 */
	private static function face( string $key ): string {
		$file = dirname( __DIR__ ) . '/hs-manacost-category-archive/art/card-' . $key . '.webp';
		return '<img class="ah-face" alt="" width="32" height="32" data-no-lazy="1" src="' . esc_url( plugin_dir_url( $file ) . basename( $file ) ) . '">';
	}

	/**
	 * Class switcher and comparison next to the title; scripts reveal it.
	 *
	 * @param array<string,list<float>> $classes Sorted by wins.
	 */
	private static function picker( array $classes ): string {
		$links = '';
		foreach ( array_keys( $classes ) as $key ) {
			$name   = HS_Arena_Class_Tiers_Data::name( $key );
			$links .= '<a href="#' . esc_attr( $key ) . '" data-pick="' . esc_attr( $key ) . '" title="' . esc_attr( $name ) . '" aria-label="' . esc_attr( $name ) . '">' . self::face( $key ) . '</a>';
		}
		return '<div class="ah-controls" hidden><nav class="ah-classes" aria-label="Классы"><a href="#all" data-all aria-label="Все классы">Все</a>' . $links . '</nav>'
			. '<button type="button" data-compare>Сравнить классы</button><select hidden aria-label="Выбрать класс"></select></div>';
	}

	/**
	 * Human-readable values in the same order as the sort menu.
	 *
	 * @param float[] $row Class figures.
	 * @return array<string,string>
	 */
	private static function figures( array $row ): array {
		return array(
			'winrate' => HS_Arena_Class_Tiers_Format::percent( $row[0] ),
			'seven'   => HS_Arena_Class_Tiers_Format::percent( $row[2] ),
			'pick'    => HS_Arena_Class_Tiers_Format::percent( $row[1], 0 ),
			'drafts'  => HS_Arena_Class_Tiers_Format::number( $row[3] ),
		);
	}

	/**
	 * Links still open filtered decks if the browser cannot switch panels.
	 *
	 * @param array<string,list<float>> $classes Sorted by wins.
	 */
	private static function ranking( array $classes ): string {
		$options = '';
		foreach ( self::METRICS as $key => $title ) {
			$options .= '<option value="' . esc_attr( $key ) . '">' . esc_html( $title ) . '</option>';
		}
		$rows = '';
		foreach ( $classes as $key => $row ) {
			$raw   = array_map( static fn( int $i ): float => $row[ $i ], HS_Arena_Class_Tiers_Data::FIGURES );
			$attrs = ' data-values="' . esc_attr( (string) wp_json_encode( $raw ) ) . '" data-labels="' . esc_attr( (string) wp_json_encode( self::figures( $row ) ) ) . '"';
			$rows .= '<li><a href="' . esc_url( self::decks( $key ) ) . '" data-rank="' . esc_attr( $key ) . '"' . $attrs
				. ( array_key_first( $classes ) === $key ? ' aria-current="true"' : '' ) . '>'
				. self::art( $key ) . '<span>' . esc_html( HS_Arena_Class_Tiers_Data::name( $key ) ) . '</span><b>'
				. esc_html( HS_Arena_Class_Tiers_Format::percent( $row[0] ) ) . '</b></a></li>';
		}
		return '<section class="ah-ranking"><div class="ah-bar"><h2>Рейтинг классов</h2>'
			. '<select hidden aria-label="Сортировка классов">' . $options . '</select></div><ol>' . $rows . '</ol></section>';
	}

	/**
	 * Deck feed filter uses the tier slugs without hyphens.
	 *
	 * @param string $key Class slug or all.
	 */
	private static function decks( string $key ): string {
		return home_url( '/arena-decks/' . ( 'all' === $key ? '' : '?arena_class=' . $key ) );
	}

	/**
	 * Class summary and up to four groups, never an entire dataset per class.
	 *
	 * @param string                         $key Class slug or all.
	 * @param float[]|null                   $row Figures for the selected class.
	 * @param list<array<string,mixed>>|null $groups Stored groups or null when disabled.
	 */
	private static function panel( string $key, ?array $row, ?array $groups ): string {
		$figures = '';
		$name    = 'Все классы';
		$art     = '';
		if ( null !== $row ) {
			$name = HS_Arena_Class_Tiers_Data::name( $key );
			$art  = self::art( $key );
			foreach ( self::figures( $row ) as $metric => $value ) {
				$figures .= '<div><dt>' . esc_html( self::METRICS[ $metric ] ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
			}
			$figures = '<dl>' . $figures . '</dl>';
		}
		$note = null !== $row && $row[3] < HS_Arena_Class_Tiers_Data::FEW_DRAFTS ? '<small>Мало забегов, оценка неточная</small>' : '';
		return '<div class="ah-profile" aria-live="polite">' . $art . '<div><h2>' . esc_html( $name ) . '</h2>' . $note
			. ( isset( self::ADVICE[ $key ] ) ? '<p class="ah-advice">' . esc_html( self::ADVICE[ $key ] ) . '</p>' : '' )
			. self::card_tiers( $key )
			. '</div>' . $figures . '</div>'
			. ( null !== $groups ? self::groups( $key, $groups ) : '' );
	}

	/**
	 * Link to the card tier list of the selection, while that page is on.
	 *
	 * @param string $key Tier slug or all.
	 */
	private static function card_tiers( string $key ): string {
		if ( ! class_exists( HS_Arena_Card_Tiers_Page::class ) || HS_Arena_Card_Tiers_Page::disabled() ) {
			return '';
		}
		$slug = array(
			'deathknight' => 'death-knight',
			'demonhunter' => 'demon-hunter',
		)[ $key ] ?? $key;
		$page = isset( HS_Arena_Card_Tiers_Data::CLASSES[ $slug ] ) ? $slug : 'all';
		return '<a href="' . esc_url( HS_Arena_Card_Tiers_Page::url( $page ) ) . '">' . esc_html( 'all' === $page ? 'Тир-лист карт Арены' : 'Тир-лист карт: ' . HS_Arena_Card_Tiers_Data::CLASSES[ $slug ] ) . '</a>';
	}

	/**
	 * Match by statistics bucket, including neutral cards playable in the selected class.
	 *
	 * @param string                    $key Tier slug.
	 * @param list<array<string,mixed>> $groups Validated snapshots.
	 */
	private static function groups( string $key, array $groups ): string {
		$slug = array(
			'deathknight' => 'death-knight',
			'demonhunter' => 'demon-hunter',
		)[ $key ] ?? $key;
		$pool = array_filter( $groups, static fn( array $group ): bool => isset( $group['stats'][ $slug ] ) );
		usort( $pool, static fn( array $a, array $b ): int => ( $b['stats'][ $slug ][1] ?? -1 ) <=> ( $a['stats'][ $slug ][1] ?? -1 ) );
		$cards = '';
		foreach ( array_slice( $pool, 0, 4 ) as $group ) {
			$cards .= self::group( $group, $slug );
		}
		$url = HS_Arena_Legendaries_Page::url() . ( 'all' === $slug ? '' : '#class=' . $slug );
		return '<section class="ah-groups"><div class="ah-bar"><h2>Легендарные группы</h2>'
			. ( $cards ? '<button type="button" data-draft hidden>Мой драфт</button>' : '' )
			. ( $groups ? '<button type="button" data-search hidden>Найти карту</button>' : '' )
			. '<a href="' . esc_url( $url ) . '">Все группы</a></div>'
			. ( '' === $cards ? '<p>Для этого класса пока нет данных о группах.</p>' : '<div class="ah-grid">' . $cards . '</div>' ) . '</section>';
	}

	/**
	 * A legendary, its companion cards and the chosen bucket's figures.
	 *
	 * @param array<string,mixed> $group Validated group.
	 * @param string              $slug Bucket.
	 */
	private static function group( array $group, string $slug ): string {
		$stat = $group['stats'][ $slug ];
		return '<article data-group="' . esc_attr( $group['id'] ) . '">' . self::cards( $group )
			. '<footer><span>Победы <b>' . esc_html( HS_Arena_Legendaries_Render::figure( $stat[0] ) )
			. '</b></span> <span>Выбор <b>' . esc_html( HS_Arena_Legendaries_Render::figure( $stat[1] ) ) . '</b></span>'
			. '<button type="button" hidden>Сравнить</button></footer></article>';
	}

	/**
	 * Shared cards for the overview and the draft.
	 *
	 * @param array<string,mixed> $group Validated group.
	 */
	private static function cards( array $group ): string {
		$id     = $group['id'];
		$name   = '' === $group['name'] ? $id : $group['name'];
		$legacy = HS_Arena_Legendaries_Render::render( $id, 256 );
		$webp   = class_exists( HS_Card_Renders::class ) ? HS_Card_Renders::url( $id ) : '';
		return '<h3>' . esc_html( $name ) . '</h3><div class="ah-cards"><a href="' . esc_url( HS_Arena_Legendaries_Render::render( $id, 512 ) ) . '" data-hs-lightbox>'
			. '<img width="256" height="388" loading="lazy" src="' . esc_url( $webp ? $webp : $legacy ) . '" alt="' . esc_attr( $name ) . '"'
			. ( $webp ? HS_Card_Image::attributes( $legacy ) : '' ) . '></a>'
			. HS_Arena_Legendaries_Render::panel( $group['cards'], false ) . '</div>';
	}

	/**
	 * One inert template for all classes, including groups outside the top four.
	 *
	 * @param list<array<string,mixed>> $groups Validated snapshots.
	 */
	private static function draft( array $groups ): string {
		$catalog = '';
		foreach ( $groups as $group ) {
			$stats = array();
			foreach ( $group['stats'] as $slug => $values ) {
				$stats[ str_replace( '-', '', $slug ) ] = array( $values[0], $values[1] );
			}
			if ( $stats ) {
				$catalog .= '<article data-entry="' . esc_attr( $group['id'] ) . '" data-stats="' . esc_attr( (string) wp_json_encode( $stats ) ) . '">'
					. self::cards( $group ) . '</article>';
			}
		}
		return '' === $catalog ? '' : '<template data-catalog>' . $catalog . '</template>'
			. '<dialog aria-labelledby="ah-find-title" data-find><div class="ah-bar"><h2 id="ah-find-title"></h2><form method="dialog"><button>Закрыть</button></form></div>'
			. '<input type="search" aria-label="Название карты или группы" placeholder="Название карты или группы" autocomplete="off">'
			. '<div class="ah-matches"></div></dialog>';
	}

	/**
	 * Recent completed runs for this selection.
	 *
	 * @param string   $key Selected class.
	 * @param string[] $links Escaped links to public decks.
	 */
	private static function runs( string $key, array $links ): string {
		$list = array() === $links ? '<p>Свежих колод этого класса пока нет.</p>' : '<div>' . implode( '', $links ) . '</div>';
		return '<section class="ah-runs"><div class="ah-bar"><h2>Колоды на 12 побед</h2><a href="' . esc_url( self::decks( $key ) ) . '">Все колоды</a></div>'
			. $list . '</section>';
	}

	/**
	 * Daily changes and a class picker in original win-rate order.
	 *
	 * @param array<string,list<float>>               $classes Class data, highest win rate first.
	 * @param array<string,array<string,list<float>>> $history Daily snapshots.
	 */
	private static function statistics( array $classes, array $history ): string {
		$rows    = '';
		$choices = '';
		foreach ( $classes as $key => $row ) {
			$name     = esc_html( HS_Arena_Class_Tiers_Data::name( $key ) );
			$delta    = HS_Arena_Class_Tiers_Render::delta( $history, $key, 0 );
			$change   = null === $delta ? '—' : HS_Arena_Class_Tiers_Format::signed( $delta ) . ' п.п.';
			$trend    = null === $delta || 0.0 === $delta ? '' : ( $delta > 0 ? ' class="ah-up"' : ' class="ah-down"' );
			$figures  = self::figures( $row );
			$rows    .= '<tr data-stat="' . esc_attr( $key ) . '"><th scope="row">' . $name . '</th><td' . $trend . '>' . esc_html( $change ) . '</td><td>'
				. esc_html( $figures['seven'] ) . '</td><td>' . esc_html( $figures['pick'] ) . '</td></tr>';
			$choices .= '<label><input type="checkbox" value="' . esc_attr( $key ) . '">' . self::face( $key ) . $name . '</label>';
		}
		return '<section><div class="ah-bar"><h2>Статистика классов</h2><a href="' . esc_url( HS_Arena_Class_Tiers_Page::url() ) . '">Графики</a></div>'
			. '<table aria-label="Статистика классов Арены"><thead><tr><th scope="col">Класс</th><th scope="col" title="Изменение доли побед в процентных пунктах">За сутки</th>'
			. '<th scope="col">7+ побед</th><th scope="col">Выбор</th></tr></thead><tbody>' . $rows . '</tbody></table></section>'
			. '<dialog data-minimum="' . (int) HS_Arena_Class_Tiers_Data::FEW_DRAFTS . '" aria-labelledby="ah-compare-title"><form method="dialog"><div class="ah-bar"><h2 id="ah-compare-title">Сравнить классы</h2><button>Закрыть</button></div>'
			. '<p>Выберите до трёх классов, которые вам предложили на Арене.</p><div class="ah-options">' . $choices . '</div>'
			. '<div class="ah-summary"><span role="status"></span><button type="reset">Сбросить</button></div><div class="ah-results"></div></form></dialog>';
	}
}
