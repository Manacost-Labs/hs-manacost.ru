<?php
/**
 * Profile header shared by the reader's own account and the public page, and everything a reader can pick for it.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Digests of the frames/ and banners/ pictures, a part of every file name there.
 * Edges keep a picture for a year and ignore its query, so changed pictures need new names.
 */
const HS_READER_FRAMES_VERSION  = 'e795b047';
const HS_READER_BANNERS_VERSION = 'c6e00852';

/**
 * Hearthstone hero skins a reader can put on the profile cover.
 *
 * Keys equal the banners/ file names and the Reader service list (services/reader/profile-look.js).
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
 * Avatar frames modelled for the site; keys equal the frames/ file names and the service list.
 *
 * @return array<string, string> Frame key => frame name.
 */
function hs_reader_profile_frames(): array {
	return array(
		'legend'        => 'Легенда',
		'dragon'        => 'Дракон',
		'light'         => 'Свет',
		'fire'          => 'Пламя',
		'fel'           => 'Скверна',
		'frost'         => 'Лёд',
		'storm'         => 'Буря',
		'arcane'        => 'Тайная магия',
		'void'          => 'Древние боги',
		'death'         => 'Рыцарь смерти',
		'iron'          => 'Железная Орда',
		'hunter'        => 'Охотник',
		'wreath'        => 'Роща',
		'pirate'        => 'Штурвал',
		'gears'         => 'Шестерни',
		'tavern'        => 'Таверна',
		'battlegrounds' => 'Поля сражений',
		'murloc'        => 'Мурлок',
		'mana'          => 'Кристаллы маны',
		'winter'        => 'Зимний Покров',
	);
}

/**
 * Name colours and effects; the styles are in ui.css under the same keys.
 *
 * @return array<string, string> Style key => name.
 */
function hs_reader_profile_nicks(): array {
	return array(
		'gold'     => 'Золото',
		'ruby'     => 'Рубин',
		'emerald'  => 'Изумруд',
		'sapphire' => 'Сапфир',
		'amethyst' => 'Аметист',
		'rose'     => 'Роза',
		'teal'     => 'Бирюза',
		'card'     => 'Как на карте',
		'fire'     => 'Пламя',
		'frost'    => 'Иней',
		'fel'      => 'Скверна',
		'light'    => 'Свет',
		'storm'    => 'Буря',
		'golden'   => 'Золотая карта',
		'diamond'  => 'Бриллиант',
		'rainbow'  => 'Радуга',
		'arcane'   => 'Тайная магия',
		'void'     => 'Бездна',
	);
}

/**
 * Name styles of Boosty subscribers. The Reader service checks the right itself.
 *
 * @return list<string>
 */
function hs_reader_profile_subscriber_nicks(): array {
	return array( 'golden', 'diamond', 'rainbow', 'arcane', 'void' );
}

/**
 * Titles under the name.
 *
 * @return array<string, string> Title key => title.
 */
function hs_reader_profile_titles(): array {
	return array(
		'ladder-legend'   => 'Легенда ладдера',
		'tavern-regular'  => 'Завсегдатай таверны',
		'murloc-lord'     => 'Повелитель мурлоков',
		'arena-master'    => 'Мастер Арены',
		'topdeck-master'  => 'Мастер топдека',
		'collector'       => 'Коллекционер',
		'yogg-favourite'  => 'Любимец Йогг-Сарона',
		'turn-five-combo' => 'Комбо на пятом ходу',
		'control-player'  => 'Контроль до последней карты',
		'out-of-dust'     => 'Вечно не хватает пыли',
		'patch-waiter'    => 'Ждёт новый патч',
	);
}

/**
 * Phrases of the speech bubble, in the order they stand around the portrait.
 *
 * @return array<string, string> Phrase key => phrase.
 */
function hs_reader_profile_phrases(): array {
	return array(
		'greetings'   => 'Приветствую!',
		'well-played' => 'Хорошо сыграно!',
		'thanks'      => 'Спасибо!',
		'wow'         => 'Ого!',
		'oops'        => 'Упс!',
		'threaten'    => 'Берегись!',
		'murloc'      => 'Мрглглгл!',
	);
}

/**
 * Header colours besides the site's navy; the values are in profile.css under the same keys.
 *
 * @return array<string, string> Tone key => name.
 */
function hs_reader_profile_tones(): array {
	return array(
		'black'    => 'Чёрный',
		'burgundy' => 'Бордовый',
		'forest'   => 'Лесной',
		'violet'   => 'Фиолетовый',
		'sea'      => 'Морской',
		'oak'      => 'Дубовый',
		'steel'    => 'Стальной',
	);
}

