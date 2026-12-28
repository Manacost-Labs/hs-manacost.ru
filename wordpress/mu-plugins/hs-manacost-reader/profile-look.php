<?php
/**
 * Profile header shared by the reader's own account and the public page, with its covers and frames.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hearthstone hero skins a reader can put on the profile cover.
 *
 * Keys equal the covers/ file names and the Reader service list (services/reader/profile-look.js).
 *
 * @return array<string, string> Cover key => skin name.
 */
function hs_reader_profile_covers(): array {
	return array(
		'diablo'           => 'Диабло, Владыка Ужаса',
		'metal-deathwing'  => 'Дэткор-Смертокрыл',
		'mecha-cthun'      => 'Меха-К\'Тун',
		'ragnaros'         => 'Рагнарос',
		'brukan'           => 'Почтенный Бру\'кан',
		'sinestra'         => 'Синестра',
		'patches'          => 'Пират Глазастик',
		'uther'            => 'Озаренный Утер',
		'finley'           => 'Кладоискатель Финли',
		'mecha-krush'      => 'Меха-Круш',
		'hakkar'           => 'Хаккар Пламя Скверны',
		'yogg-saron'       => 'Небесный Йогг-Сарон',
		'xuen'             => 'Астральный Сюэнь',
		'sargeras'         => 'Саргерас',
		'nzoth'            => 'Н\'Зот',
		'celestial-dragon' => 'Селеста',
		'ice-fairy'        => 'Ледяная фея Джайна',
		'tyrande'          => 'Героическая Тиранда',
		'talanji'          => 'Героическая Таланджи',
		'illidan'          => 'Иллидан Пламя Скверны',
		'aranna'           => 'Аранна в рунических латах',
		'metal-king'       => 'Король дэт-метала',
		'arfas'            => 'Псартас',
		'jailer'           => 'Тюремщик',
	);
}

/**
 * Avatar frames drawn for the site; keys equal the frames/ file names and the service list.
 *
 * @return array<string, string> Frame key => frame name.
 */
function hs_reader_profile_frames(): array {
	return array(
		'legend' => 'Легенда',
		'light'  => 'Свет',
		'fire'   => 'Пламя',
		'fel'    => 'Скверна',
		'frost'  => 'Лёд',
		'storm'  => 'Буря',
		'arcane' => 'Тайная магия',
		'void'   => 'Бездна',
		'iron'   => 'Железо',
		'gears'  => 'Шестерни',
		'wreath' => 'Венок',
		'winter' => 'Зимний Покров',
	);
}

/**
 * One choice of a picker; the editor script marks the current one and saves on click.
 *
 * @param string $kind  Picker name: cover or frame.
 * @param string $key   Stored key, empty for the default look.
 * @param string $label Visible name.
 * @param string $image Image markup.
 */
function hs_reader_profile_look_choice( string $kind, string $key, string $label, string $image ): string {
	return '<button type="button" class="mc-reader__choice mc-reader__choice--' . esc_attr( $kind ) . '" data-reader-' . esc_attr( $kind ) . '="' . esc_attr( $key ) . '" aria-pressed="false">'
		. '<span class="mc-reader__choice-art">' . $image . '</span><span class="mc-reader__choice-name">' . esc_html( $label ) . '</span></button>';
}

