<?php
/**
 * Advertising slots: the form of one place and the showcase screen.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * The form asks only for what the place shows: a picture, a link and, for
 * text layouts, the words. Dates, numbers and history are folded away.
 *
 * @phpstan-import-type Creative from HS_Ad_Slots_Model
 * @phpstan-import-type SlotDef from HS_Ad_Slots_Catalog
 */
final class HS_Ad_Slots_Admin_View {

	/** Fields shown for each creative layout, besides the picture and the link. */
	private const FIELDS = array(
		'banner' => array(),
		'card'   => array( 'title', 'text', 'cta' ),
		'line'   => array( 'text' ),
		'promo'  => array( 'title', 'text', 'code', 'cta' ),
		'sticky' => array( 'title', 'cta' ),
		'tip'    => array( 'title', 'text', 'cta' ),
	);

	/** Field names and hints. */
	private const LABELS = array(
		'title' => array( 'Заголовок', '' ),
		'text'  => array( 'Текст', '' ),
		'cta'   => array( 'Надпись на кнопке', 'Если пусто — «Подробнее».' ),
		'code'  => array( 'Промокод', '' ),
	);

	/** Status messages after a redirect. */
	private const NOTICES = array(
		'saved'          => array( 'success', 'Сохранено. На сайте обновится в течение минуты.' ),
		'removed'        => array( 'success', 'Реклама снята с места. Статистика осталась в истории.' ),
		'error'          => array( 'error', 'Не сохранено: исправьте поля, отмеченные красным.' ),
		'unknown'        => array( 'error', 'Такого места нет.' ),
		'rotation'       => array( 'success', 'Скорость карусели сохранена. На сайте обновится в течение минуты.' ),
		'rotation-error' => array( 'error', 'Не сохранено: укажите от 3 до 30 секунд.' ),
	);

	/**
	 * Form, numbers and history of one place.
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
		$tab     = array() !== $errors ? 'ad' : HS_Ad_Slots_Admin_Cabinet::tab();
		$now     = HS_Ad_Slots_Admin_Board::now( $slot, $creative );
		printf( '<p class="hs-ad-cab__back"><a href="%s">← Все рекламные места</a>%s</p>', esc_url( HS_Ad_Slots_Admin::url() ), in_array( $slot, array( 'header_1', 'header_2', 'header' ), true ) ? ' · <a href="' . esc_url( HS_Ad_Slots_Admin::url( '', '', array( 'view' => 'carousel' ) ) ) . '">Карусель в шапке</a>' : '' );
		echo '<div class="hs-ad-cab__head"><div><h1>' . esc_html( $def['title'] ) . ' ' . HS_Ad_Slots_Admin_Board::pill( $now['state'], $creative ) . '</h1>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in pill().
		printf( '<p class="hs-ad-edit__where">%s%s</p></div>', esc_html( $def['where'] ), '' !== $now['name'] ? ' ' . esc_html( 'Сейчас: ' . $now['name'] . HS_Ad_Slots_Admin_Board::until( $creative ) . '.' ) : '' );
		echo '<div class="hs-ad-cab__actions">' . HS_Ad_Slots_Admin_Board::copy_button( $def ) . '</div></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in copy_button().
		self::notice( $state );
		HS_Ad_Slots_Admin_Cabinet::nav( $slot, $tab );
		if ( 'stats' === $tab ) {
			HS_Ad_Slots_Admin_Cabinet::stats( $slot, $creative );
			return;
		}
		if ( 'client' === $tab ) {
			HS_Ad_Slots_Admin_Cabinet::client( $slot, $def, $creative );
			return;
		}
		if ( 'history' === $tab ) {
			HS_Ad_Slots_Admin_Cabinet::history( $slot, $creative );
			return;
		}
		echo '<div class="hs-ad-edit">';
		self::form( $slot, $def, $values, $errors, $creative );
		self::aside( $slot, $def );
		echo '</div>';
		if ( null !== $creative ) {
			printf( '<form method="post" action="%s" class="hs-ad-edit__remove" data-hs-confirm="Снять рекламу с этого места? Статистика останется в истории.">', esc_url( admin_url( 'admin-post.php' ) ) );
			printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="slot" value="%s">', esc_attr( HS_Ad_Slots_Admin::REMOVE ), esc_attr( $slot ) );
			wp_nonce_field( HS_Ad_Slots_Admin::REMOVE );
			echo '<button type="submit" class="button-link button-link-delete">' . esc_html( null === HS_Ad_Slots_Partners::builtin( $slot ) ? 'Снять рекламу с места' : 'Вернуть прежнего партнёра' ) . '</button></form>';
		}
	}

	/** Showcase screen for selling places. */
	public static function showcase(): void {
		HS_Ad_Slots_Admin_Showcase::page();
	}

