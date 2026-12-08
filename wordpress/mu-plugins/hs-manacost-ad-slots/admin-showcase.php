<?php
/**
 * Advertising slots: the showcase screen for selling places to advertisers.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Every place with its format, size, devices, whether it is free and its
 * numbers; filters, and a proposal assembled from the ticked places.
 *
 * @phpstan-import-type Creative from HS_Ad_Slots_Model
 * @phpstan-import-type SlotDef from HS_Ad_Slots_Catalog
 */
final class HS_Ad_Slots_Admin_Showcase {

	/** The screen. */
	public static function page(): void {
		$saved  = HS_Ad_Slots_Model::store()['slots'];
		$places = HS_Ad_Slots_Catalog::showcase();
		uasort( $places, static fn( array $a, array $b ): int => $a['n'] <=> $b['n'] );
		$ids   = array_merge( array_column( $saved, 'id' ), array_values( HS_Ad_Slots_Partners::BUILTIN_IDS ) );
		$month = HS_Ad_Slots_Stats::totals( $ids, 30 );
		$free  = 0;
		foreach ( array_keys( $places ) as $slot ) {
			$free += 'empty' === HS_Ad_Slots_Admin_Board::now( (string) $slot, $saved[ $slot ] ?? null )['state'] ? 1 : 0;
		}
		echo '<h1>Витрина рекламных мест</h1>';
		printf( '<p class="hs-ad-sc-admin__lead">%s</p>', esc_html( sprintf( 'Мест на сайте: %d, свободно: %d. Отметьте места галочкой — внизу появится кнопка, которая соберёт одно письмо рекламодателю со всеми отмеченными местами.', count( $places ), $free ) ) );
		printf(
			'<p class="hs-ad-slots-admin__share"><label for="hs-ad-showcase-url">Публичная витрина:</label> <input type="text" class="regular-text" id="hs-ad-showcase-url" value="%1$s" readonly> <button type="button" class="button" data-hs-copy="#hs-ad-showcase-url">Копировать ссылку</button> <a class="button" href="%1$s" target="_blank" rel="noopener">Открыть ↗</a> <a class="button" href="%2$s" target="_blank" rel="noopener">Пробная страница ↗</a> <span class="hs-ad-slots-admin__copied" role="status" aria-live="polite"></span></p>',
			esc_url( HS_Ad_Slots_Route::showcase_url() ),
			esc_url( HS_Ad_Slots_Route::trial_url() )
		);
		self::filters();
		echo '<div class="hs-ad-sc-admin__grid">';
		foreach ( $places as $slot => $def ) {
			self::card( (string) $slot, $def, $saved[ $slot ] ?? null, $month );
		}
		echo '</div><p class="hs-ad-sc-admin__none" hidden>Под фильтр не подошло ни одно место.</p>';
		printf(
			'<div class="hs-ad-sc-admin__bar" data-hs-proposal data-site="%1$s" data-showcase="%2$s" data-rates="%3$s" data-mail="%4$s" hidden><span data-hs-proposal-count></span> <button type="button" class="button button-primary" data-hs-proposal-copy>Скопировать предложение</button> <button type="button" class="button-link" data-hs-proposal-clear>Снять отметки</button> <span class="hs-ad-sc-admin__done" role="status" aria-live="polite"></span></div>',
			esc_attr( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ),
			esc_url( HS_Ad_Slots_Route::showcase_url() ),
			esc_url( home_url( '/reklama-na-sajte/' ) ),
			esc_attr( HS_Ad_Slots_Showcase::CONTACT_EMAIL )
		);
	}

	/** Section, state and device filters. */
	private static function filters(): void {
		echo '<div class="hs-ad-sc-admin__filters"><div role="group" aria-label="Раздел сайта">';
		printf( '<button type="button" class="button is-active" data-hs-sc-group="" aria-pressed="true">%s</button>', esc_html( 'Все разделы' ) );
		foreach ( HS_Ad_Slots_Catalog::GROUPS as $group => $label ) {
			printf( '<button type="button" class="button" data-hs-sc-group="%s" aria-pressed="false">%s</button>', esc_attr( $group ), esc_html( $label ) );
		}
		echo '</div><label>Состояние <select data-hs-sc-state><option value="">Любые</option><option value="free">Свободные</option><option value="busy">Занятые</option></select></label>';
		echo '<label>Устройство <select data-hs-sc-device><option value="">Любое</option><option value="mobile">Телефон</option><option value="desktop">Компьютер</option></select></label></div>';
	}

