<?php
/**
 * Advertising slots: the cabinet of one place — statistics, advertiser tools and history.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tabs of a place besides its form: charts with a period switch, the report
 * link and texts for an advertiser, and every earlier placement.
 *
 * @phpstan-import-type Creative from HS_Ad_Slots_Model
 * @phpstan-import-type SlotDef from HS_Ad_Slots_Catalog
 */
final class HS_Ad_Slots_Admin_Cabinet {

	/** Tabs and their names. */
	public const TABS = array(
		'ad'      => 'Реклама',
		'stats'   => 'Статистика',
		'client'  => 'Для рекламодателя',
		'history' => 'История',
	);

	/** Periods of the statistics tab in days. */
	public const PERIODS = array( 7, 30, 90 );

	/**
	 * Current tab from the address, «Реклама» by default.
	 */
	public static function tab(): string {
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'ad'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation state.
		return isset( self::TABS[ $tab ] ) ? $tab : 'ad';
	}

	/**
	 * Tab links.
	 *
	 * @param string $slot   Slot key.
	 * @param string $active Active tab.
	 */
	public static function nav( string $slot, string $active ): void {
		echo '<nav class="nav-tab-wrapper hs-ad-cab__tabs" aria-label="Разделы места">';
		foreach ( self::TABS as $tab => $label ) {
			printf(
				'<a class="nav-tab%s" href="%s"%s>%s</a>',
				$tab === $active ? ' nav-tab-active' : '',
				esc_url( HS_Ad_Slots_Admin::url( $slot, '', 'ad' === $tab ? array() : array( 'tab' => $tab ) ) ),
				$tab === $active ? ' aria-current="page"' : '',
				esc_html( $label )
			);
		}
		echo '</nav>';
	}

	/**
	 * Why a period has no numbers yet, in words.
	 *
	 * @param array<string, mixed> $creative    Saved creative.
	 * @phpstan-param Creative $creative
	 * @param int                  $days        Period in days.
	 * @param bool                 $clicks_only Whether only clicks are counted.
	 */
	private static function quiet( array $creative, int $days, bool $clicks_only ): string {
		switch ( HS_Ad_Slots_Model::state( $creative ) ) {
			case 'scheduled':
				return 'Реклама ещё не началась: показ начнётся ' . wp_date( 'j F в H:i', $creative['starts'] ) . '. Тогда здесь появятся цифры.';
			case 'off':
				return 'Реклама выключена во вкладке «Реклама», поэтому на сайте её не видно и цифр нет.';
			case 'ended':
				return sprintf( 'За последние %d дн. %s не было: размещение закончилось %s.', $days, $clicks_only ? 'кликов' : 'показов', wp_date( 'j F', $creative['ends'] ) );
		}
		return sprintf( 'За последние %d дн. %s пока нет. Цифры появляются, когда читатели видят рекламу на сайте; проверить место можно на пробной странице.', $days, $clicks_only ? 'кликов' : 'показов' );
	}

