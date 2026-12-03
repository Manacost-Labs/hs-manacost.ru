<?php
/**
 * Advertising slots: admin screen markup.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Markup for the list, the form and the showcase screens.
 *
 * @phpstan-import-type Creative from HS_Ad_Slots_Model
 * @phpstan-import-type SlotDef from HS_Ad_Slots_Catalog
 */
final class HS_Ad_Slots_Admin_View {

	/** Fields shown for each creative layout, besides advertiser, erid and link. */
	private const FIELDS = array(
		'banner' => array( 'image_id', 'alt' ),
		'card'   => array( 'image_id', 'alt', 'title', 'text', 'cta' ),
		'line'   => array( 'image_id', 'text' ),
		'promo'  => array( 'image_id', 'title', 'text', 'code', 'cta' ),
		'sticky' => array( 'image_id', 'title', 'cta' ),
		'tip'    => array( 'image_id', 'title', 'text', 'cta' ),
	);

	/** Human labels of the scheduling states. */
	private const STATES = array(
		'live'      => 'Показывается',
		'scheduled' => 'Запланирован',
		'ended'     => 'Закончился',
		'off'       => 'Выключен',
	);

	/** Status messages after a redirect. */
	private const NOTICES = array(
		'saved'         => array( 'success', 'Сохранено. Блок обновится на сайте в течение минуты.' ),
		'saved-no-erid' => array( 'warning', 'Сохранено, но без erid. Получите токен в ОРД и добавьте его: без него размещение нарушает закон о рекламе.' ),
		'removed'       => array( 'success', 'Креатив снят с места. Его статистика осталась в истории.' ),
		'error'         => array( 'error', 'Не сохранено: исправьте отмеченные поля.' ),
		'unknown'       => array( 'error', 'Такого места нет или оно ещё не подключено на сайте.' ),
	);

	/**
	 * List of every place with its creative and numbers.
	 *
	 * @param string $state Status flag.
	 */
	public static function overview( string $state ): void {
		$store  = HS_Ad_Slots_Model::store();
		$ids    = array_map( static fn( array $c ): int => $c['id'], array_values( $store['slots'] ) );
		$week   = HS_Ad_Slots_Stats::totals( $ids, 7 );
		$month  = HS_Ad_Slots_Stats::totals( $ids, 30 );
		$views  = array_sum( array_column( $month, 'views' ) );
		$clicks = array_sum( array_column( $month, 'clicks' ) );
		echo '<h1>Рекламные места</h1>';
		self::notice( $state );
		echo '<p class="hs-ad-slots-admin__intro">Выберите место, загрузите картинку и ссылку и сохраните — блок появится на сайте в течение минуты. Показ засчитывается, когда блок видно на экране; клик — когда читатель переходит по ссылке. Повторы от одного читателя в течение двух минут не считаются.</p>';
		printf(
			'<p><a class="button" href="%s" target="_blank" rel="noopener">Пробная страница со всеми местами ↗</a> <a class="button" href="%s" target="_blank" rel="noopener">Витрина для рекламодателей ↗</a></p>',
			esc_url( HS_Ad_Slots_Route::trial_url() ),
			esc_url( HS_Ad_Slots_Route::showcase_url() )
		);
		printf(
			'<ul class="hs-ad-slots-admin__summary"><li><strong>%s</strong> показов за 30 дней</li><li><strong>%s</strong> кликов</li><li><strong>%s</strong> CTR</li></ul>',
			esc_html( number_format_i18n( $views ) ),
			esc_html( number_format_i18n( $clicks ) ),
			esc_html( HS_Ad_Slots_Stats::ctr( $views, $clicks ) )
		);
		HS_Ad_Slots_Admin_Partners::section( $store['slots'], $month );
		echo '<h2>Все рекламные места</h2><table class="widefat striped hs-ad-slots-admin__table"><thead><tr><th scope="col">Место</th><th scope="col">Креатив</th><th scope="col">Показы 7 дн.</th><th scope="col">Показы 30 дн.</th><th scope="col">Клики 30 дн.</th><th scope="col">CTR</th><th scope="col"><span class="screen-reader-text">Действие</span></th></tr></thead><tbody>';
		foreach ( HS_Ad_Slots_Catalog::all() as $key => $slot ) {
			if ( ! in_array( $key, HS_Ad_Slots_Admin_Partners::SLOTS, true ) ) {
				self::row( $key, $slot, $store['slots'][ $key ] ?? null, $week, $month );
			}
		}
		echo '</tbody></table>';
	}

