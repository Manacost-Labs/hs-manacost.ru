<?php
/**
 * Advertising slots: the list of every place and the header carousel cabinet.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * One compact row per place: what it shows, its state and 30-day numbers.
 * A row opens the cabinet of the place; the carousel has its own cabinet.
 *
 * @phpstan-import-type Creative from HS_Ad_Slots_Model
 * @phpstan-import-type SlotDef from HS_Ad_Slots_Catalog
 */
final class HS_Ad_Slots_Admin_Board {

	/** Header carousel slides in the order the site shows them. */
	public const SLIDES = array( 'header_1', 'header_2', 'header' );

	/** Short names of the slides. */
	private const SLIDE_NAMES = array(
		'header_1' => 'Слайд 1',
		'header_2' => 'Слайд 2',
		'header'   => 'Слайд 3',
	);

	/** Sections of the list; the header slides come first. */
	private const SECTIONS = array(
		'header'     => 'Шапка сайта',
		'articles'   => 'Статьи, патчи и гайды',
		'decks'      => 'Лента колод и подборки',
		'sections'   => 'Рубрики, лента сайта, классы и Арена',
		'everywhere' => 'На всех страницах',
	);

	/** State filters above the list. */
	private const FILTERS = array(
		'all'   => 'Все',
		'live'  => 'Показываются',
		'empty' => 'Свободные',
		'other' => 'Выключены, ждут или закончились',
	);

	/**
	 * The list of places.
	 *
	 * @param string $state Status flag.
	 */
	public static function overview( string $state ): void {
		$days   = HS_Ad_Slots_Admin_Cabinet::period();
		$rows   = self::rows( $days );
		$counts = array_count_values( array_map( static fn( array $row ): string => $row['filter'], $rows ) );
		$views  = array_sum( array_column( $rows, 'views' ) );
		$clicks = array_sum( array_column( $rows, 'clicks' ) );
		echo '<div class="hs-ad-list__head"><h1>Рекламные места</h1><p>';
		printf( '<a href="%s" target="_blank" rel="noopener">Пробная страница ↗</a> · <a href="%s">Витрина для рекламодателей</a>', esc_url( HS_Ad_Slots_Route::trial_url() ), esc_url( admin_url( 'admin.php?page=' . HS_Ad_Slots_Admin::SHOWCASE ) ) );
		echo '</p></div>';
		HS_Ad_Slots_Admin_View::notice( $state );
		self::attention();
		HS_Ad_Slots_Admin_Cabinet::periods( '', $days );
		echo '<div class="hs-ad-list__kpis">';
		self::kpi( 'Показываются', ( $counts['live'] ?? 0 ) . ' из ' . count( $rows ), 'мест с рекламой или партнёром' );
		self::kpi( 'Свободно', (string) ( $counts['empty'] ?? 0 ), 'мест можно продать' );
		HS_Ad_Slots_Admin_Cabinet::kpi( 'Показы', $views, array_sum( array_column( $rows, 'previous_views' ) ), $days );
		HS_Ad_Slots_Admin_Cabinet::kpi( 'Клики', $clicks, array_sum( array_column( $rows, 'previous_clicks' ) ), $days );
		echo '</div>';
		echo '<p class="hs-ad-cab__note">Текущие размещения · CTR ' . esc_html( HS_Ad_Slots_Stats::ctr( $views, $clicks ) ) . ' · Сегодня входит в выбранный период. Прошлые размещения доступны в истории каждого места.</p>';
		echo '<details class="hs-ad-edit__more"><summary>Динамика по дням</summary>';
		HS_Ad_Slots_Admin_Cabinet::charts( self::combined_daily( $rows ) );
		echo '</details><div class="hs-ad-list__filters" role="group" aria-label="Показать места">';
		foreach ( self::FILTERS as $filter => $label ) {
			$count = 'all' === $filter ? count( $rows ) : ( $counts[ $filter ] ?? 0 );
			printf( '<button type="button" class="button%s" data-hs-filter="%s" aria-pressed="%s">%s <span>%d</span></button>', 'all' === $filter ? ' is-active' : '', esc_attr( $filter ), 'all' === $filter ? 'true' : 'false', esc_html( $label ), (int) $count );
		}
		echo '</div>';
		foreach ( self::SECTIONS as $section => $label ) {
			$in = array_filter( $rows, static fn( array $row ): bool => $row['section'] === $section );
			if ( array() === $in ) {
				continue;
			}
			echo '<section class="hs-ad-list__section" data-hs-section><h2>' . esc_html( $label ) . '</h2>';
			self::table( $in, 'header' === $section, $days );
			echo '</section>';
		}
		echo '<p class="hs-ad-list__empty" hidden>Таких мест нет.</p>';
	}