/**
 * Moving marks over the cover; drawn by profile-look.js and profile.css under the same keys.
 *
 * @return array<string, string> Effect key => name.
 */
function hs_reader_profile_effects(): array {
	return array(
		'snow'   => 'Снег',
		'ember'  => 'Искры',
		'bubble' => 'Пузыри',
		'leaf'   => 'Листопад',
		'rune'   => 'Руны',
		'fly'    => 'Светлячки',
		'star'   => 'Звёзды',
	);
}

/**
 * Address of a small picture for the pickers.
 *
 * @param string $folder Either frames or banners.
 * @param string $key    Frame or cover key.
 */
function hs_reader_profile_picture( string $folder, string $key ): string {
	return '/wp-content/mu-plugins/hs-manacost-reader/' . $folder . '/' . $key . '-small-' . ( 'frames' === $folder ? HS_READER_FRAMES_VERSION : HS_READER_BANNERS_VERSION ) . '.webp';
}

/**
 * One choice of a picker; the editor script marks the current one and saves on click.
 *
 * @param string $kind  Picker name, a field of the stored look.
 * @param string $key   Stored key, empty for the default look.
 * @param string $label Visible name.
 * @param string $image Image markup.
 */
function hs_reader_profile_look_choice( string $kind, string $key, string $label, string $image ): string {
	return '<button type="button" class="mc-reader__choice mc-reader__choice--' . esc_attr( $kind ) . '" data-reader-' . esc_attr( $kind ) . '="' . esc_attr( $key ) . '" aria-pressed="false">'
		. '<span class="mc-reader__choice-art">' . $image . '</span><span class="mc-reader__choice-name">' . esc_html( $label ) . '</span></button>';
}

/**
 * Choices of one simple list, the default look first.
 *
 * @param string                $kind     Picker name.
 * @param string                $fallback Name of the default look.
 * @param array<string, string> $choices  Key => name.
 * @param callable              $art      Markup of a choice for its key.
 */
function hs_reader_profile_look_list( string $kind, string $fallback, array $choices, callable $art ): string {
	$html = '' === $fallback ? '' : hs_reader_profile_look_choice( $kind, '', $fallback, $art( '' ) );
	foreach ( $choices as $key => $name ) {
		$html .= hs_reader_profile_look_choice( $kind, $key, $name, $art( $key ) );
	}
	return '<div class="mc-reader__choices mc-reader__choices--' . esc_attr( $kind ) . '">' . $html . '</div>';
}

/** Covers: without a choice the favourite class decides the art. */
function hs_reader_profile_cover_picker(): string {
	return hs_reader_profile_look_list(
		'cover',
		'По любимому классу',
		hs_reader_profile_covers(),
		static fn( string $key ): string => '' === $key ? '<img data-reader-default-cover alt="" loading="lazy" decoding="async" hidden>'
			: '<img src="' . esc_attr( hs_reader_profile_picture( 'banners', $key ) ) . '" width="420" height="252" alt="" loading="lazy" decoding="async">'
	);
}

/** Frames around the reader's own avatar. */
function hs_reader_profile_frame_picker(): string {
	return hs_reader_profile_look_list(
		'frame',
		'Золотой ободок',
		hs_reader_profile_frames(),
		static fn( string $key ): string => '<img class="mc-reader__choice-face" data-reader-frame-face alt="" hidden>'
			. ( '' === $key ? '' : '<img class="mc-profile__frame" src="' . esc_attr( hs_reader_profile_picture( 'frames', $key ) ) . '" width="220" height="220" alt="" loading="lazy" decoding="async">' )
	);
}

/** Name styles shown on the reader's own name; the subscribers' ones open with the subscription. */
function hs_reader_profile_nick_picker(): string {
	$sample     = static fn( string $key ): string => '<span class="mc-reader__nick" data-reader-nick-sample' . ( '' === $key ? '' : ' data-nick="' . esc_attr( $key ) . '"' ) . '></span>';
	$subscriber = array_flip( hs_reader_profile_subscriber_nicks() );
	$nicks      = hs_reader_profile_nicks();
	return hs_reader_profile_look_list( 'nick', 'Белый', array_diff_key( $nicks, $subscriber ), $sample )
		. '<div data-reader-subscriber-nicks><p class="mc-reader__look-note">Для подписчиков <a href="https://boosty.to/kolodahearthstone" target="_blank" rel="noopener noreferrer">Boosty</a></p>'
		. hs_reader_profile_look_list( 'nick', '', array_intersect_key( $nicks, $subscriber ), $sample ) . '</div>';
}