	/**
	 * Notice after a redirect.
	 *
	 * @param string $state Status flag.
	 */
	public static function notice( string $state ): void {
		if ( ! isset( self::NOTICES[ $state ] ) ) {
			return;
		}
		list( $type, $text ) = self::NOTICES[ $state ];
		printf( '<div class="notice notice-%s" role="status"><p>%s</p></div>', esc_attr( $type ), esc_html( $text ) );
	}

	/**
	 * The form.
	 *
	 * @param string                    $slot     Slot key.
	 * @param array<string, mixed>      $def      Slot definition.
	 * @phpstan-param SlotDef $def
	 * @param array<string, string>     $values   Field values.
	 * @param array<string, string>     $errors   Field errors.
	 * @param array<string, mixed>|null $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 */
	private static function form( string $slot, array $def, array $values, array $errors, ?array $creative ): void {
		printf( '<form class="hs-ad-edit__form" method="post" action="%s" novalidate>', esc_url( admin_url( 'admin-post.php' ) ) );
		printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="slot" value="%s">', esc_attr( HS_Ad_Slots_Admin::SAVE ), esc_attr( $slot ) );
		wp_nonce_field( HS_Ad_Slots_Admin::SAVE );
		self::picture( $slot, $def, $values, $errors, $creative );
		self::field( 'link', 'Ссылка', $values, $errors, 'Куда попадёт читатель после клика.', 'url', 'https://' );
		foreach ( self::FIELDS[ $def['kind'] ] ?? array() as $field ) {
			$hint = self::LABELS[ $field ][1];
			if ( 'text' === $field && 'line' === $def['kind'] ) {
				$hint = 'Одна строка, например «Раздел при поддержке …».';
			}
			self::field( $field, self::LABELS[ $field ][0], $values, $errors, $hint );
		}
		printf(
			'<p class="hs-ad-edit__show"><label><input type="checkbox" name="%s[enabled]" value="1"%s> Показывать на сайте</label></p>',
			esc_attr( HS_Ad_Slots_Admin::FIELD ),
			checked( '1', $values['enabled'] ?? '1', false )
		);
		$dated = '' !== ( $values['starts'] ?? '' ) || '' !== ( $values['ends'] ?? '' ) || isset( $errors['starts'] ) || isset( $errors['ends'] );
		echo '<details class="hs-ad-edit__dates"' . ( $dated ? ' open' : '' ) . '><summary>Сроки показа (необязательно)</summary>';
		self::field( 'starts', 'Начать показ', $values, $errors, 'Пусто — сразу после сохранения.', 'datetime-local' );
		self::field( 'ends', 'Закончить показ', $values, $errors, 'Пусто — без срока. В это время реклама исчезнет сама.', 'datetime-local' );
		echo '</details>';
		submit_button( null === $creative ? 'Сохранить и показать' : 'Сохранить', 'primary large', 'submit', false );
		echo '</form>';
	}