	/**
	 * Cabinet of the header carousel: how it turns, the delay and its slides.
	 *
	 * @param string $state Status flag.
	 */
	public static function carousel( string $state ): void {
		$saved = HS_Ad_Slots_Model::store()['slots'];
		printf( '<p class="hs-ad-cab__back"><a href="%s">← Все рекламные места</a></p>', esc_url( HS_Ad_Slots_Admin::url() ) );
		echo '<h1>Карусель в шапке</h1><p class="hs-ad-edit__where">Баннеры рядом с логотипом на всех страницах сайта. Слайды сменяют друг друга по кругу; пустой слайд пропускается.</p>';
		HS_Ad_Slots_Admin_View::notice( $state );
		self::header( $saved );
		echo '<h2>Слайды</h2>';
		self::table( array_filter( self::rows( 30 ), static fn( array $row ): bool => in_array( $row['slot'], self::SLIDES, true ) ), false, 30 );
	}

	/**
	 * What a place shows now: picture, link, state and advertiser.
	 *
	 * @param string                    $slot     Slot key.
	 * @param array<string, mixed>|null $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 * @return array{state: string, image: string, link: string, name: string}
	 */
	public static function now( string $slot, ?array $creative ): array {
		$builtin = HS_Ad_Slots_Partners::builtin( $slot );
		$state   = null === $creative ? ( null === $builtin ? 'empty' : 'live' ) : HS_Ad_Slots_Model::state( $creative );
		$image   = null !== $creative && $creative['image_id'] > 0 ? (string) wp_get_attachment_image_url( $creative['image_id'], 'branding' === $slot ? 'medium_large' : 'full' ) : ( $builtin['image'] ?? '' );
		$link    = null !== $creative ? $creative['link'] : ( $builtin['link'] ?? '' );
		return array(
			'state' => $state,
			'image' => $image,
			'link'  => $link,
			'name'  => null !== $creative ? HS_Ad_Slots_Model::site_name( $link ) : ( $builtin['advertiser'] ?? '' ),
		);
	}

	/**
	 * State badge.
	 *
	 * @param string                    $state    State or empty.
	 * @param array<string, mixed>|null $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 */
	public static function pill( string $state, ?array $creative ): string {
		$labels = array(
			'live'      => 'Показывается',
			'scheduled' => 'Запланировано',
			'ended'     => 'Закончилось',
			'off'       => 'Выключено',
			'empty'     => 'Свободно',
		);
		$text   = $labels[ $state ] ?? $state;
		$class  = $state;
		if ( 'scheduled' === $state && null !== $creative ) {
			$text .= ' с ' . wp_date( 'j F, H:i', $creative['starts'] );
		}
		$days = null !== $creative ? HS_Ad_Slots_Model::days_left( $creative ) : null;
		if ( null !== $days && $days < HS_Ad_Slots_Model::ENDING_DAYS ) {
			$class = 'ending';
			$text  = 'Закончится ' . ( 0 === $days ? 'сегодня' : wp_date( 'j F', $creative['ends'] ) );
		}
		return '<span class="hs-ad-board__pill is-' . esc_attr( $class ) . '">' . esc_html( $text ) . '</span>';
	}

