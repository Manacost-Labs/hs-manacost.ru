<?php
/**
 * Form controls of the «Реклама» screen.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Labelled native controls; every value is escaped for its attribute or element context.
 */
final class HS_Ad_Rates_Admin_Fields {

	private const FIELD = 'hs_ad_rates';

	/**
	 * One format row: visibility, texts, price with unit, reach.
	 *
	 * @param string               $key    Format key.
	 * @param array<string, mixed> $values Form strings.
	 * @param string               $error  Price error.
	 */
	public static function format_row( string $key, array $values, string $error ): void {
		$id    = 'hs-ad-' . $key;
		$name  = self::FIELD . '[formats][' . $key . ']';
		$title = self::value( $values, 'title' );
		echo '<tr class="' . esc_attr( '' !== $error ? 'hs-ad-rates-row has-error' : 'hs-ad-rates-row' ) . '">';
		printf(
			'<td class="hs-ad-rates-col-show" data-label="Показывать"><input type="checkbox" id="%1$s-enabled" name="%2$s[enabled]" value="1"%3$s><label for="%1$s-enabled" class="screen-reader-text hs-ad-rates-show-label">Показывать «%4$s» на странице</label></td>',
			esc_attr( $id ),
			esc_attr( $name ),
			checked( self::value( $values, 'enabled' ), '1', false ),
			esc_html( $title )
		);
		echo '<td data-label="Формат">';
		self::text( $id . '-title', $name . '[title]', 'Название', $title, HS_Ad_Rates_Model::TEXT_LIMITS['title'], $title );
		printf(
			'<label for="%1$s-description" class="hs-ad-rates-label">Описание<span class="screen-reader-text"> — %5$s</span></label><textarea id="%1$s-description" name="%2$s[description]" rows="3" maxlength="%3$d">%4$s</textarea>',
			esc_attr( $id ),
			esc_attr( $name ),
			(int) HS_Ad_Rates_Model::TEXT_LIMITS['description'],
			esc_textarea( self::value( $values, 'description' ) ),
			esc_html( $title )
		);
		echo '</td><td class="hs-ad-rates-col-price" data-label="Цена">';
		self::price( $id, $name, self::value( $values, 'price' ), $error, $title );
		self::unit( $id, $name, self::value( $values, 'unit' ), $title );
		echo '</td><td data-label="Охват">';
		self::text( $id . '-reach', $name . '[reach]', 'Охват', self::value( $values, 'reach' ), HS_Ad_Rates_Model::TEXT_LIMITS['reach'], $title );
		echo '</td></tr>';
	}

	/**
	 * One row of the shared settings table.
	 *
	 * @param string $key     Setting key.
	 * @param string $label   Label.
	 * @param string $value   Current value.
	 * @param string $help    Help text.
	 * @param string $error   Validation error.
	 * @param bool   $is_numeric Whether the field holds a whole number.
	 */
	public static function setting( string $key, string $label, string $value, string $help, string $error = '', bool $is_numeric = false ): void {
		$id        = 'hs-ad-setting-' . $key;
		$described = $id . '-help' . ( '' !== $error ? ' ' . $id . '-error' : '' );
		printf(
			'<tr><th scope="row"><label for="%1$s">%2$s</label></th><td><input type="text" id="%1$s" name="%3$s[settings][%4$s]" value="%5$s" class="%6$s" maxlength="%7$d"%8$s aria-describedby="%9$s"%10$s><p class="description" id="%1$s-help">%11$s</p>%12$s</td></tr>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( self::FIELD ),
			esc_attr( $key ),
			esc_attr( $value ),
			esc_attr( $is_numeric ? 'small-text' : 'regular-text' ),
			$is_numeric ? 4 : (int) ( HS_Ad_Rates_Model::SETTING_TEXTS[ $key ] ?? 80 ),
			$is_numeric ? ' inputmode="numeric" pattern="[0-9]*"' : '',
			esc_attr( $described ),
			'' !== $error ? ' aria-invalid="true"' : '',
			esc_html( $help ),
			'' !== $error ? '<p class="hs-ad-rates-error" id="' . esc_attr( $id . '-error' ) . '">' . esc_html( $error ) . '</p>' : ''
		);
	}

	/**
	 * Price input with an inline error.
	 *
	 * @param string $id    Field id prefix.
	 * @param string $name  Field name prefix.
	 * @param string $value Current value.
	 * @param string $error   Validation error.
	 * @param string $context Format title for screen-reader row context.
	 */
	private static function price( string $id, string $name, string $value, string $error, string $context ): void {
		printf(
			'<label for="%1$s-price" class="hs-ad-rates-label">Цена от, ₽<span class="screen-reader-text"> — %7$s</span></label><input type="text" id="%1$s-price" name="%2$s[price]" value="%3$s" class="hs-ad-rates-price" inputmode="numeric" pattern="[0-9 ]*" maxlength="12" placeholder="по запросу"%4$s%5$s>%6$s',
			esc_attr( $id ),
			esc_attr( $name ),
			esc_attr( $value ),
			'' !== $error ? ' aria-describedby="' . esc_attr( $id ) . '-price-error"' : '',
			'' !== $error ? ' aria-invalid="true"' : '',
			'' !== $error ? '<span class="hs-ad-rates-error" id="' . esc_attr( $id . '-price-error' ) . '">' . esc_html( $error ) . '</span>' : '',
			esc_html( $context )
		);
	}

	/**
	 * Unit select.
	 *
	 * @param string $id    Field id prefix.
	 * @param string $name  Field name prefix.
	 * @param string $value   Current unit.
	 * @param string $context Format title for screen-reader row context.
	 */
	private static function unit( string $id, string $name, string $value, string $context ): void {
		printf( '<label for="%1$s-unit" class="hs-ad-rates-label">Единица<span class="screen-reader-text"> — %3$s</span></label><select id="%1$s-unit" name="%2$s[unit]">', esc_attr( $id ), esc_attr( $name ), esc_html( $context ) );
		foreach ( HS_Ad_Rates_Model::UNITS as $unit => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $unit ), selected( $value, $unit, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * Labelled text input.
	 *
	 * @param string $id    Field id.
	 * @param string $name  Field name.
	 * @param string $label Visible label.
	 * @param string $value Current value.
	 * @param int    $limit   Maximum length.
	 * @param string $context Format title for screen-reader row context.
	 */
	private static function text( string $id, string $name, string $label, string $value, int $limit, string $context ): void {
		printf(
			'<label for="%1$s" class="hs-ad-rates-label">%2$s<span class="screen-reader-text"> — %6$s</span></label><input type="text" id="%1$s" name="%3$s" value="%4$s" maxlength="%5$d">',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( $name ),
			esc_attr( $value ),
			(int) $limit,
			esc_html( $context )
		);
	}

	/**
	 * String value from form data.
	 *
	 * @param array<string, mixed> $values Form strings.
	 * @param string               $key    Field.
	 */
	private static function value( array $values, string $key ): string {
		return isset( $values[ $key ] ) && is_scalar( $values[ $key ] ) ? (string) $values[ $key ] : '';
	}
}