/** Phrases around the portrait, as in a match. */
function hs_reader_profile_phrase_picker(): string {
	$html = '';
	foreach ( hs_reader_profile_phrases() as $key => $phrase ) {
		$html .= '<button type="button" class="mc-profile__say" data-reader-phrase="' . esc_attr( $key ) . '" aria-pressed="false">' . esc_html( $phrase ) . '</button>';
	}
	return '<div class="mc-reader__emotes"><span class="mc-reader__emotes-face"><img data-reader-frame-face alt="" hidden><img class="mc-profile__frame" data-reader-emotes-frame alt="" hidden></span>' . $html . '</div>'
		. '<button type="button" class="mc-ui-button mc-ui-button--secondary mc-reader__no-phrase" data-reader-phrase="" aria-pressed="false">Без фразы</button>';
}

/** Search over the whole card library; favorite-cards.php answers it. */
function hs_reader_profile_cards_picker(): string {
	return '<ul class="mc-reader__cards mc-reader__cards--chosen" data-reader-cards-chosen aria-label="Выбранные карты"></ul>'
		. '<label class="mc-reader__search mc-reader__search--cards">' . ( function_exists( 'hs_manacost_reader_account_icon' ) ? hs_manacost_reader_account_icon( 'search' ) : '' )
		. '<input type="search" data-reader-card-search maxlength="60" placeholder="Название карты" aria-label="Найти карту" autocomplete="off"></label>'
		. '<p class="mc-reader__look-note" data-reader-cards-status role="status" aria-live="polite"></p>'
		. '<ul class="mc-reader__cards" data-reader-cards-found aria-label="Найденные карты"></ul>';
}

/** Everything a reader can pick for the profile, hidden until the service knows the fields. */
function hs_reader_profile_look_pickers(): string {
	$text   = static fn(): string => '';
	$panels = array(
		'cover'  => array( 'Обложка', hs_reader_profile_cover_picker() ),
		'frame'  => array( 'Рамка', hs_reader_profile_frame_picker() ),
		'nick'   => array( 'Ник', hs_reader_profile_nick_picker() ),
		'title'  => array( 'Звание', hs_reader_profile_look_list( 'title', 'Без звания', hs_reader_profile_titles(), $text ) ),
		'phrase' => array( 'Фраза', hs_reader_profile_phrase_picker() ),
		'tone'   => array( 'Цвет', hs_reader_profile_look_list( 'tone', 'Синий', hs_reader_profile_tones(), static fn( string $key ): string => '<span class="mc-reader__tone"' . ( '' === $key ? '' : ' data-tone="' . esc_attr( $key ) . '"' ) . '></span>' ) ),
		'effect' => array( 'Эффект', hs_reader_profile_look_list( 'effect', 'Без эффекта', hs_reader_profile_effects(), static fn( string $key ): string => '' === $key ? '' : '<span class="mc-profile__effect" data-reader-effect-sample="' . esc_attr( $key ) . '"></span>' ) ),
		'cards'  => array( 'Карты', hs_reader_profile_cards_picker() ),
	);
	$tabs   = '';
	$html   = '';
	foreach ( $panels as $name => list( $label, $panel ) ) {
		$on = 'cover' === $name;
		// A service of the first release stores only a cover and a frame.
		$later = in_array( $name, array( 'cover', 'frame' ), true ) ? '' : ' data-reader-look-later';
		$tabs .= '<button type="button" class="mc-reader__look-tab" role="tab" id="mc-reader-look-tab-' . esc_attr( $name ) . '" aria-controls="mc-reader-look-' . esc_attr( $name ) . '" aria-selected="' . ( $on ? 'true' : 'false' ) . '" data-reader-look-tab="' . esc_attr( $name ) . '"' . ( $on ? '' : ' tabindex="-1"' ) . $later . '>' . esc_html( $label ) . '</button>';
		$html .= '<div class="mc-reader__look-panel" role="tabpanel" id="mc-reader-look-' . esc_attr( $name ) . '" aria-labelledby="mc-reader-look-tab-' . esc_attr( $name ) . '" data-reader-look-panel="' . esc_attr( $name ) . '"' . ( $on ? '' : ' hidden' ) . '>' . $panel . '</div>';
	}
	return '<section class="mc-reader__setting" data-reader-look aria-labelledby="mc-reader-look-heading" hidden>'
		. '<div class="mc-reader__look-head"><h2 class="mc-profile__heading" id="mc-reader-look-heading">Оформление</h2>'
		. '<button type="button" class="mc-ui-button mc-ui-button--text mc-reader__random" data-reader-random data-reader-look-later>' . ( function_exists( 'hs_manacost_reader_account_icon' ) ? hs_manacost_reader_account_icon( 'dice' ) : '' ) . '<span>Случайный образ</span></button></div>'
		. '<div data-reader-look-top></div><div class="mc-reader__look-bar" data-reader-look-bar><div class="mc-reader__live" data-reader-live aria-hidden="true" hidden></div>'
		. '<div class="mc-reader__look-tabs" role="tablist" aria-label="Оформление профиля">' . $tabs . '</div></div>' . $html . '</section>';
}

