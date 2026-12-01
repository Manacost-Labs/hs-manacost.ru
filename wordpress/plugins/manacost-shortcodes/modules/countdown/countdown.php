<?php
/**
 * [su_countdown] — countdown timer.
 *
 * Not part of Shortcodes Ultimate 7.9.3, Extra 1.8.2 or Skins 1.6.1 (it exists only in SU Pro).
 * Own implementation of the attributes and behaviour documented at https://getshortcodes.com/docs/countdown-timer/
 * with the same markup class names (sue-countdown-*), so content written for SU Pro keeps working.
 */

defined( 'ABSPATH' ) || exit;

define( 'MCS_COUNTDOWN_VERSION', '1.0.0' );

add_action( 'init', 'mcs_countdown_register', 35 );
add_action( 'init', 'mcs_countdown_register_assets' );

function mcs_countdown_register_assets() {
	$base = plugin_dir_path( __FILE__ );
	wp_register_style( 'mcs-countdown', plugins_url( 'countdown.css', __FILE__ ), array(), filemtime( $base . 'countdown.css' ) );
	wp_register_script( 'mcs-countdown', plugins_url( 'countdown.js', __FILE__ ), array(), filemtime( $base . 'countdown.js' ), true );
}

function mcs_countdown_yes_no( $default, $name, $desc ) {
	return array( 'type' => 'bool', 'default' => $default, 'name' => $name, 'desc' => $desc );
}

function mcs_countdown_slider( $default, $min, $max, $name, $desc ) {
	return array( 'type' => 'slider', 'min' => $min, 'max' => $max, 'step' => 1, 'default' => $default, 'name' => $name, 'desc' => $desc );
}

function mcs_countdown_color( $default, $name, $desc ) {
	return array( 'type' => 'color', 'default' => $default, 'values' => array(), 'name' => $name, 'desc' => $desc );
}