	/**
	 * Button that puts a short description of the place for an advertiser on the clipboard.
	 *
	 * @param array<string, mixed> $def Slot definition.
	 * @phpstan-param SlotDef $def
	 */
	public static function copy_button( array $def ): string {
		return '<button type="button" class="button hs-ad-board__copy" data-hs-copy-text="' . esc_attr( self::copy_text( $def ) ) . '" title="' . esc_attr( 'Скопировать описание места, чтобы отправить рекламодателю' ) . '">Скопировать для рекламодателя</button>';
	}

	/**
	 * Plain description of a place: name, where it is shown, devices, picture size and the showcase link.
	 *
	 * @param array<string, mixed> $def Slot definition.
	 * @phpstan-param SlotDef $def
	 */
	public static function copy_text( array $def ): string {
		$devices = array(
			'mobile'  => 'телефон',
			'desktop' => 'компьютер',
		);
		$lines   = array(
			'Рекламное место на ' . wp_parse_url( home_url(), PHP_URL_HOST ) . ': ' . $def['title'],
			'Где: ' . $def['where'],
			'Устройства: ' . implode( ' и ', array_intersect_key( $devices, array_flip( $def['devices'] ) ) ),
		);
		if ( '' !== $def['size'] ) {
			$lines[] = 'Размер картинки: ' . $def['size'];
		}
		$lines[] = 'Как выглядит: ' . HS_Ad_Slots_Route::showcase_url() . '#mesto-' . $def['n'];
		return implode( "\n", $lines );
	}

	/**
	 * « · до 12 декабря» for a running placement with an end date.
	 *
	 * @param array<string, mixed>|null $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 */
	public static function until( ?array $creative ): string {
		if ( null === $creative || $creative['ends'] <= 0 || 'live' !== HS_Ad_Slots_Model::state( $creative ) ) {
			return '';
		}
		return ' · до ' . wp_date( 'j F', $creative['ends'] );
	}

	/** Warning above the list about placements that end soon or have ended. */
	private static function attention(): void {
		$items = array();
		foreach ( HS_Ad_Slots_Model::attention() as $slot => $item ) {
			$def = HS_Ad_Slots_Catalog::get( $slot );
			if ( null === $def ) {
				continue;
			}
			$title   = isset( self::SLIDE_NAMES[ $slot ] ) ? self::SLIDE_NAMES[ $slot ] . ' карусели' : $def['title'];
			$when    = 'ended' === $item['state'] ? 'закончилось ' . wp_date( 'j F', $item['ends'] ) : ( 0 === $item['days'] ? 'заканчивается сегодня' : 'закончится ' . wp_date( 'j F', $item['ends'] ) );
			$items[] = sprintf( '<a href="%s">%s</a> — %s', esc_url( HS_Ad_Slots_Admin::url( $slot ) ), esc_html( $title ), esc_html( $when ) );
		}
		if ( array() === $items ) {
			return;
		}
		echo '<div class="notice notice-warning inline hs-ad-list__attention"><p><strong>Сроки размещений:</strong> ' . implode( '; ', $items ) . '. Продлите дату окончания в кабинете места или поставьте новую рекламу.</p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Parts escaped above.
	}