	/**
	 * Picture field with a large preview.
	 *
	 * @param string                    $slot     Slot key.
	 * @param array<string, mixed>      $def      Slot definition.
	 * @phpstan-param SlotDef $def
	 * @param array<string, string>     $values   Field values.
	 * @param array<string, string>     $errors   Field errors.
	 * @param array<string, mixed>|null $creative Saved creative.
	 * @phpstan-param Creative|null $creative
	 */
	private static function picture( string $slot, array $def, array $values, array $errors, ?array $creative ): void {
		$id      = absint( $values['image_id'] ?? 0 );
		$current = $id > 0 ? (string) wp_get_attachment_image_url( $id, 'branding' === $slot ? 'medium_large' : 'full' ) : '';
		$keep    = '' === $current ? HS_Ad_Slots_Admin_Board::now( $slot, $creative )['image'] : '';
		$logo    = in_array( $def['kind'], array( 'line', 'promo', 'sticky', 'tip' ), true );
		echo '<div class="hs-ad-edit__field' . ( isset( $errors['image_id'] ) ? ' has-error' : '' ) . '"><span class="hs-ad-edit__label">' . esc_html( $logo ? 'Логотип (необязательно)' : 'Картинка' ) . '</span>';
		echo '<div class="hs-ad-edit__media' . ( 'branding' === $slot ? ' is-wallpaper' : '' ) . ( $logo ? ' is-logo' : '' ) . '" data-hs-media' . self::ratio( $def ) . '>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in ratio().
		printf( '<input type="hidden" name="%s" value="%s" data-hs-media-id>', esc_attr( HS_Ad_Slots_Admin::FIELD . '[image_id]' ), esc_attr( $id > 0 ? (string) $id : '' ) );
		$src = '' !== $current ? $current : $keep;
		echo '<div class="hs-ad-edit__preview" data-hs-media-preview data-keep="' . esc_url( $keep ) . '">' . ( '' !== $src ? '<img src="' . esc_url( $src ) . '" alt="">' : '<span>Картинка не выбрана</span>' ) . '</div>';
		echo '<p class="hs-ad-edit__warn" data-hs-media-warn hidden></p>';
		echo '<p><button type="button" class="button" data-hs-media-pick>' . esc_html( '' !== $src ? 'Заменить картинку' : 'Выбрать картинку' ) . '</button> <button type="button" class="button-link" data-hs-media-clear' . ( $id > 0 ? '' : ' hidden' ) . '>Убрать</button></p>';
		echo '</div>' . self::help( 'image_id', self::picture_hint( $slot, $def ), $errors ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in help().
	}

	/**
	 * Attribute with the size a banner must have, so the picker can warn about bars.
	 *
	 * @param array<string, mixed> $def Slot definition.
	 * @phpstan-param SlotDef $def
	 */
	private static function ratio( array $def ): string {
		if ( 'banner' !== $def['kind'] || 1 !== preg_match( '/^(\d+)×(\d+)/u', $def['size'], $size ) ) {
			return '';
		}
		return ' data-size="' . esc_attr( $size[1] . '×' . $size[2] ) . '"';
	}

	/**
	 * Size and rules of the picture of a place.
	 *
	 * @param string               $slot Slot key.
	 * @param array<string, mixed> $def  Slot definition.
	 * @phpstan-param SlotDef $def
	 */
	private static function picture_hint( string $slot, array $def ): string {
		$hint = '' !== $def['size'] ? 'Размер: ' . $def['size'] . '.' : '';
		if ( HS_Ad_Slots_Catalog::builtin( $slot ) ) {
			$hint .= ' Если не выбирать — останется картинка, которая стоит сейчас.';
		}
		if ( 'branding' === $slot ) {
			$hint .= ' По 720 px слева и справа — боковые поля, верхние 168 px — полоса над шапкой, середину закрывает сайт.';
		}
		return trim( $hint );
	}

	/**
	 * Labelled input with a hint and an inline error.
	 *
	 * @param string                $field       Field name.
	 * @param string                $label       Label.
	 * @param array<string, string> $values      Field values.
	 * @param array<string, string> $errors      Field errors.
	 * @param string                $hint        Hint.
	 * @param string                $type        Input type.
	 * @param string                $placeholder Placeholder.
	 */
	private static function field( string $field, string $label, array $values, array $errors, string $hint = '', string $type = 'text', string $placeholder = '' ): void {
		$id    = 'hs-ad-' . $field;
		$limit = HS_Ad_Slots_Model::LIMITS[ $field ] ?? 0;
		printf( '<div class="hs-ad-edit__field%s"><label class="hs-ad-edit__label" for="%s">%s</label>', isset( $errors[ $field ] ) ? ' has-error' : '', esc_attr( $id ), esc_html( $label ) );
		printf(
			'<input type="%1$s" class="large-text" id="%2$s" name="%3$s[%4$s]" value="%5$s"%6$s%7$s aria-describedby="%2$s-help"%8$s>',
			esc_attr( $type ),
			esc_attr( $id ),
			esc_attr( HS_Ad_Slots_Admin::FIELD ),
			esc_attr( $field ),
			esc_attr( $values[ $field ] ?? '' ),
			$limit > 0 ? ' maxlength="' . esc_attr( (string) $limit ) . '"' : '',
			'' !== $placeholder ? ' placeholder="' . esc_attr( $placeholder ) . '"' : '',
			isset( $errors[ $field ] ) ? ' aria-invalid="true"' : ''
		);
		echo self::help( $field, $hint, $errors ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in help().
	}

	/**
	 * Hint and error under a field.
	 *
	 * @param string                $field  Field name.
	 * @param string                $hint   Hint.
	 * @param array<string, string> $errors Field errors.
	 */
	private static function help( string $field, string $hint, array $errors ): string {
		$id  = 'hs-ad-' . $field . '-help';
		$out = isset( $errors[ $field ] ) ? '<p class="hs-ad-slots-admin__error" id="' . esc_attr( $id ) . '">' . esc_html( $errors[ $field ] ) . '</p>' : '';
		if ( '' !== $hint ) {
			$out .= '<p class="description"' . ( '' === $out ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>' . esc_html( $hint ) . '</p>';
		}
		return $out;
	}

	/**
	 * How the place looks: screenshots, the trial page and the shortcode.
	 *
	 * @param string               $slot Slot key.
	 * @param array<string, mixed> $def  Slot definition.
	 * @phpstan-param SlotDef $def
	 */
	private static function aside( string $slot, array $def ): void {
		echo '<aside class="hs-ad-edit__aside"><span class="hs-ad-edit__label">Как это выглядит на сайте</span><div class="hs-ad-edit__shots">';
		foreach ( HS_Ad_Slots_Catalog::mockups( $def ) as $device => $file ) {
			$url = HS_Ad_Slots_Showcase::mockup_url( $file );
			echo '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener"><img src="' . esc_url( $url ) . '" alt="' . esc_attr( 'Пример: ' . ( 'mobile' === $device ? 'телефон' : 'компьютер' ) ) . '" loading="lazy"></a>';
		}
		echo '</div>';
		printf( '<p><a class="button" href="%s" target="_blank" rel="noopener">Открыть на пробной странице ↗</a></p>', esc_url( HS_Ad_Slots_Route::trial_url() . '#mesto-' . $slot ) );
		if ( 'shortcode' === $def['placement'] ) {
			printf( '<p class="hs-ad-edit__code">Это место ставится в статью вручную: вставьте в текст <code>[hs_ad slot="%s"]</code>.</p>', esc_html( $slot ) );
		}
		echo '</aside>';
	}

	/**
	 * Form values from a saved creative or the built-in partner.
	 *
	 * @param array<string, mixed>|null  $creative Creative.
	 * @phpstan-param Creative|null $creative
	 * @param array<string, string>|null $builtin  Built-in partner of the place.
	 * @return array<string, string>
	 */
	private static function values( ?array $creative, ?array $builtin = null ): array {
		if ( null === $creative ) {
			return array(
				'enabled' => '1',
				'link'    => $builtin['link'] ?? '',
			);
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
}