function mcs_countdown_register() {
	$border = array( 'type' => 'border', 'default' => '0px solid #CCCCCC' );
	su_add_shortcode(
		array(
			'id'       => 'countdown',
			'callback' => 'mcs_shortcode_countdown',
			'name'     => 'Таймер обратного отсчёта',
			'type'     => 'single',
			'group'    => 'content extra',
			'desc'     => 'Таймер до запуска, распродажи, события или дедлайна',
			'note'     => 'Время считается в часовом поясе сайта (Настройки → Общие).',
			'atts'     => array(
				'end_date'                   => array( 'type' => 'date_picker', 'default' => '2099-12-31', 'name' => 'Дата окончания', 'desc' => 'Форматы: 2027-12-31, 31-12-2027, 31 Dec 2027, 12/31/2027.' ),
				'end_time'                   => array( 'type' => 'time_picker', 'default' => '00:00', 'name' => 'Время окончания', 'desc' => 'ЧЧ:ММ или ЧЧ:ММ:СС, часовой пояс сайта.' ),
				'after_expiration'           => array(
					'type'    => 'select',
					'default' => 'show_empty_text',
					'values'  => array(
						'show_empty_text' => 'Показать текст',
						'show_zeros'      => 'Показать нули',
						'hide'            => 'Скрыть таймер',
						'redirect'        => 'Перейти по ссылке',
					),
					'name'    => 'После окончания',
					'desc'    => 'Что показать, когда время вышло.',
				),
				'expired_text'               => array( 'default' => 'Time is up', 'name' => 'Текст после окончания', 'desc' => '' ),
				'redirect_url'               => array( 'default' => '', 'name' => 'Ссылка для перехода', 'desc' => 'Используется, если после окончания выбран переход.' ),
				'expired_text_color'         => mcs_countdown_color( '#333333', 'Цвет текста после окончания', '' ),
				'expired_text_size'          => mcs_countdown_slider( 14, 0, 120, 'Размер текста после окончания', 'В пикселях.' ),
				'show_separators'            => mcs_countdown_yes_no( 'yes', 'Разделители', 'Показывать разделители между единицами.' ),
				'separator'                  => array( 'default' => ':', 'name' => 'Символ разделителя', 'desc' => '' ),
				'separator_color'            => mcs_countdown_color( '#333333', 'Цвет разделителя', '' ),
				'separator_animation'        => mcs_countdown_yes_no( 'yes', 'Мигание разделителя', '' ),
				'align'                      => array(
					'type'    => 'select',
					'default' => 'center',
					'values'  => array( 'left' => 'Слева', 'center' => 'По центру', 'right' => 'Справа' ),
					'name'    => 'Выравнивание',
					'desc'    => '',
				),
				'horizontal_spacing'         => mcs_countdown_slider( 20, 0, 100, 'Отступ между единицами', 'В пикселях.' ),
				'vertical_spacing'           => mcs_countdown_slider( 10, 0, 100, 'Отступ между цифрой и подписью', 'В пикселях.' ),
				'container_background_color' => mcs_countdown_color( 'transparent', 'Фон таймера', '' ),
				'container_border'           => $border + array( 'name' => 'Рамка таймера', 'desc' => '' ),
				'container_border_radius'    => mcs_countdown_slider( 10, 0, 100, 'Скругление таймера', 'В пикселях.' ),
				'container_padding'          => mcs_countdown_slider( 10, 0, 100, 'Внутренний отступ таймера', 'В пикселях.' ),
				'show_years'                 => mcs_countdown_yes_no( 'yes', 'Годы', 'Если скрыть, годы перейдут в месяцы.' ),
				'show_months'                => mcs_countdown_yes_no( 'yes', 'Месяцы', 'Если скрыть, месяцы перейдут в дни.' ),
				'show_days'                  => mcs_countdown_yes_no( 'yes', 'Дни', 'Если скрыть, дни перейдут в часы.' ),
				'show_hours'                 => mcs_countdown_yes_no( 'yes', 'Часы', 'Если скрыть, часы перейдут в минуты.' ),
				'digit_background_color'     => mcs_countdown_color( 'transparent', 'Фон цифр', '' ),
				'digit_border'               => $border + array( 'name' => 'Рамка цифр', 'desc' => '' ),
				'digit_color'                => mcs_countdown_color( '#333333', 'Цвет цифр', '' ),
				'digits_text_size'           => mcs_countdown_slider( 0, 0, 120, 'Размер цифр', '0 — размер по умолчанию (2em).' ),
				'digit_border_radius'        => mcs_countdown_slider( 10, 0, 1000, 'Скругление цифр', 'В пикселях.' ),
				'digit_padding'              => mcs_countdown_slider( 10, 0, 100, 'Отступ вокруг цифр', 'В пикселях.' ),
				'digit_animation'            => array(
					'type'    => 'select',
					'default' => 'opacity',
					'values'  => array( 'disabled' => 'Без анимации', 'flip' => 'Перелистывание', 'opacity' => 'Прозрачность' ),
					'name'    => 'Анимация цифр',
					'desc'    => '',
				),
				'auto_hide_zero_digits'      => mcs_countdown_yes_no( 'no', 'Скрывать нулевые старшие единицы', 'Например, скрыть «0 лет».' ),
				'years_label'                => array( 'default' => 'YEARS', 'name' => 'Подпись: годы', 'desc' => '' ),
				'months_label'               => array( 'default' => 'MONTHS', 'name' => 'Подпись: месяцы', 'desc' => '' ),
				'days_label'                 => array( 'default' => 'DAYS', 'name' => 'Подпись: дни', 'desc' => '' ),
				'hours_label'                => array( 'default' => 'HOURS', 'name' => 'Подпись: часы', 'desc' => '' ),
				'minutes_label'              => array( 'default' => 'MINUTES', 'name' => 'Подпись: минуты', 'desc' => '' ),
				'seconds_label'              => array( 'default' => 'SECONDS', 'name' => 'Подпись: секунды', 'desc' => '' ),
				'label_position'             => array(
					'type'    => 'select',
					'default' => 'bottom',
					'values'  => array( 'bottom' => 'Под цифрами', 'right' => 'Справа', 'right_bottom' => 'Справа внизу' ),
					'name'    => 'Положение подписей',
					'desc'    => '',
				),
				'label_color'                => mcs_countdown_color( '#aaaaaa', 'Цвет подписей', '' ),
				'labels_text_size'           => mcs_countdown_slider( 0, 0, 120, 'Размер подписей', '0 — размер по умолчанию (0.72em).' ),
				'class'                      => array( 'type' => 'extra_css_class', 'default' => '', 'name' => __( 'Extra CSS class', 'shortcodes-ultimate' ), 'desc' => __( 'Additional CSS class name(s) separated by space(s)', 'shortcodes-ultimate' ) ),
			),
		)
	);
}