	/**
	 * One place.
	 *
	 * @param string                                     $slot     Slot key.
	 * @param array<string, mixed>                       $def      Slot definition.
	 * @phpstan-param SlotDef $def
	 * @param array<string, mixed>|null                  $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 * @param array<int, array{views: int, clicks: int}> $month    30-day totals.
	 */
	private static function card( string $slot, array $def, ?array $creative, array $month ): void {
		$now  = HS_Ad_Slots_Admin_Board::now( $slot, $creative );
		$free = 'empty' === $now['state'];
		$text = HS_Ad_Slots_Admin_Board::copy_text( $def );
		printf(
			'<article class="hs-ad-sc-admin__card" id="mesto-%1$d" data-group="%2$s" data-state="%3$s" data-devices="%4$s">',
			(int) $def['n'],
			esc_attr( $def['group'] ),
			$free ? 'free' : 'busy',
			esc_attr( implode( ' ', $def['devices'] ) )
		);
		printf(
			'<header><span class="hs-ad-sc-admin__num">%1$d</span><h2>%2$s</h2><label class="hs-ad-sc-admin__pick"><input type="checkbox" data-hs-pick data-text="%3$s"> В предложение</label></header>',
			(int) $def['n'],
			esc_html( $def['title'] ),
			esc_attr( $text )
		);
		echo '<p class="hs-ad-sc-admin__status">' . HS_Ad_Slots_Admin_Board::pill( $now['state'], $creative ) . ' ' . esc_html( self::status( $slot, $now, $creative ) ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in pill().
		echo '<p class="hs-ad-sc-admin__where">' . esc_html( $def['where'] ) . '</p>';
		echo '<dl class="hs-ad-cab__facts">';
		$facts   = array(
			'Формат'       => HS_Ad_Slots_Catalog::KINDS[ $def['kind'] ] ?? $def['kind'],
			'Размер'       => '' !== $def['size'] ? $def['size'] : '—',
			'Устройства'   => HS_Ad_Slots_Admin_Cabinet::devices( $def ),
			'Как ставится' => 'shortcode' === $def['placement'] ? 'вручную в статью' : 'само, на всех нужных страницах',
		);
		$builtin = HS_Ad_Slots_Partners::builtin_counter( $slot );
		$id      = $builtin > 0 ? $builtin : ( $creative['id'] ?? 0 );
		if ( $id > 0 ) {
			$n               = $month[ $id ] ?? array(
				'views'  => 0,
				'clicks' => 0,
			);
			$label           = $builtin > 0 && null !== $creative ? 'Встроенная реклама за 30 дней' : 'За 30 дней';
			$facts[ $label ] = sprintf( '%s показов · %s кликов · CTR %s', number_format_i18n( $n['views'] ), number_format_i18n( $n['clicks'] ), HS_Ad_Slots_Stats::ctr( $n['views'], $n['clicks'] ) );
		}
		foreach ( $facts as $term => $value ) {
			echo '<div><dt>' . esc_html( $term ) . '</dt><dd>' . esc_html( $value ) . '</dd></div>';
		}
		echo '</dl><div class="hs-ad-sc-admin__shots">';
		foreach ( HS_Ad_Slots_Catalog::mockups( $def ) as $device => $file ) {
			$url = HS_Ad_Slots_Showcase::mockup_url( $file );
			printf(
				'<a class="is-%1$s" href="%2$s" target="_blank" rel="noopener"><img src="%2$s" alt="%3$s" loading="lazy"><span>%4$s</span></a>',
				esc_attr( $device ),
				esc_url( $url ),
				esc_attr( $def['title'] ),
				esc_html( 'mobile' === $device ? 'Телефон' : 'Компьютер' )
			);
		}
		echo '</div><div class="hs-ad-sc-admin__actions">';
		printf( '<a class="button button-primary" href="%s">Кабинет места</a>', esc_url( HS_Ad_Slots_Admin::url( $slot ) ) );
		echo HS_Ad_Slots_Admin_Board::copy_button( $def ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in copy_button().
		printf( '<a href="%s" target="_blank" rel="noopener">Вживую ↗</a>', esc_url( HS_Ad_Slots_Route::trial_url() . '#mesto-' . $slot ) );
		echo '</div></article>';
	}

	/**
	 * Who is on the place and until when, in words.
	 *
	 * @param string                                                          $slot     Slot key.
	 * @param array{state: string, image: string, link: string, name: string} $now      What the place shows.
	 * @param array<string, mixed>|null                                       $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 */
	private static function status( string $slot, array $now, ?array $creative ): string {
		if ( 'empty' === $now['state'] ) {
			return 'можно продавать';
		}
		if ( null === $creative ) {
			return 'партнёр по умолчанию: ' . $now['name'] . ( 'header' === $slot ? '' : '. Можно заменить рекламой' );
		}
		$text = $now['name'];
		if ( $creative['ends'] > 0 ) {
			$text .= ' до ' . wp_date( 'j F', $creative['ends'] );
		}
		return $text;
	}
}
