<?php
/**
 * Arena overview built from the two validated hourly snapshots.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Render the leader on the server and keep alternate selections inert until needed. */
final class HS_Arena_Hub {
	private const METRICS = array(
		'winrate' => 'Победы',
		'seven'   => '7+ побед',
		'pick'    => 'Выбор',
		'drafts'  => 'Забеги',
	);

	/**
	 * Overview inside the Newspaper frame.
	 *
	 * @param array{classes: array<string, list<float>>, fetched_at: int, patches: list<array{version: string, at: int, url: string}>} $stored Tier snapshot.
	 */
	public static function page( array $stored ): string {
		$classes = $stored['classes'];
		$leader  = array_key_first( $classes );
		$groups  = class_exists( HS_Arena_Legendaries_Page::class ) && ! HS_Arena_Legendaries_Page::disabled()
			? HS_Arena_Legendaries_Sync::stored()['groups'] : null;
		$body    = '<h1>Арена Hearthstone</h1><p>Статистика классов пока недоступна.</p><a href="' . esc_url( home_url( '/arena-decks/' ) ) . '">Колоды на 12 побед</a>';
		if ( null !== $leader ) {
			$panels = '';
			foreach ( array_merge( array_keys( $classes ), array( 'all' ) ) as $key ) {
				$panel   = self::panel( $key, $classes[ $key ] ?? null, $groups );
				$panels .= $leader === $key ? '<div data-current>' . $panel . '</div>' : '<template data-panel="' . esc_attr( $key ) . '">' . $panel . '</template>';
			}
			$body = '<div class="ah-title"><h1>Арена Hearthstone</h1><div class="ah-controls" hidden><a href="#all" data-all>Все классы</a><select aria-label="Выбрать класс"></select></div></div>'
				. '<div class="ah-layout">' . self::ranking( $classes ) . $panels . '</div>';
		}
		$category = get_category_by_slug( 'arena-hearthstone' );
		$guides   = $category instanceof WP_Term ? '<a href="' . esc_url( (string) get_category_link( $category ) ) . '">Гайды по Арене</a>' : '';
		return '<div class="td-main-content-wrap td-main-page-wrap td-container-wrap"><main class="td-container" id="mc-arena">'
			. self::heading( $stored ) . $body
			. '<nav class="ah-more" aria-label="Ещё по Арене"><a href="' . esc_url( HS_Arena_Class_Tiers_Page::url() ) . '">Статистика классов и графики</a>'
			. $guides . '</nav></main></div>';
	}

	/**
	 * Breadcrumbs, patch and date of collection.
	 *
	 * @param array{classes: array<string, list<float>>, fetched_at: int, patches: list<array{version: string, at: int, url: string}>} $stored Snapshot.
	 */
	private static function heading( array $stored ): string {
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
		return '<div class="ah-meta"><nav aria-label="Вы здесь"><a href="' . esc_url( home_url( '/' ) ) . '">Главная</a> › <span aria-current="page">Арена</span></nav>'
			. $meta . '</div>';
	}

	/**
	 * The same local hero art as the tier list.
	 *
	 * @param string $key Class slug.
	 */
	private static function art( string $key ): string {
		$file = dirname( __DIR__ ) . '/hs-manacost-category-archive/art/card-' . $key . '.webp';
		return '<img class="ah-art" alt="" width="480" height="240" data-no-lazy="1" src="' . esc_url( plugin_dir_url( $file ) . basename( $file ) ) . '">';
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
			. '<a href="' . esc_url( self::decks( $key ) ) . '">Колоды на 12 побед</a></div>' . $figures . '</div>'
			. ( null !== $groups ? self::groups( $key, $groups ) : '' );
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
		return '<section class="ah-groups"><div class="ah-bar"><h2>Легендарные группы</h2><a href="' . esc_url( $url ) . '">Все группы</a></div>'
			. ( '' === $cards ? '<p>Для этого класса пока нет данных о группах.</p>' : '<div class="ah-grid">' . $cards . '</div>' ) . '</section>';
	}

	/**
	 * A legendary, its companion cards and the chosen bucket's figures.
	 *
	 * @param array<string,mixed> $group Validated group.
	 * @param string              $slug Bucket.
	 */
	private static function group( array $group, string $slug ): string {
		$tiles = '';
		foreach ( $group['cards'] as $card ) {
			$tiles .= HS_Arena_Legendaries_Render::tile( $card, false );
		}
		$id   = $group['id'];
		$name = '' === $group['name'] ? $id : $group['name'];
		$stat = $group['stats'][ $slug ];
		return '<article><h3>' . esc_html( $name ) . '</h3><div class="ah-cards"><a href="' . esc_url( HS_Arena_Legendaries_Render::render( $id, 512 ) ) . '" data-hs-lightbox>'
			. '<img width="256" height="388" loading="lazy" src="' . esc_url( HS_Arena_Legendaries_Render::render( $id, 256 ) ) . '" alt="' . esc_attr( $name ) . '"></a>'
			. '<div>' . $tiles . '</div></div><footer>Победы <b>' . esc_html( HS_Arena_Legendaries_Render::figure( $stat[0] ) )
			. '</b> Выбор <b>' . esc_html( HS_Arena_Legendaries_Render::figure( $stat[1] ) ) . '</b></footer></article>';
	}
}