/**
 * CSS color: #hex, rgb()/rgba()/hsl()/hsla(), transparent or a named color. Anything else falls back.
 */
function mcs_countdown_css_color( $value, $fallback ) {
	$value = trim( (string) $value );
	if ( preg_match( '/^(#[0-9a-f]{3,8}|(?:rgb|hsl)a?\([0-9.,%\s\/-]+\)|[a-z]{3,20})$/i', $value ) ) {
		return $value;
	}
	return $fallback;
}

function mcs_countdown_css_border( $value, $fallback ) {
	$value = trim( (string) $value );
	if ( preg_match( '/^(\d{1,2})px\s+(none|solid|dotted|dashed|double|groove|ridge|inset|outset)\s+(\S+)$/i', $value, $m ) ) {
		return min( 15, (int) $m[1] ) . 'px ' . strtolower( $m[2] ) . ' ' . mcs_countdown_css_color( $m[3], '#CCCCCC' );
	}
	return $fallback;
}

function mcs_countdown_int( $value, $min, $max, $fallback ) {
	if ( ! is_numeric( $value ) ) {
		return $fallback;
	}
	return max( $min, min( $max, (int) $value ) );
}

/**
 * End moment in the site time zone. Invalid or empty input falls back to 2099-12-31 00:00:00.
 */
function mcs_countdown_end( $date, $time, DateTimeZone $tz ) {
	$date    = trim( (string) $date );
	$time    = trim( (string) $time );
	$formats = array( 'Y-m-d', 'd-M-Y', 'j-M-Y', 'd M Y', 'j M Y', 'd-m-Y', 'j-m-Y', 'm/d/Y', 'm-d-Y' );
	$day     = null;
	foreach ( $formats as $format ) {
		$parsed = DateTimeImmutable::createFromFormat( '!' . $format, $date, $tz );
		$errors = DateTimeImmutable::getLastErrors();
		if ( $parsed && ( ! $errors || ( 0 === $errors['warning_count'] && 0 === $errors['error_count'] ) ) ) {
			$day = $parsed;
			break;
		}
	}
	if ( ! $day ) {
		$day = new DateTimeImmutable( '2099-12-31 00:00:00', $tz );
	}
	if ( ! preg_match( '/^(\d{1,2}):(\d{2})(?::(\d{2}))?$/', $time, $m ) || (int) $m[1] > 23 || (int) $m[2] > 59 || ( isset( $m[3] ) && (int) $m[3] > 59 ) ) {
		$m = array( '', 0, 0, 0 );
	}
	return $day->setTime( (int) $m[1], (int) $m[2], isset( $m[3] ) ? (int) $m[3] : 0 );
}

/**
 * Remaining time split into the visible units; hidden units roll into the next smaller visible unit.
 *
 * @return array<string,int> years, months, days, hours, minutes, seconds
 */