	/**
	 * Every place with its state and numbers.
	 *
	 * @param int $days Report period in days.
	 * @return list<array{slot: string, def: SlotDef, section: string, now: array{state: string, image: string, link: string, name: string}, creative: Creative|null, filter: string, counter: int, views: int, clicks: int, previous_views: int, previous_clicks: int, daily: list<array{day: string, views: int, clicks: int}>}>
	 */
	private static function rows( int $days ): array {
		$saved = HS_Ad_Slots_Model::store()['slots'];
		$ids   = array_merge( array_column( $saved, 'id' ), array_values( HS_Ad_Slots_Partners::BUILTIN_IDS ) );
		$daily = HS_Ad_Slots_Stats::daily_many( $ids, 2 * $days );
		$rows  = array();
		foreach ( HS_Ad_Slots_Catalog::all() as $slot => $def ) {
			if ( ! $def['wired'] ) {
				continue;
			}
			$creative = $saved[ $slot ] ?? null;
			$now      = self::now( $slot, $creative );
			$builtin  = HS_Ad_Slots_Partners::builtin_counter( $slot );
			$counter  = $builtin > 0 ? $builtin : ( $creative['id'] ?? 0 );
			$series   = $daily[ $counter ] ?? array();
			$current  = array_slice( $series, 0, $days );
			$numbers  = HS_Ad_Slots_Stats::sum_days( $current );
			$previous = HS_Ad_Slots_Stats::sum_days( array_slice( $series, $days ) );
			$rows[]   = array(
				'slot'            => $slot,
				'def'             => $def,
				'section'         => in_array( $slot, self::SLIDES, true ) ? 'header' : $def['group'],
				'now'             => $now,
				'creative'        => $creative,
				'filter'          => in_array( $now['state'], array( 'live', 'empty' ), true ) ? $now['state'] : 'other',
				'counter'         => $counter,
				'views'           => $numbers['views'],
				'clicks'          => $numbers['clicks'],
				'previous_views'  => $previous['views'],
				'previous_clicks' => $previous['clicks'],
				'daily'           => $current,
			);
		}
		return $rows;
	}

	/**
	 * Combine the per-place series for the overview trend and its data table.
	 *
	 * @param array $rows Place rows.
	 * @phpstan-param list<array{daily: list<array{day: string, views: int, clicks: int}>, ...}> $rows
	 * @return list<array{day: string, views: int, clicks: int}>
	 */
	private static function combined_daily( array $rows ): array {
		$combined = array();
		foreach ( $rows as $row ) {
			foreach ( $row['daily'] as $day ) {
				$key = $day['day'];
				if ( ! isset( $combined[ $key ] ) ) {
					$combined[ $key ] = $day;
					continue;
				}
				$combined[ $key ]['views']  += $day['views'];
				$combined[ $key ]['clicks'] += $day['clicks'];
			}
		}
		return array_values( $combined );
	}

	/**
	 * Table of places.
	 *
	 * @param array<int, array<string, mixed>> $rows     Rows from rows().
	 * @param bool                             $carousel Whether to start with the carousel row.
	 * @param int                              $days     Report period in days.
	 */
	private static function table( array $rows, bool $carousel, int $days ): void {
		echo '<table class="hs-ad-list"><thead><tr><th scope="col">Место</th><th scope="col">Сейчас</th><th scope="col" class="num">Показы, ' . esc_html( (string) $days ) . ' дн.</th><th scope="col" class="num">Клики</th><th scope="col" class="num">CTR</th><th scope="col">Динамика показов</th><th scope="col"><span class="screen-reader-text">Действие</span></th></tr></thead><tbody>';
		if ( $carousel ) {
			self::carousel_row();
		}
		foreach ( $rows as $row ) {
			self::row( $row, $days );
		}
		echo '</tbody></table>';
	}