/** Favourite cards under the header; profile-look.js fills the list. */
function hs_reader_profile_cards(): string {
	return '<section class="mc-profile__cards" data-profile-cards aria-label="Любимые карты" hidden><h2 class="mc-profile__cards-title">Любимые карты</h2><ul></ul></section>';
}

/**
 * Profile header: cover art, effect, framed avatar, phrase, name, title, class, links, ID and bio, then favourite cards.
 *
 * Both surfaces print the same markup and only name their script hooks differently.
 *
 * @param string $surface  Either reader (own account) or public.
 * @param string $title_id Heading element ID.
 * @param string $extra    Trusted markup after the bio, for example the owner's buttons.
 */
function hs_reader_profile_hero( string $surface, string $title_id, string $extra = '' ): string {
	$hooks = 'reader' === $surface
		? array( 'avatar-image', 'avatar-placeholder', 'identity', 'class-mark', 'class-crest', 'preview-class', 'administrator', 'site-author', 'paid', 'public-number', 'preview-bio' )
		: array( 'avatar', 'placeholder', 'name', 'class-row', 'class-crest', 'class', 'administrator', 'site-author', 'paid', 'number', 'bio' );
	$name  = 'reader' === $surface ? 'data-reader-' : 'data-public-profile-';
	list( $avatar, $initials, $title, $class_row, $crest, $class_name, $admin, $author, $paid, $number, $bio ) = array_map( static fn( string $hook ): string => $name . $hook, $hooks );
	$socials = '';
	foreach (
		array(
			'twitch'  => 'Twitch',
			'youtube' => 'YouTube',
		) as $service => $label
	) {
		$socials .= '<a ' . $name . $service . ( 'reader' === $surface ? '-mark' : '' ) . ' target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( 'Канал на ' . $label ) . '" hidden>' . hs_reader_platform_icon( $service ) . '<span>' . esc_html( $label ) . '</span></a>';
	}
	$labels = ' data-titles="' . esc_attr( (string) wp_json_encode( hs_reader_profile_titles(), JSON_UNESCAPED_UNICODE ) ) . '" data-phrases="' . esc_attr( (string) wp_json_encode( hs_reader_profile_phrases(), JSON_UNESCAPED_UNICODE ) ) . '"';
	return '<div class="mc-profile__hero" data-profile-hero' . $labels . '><img class="mc-profile__art" data-profile-art alt="" decoding="async" hidden><span class="mc-profile__effect" data-profile-effect aria-hidden="true" hidden></span>'
		. '<div class="mc-profile__face"><span class="mc-profile__avatar"><img ' . $avatar . ' alt="" hidden><span ' . $initials . ' aria-hidden="true">М</span></span><img class="mc-profile__frame" data-profile-frame alt="" width="220" height="220" decoding="async" hidden></div>'
		. '<div class="mc-profile__copy"><div class="mc-profile__say" data-profile-phrase hidden></div><h1 class="mc-profile__name" id="' . esc_attr( $title_id ) . '" ' . $title . '></h1>'
		. '<div class="mc-profile__title" data-profile-title hidden></div>'
		. '<div class="mc-profile__meta"><span ' . $class_row . ' hidden><span class="mc-profile__sr">Любимый класс: </span><img ' . $crest . ' alt="" width="22" height="22" hidden><span ' . $class_name . '></span></span>' . $socials
		. '<span class="mc-profile__role" ' . $admin . ' hidden>Администратор</span><span class="mc-profile__role mc-profile__role--author" ' . $author . ' hidden>Автор</span><span class="mc-profile__role mc-profile__role--vip" title="Подписчик Boosty" ' . $paid . ' hidden>VIP</span>'
		. '<span class="mc-profile__id" ' . $number . ' hidden></span></div>'
		. '<p class="mc-profile__bio" ' . $bio . ' hidden></p>' . $extra . '</div></div>' . hs_reader_profile_cards();
}