	/**
	 * Statistics of the current creative over 7, 30 or 90 days.
	 *
	 * @param string                    $slot     Slot key.
	 * @param array<string, mixed>|null $creative Current creative.
	 * @phpstan-param Creative|null $creative
	 */
	public static function stats( string $slot, ?array $creative ): void {
		$id = $creative['id'] ?? HS_Ad_Slots_Partners::builtin_counter( $slot );
		if ( $id < 1 ) {
			$text = null !== HS_Ad_Slots_Partners::builtin( $slot )
				? 'Сейчас здесь партнёр по умолчанию. Статистика появится, когда вы поставите сюда рекламу во вкладке «Реклама».'
				: 'На месте пока нет рекламы, поэтому и статистики нет.';
			if ( array() !== HS_Ad_Slots_Model::history( $slot ) ) {
				$text .= ' Цифры прошлых размещений — во вкладке «История».';
			}
			echo '<div class="hs-ad-cab__empty"><p>' . esc_html( $text ) . '</p></div>';
			return;
		}
		$days        = self::period();
		$clicks_only = 'branding' === $slot;
		$now         = HS_Ad_Slots_Stats::totals( array( $id ), $days )[ $id ];
		$double      = HS_Ad_Slots_Stats::totals( array( $id ), 2 * $days )[ $id ];
		$before      = array(
			'views'  => $double['views'] - $now['views'],
			'clicks' => $double['clicks'] - $now['clicks'],
		);
		self::periods( $slot, $days );
		echo '<div class="hs-ad-cab__kpis">';
		if ( ! $clicks_only ) {
			self::kpi( 'Показы', $now['views'], $before['views'], $days );
		}
		self::kpi( 'Клики', $now['clicks'], $before['clicks'], $days );
		if ( ! $clicks_only ) {
			echo '<div class="hs-ad-cab__kpi"><span>CTR</span><strong>' . esc_html( HS_Ad_Slots_Stats::ctr( $now['views'], $now['clicks'] ) ) . '</strong><small>клики ÷ видимые показы</small></div>';
			echo '<div class="hs-ad-cab__kpi"><span>В среднем в день</span><strong>' . esc_html( number_format_i18n( (int) round( $now['views'] / $days ) ) ) . '</strong><small>показов</small></div>';
		}
		echo '</div>';
		if ( 0 === $now['views'] && 0 === $now['clicks'] ) {
			echo '<p class="hs-ad-cab__hint">' . esc_html( null === $creative ? 'Пока нет зарегистрированных показов или кликов встроенного баннера.' : self::quiet( $creative, $days, $clicks_only ) ) . '</p>';
		}
		$daily  = array_reverse( HS_Ad_Slots_Stats::daily( $id, $days ) );
		$views  = array();
		$clicks = array();
		foreach ( $daily as $day ) {
			$views[]  = array(
				'day'   => $day['day'],
				'value' => $day['views'],
			);
			$clicks[] = array(
				'day'   => $day['day'],
				'value' => $day['clicks'],
			);
		}
		if ( ! $clicks_only ) {
			echo HS_Ad_Slots_Admin_Chart::bars( 'Показы по дням', $views, 'показов' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		}
		echo HS_Ad_Slots_Admin_Chart::bars( 'Клики по дням', $clicks, 'кликов' ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		self::table( array_reverse( $daily ), $clicks_only );
		if ( ! $clicks_only && null !== $creative ) {
			printf( '<p><a class="button" href="%s">Скачать CSV за всё время</a></p>', esc_url( HS_Ad_Slots_Report::csv_url( $creative ) ) );
		}
		$all = HS_Ad_Slots_Stats::totals( array( $id ), 0 )[ $id ];
		printf(
			'<p class="hs-ad-cab__note">За всё время этого размещения (%s): %s показов, %s кликов. Показ засчитывается, когда блок не меньше чем наполовину виден непрерывную секунду в открытой вкладке. Повторные события в коротком окне и события роботов отфильтровываются. Быстрый клик может учитываться без показа.</p>',
			esc_html( null === $creative ? 'встроенный баннер' : self::when( $creative ) ),
			esc_html( number_format_i18n( $all['views'] ) ),
			esc_html( number_format_i18n( $all['clicks'] ) )
		);
	}

	/**
	 * Everything to send an advertiser: the report, the place description and links.
	 *
	 * @param string                    $slot     Slot key.
	 * @param array<string, mixed>      $def      Slot definition.
	 * @phpstan-param SlotDef $def
	 * @param array<string, mixed>|null $creative Current creative.
	 * @phpstan-param Creative|null $creative
	 */
	public static function client( string $slot, array $def, ?array $creative ): void {
		echo '<div class="hs-ad-cab__grid">';
		echo '<section class="hs-ad-cab__box"><h2>Отчёт для рекламодателя</h2>';
		if ( null !== $creative && 'branding' !== $slot ) {
			echo '<p>По ссылке рекламодатель видит показы, клики и CTR по дням без доступа к админке. Ссылка секретная и не видна поисковикам.</p>';
			self::share( 'hs-ad-report-url', HS_Ad_Slots_Report::url( $creative ), 'Открыть отчёт ↗' );
		} else {
			echo '<p>' . esc_html( 'branding' === $slot ? 'Для фона считаются только клики, отчёт с показами для него не делается.' : 'Ссылка на отчёт появится, когда на месте будет реклама.' ) . '</p>';
		}
		echo '</section>';
		echo '<section class="hs-ad-cab__box"><h2>Описание места</h2><p>Готовый текст для письма или мессенджера.</p>';
		printf( '<textarea class="large-text" id="hs-ad-place-text" rows="6" readonly>%s</textarea>', esc_textarea( HS_Ad_Slots_Admin_Board::copy_text( $def ) ) );
		echo '<p><button type="button" class="button" data-hs-copy="#hs-ad-place-text">Скопировать текст</button> <span class="hs-ad-slots-admin__copied" role="status" aria-live="polite"></span></p></section>';
		echo '<section class="hs-ad-cab__box"><h2>Требования</h2><dl class="hs-ad-cab__facts">';
		$facts = array(
			'Формат'       => HS_Ad_Slots_Catalog::KINDS[ $def['kind'] ] ?? $def['kind'],
			'Размер'       => '' !== $def['size'] ? $def['size'] : 'без картинки или логотип',
			'Устройства'   => self::devices( $def ),
			'Как ставится' => 'shortcode' === $def['placement'] ? 'Вручную в статью: «Вставить → Рекламное место»' : 'Сам появляется на страницах',
			'Пометка'      => '«Реклама», ссылка открывается в новой вкладке',
		);
		foreach ( $facts as $term => $value ) {
			echo '<div><dt>' . esc_html( $term ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		echo '</dl></section>';
		echo '<section class="hs-ad-cab__box"><h2>Ссылки</h2><p>Место в витрине со скриншотами:</p>';
		self::share( 'hs-ad-place-url', HS_Ad_Slots_Route::showcase_url() . '#mesto-' . $def['n'], 'Открыть витрину ↗' );
		printf( '<p><a href="%s" target="_blank" rel="noopener">Посмотреть место вживую на пробной странице ↗</a></p>', esc_url( HS_Ad_Slots_Route::trial_url() . '#mesto-' . $slot ) );
		echo '</section></div>';
	}

	/**
	 * Every placement of the place with its numbers and report.
	 *
	 * @param string                    $slot     Slot key.
	 * @param array<string, mixed>|null $creative Current creative.
	 * @phpstan-param Creative|null $creative
	 */
	public static function history( string $slot, ?array $creative ): void {
		$items = HS_Ad_Slots_Model::history( $slot );
		if ( null !== $creative ) {
			array_unshift( $items, $creative );
		}
		if ( array() === $items ) {
			echo '<div class="hs-ad-cab__empty"><p>На этом месте ещё не было рекламы.</p></div>';
			return;
		}
		$totals = HS_Ad_Slots_Stats::totals( array_map( static fn( array $c ): int => $c['id'], $items ), 0 );
		echo '<table class="widefat striped hs-ad-cab__history"><thead><tr><th scope="col">Рекламодатель</th><th scope="col">Когда</th><th scope="col">Состояние</th><th scope="col" class="num">Показы</th><th scope="col" class="num">Клики</th><th scope="col" class="num">CTR</th><th scope="col">Отчёт</th></tr></thead><tbody>';
		foreach ( $items as $item ) {
			$t = $totals[ $item['id'] ] ?? array(
				'views'  => 0,
				'clicks' => 0,
			);
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td class="num">%s</td><td class="num">%s</td><td class="num">%s</td><td><a href="%s" target="_blank" rel="noopener">Открыть ↗</a></td></tr>',
				esc_html( '' !== $item['advertiser'] ? $item['advertiser'] : HS_Ad_Slots_Model::site_name( $item['link'] ) ),
				esc_html( self::when( $item ) ),
				esc_html( null !== $creative && $item['id'] === $creative['id'] ? self::state_name( $item ) : 'Снято с места' ),
				esc_html( number_format_i18n( $t['views'] ) ),
				esc_html( number_format_i18n( $t['clicks'] ) ),
				esc_html( HS_Ad_Slots_Stats::ctr( $t['views'], $t['clicks'] ) ),
				esc_url( HS_Ad_Slots_Report::url( $item ) )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * «с 3 декабря 2026 по 10 декабря 2026».
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	public static function when( array $creative ): string {
		$from = $creative['starts'] > 0 ? $creative['starts'] : $creative['created'];
		$text = 'с ' . wp_date( 'j F Y', $from );
		return $creative['ends'] > 0 ? $text . ' по ' . wp_date( 'j F Y', $creative['ends'] ) : $text;
	}

	/**
	 * Name of a creative state.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	public static function state_name( array $creative ): string {
		$names = array(
			'live'      => 'Показывается',
			'scheduled' => 'Запланировано',
			'ended'     => 'Закончилось',
			'off'       => 'Выключено',
		);
		$state = HS_Ad_Slots_Model::state( $creative );
		return $names[ $state ] ?? $state;
	}

	/**
	 * «Телефон и компьютер».
	 *
	 * @param array<string, mixed> $def Slot definition.
	 * @phpstan-param SlotDef $def
	 */
	public static function devices( array $def ): string {
		if ( count( $def['devices'] ) > 1 ) {
			return 'Телефон и компьютер';
		}
		return 'mobile' === ( $def['devices'][0] ?? '' ) ? 'Только телефон' : 'Только компьютер';
	}

	/** Selected period in days. */
	private static function period(): int {
		$days = isset( $_GET['period'] ) ? absint( wp_unslash( $_GET['period'] ) ) : 30; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation state.
		return in_array( $days, self::PERIODS, true ) ? $days : 30;
	}

	/**
	 * Period switch.
	 *
	 * @param string $slot Slot key.
	 * @param int    $days Selected period.
	 */
	private static function periods( string $slot, int $days ): void {
		echo '<div class="hs-ad-cab__periods" role="group" aria-label="Период">';
		foreach ( self::PERIODS as $period ) {
			printf(
				'<a class="button%s" href="%s"%s>%s</a>',
				$period === $days ? ' button-primary' : '',
				esc_url(
					HS_Ad_Slots_Admin::url(
						$slot,
						'',
						array(
							'tab'    => 'stats',
							'period' => (string) $period,
						)
					)
				),
				$period === $days ? ' aria-current="true"' : '',
				esc_html( $period . ' дней' )
			);
		}
		echo '</div>';
	}

	/**
	 * One number with the change against the previous period of the same length.
	 *
	 * @param string $label  Name.
	 * @param int    $value  This period.
	 * @param int    $before Previous period.
	 * @param int    $days   Period length.
	 */
	private static function kpi( string $label, int $value, int $before, int $days ): void {
		$delta = '';
		if ( $before > 0 ) {
			$change = (int) round( 100 * ( $value - $before ) / $before );
			$delta  = ( $change > 0 ? '▲ +' : ( $change < 0 ? '▼ ' : '' ) ) . $change . '% к прошлым ' . $days . ' дням';
		} elseif ( $value > 0 ) {
			$delta = 'в прошлом периоде данных нет';
		}
		echo '<div class="hs-ad-cab__kpi"><span>' . esc_html( $label ) . '</span><strong>' . esc_html( number_format_i18n( $value ) ) . '</strong><small>' . esc_html( $delta ) . '</small></div>';
	}

	/**
	 * The same numbers as a table, newest day first.
	 *
	 * @param list<array{day: string, views: int, clicks: int}> $days        Days.
	 * @param bool                                              $clicks_only Whether views are not counted.
	 */
	private static function table( array $days, bool $clicks_only ): void {
		echo '<details class="hs-ad-edit__more"><summary>Таблица по дням</summary><table class="widefat striped hs-ad-slots-admin__days"><thead><tr><th scope="col">День</th>'
			. ( $clicks_only ? '' : '<th scope="col" class="num">Показы</th>' ) . '<th scope="col" class="num">Клики</th>' . ( $clicks_only ? '' : '<th scope="col" class="num">CTR</th>' ) . '</tr></thead><tbody>';
		foreach ( $days as $row ) {
			echo '<tr><td>' . esc_html( (string) wp_date( 'j F, D', (int) strtotime( $row['day'] . ' 12:00' ) ) ) . '</td>'
				. ( $clicks_only ? '' : '<td class="num">' . esc_html( number_format_i18n( $row['views'] ) ) . '</td>' )
				. '<td class="num">' . esc_html( number_format_i18n( $row['clicks'] ) ) . '</td>'
				. ( $clicks_only ? '' : '<td class="num">' . esc_html( HS_Ad_Slots_Stats::ctr( $row['views'], $row['clicks'] ) ) . '</td>' ) . '</tr>';
		}
		echo '</tbody></table></details>';
	}

	/**
	 * Read-only link with copy and open buttons.
	 *
	 * @param string $id    Field id.
	 * @param string $url   Link.
	 * @param string $label Open button text.
	 */
	private static function share( string $id, string $url, string $label ): void {
		printf(
			'<p class="hs-ad-slots-admin__share"><input type="text" class="regular-text" id="%1$s" value="%2$s" readonly aria-label="Ссылка"> <button type="button" class="button" data-hs-copy="#%1$s">Копировать</button> <a class="button" href="%2$s" target="_blank" rel="noopener">%3$s</a> <span class="hs-ad-slots-admin__copied" role="status" aria-live="polite"></span></p>',
			esc_attr( $id ),
			esc_url( $url ),
			esc_html( $label )
		);
	}
}