	/**
	 * One place.
	 *
	 * @param array<string, mixed> $row  Row from rows().
	 * @param int                  $days Report period in days.
	 */
	private static function row( array $row, int $days ): void {
		$def      = $row['def'];
		$now      = $row['now'];
		$creative = $row['creative'];
		$url      = HS_Ad_Slots_Admin::url( $row['slot'] );
		$title    = isset( self::SLIDE_NAMES[ $row['slot'] ] ) ? self::SLIDE_NAMES[ $row['slot'] ] . ' карусели' : $def['title'];
		$counted  = $row['counter'] > 0;
		printf( '<tr class="hs-ad-list__row" data-status="%s" data-href="%s">', esc_attr( $row['filter'] ), esc_url( $url ) );
		echo '<td class="hs-ad-list__place">' . self::thumb( $row['slot'], $def, $now['image'] ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in thumb().
			. '<div><a class="hs-ad-list__name" href="' . esc_url( $url ) . '">' . esc_html( $title ) . '</a><span class="hs-ad-list__where">' . esc_html( $def['where'] ) . '</span></div></td>';
		echo '<td class="hs-ad-list__now">' . self::pill( $now['state'], $creative ) // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in pill().
			. ( '' !== $now['name'] ? '<span class="hs-ad-list__who">' . esc_html( $now['name'] . self::until( $creative ) ) . '</span>' : '' );
		if ( $counted && null !== $creative && $row['counter'] !== $creative['id'] ) {
			echo '<span class="hs-ad-list__who">Статистика встроенной рекламы</span>';
		}
		echo '</td>';
		echo '<td class="num">' . esc_html( $counted ? number_format_i18n( $row['views'] ) : '—' ) . '</td>';
		echo '<td class="num">' . esc_html( $counted ? number_format_i18n( $row['clicks'] ) : '—' ) . '</td>';
		echo '<td class="num">' . esc_html( $counted ? HS_Ad_Slots_Stats::ctr( $row['views'], $row['clicks'] ) : '—' ) . '</td>';
		echo '<td>' . HS_Ad_Slots_Admin_Chart::sparkline( array_reverse( array_column( $row['daily'], 'views' ) ) ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		printf( '<td class="hs-ad-list__go"><a class="button" href="%s">%s</a>', esc_url( $url ), esc_html( 'empty' === $now['state'] ? 'Поставить рекламу' : 'Открыть' ) );
		if ( $counted ) {
			printf(
				'<a class="hs-ad-list__stats" href="%s" aria-label="%s">Статистика</a>',
				esc_url(
					HS_Ad_Slots_Admin::url(
						$row['slot'],
						'',
						array(
							'tab'    => 'stats',
							'period' => (string) $days,
						)
					)
				),
				esc_attr( 'Статистика — ' . $title )
			);
		}
		echo '</td></tr>';
	}

	/** Row that opens the carousel cabinet. */
	private static function carousel_row(): void {
		$saved  = HS_Ad_Slots_Model::store()['slots'];
		$slides = count( self::slides( $saved ) );
		$url    = HS_Ad_Slots_Admin::url( '', '', array( 'view' => 'carousel' ) );
		printf( '<tr class="hs-ad-list__row is-carousel" data-status="all" data-href="%s">', esc_url( $url ) );
		echo '<td class="hs-ad-list__place"><span class="hs-ad-list__thumb is-icon dashicons dashicons-images-alt2" aria-hidden="true"></span><div><a class="hs-ad-list__name" href="' . esc_url( $url ) . '">Карусель в шапке</a><span class="hs-ad-list__where">Порядок слайдов, задержка смены и как она крутится</span></div></td>';
		printf( '<td class="hs-ad-list__now" colspan="5">%s</td>', esc_html( sprintf( 'Слайдов на сайте: %d · смена каждые %d с', $slides, HS_Ad_Slots_Model::rotation() ) ) );
		printf( '<td class="hs-ad-list__go"><a class="button" href="%s">Настроить</a></td></tr>', esc_url( $url ) );
	}

	/**
	 * Small picture of a place: its current creative, or the place screenshot.
	 *
	 * @param string               $slot  Slot key.
	 * @param array<string, mixed> $def   Slot definition.
	 * @phpstan-param SlotDef $def
	 * @param string               $image Current picture.
	 */
	private static function thumb( string $slot, array $def, string $image ): string {
		if ( '' !== $image ) {
			return '<img class="hs-ad-list__thumb is-picture' . ( 'branding' === $slot ? ' is-wallpaper' : '' ) . '" src="' . esc_url( $image ) . '" alt="" loading="lazy">';
		}
		$files = HS_Ad_Slots_Catalog::mockups( $def );
		$file  = $files['mobile'] ?? reset( $files );
		return false !== $file ? '<img class="hs-ad-list__thumb is-mockup" src="' . esc_url( HS_Ad_Slots_Showcase::mockup_url( (string) $file ) ) . '" alt="" loading="lazy">' : '<span class="hs-ad-list__thumb"></span>';
	}

	/**
	 * Number block above the list.
	 *
	 * @param string $label Name.
	 * @param string $value Value.
	 * @param string $note  Small text.
	 */
	private static function kpi( string $label, string $value, string $note ): void {
		echo '<div class="hs-ad-cab__kpi"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( $value ) . '</strong><small>' . esc_html( $note ) . '</small></div>';
	}

	/**
	 * Slides that are on the site now, in order.
	 *
	 * @param array<string, mixed> $saved Saved creatives by slot.
	 * @phpstan-param array<string, Creative> $saved
	 * @return list<array{number: int, state: string, image: string, link: string, name: string}>
	 */
	private static function slides( array $saved ): array {
		$slides = array();
		foreach ( self::SLIDES as $index => $slot ) {
			$now = self::now( $slot, $saved[ $slot ] ?? null );
			if ( 'live' === $now['state'] && '' !== $now['image'] ) {
				$slides[] = array( 'number' => $index + 1 ) + $now;
			}
		}
		return $slides;
	}

	/**
	 * Header carousel as visitors see it: slides in turn, their links and the delay.
	 *
	 * @param array<string, mixed> $saved Saved creatives by slot.
	 * @phpstan-param array<string, Creative> $saved
	 */
	private static function header( array $saved ): void {
		$slides  = self::slides( $saved );
		$seconds = HS_Ad_Slots_Model::rotation();
		echo '<section class="hs-ad-board__carousel" data-hs-carousel data-interval="' . esc_attr( (string) ( $seconds * 1000 ) ) . '">';
		echo '<div class="hs-ad-board__row"><strong class="hs-ad-board__name">Так карусель крутится на сайте</strong></div>';
		if ( array() === $slides ) {
			echo '<div class="hs-ad-board__picture is-empty">Сейчас в шапке нет баннеров</div>';
		} else {
			echo '<div class="hs-ad-board__stage">';
			foreach ( $slides as $i => $slide ) {
				echo '<img class="hs-ad-board__slide' . ( 0 === $i ? ' is-active' : '' ) . '" src="' . esc_url( $slide['image'] ) . '" alt="' . esc_attr( 'Слайд ' . $slide['number'] ) . '">';
			}
			echo '</div><div class="hs-ad-board__progress" aria-hidden="true"><i></i></div><ol class="hs-ad-board__order">';
			foreach ( $slides as $i => $slide ) {
				printf(
					'<li class="%1$s"><button type="button" data-index="%2$d"><b>%3$d</b> %4$s</button> <span>%5$s</span></li>',
					0 === $i ? 'is-active' : '',
					(int) $i,
					(int) $slide['number'],
					esc_html( '' !== $slide['name'] ? $slide['name'] : 'Слайд ' . $slide['number'] ),
					esc_html( (string) preg_replace( '#^https?://(www\.)?#', '', $slide['link'] ) )
				);
			}
			echo '</ol>';
		}
		printf( '<form method="post" action="%s" class="hs-ad-board__speed">', esc_url( admin_url( 'admin-post.php' ) ) );
		echo '<input type="hidden" name="action" value="' . esc_attr( HS_Ad_Slots_Admin::ROTATION ) . '">';
		wp_nonce_field( HS_Ad_Slots_Admin::ROTATION );
		echo '<label for="hs-ad-seconds">Менять баннер каждые</label> <input type="number" id="hs-ad-seconds" name="seconds" min="3" max="30" step="1" required value="' . esc_attr( (string) $seconds ) . '"> <span>секунд</span> <button type="submit" class="button">Сохранить</button></form>';
		echo '<p class="hs-ad-board__hint">' . esc_html( self::rotation_text( count( $slides ), $seconds ) ) . '</p></section>';
	}

	/**
	 * Plain description of the rotation.
	 *
	 * @param int $count   Slides on the site.
	 * @param int $seconds Seconds per slide.
	 */
	private static function rotation_text( int $count, int $seconds ): string {
		if ( $count < 2 ) {
			return 'Пока в шапке один баннер или меньше, карусель стоит на месте.';
		}
		return sprintf(
			'%1$d баннера по кругу: каждый виден %2$d с, полный круг %3$d с. Смена плавная, около 0,7 с. Пока посетитель держит мышь над баннером, карусель стоит.',
			$count,
			$seconds,
			$count * $seconds
		);
	}
}