function mcs_countdown_parts( DateTimeImmutable $now, DateTimeImmutable $end, array $show ) {
	$zero = array_fill_keys( array( 'years', 'months', 'days', 'hours', 'minutes', 'seconds' ), 0 );
	if ( $end <= $now ) {
		return $zero;
	}
	$cursor = $now;
	$out    = $zero;
	if ( $show['years'] ) {
		$out['years'] = (int) $cursor->diff( $end )->y;
		$cursor       = $cursor->modify( '+' . $out['years'] . ' years' );
	}
	if ( $show['months'] ) {
		$diff          = $cursor->diff( $end );
		$out['months'] = (int) $diff->y * 12 + (int) $diff->m;
		$cursor        = $cursor->modify( '+' . $out['months'] . ' months' );
	}
	$rest = max( 0, $end->getTimestamp() - $cursor->getTimestamp() );
	if ( $show['days'] ) {
		$out['days'] = intdiv( $rest, 86400 );
		$rest       -= $out['days'] * 86400;
	}
	if ( $show['hours'] ) {
		$out['hours'] = intdiv( $rest, 3600 );
		$rest        -= $out['hours'] * 3600;
	}
	$out['minutes'] = intdiv( $rest, 60 );
	$out['seconds'] = $rest % 60;
	return $out;
}