	/**
	 * Form, statistics and history of one place.
	 *
	 * @param string                $slot   Slot key.
	 * @param string                $state  Status flag.
	 * @param array<string, string> $draft  Unsaved input.
	 * @param array<string, string> $errors Field errors.
	 */
	public static function edit( string $slot, string $state, array $draft, array $errors ): void {
		$def      = HS_Ad_Slots_Catalog::get( $slot );
		$creative = HS_Ad_Slots_Model::current( $slot );
		if ( null === $def ) {
			return;
		}
		$builtin = null === $creative ? HS_Ad_Slots_Partners::builtin( $slot ) : null;
		$values  = array() !== $draft ? $draft : self::values( $creative, $builtin );
		printf( '<p><a href="%s">← Все рекламные места</a></p>', esc_url( HS_Ad_Slots_Admin::url() ) );
		printf( '<h1>%s. %s</h1>', esc_html( (string) $def['n'] ), esc_html( $def['title'] ) );
		self::notice( $state );
		echo '<div class="hs-ad-slots-admin__about"><div>';
		printf( '<p>%s</p>', esc_html( $def['where'] ) );
		printf( '<p><strong>Формат:</strong> %s.%s</p>', esc_html( HS_Ad_Slots_Catalog::KINDS[ $def['kind'] ] ?? $def['kind'] ), '' !== $def['size'] ? ' <strong>Картинка:</strong> ' . esc_html( $def['size'] ) . '.' : '' );
		if ( 'shortcode' === $def['placement'] ) {
			printf( '<p><strong>Как поставить в статью:</strong> вставьте шорткод <code class="hs-ad-slots-admin__code">[hs_ad slot="%s"]</code> туда, где должен стоять блок. Пока места нет, шорткод ничего не выводит.</p>', esc_html( $slot ) );
		}
		HS_Ad_Slots_Admin_Partners::about( $slot, $creative, $builtin );
		printf( '<p><a class="button" href="%s" target="_blank" rel="noopener">Посмотреть на пробной странице ↗</a></p>', esc_url( HS_Ad_Slots_Route::trial_url() . '#mesto-' . $slot ) );
		echo '</div>' . self::thumbs( $def ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in thumbs().
		self::form( $slot, $def, $values, $errors, null !== $creative );
		if ( null !== $creative ) {
			self::stats( $creative );
		}
		self::history( $slot );
	}

	/** Gallery screen with the public link. */
	public static function showcase(): void {
		$url = HS_Ad_Slots_Route::showcase_url();
		echo '<h1>Витрина рекламных мест</h1>';
		echo '<p class="hs-ad-slots-admin__intro">Это страница для рекламодателей: все места на телефоне и компьютере. Она открыта по прямой ссылке и не индексируется поисковиками. Отправьте ссылку рекламодателю или скачайте нужные скриншоты.</p>';
		printf(
			'<p class="hs-ad-slots-admin__share"><input type="text" class="regular-text" id="hs-ad-showcase-url" value="%1$s" readonly aria-label="Ссылка на витрину"> <button type="button" class="button" data-hs-copy="#hs-ad-showcase-url">Копировать ссылку</button> <a class="button button-primary" href="%1$s" target="_blank" rel="noopener">Открыть витрину ↗</a> <span class="hs-ad-slots-admin__copied" role="status" aria-live="polite"></span></p>',
			esc_url( $url )
		);
		echo HS_Ad_Slots_Showcase::gallery( true ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
	}

	/**
	 * One wired place in the list.
	 *
	 * @param string                                     $key      Slot key.
	 * @param array<string, mixed>                       $slot     Slot definition.
	 * @phpstan-param SlotDef $slot
	 * @param array<string, mixed>|null                  $creative Current creative.
	 * @phpstan-param Creative|null $creative
	 * @param array<int, array{views: int, clicks: int}> $week     7-day totals.
	 * @param array<int, array{views: int, clicks: int}> $month    30-day totals.
	 */
	private static function row( string $key, array $slot, ?array $creative, array $week, array $month ): void {
		$w = self::totals_of( $week, $creative );
		$m = self::totals_of( $month, $creative );
		echo '<tr><td data-label="Место"><div class="hs-ad-slots-admin__place">' . self::thumb( $slot ) . '<span><strong>' . esc_html( $slot['n'] . '. ' . $slot['title'] ) . '</strong>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in thumb().
		echo '<span class="hs-ad-slots-admin__muted">' . esc_html( 'shortcode' === $slot['placement'] ? 'Ставится шорткодом [hs_ad slot="' . $key . '"]' : 'Ставится автоматически' ) . '</span></span></div></td>';
		echo '<td data-label="Креатив">' . self::creative_summary( $creative ) . '</td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in creative_summary().
		printf( '<td data-label="Показы 7 дн.">%s</td>', esc_html( number_format_i18n( $w['views'] ) ) );
		printf( '<td data-label="Показы 30 дн.">%s</td>', esc_html( number_format_i18n( $m['views'] ) ) );
		printf( '<td data-label="Клики 30 дн.">%s</td>', esc_html( number_format_i18n( $m['clicks'] ) ) );
		printf( '<td data-label="CTR">%s</td>', esc_html( HS_Ad_Slots_Stats::ctr( $m['views'], $m['clicks'] ) ) );
		printf( '<td><a class="button" href="%s">%s</a></td></tr>', esc_url( HS_Ad_Slots_Admin::url( $key ) ), esc_html( null === $creative ? 'Добавить рекламу' : 'Изменить' ) );
	}

	/**
	 * Totals of the creative or zeros.
	 *
	 * @param array<int, array{views: int, clicks: int}> $totals   Totals by creative id.
	 * @param array<string, mixed>|null                  $creative Creative.
	 * @phpstan-param Creative|null $creative
	 * @return array{views: int, clicks: int}
	 */
	private static function totals_of( array $totals, ?array $creative ): array {
		$zero = array(
			'views'  => 0,
			'clicks' => 0,
		);
		return null === $creative ? $zero : ( $totals[ $creative['id'] ] ?? $zero );
	}

	/**
	 * State, advertiser and period of a creative.
	 *
	 * @param array<string, mixed>|null $creative Creative.
	 * @phpstan-param Creative|null $creative
	 */
	private static function creative_summary( ?array $creative ): string {
		if ( null === $creative ) {
			return '<span class="hs-ad-slots-admin__pill">Пусто</span>';
		}
		$state = HS_Ad_Slots_Model::state( $creative );
		return '<span class="hs-ad-slots-admin__pill is-' . esc_attr( $state ) . '">' . esc_html( self::STATES[ $state ] ) . '</span> '
			. '<strong>' . esc_html( $creative['advertiser'] ) . '</strong>'
			. '<span class="hs-ad-slots-admin__muted">' . esc_html( self::period( $creative ) ) . '</span>';
	}

	/**
	 * The edit form.
	 *
	 * @param string                $slot    Slot key.
	 * @param array<string, mixed>  $def     Slot definition.
	 * @phpstan-param SlotDef $def
	 * @param array<string, string> $values  Field values.
	 * @param array<string, string> $errors  Field errors.
	 * @param bool                  $has_one Whether a creative is saved.
	 */
	private static function form( string $slot, array $def, array $values, array $errors, bool $has_one ): void {
		printf( '<form class="hs-ad-slots-admin__form" method="post" action="%s" novalidate>', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="slot" value="%s">', esc_attr( HS_Ad_Slots_Admin::SAVE ), esc_attr( $slot ) );
		wp_nonce_field( HS_Ad_Slots_Admin::SAVE );
		echo '<table class="form-table" role="presentation"><tbody>';
		printf(
			'<tr><th scope="row">Показ</th><td><label><input type="checkbox" name="%s[enabled]" value="1"%s> Показывать на сайте</label><p class="description">Снимите галочку, чтобы временно убрать блок, не теряя настройки и статистику.</p></td></tr>',
			esc_attr( HS_Ad_Slots_Admin::FIELD ),
			checked( '1', $values['enabled'] ?? '1', false )
		);
		self::text_field( 'advertiser', 'Рекламодатель', $values, $errors, 'Название попадёт в пометку «Реклама · …» на сайте.', true );
		self::text_field( 'erid', 'erid', $values, $errors, 'Токен из ОРД. Обязателен по закону о рекламе.' );
		self::text_field( 'link', 'Ссылка', $values, $errors, 'Куда ведёт клик. Переход идёт через счётчик кликов сайта.', true, 'url' );
		foreach ( self::FIELDS[ $def['kind'] ] ?? array() as $field ) {
			self::kind_field( $field, $def, $values, $errors, $slot );
		}
		self::text_field( 'starts', 'Начало показа', $values, $errors, 'Пусто — сразу после сохранения. Время сайта: ' . wp_timezone_string() . '.', false, 'datetime-local' );
		self::text_field( 'ends', 'Окончание показа', $values, $errors, 'Пусто — без ограничения. В этот момент блок исчезнет сам.', false, 'datetime-local' );
		echo '</tbody></table>';
		submit_button( $has_one ? 'Сохранить' : 'Поставить рекламу' );
		echo '</form>';
		if ( $has_one ) {
			printf( '<form method="post" action="%s" class="hs-ad-slots-admin__remove" data-hs-confirm="Снять креатив с места? Он пропадёт с сайта, статистика останется в истории.">', esc_url( admin_url( 'admin-post.php' ) ) );
			printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="slot" value="%s">', esc_attr( HS_Ad_Slots_Admin::REMOVE ), esc_attr( $slot ) );
			wp_nonce_field( HS_Ad_Slots_Admin::REMOVE );
			echo '<button type="submit" class="button button-link-delete">Снять с места</button></form>';
		}
	}

	/**
	 * A layout-specific field.
	 *
	 * @param string                $field  Field name.
	 * @param array<string, mixed>  $def    Slot definition.
	 * @phpstan-param SlotDef $def
	 * @param array<string, string> $values Field values.
	 * @param array<string, string> $errors Field errors.
	 * @param string                $slot   Slot key.
	 */
	private static function kind_field( string $field, array $def, array $values, array $errors, string $slot ): void {
		$needs_image = in_array( $def['kind'], array( 'banner', 'card' ), true );
		switch ( $field ) {
			case 'image_id':
				$keep = HS_Ad_Slots_Catalog::builtin( $slot ) ? ' Пусто — останется текущая картинка.' : '';
				self::image_field( $values, $errors, $needs_image ? 'Картинка' : 'Логотип', $needs_image && '' === $keep, $def['size'], $keep . HS_Ad_Slots_Admin_Partners::image_help( $slot ) );
				return;
			case 'alt':
				self::text_field( 'alt', 'Описание картинки', $values, $errors, 'Для незрячих читателей и если картинка не загрузится. Пусто — название рекламодателя.' );
				return;
			case 'title':
				self::text_field( 'title', 'Заголовок', $values, $errors, '', in_array( $def['kind'], array( 'promo', 'sticky', 'tip' ), true ) );
				return;
			case 'text':
				self::text_field( 'text', 'line' === $def['kind'] ? 'Текст строки' : 'Текст', $values, $errors, 'line' === $def['kind'] ? 'Например: «Раздел «Арена» — при поддержке Вашего бренда».' : 'До 200 знаков.', in_array( $def['kind'], array( 'line', 'tip' ), true ) );
				return;
			case 'code':
				self::text_field( 'code', 'Промокод', $values, $errors, '', true );
				return;
			default:
				self::text_field( 'cta', 'Текст кнопки', $values, $errors, 'Пусто — «Подробнее».' );
		}
	}

	/**
	 * Media library picker.
	 *
	 * @param array<string, string> $values   Field values.
	 * @param array<string, string> $errors   Field errors.
	 * @param string                $label    Label.
	 * @param bool                  $required Whether required.
	 * @param string                $size     Recommended size.
	 * @param string                $extra    Extra help.
	 */
	private static function image_field( array $values, array $errors, string $label, bool $required, string $size, string $extra = '' ): void {
		$id      = absint( $values['image_id'] ?? 0 );
		$preview = $id > 0 ? wp_get_attachment_image( $id, 'medium', false, array( 'alt' => '' ) ) : '';
		$name    = HS_Ad_Slots_Admin::FIELD . '[image_id]';
		echo '<tr><th scope="row">' . esc_html( $label . ( $required ? ' *' : '' ) ) . '</th><td><div class="hs-ad-slots-admin__media" data-hs-media>';
		printf( '<input type="hidden" name="%s" value="%s" data-hs-media-id>', esc_attr( $name ), esc_attr( $id > 0 ? (string) $id : '' ) );
		echo '<div class="hs-ad-slots-admin__preview" data-hs-media-preview>' . ( '' !== $preview ? $preview : '' ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core image markup.
		echo '<button type="button" class="button" data-hs-media-pick>Выбрать в медиатеке</button> <button type="button" class="button-link" data-hs-media-clear' . ( $id > 0 ? '' : ' hidden' ) . '>Убрать</button>';
		$help = trim( ( '' !== $size ? 'Рекомендуемый размер: ' . $size . '.' : '' ) . $extra );
		echo '</div>' . self::help( 'image_id', $help, $errors ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in help().
	}

	/**
	 * Labelled text input with help and an inline error.
	 *
	 * @param string                $field    Field name.
	 * @param string                $label    Label.
	 * @param array<string, string> $values   Field values.
	 * @param array<string, string> $errors   Field errors.
	 * @param string                $help     Help text.
	 * @param bool                  $required Whether required.
	 * @param string                $type     Input type.
	 */
	private static function text_field( string $field, string $label, array $values, array $errors, string $help = '', bool $required = false, string $type = 'text' ): void {
		$id    = 'hs-ad-' . $field;
		$limit = HS_Ad_Slots_Model::LIMITS[ $field ] ?? 0;
		printf( '<tr><th scope="row"><label for="%s">%s</label></th><td>', esc_attr( $id ), esc_html( $label . ( $required ? ' *' : '' ) ) );
		printf(
			'<input type="%1$s" class="regular-text" id="%2$s" name="%3$s[%4$s]" value="%5$s"%6$s%7$s aria-describedby="%2$s-help"%8$s>',
			esc_attr( $type ),
			esc_attr( $id ),
			esc_attr( HS_Ad_Slots_Admin::FIELD ),
			esc_attr( $field ),
			esc_attr( $values[ $field ] ?? '' ),
			$limit > 0 ? ' maxlength="' . esc_attr( (string) $limit ) . '"' : '',
			$required ? ' aria-required="true"' : '',
			isset( $errors[ $field ] ) ? ' aria-invalid="true"' : ''
		);
		echo self::help( $field, $help, $errors ) . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in help().
	}

	/**
	 * Help text and error under a field.
	 *
	 * @param string                $field  Field name.
	 * @param string                $help   Help text.
	 * @param array<string, string> $errors Field errors.
	 */
	private static function help( string $field, string $help, array $errors ): string {
		$id  = 'hs-ad-' . $field . '-help';
		$out = isset( $errors[ $field ] ) ? '<p class="hs-ad-slots-admin__error" id="' . esc_attr( $id ) . '">' . esc_html( $errors[ $field ] ) . '</p>' : '';
		if ( '' !== $help ) {
			$out .= '<p class="description"' . ( '' === $out ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>' . esc_html( $help ) . '</p>';
		}
		return $out;
	}

	/**
	 * Statistics of the current creative.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function stats( array $creative ): void {
		$id    = $creative['id'];
		$all   = HS_Ad_Slots_Stats::totals( array( $id ), 0 )[ $id ];
		$month = HS_Ad_Slots_Stats::totals( array( $id ), 30 )[ $id ];
		echo '<h2>Статистика</h2>';
		printf(
			'<ul class="hs-ad-slots-admin__summary"><li><strong>%s</strong> показов за 30 дней</li><li><strong>%s</strong> кликов</li><li><strong>%s</strong> CTR</li><li><strong>%s</strong> показов и <strong>%s</strong> кликов за всё время</li></ul>',
			esc_html( number_format_i18n( $month['views'] ) ),
			esc_html( number_format_i18n( $month['clicks'] ) ),
			esc_html( HS_Ad_Slots_Stats::ctr( $month['views'], $month['clicks'] ) ),
			esc_html( number_format_i18n( $all['views'] ) ),
			esc_html( number_format_i18n( $all['clicks'] ) )
		);
		echo '<table class="widefat striped hs-ad-slots-admin__days"><caption class="screen-reader-text">По дням за 14 дней</caption><thead><tr><th scope="col">День</th><th scope="col">Показы</th><th scope="col">Клики</th><th scope="col">CTR</th></tr></thead><tbody>';
		foreach ( HS_Ad_Slots_Stats::daily( $id, 14 ) as $row ) {
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( (string) wp_date( 'j M, D', (int) strtotime( $row['day'] . ' 12:00' ) ) ),
				esc_html( number_format_i18n( $row['views'] ) ),
				esc_html( number_format_i18n( $row['clicks'] ) ),
				esc_html( HS_Ad_Slots_Stats::ctr( $row['views'], $row['clicks'] ) )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Earlier creatives of the place.
	 *
	 * @param string $slot Slot key.
	 */
	private static function history( string $slot ): void {
		$items = HS_Ad_Slots_Model::history( $slot );
		if ( array() === $items ) {
			return;
		}
		$totals = HS_Ad_Slots_Stats::totals( array_map( static fn( array $c ): int => $c['id'], $items ), 0 );
		echo '<h2>Прошлые размещения</h2><table class="widefat striped"><thead><tr><th scope="col">Рекламодатель</th><th scope="col">Период</th><th scope="col">Показы</th><th scope="col">Клики</th><th scope="col">CTR</th></tr></thead><tbody>';
		foreach ( $items as $item ) {
			$t = $totals[ $item['id'] ] ?? array(
				'views'  => 0,
				'clicks' => 0,
			);
			printf(
				'<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
				esc_html( $item['advertiser'] ),
				esc_html( self::period( $item ) ),
				esc_html( number_format_i18n( $t['views'] ) ),
				esc_html( number_format_i18n( $t['clicks'] ) ),
				esc_html( HS_Ad_Slots_Stats::ctr( $t['views'], $t['clicks'] ) )
			);
		}
		echo '</tbody></table>';
	}

	/**
	 * Small mockup preview.
	 *
	 * @param array<string, mixed> $slot Slot definition.
	 * @phpstan-param SlotDef $slot
	 */
	private static function thumb( array $slot ): string {
		$files = HS_Ad_Slots_Catalog::mockups( $slot );
		$file  = $files['mobile'] ?? reset( $files );
		if ( false === $file ) {
			return '';
		}
		return '<img class="hs-ad-slots-admin__thumb" src="' . esc_url( HS_Ad_Slots_Showcase::mockup_url( (string) $file ) ) . '" alt="" loading="lazy" width="64" height="64">';
	}

	/**
	 * All mockups of a place.
	 *
	 * @param array<string, mixed> $slot Slot definition.
	 * @phpstan-param SlotDef $slot
	 */
	private static function thumbs( array $slot ): string {
		$out = '<div class="hs-ad-slots-admin__mockups">';
		foreach ( HS_Ad_Slots_Catalog::mockups( $slot ) as $device => $file ) {
			$url  = HS_Ad_Slots_Showcase::mockup_url( $file );
			$out .= '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener"><img src="' . esc_url( $url ) . '" alt="' . esc_attr( 'Макет: ' . ( 'mobile' === $device ? 'телефон' : 'компьютер' ) ) . '" loading="lazy"></a>';
		}
		return $out . '</div>';
	}

	/**
	 * Form values from a saved creative.
	 *
	 * @param array<string, mixed>|null  $creative Creative.
	 * @phpstan-param Creative|null $creative
	 * @param array<string, string>|null $builtin  Built-in partner of the place.
	 * @return array<string, string>
	 */
	private static function values( ?array $creative, ?array $builtin = null ): array {
		if ( null === $creative ) {
			$values = array( 'enabled' => '1' );
			if ( null !== $builtin ) {
				$values['advertiser'] = $builtin['advertiser'];
				$values['link']       = $builtin['link'];
			}
			return $values;
		}
		$values = array();
		foreach ( array_keys( HS_Ad_Slots_Model::LIMITS ) as $field ) {
			$values[ $field ] = $creative[ $field ];
		}
		$values['enabled']  = $creative['enabled'] ? '1' : '';
		$values['image_id'] = $creative['image_id'] > 0 ? (string) $creative['image_id'] : '';
		$values['starts']   = HS_Ad_Slots_Model::field_time( $creative['starts'] );
		$values['ends']     = HS_Ad_Slots_Model::field_time( $creative['ends'] );
		return $values;
	}

	/**
	 * «с 3 декабря по 10 декабря» style period.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function period( array $creative ): string {
		$from = $creative['starts'] > 0 ? $creative['starts'] : $creative['created'];
		$text = 'с ' . wp_date( 'j F Y, H:i', $from );
		return $creative['ends'] > 0 ? $text . ' по ' . wp_date( 'j F Y, H:i', $creative['ends'] ) : $text;
	}

	/**
	 * Notice after a redirect.
	 *
	 * @param string $state Status flag.
	 */
	private static function notice( string $state ): void {
		if ( ! isset( self::NOTICES[ $state ] ) ) {
			return;
		}
		list( $type, $text ) = self::NOTICES[ $state ];
		printf( '<div class="notice notice-%s" role="status"><p>%s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}
}