/** Cover and frame pickers of the settings tab, hidden until the service knows both fields. */
function hs_reader_profile_look_pickers(): string {
	$base   = '/wp-content/mu-plugins/hs-manacost-reader/';
	$covers = hs_reader_profile_look_choice( 'cover', '', 'По любимому классу', '<img data-reader-default-cover alt="" loading="lazy" decoding="async" hidden>' );
	foreach ( hs_reader_profile_covers() as $key => $name ) {
		$covers .= hs_reader_profile_look_choice( 'cover', $key, $name, '<img src="' . esc_attr( $base . 'covers/' . $key . '-thumb.webp' ) . '" width="224" height="134" alt="" loading="lazy" decoding="async">' );
	}
	$face   = '<img class="mc-reader__choice-face" data-reader-frame-face alt="" hidden>';
	$frames = hs_reader_profile_look_choice( 'frame', '', 'Золотой ободок', $face );
	foreach ( hs_reader_profile_frames() as $key => $name ) {
		$frames .= hs_reader_profile_look_choice( 'frame', $key, $name, $face . '<img class="mc-profile__frame" src="' . esc_attr( $base . 'frames/' . $key . '.svg' ) . '" width="220" height="220" alt="" loading="lazy" decoding="async">' );
	}
	return '<div data-reader-look hidden><section class="mc-reader__setting" aria-labelledby="mc-reader-cover-title"><h2 class="mc-profile__heading" id="mc-reader-cover-title">Обложка</h2><div class="mc-reader__choices mc-reader__choices--cover">' . $covers . '</div></section>'
		. '<section class="mc-reader__setting" aria-labelledby="mc-reader-frame-title"><h2 class="mc-profile__heading" id="mc-reader-frame-title">Рамка аватара</h2><div class="mc-reader__choices mc-reader__choices--frame">' . $frames . '</div></section></div>';
}

/**
 * Navy profile header: cover art, framed avatar, name, class, links, ID and bio.
 *
 * Both surfaces print the same markup and only name their script hooks differently.
 *
 * @param string $surface  Either reader (own account) or public.
 * @param string $title_id Heading element ID.
 * @param string $extra    Trusted markup after the bio, for example the owner's buttons.
 */
function hs_reader_profile_hero( string $surface, string $title_id, string $extra = '' ): string {
	$hooks = 'reader' === $surface
		? array( 'avatar-image', 'avatar-placeholder', 'identity', 'class-mark', 'class-crest', 'preview-class', 'administrator', 'paid', 'public-number', 'preview-bio' )
		: array( 'avatar', 'placeholder', 'name', 'class-row', 'class-crest', 'class', 'administrator', 'paid', 'number', 'bio' );
	$name  = 'reader' === $surface ? 'data-reader-' : 'data-public-profile-';
	list( $avatar, $initials, $title, $class_row, $crest, $class_name, $admin, $paid, $number, $bio ) = array_map( static fn( string $hook ): string => $name . $hook, $hooks );
	$socials = '';
	foreach (
		array(
			'twitch'  => 'Twitch',
			'youtube' => 'YouTube',
		) as $service => $label
	) {
		$socials .= '<a ' . $name . $service . ( 'reader' === $surface ? '-mark' : '' ) . ' target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( 'Канал на ' . $label ) . '" hidden>' . hs_reader_platform_icon( $service ) . '<span>' . esc_html( $label ) . '</span></a>';
	}
	return '<div class="mc-profile__hero" data-profile-hero><img class="mc-profile__art" data-profile-art alt="" decoding="async" hidden>'
		. '<div class="mc-profile__face"><span class="mc-profile__avatar"><img ' . $avatar . ' alt="" hidden><span ' . $initials . ' aria-hidden="true">М</span></span><img class="mc-profile__frame" data-profile-frame alt="" width="220" height="220" decoding="async" hidden></div>'
		. '<div class="mc-profile__copy"><h1 class="mc-profile__name" id="' . esc_attr( $title_id ) . '" ' . $title . '></h1>'
		. '<div class="mc-profile__meta"><span ' . $class_row . ' hidden><span class="mc-profile__sr">Любимый класс: </span><img ' . $crest . ' alt="" width="22" height="22" hidden><span ' . $class_name . '></span></span>' . $socials
		. '<span ' . $admin . ' hidden>Администратор</span><span class="mc-profile__paid" ' . $paid . ' hidden><svg viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="m4 8 4.25 3.25L12 5l3.75 6.25L20 8l-1.7 10H5.7L4 8Z"></path></svg>Подписчик Boosty</span>'
		. '<span class="mc-profile__id" ' . $number . ' hidden></span></div>'
		. '<p class="mc-profile__bio" ' . $bio . ' hidden></p>' . $extra . '</div></div>';
}