function mcs_shortcode_countdown( $atts = null, $content = null ) {
	$atts = su_parse_shortcode_atts( 'countdown', $atts );

	$tz       = wp_timezone();
	$end      = mcs_countdown_end( $atts['end_date'], $atts['end_time'], $tz );
	$now      = new DateTimeImmutable( 'now', $tz );
	$offset   = (int) ( $tz->getOffset( $end ) / 60 );
	$tz_name  = $tz->getName(); // IANA name (Europe/Moscow), UTC or a fixed offset (+03:00).

	$yes   = function ( $key ) use ( $atts ) {
		return 'no' !== $atts[ $key ];
	};
	$show  = array(
		'years'  => $yes( 'show_years' ),
		'months' => $yes( 'show_months' ),
		'days'   => $yes( 'show_days' ),
		'hours'  => $yes( 'show_hours' ),
	);
	$parts = mcs_countdown_parts( $now, $end, $show );

	$align          = in_array( $atts['align'], array( 'left', 'center', 'right' ), true ) ? $atts['align'] : 'center';
	$label_position = in_array( $atts['label_position'], array( 'bottom', 'right', 'right_bottom' ), true ) ? $atts['label_position'] : 'bottom';
	$animation      = in_array( $atts['digit_animation'], array( 'disabled', 'flip', 'opacity' ), true ) ? $atts['digit_animation'] : 'opacity';
	$after          = in_array( $atts['after_expiration'], array( 'show_empty_text', 'show_zeros', 'hide', 'redirect' ), true ) ? $atts['after_expiration'] : 'show_empty_text';
	$redirect       = esc_url( $atts['redirect_url'], array( 'http', 'https' ) );

	$vars = array(
		'horizontal-spacing'         => mcs_countdown_int( $atts['horizontal_spacing'], 0, 100, 20 ) . 'px',
		'vertical-spacing'           => mcs_countdown_int( $atts['vertical_spacing'], 0, 100, 10 ) . 'px',
		'container-background-color' => mcs_countdown_css_color( $atts['container_background_color'], 'transparent' ),
		'container-border'           => mcs_countdown_css_border( $atts['container_border'], '0px solid #CCCCCC' ),
		'container-border-radius'    => mcs_countdown_int( $atts['container_border_radius'], 0, 100, 10 ) . 'px',
		'container-padding'          => mcs_countdown_int( $atts['container_padding'], 0, 100, 10 ) . 'px',
		'digit-background-color'     => mcs_countdown_css_color( $atts['digit_background_color'], 'transparent' ),
		'digit-border'               => mcs_countdown_css_border( $atts['digit_border'], '0px solid #CCCCCC' ),
		'digit-color'                => mcs_countdown_css_color( $atts['digit_color'], '#333333' ),
		'separator-color'            => mcs_countdown_css_color( $atts['separator_color'], '#333333' ),
		'label-color'                => mcs_countdown_css_color( $atts['label_color'], '#aaaaaa' ),
		'digit-border-radius'        => mcs_countdown_int( $atts['digit_border_radius'], 0, 1000, 10 ) . 'px',
		'digit-padding'              => mcs_countdown_int( $atts['digit_padding'], 0, 100, 10 ) . 'px',
		'expired-text-color'         => mcs_countdown_css_color( $atts['expired_text_color'], '#333333' ),
		'expired-text-size'          => mcs_countdown_int( $atts['expired_text_size'], 0, 120, 14 ) . 'px',
	);
	$digits_size = mcs_countdown_int( $atts['digits_text_size'], 0, 120, 0 );
	$labels_size = mcs_countdown_int( $atts['labels_text_size'], 0, 120, 0 );
	if ( $digits_size ) {
		$vars['digits-text-size'] = $digits_size . 'px';
	}
	if ( $labels_size ) {
		$vars['labels-text-size'] = $labels_size . 'px';
	}
	$style = '';
	foreach ( $vars as $name => $value ) {
		$style .= '--sue-countdown-' . $name . ':' . $value . ';';
	}

	$classes = array(
		'sue-countdown',
		'sue-countdown-align-' . $align,
		'sue-countdown-label-position-' . $label_position,
		'sue-countdown-digit-animation-' . $animation,
	);
	if ( $yes( 'separator_animation' ) ) {
		$classes[] = 'sue-countdown-separator-animation';
	}

	$units = array( 'years', 'months', 'days', 'hours', 'minutes', 'seconds' );
	$html  = array();
	foreach ( $units as $unit ) {
		if ( isset( $show[ $unit ] ) && ! $show[ $unit ] ) {
			continue;
		}
		$value  = $parts[ $unit ];
		$text   = in_array( $unit, array( 'hours', 'minutes', 'seconds' ), true ) ? sprintf( '%02d', $value ) : (string) $value;
		$html[] = sprintf(
			'<span class="sue-countdown-unit sue-countdown-unit-%1$s" data-unit="%1$s"><span class="sue-countdown-digit" data-value="%2$d">%3$s</span><span class="sue-countdown-label">%4$s</span></span>',
			$unit,
			$value,
			$text,
			esc_html( sanitize_text_field( $atts[ $unit . '_label' ] ) )
		);
	}
	$separator = $yes( 'show_separators' )
		? '<span class="sue-countdown-separator" aria-hidden="true">' . esc_html( $atts['separator'] ) . '</span>'
		: '';

	$expired    = $end <= $now;
	$expired_el = '<div class="sue-countdown-expired-text"' . ( $expired && 'show_empty_text' === $after ? '' : ' hidden' ) . '>' . esc_html( $atts['expired_text'] ) . '</div>';
	$inner_hide = $expired && 'show_empty_text' === $after ? ' hidden' : '';
	if ( $expired && in_array( $after, array( 'hide', 'redirect' ), true ) ) {
		$classes[] = 'sue-countdown-hidden';
	}

	wp_enqueue_style( 'mcs-countdown' );
	wp_enqueue_script( 'mcs-countdown' );

	return sprintf(
		'<div class="%1$s%2$s" style="%3$s" data-timestamp="%4$d" data-timezone="%5$s" data-timezone-offset="%6$d" data-expired-text="%7$s" data-after-expiration="%8$s" data-auto-hide-zero-digits="%9$s" data-redirect-url="%10$s" data-show="%11$s"><div class="sue-countdown-inner"%12$s>%13$s</div>%14$s</div>',
		esc_attr( implode( ' ', $classes ) ),
		esc_attr( su_get_css_class( $atts ) ),
		esc_attr( $style ),
		$end->getTimestamp(),
		esc_attr( $tz_name ),
		$offset,
		esc_attr( $atts['expired_text'] ),
		esc_attr( $after ),
		'yes' === $atts['auto_hide_zero_digits'] ? 'yes' : 'no',
		esc_attr( $redirect ),
		esc_attr( implode( ',', array_keys( array_filter( $show ) ) ) ),
		$inner_hide,
		implode( $separator, $html ),
		$expired_el
	);
}
