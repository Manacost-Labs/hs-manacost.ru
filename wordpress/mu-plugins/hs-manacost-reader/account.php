<?php
/**
 * Cache-safe account shell; loader owns hooks and no WP identity is read.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/platform-icons.php';

/**
 * Return a small, decorative UI icon from the account's own asset-free set.
 *
 * Text remains in every control, so the SVG never carries its accessible name.
 *
 * @param string $name Icon identifier.
 */
function hs_manacost_reader_account_icon( string $name ): string {
	if ( in_array( $name, array( 'twitch', 'youtube' ), true ) ) {
		return hs_reader_platform_icon( $name );
	}
	$icons = array(
		'account' => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><circle cx="12" cy="8" r="3.25"></circle><path d="M5.25 20c.72-3.16 3.18-5 6.75-5s6.03 1.84 6.75 5"></path></svg>',
		'chevron' => '<svg class="mc-reader__chevron" viewBox="0 0 16 16" focusable="false" aria-hidden="true"><path d="m4 6 4 4 4-4"></path></svg>',
		'edit'    => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="m4 16.75-.75 4 4-.75L19 8.25a2.83 2.83 0 0 0-4-4L3.25 16.75Z"></path><path d="m13.75 5.5 4.75 4.75"></path></svg>',
		'close'   => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18"></path></svg>',
		'camera'  => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M4 7.5h3l1.25-2h7.5L17 7.5h3A1.5 1.5 0 0 1 21.5 9v9A1.5 1.5 0 0 1 20 19.5H4A1.5 1.5 0 0 1 2.5 18V9A1.5 1.5 0 0 1 4 7.5Z"></path><circle cx="12" cy="13.25" r="3.25"></circle></svg>',
		'trash'   => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M4.5 7.5h15M9 7.5v-2h6v2M7 7.5l.75 12h8.5l.75-12M10 11v5M14 11v5"></path></svg>',
		'check'   => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="m5 12.5 4.25 4.25L19.5 6.5"></path></svg>',
		'retry'   => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M19.5 8.5V4.75L22 7.25A8 8 0 1 0 20 17.5"></path></svg>',
		'crown'   => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="m4 8 4.25 3.25L12 5l3.75 6.25L20 8l-1.7 10H5.7L4 8Z"></path><path d="M6.25 20h11.5"></path></svg>',
		'saved'   => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M6.5 3.75h11v16.5L12 16.5l-5.5 3.75V3.75Z"></path></svg>',
		'back'    => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M19 12H5M11 18l-6-6 6-6"></path></svg>',
		'discuss' => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M4 5h16v11H9.5L5 19.5V16H4z"></path></svg>',
		'reply'   => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M10 7.5 5 12l5 4.5M5 12h9a5 5 0 0 1 5 5v1.5"></path></svg>',
		'search'  => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><circle cx="11" cy="11" r="6"></circle><path d="m20 20-4.5-4.5"></path></svg>',
		'open'    => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M14 4.5h5.5V10M19.5 4.5 11 13M18 14v5.5H4.5V6H10"></path></svg>',
	);

	return $icons[ $name ] ?? '';
}

/**
 * Render a compact, consent-based social link after the reader name.
 *
 * The profile editor toggles these static, accessible marks; profile input is
 * never concatenated into HTML.
 *
 * @param string $service Consent-based platform identifier.
 */
function hs_manacost_reader_author_mark( string $service ): string {
	$labels = array(
		'twitch'  => 'Открыть Twitch-канал',
		'youtube' => 'Открыть YouTube-канал',
	);
	if ( ! isset( $labels[ $service ] ) ) {
		return '';
	}
	$title = 'youtube' === $service ? 'YouTube' : 'Twitch';
	return '<a class="mc-reader__author-mark mc-reader__author-mark--' . esc_attr( $service ) . '" data-reader-' . esc_attr( $service ) . '-mark href="#" target="_blank" rel="noopener noreferrer" aria-label="' . esc_attr( $labels[ $service ] ) . '" title="' . esc_attr( $labels[ $service ] ) . '" hidden>' . hs_manacost_reader_account_icon( $service ) . '<span>' . esc_html( $title ) . '</span></a>';
}

/** Only instantiate these fields when a guest chooses email. WordPress never handles a submission. */
function hs_manacost_reader_email_template(): string {
	return '<template data-reader-email-template>'
		. '<form class="mc-reader__mail" action="https://hearthpulse.net/api/auth/reader/verify" method="post">'
		. '<div class="mc-reader__register-fields" data-register-fields>'
		. '<label>Имя<input data-name autocomplete="nickname" maxlength="80" required></label>'
		. '<label>Страна<input data-country autocomplete="country-name" maxlength="80" required></label>'
		. '</div>'
		. '<label>Почта<input type="email" name="email" autocomplete="email" maxlength="254" required></label>'
		. '<div class="mc-reader__password"><label>Пароль<input type="password" autocomplete="current-password" maxlength="128" required></label>'
		. '<button type="button" aria-label="Показать пароль" data-reveal></button></div>'
		. '<label>Код из письма<input name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></label>'
		. '<small data-consent hidden>Подтверждая вход, вы разрешаете Манакосту получить ID и имя профиля из HearthPulse и сохранять вход до 30 дней. Выйти можно в любой момент.</small>'
		. '<p role="alert" hidden></p>'
		. '<button type="submit" class="mc-reader__email">Получить код</button>'
		. '<button type="button" class="mc-reader__login" data-code-entry hidden>У меня есть код</button>'
		. '<small data-terms>Продолжая, вы принимаете <a href="https://hearthpulse.net/terms/" target="_blank" rel="noopener noreferrer">условия использования</a> и <a href="https://hearthpulse.net/privacy/" target="_blank" rel="noopener noreferrer">политику конфиденциальности</a>.</small>'
		. '<button type="button" class="mc-reader__login" data-methods>Другие способы входа</button>'
		. '</form></template>';
}

/**
 * Keep the public shell free of credentials and per-visitor OAuth state.
 */
function hs_manacost_reader_guest_methods(): string {
	$providers = array(
		'telegram' => 'Telegram',
		'google'   => 'Google',
		'discord'  => 'Discord',
		'yandex'   => 'Яндекс ID',
	);
	$buttons   = '';
	foreach ( $providers as $icon => $name ) {
		$buttons .= '<button type="button" aria-describedby="mc-reader-social-consent" data-provider="' . esc_attr( $icon ) . '">'
			. '<img src="/wp-content/mu-plugins/hs-manacost-reader/art/' . esc_attr( $icon ) . '.svg" width="20" height="20" alt="" loading="lazy">'
			. esc_html( $name ) . '</button>';
	}

	return '<div class="mc-reader__guest" data-reader-guest hidden>'
		. '<h2 class="mc-reader__guest-title">' . esc_html__( 'Регистрация', 'hs-manacost-reader' ) . '</h2>'
		. '<p>' . esc_html__( 'Сохраняйте колоды и обсуждайте статьи', 'hs-manacost-reader' ) . '</p>'
		. '<form class="mc-reader__methods" method="post" action="https://hearthpulse.net/identity/reader/social" aria-label="Вход через сервис">'
		. $buttons
		. '<small id="mc-reader-social-consent">Выбирая сервис, вы разрешаете Манакосту получить из HearthPulse ID и имя профиля и сохранить вход до 30 дней.</small>'
		. '<small role="alert" data-social-error hidden>Вход не удался. Повторите попытку.</small></form>'
		. '<span class="mc-reader__or">' . esc_html__( 'или', 'hs-manacost-reader' ) . '</span>'
		. '<button type="button" class="mc-reader__email" data-reader-register>' . esc_html__( 'Регистрация по почте', 'hs-manacost-reader' ) . '</button>'
		. hs_manacost_reader_email_template()
		. '</div>';
}

/**
 * Classic hero portraits a reader can use instead of an uploaded photo.
 *
 * @return array<string, string> Preset key => hero name.
 */
function hs_manacost_reader_avatar_presets(): array {
	return array(
		'mage'         => 'Джайна',
		'warrior'      => 'Гаррош',
		'shaman'       => 'Тралл',
		'paladin'      => 'Утер',
		'hunter'       => 'Рексар',
		'druid'        => 'Малфурион',
		'rogue'        => 'Валира',
		'priest'       => 'Андуин',
		'warlock'      => 'Гул\'дан',
		'demon-hunter' => 'Иллидан',
		'death-knight' => 'Артас',
	);
}

/** Portrait buttons; the editor script marks the chosen one and saves on click. */
function hs_manacost_reader_avatar_preset_picker(): string {
	$buttons = '';
	foreach ( hs_manacost_reader_avatar_presets() as $key => $hero ) {
		$buttons .= '<button type="button" class="mc-reader__preset" data-reader-avatar-preset="' . esc_attr( $key ) . '" aria-pressed="false" title="' . esc_attr( $hero ) . '">'
			. '<img src="/wp-content/mu-plugins/hs-manacost-reader/avatars/' . esc_attr( $key ) . '.webp" width="64" height="64" alt="" loading="lazy" decoding="async">'
			. '<span>' . esc_html( $hero ) . '</span></button>';
	}
	return '<fieldset class="mc-reader__presets"><legend class="mc-ui-label">Или герой Hearthstone</legend>'
		. '<div class="mc-reader__preset-grid">' . $buttons . '</div></fieldset>';
}

/**
 * Render one account section tab; the reader script owns selection and counts.
 *
 * @param string $name  Panel identifier.
 * @param string $icon  Icon identifier.
 * @param string $label Visible tab name.
 */
function hs_manacost_reader_account_tab( string $name, string $icon, string $label ): string {
	$selected = 'favorites' === $name;
	return '<button class="mc-reader__tab" type="button" role="tab" id="mc-reader-tab-' . esc_attr( $name ) . '" aria-controls="mc-reader-panel-' . esc_attr( $name ) . '" aria-selected="' . ( $selected ? 'true' : 'false' ) . '" data-reader-tab="' . esc_attr( $name ) . '"' . ( $selected ? '' : ' tabindex="-1" hidden' ) . '>'
		. hs_manacost_reader_account_icon( $icon ) . '<span>' . esc_html( $label ) . '</span><em data-reader-count="' . esc_attr( $name ) . '"></em>' . ( $selected ? '' : '<i class="mc-reader__new" data-reader-new role="img" aria-label="есть новые ответы" hidden></i>' ) . '</button>';
}

/**
 * Render anonymous public markup only.
 *
 * @param array<string, mixed> $config Public shortcode attributes.
 */
function hs_manacost_reader_account_shell( array $config = array() ): string {
	if ( ! function_exists( 'hs_manacost_reader_is_account_request' ) || ! hs_manacost_reader_is_account_request() ) {
		return '';
	}
	if ( function_exists( 'hs_reader_public_profile_request' ) && hs_reader_public_profile_request() ) {
		$id = hs_reader_public_profile_id();
		return '' !== $id ? hs_reader_public_profile_shell( $id )
			: '<section class="mc-reader-ui mc-public-profile"><h1>Профиль недоступен</h1><a class="mc-public-profile__back" href="/">К материалам</a></section>';
	}
	$defaults = array(
		'me_endpoint'      => '/reader-api/v1/me',
		'profile_endpoint' => '/reader-api/v1/profile',
		'avatar_endpoint'  => '/reader-api/v1/profile/avatar',
		'logout_endpoint'  => '/reader-auth/logout',
	);
	$public   = array();
	foreach ( $defaults as $key => $fallback ) {
		$value = isset( $config[ $key ] ) && is_string( $config[ $key ] ) ? $config[ $key ] : $fallback;
		if ( ! str_starts_with( $value, '/' ) || str_starts_with( $value, '//' ) || false !== strpos( $value, '\\' ) || preg_match( '/[\x00-\x1F\x7F]/', $value ) ) {
			$value = $fallback;
		}
		$public[ $key ] = $value;
	}
	$default_avatar = function_exists( 'hs_manacost_reader_default_avatar_url' ) ? hs_manacost_reader_default_avatar_url() : '';
	return '<section class="mc-reader mc-reader-ui" aria-label="Кабинет читателя" data-mc-reader-root'
		. ' data-me-endpoint="' . esc_attr( $public['me_endpoint'] ) . '"'
		. ' data-profile-endpoint="' . esc_attr( $public['profile_endpoint'] ) . '"'
		. ' data-avatar-endpoint="' . esc_attr( $public['avatar_endpoint'] ) . '"'
		. ' data-default-avatar-url="' . esc_attr( $default_avatar ) . '"'
		. ' data-class-icon-base="/wp-content/mu-plugins/hs-manacost-reader/class-icons/"'
		. ' data-logout-endpoint="' . esc_attr( $public['logout_endpoint'] ) . '"'
		. ' data-reader-checking>'
		. '<div class="mc-reader__shell"><header class="mc-reader__masthead">'
		// The hub banner art; lazy, so guests (banner hidden) never download it.
		. '<img class="mc-reader__masthead-art" src="/wp-content/mu-plugins/hs-manacost-category-archive/art/heroes-838.webp" srcset="/wp-content/mu-plugins/hs-manacost-category-archive/art/heroes-838.webp 838w, /wp-content/mu-plugins/hs-manacost-category-archive/art/heroes-1676.webp 1676w" sizes="(max-width: 767px) 100vw, 800px" width="838" height="216" alt="" loading="lazy" decoding="async">'
		. '<div class="mc-reader__title-group"><nav class="mc-reader__crumbs" aria-label="Навигация"><a href="/">Главная</a><span aria-hidden="true">›</span><span aria-current="page">Личный кабинет</span></nav>'
		. '<h1 class="mc-reader__eyebrow">Личный кабинет</h1><p class="mc-reader__lead">Закладки, ответы на ваши комментарии и профиль читателя</p></div>'
		. '<details class="mc-reader__account-menu" data-reader-account-menu hidden><summary>' . hs_manacost_reader_account_icon( 'account' ) . 'Аккаунт' . hs_manacost_reader_account_icon( 'chevron' ) . '</summary><div class="mc-reader__account-actions" data-reader-account-actions></div></details></header>'
		. '<div class="mc-reader__gate">' . hs_manacost_reader_guest_methods()
		. '<p class="mc-reader__status" data-reader-status role="status" aria-live="polite">Проверяем вход…</p>'
		. '<div class="mc-reader__actions" data-reader-actions></div></div>'
		. '<section class="mc-reader__profile" aria-labelledby="mc-reader-profile-title" data-reader-profile-overview hidden>'
		. '<div class="mc-reader__identity-wrap"><div class="mc-reader__face"><div class="mc-reader__avatar" role="img" aria-label="Фото профиля">'
		. '<img data-reader-avatar-image alt="" hidden><span data-reader-avatar-placeholder aria-hidden="true">М</span></div></div>'
		. '<div class="mc-reader__identity-copy"><h2 id="mc-reader-profile-title" class="mc-reader__identity" data-reader-identity></h2>'
		. '<div class="mc-reader__tags"><span class="mc-reader__class-mark" title="Любимый класс"><span class="mc-reader__sr">Любимый класс: </span><img class="mc-reader__crest" data-reader-class-crest alt="" width="22" height="22" hidden><strong data-reader-preview-class></strong></span>'
		. '<span class="mc-reader__paid-badge" data-reader-paid role="img" aria-label="Подписчик Boosty" title="Платный подписчик" hidden>' . hs_manacost_reader_account_icon( 'crown' ) . '<span>Подписчик Boosty</span></span><span class="mc-reader__admin-badge" data-reader-administrator hidden>Администратор</span><a class="mc-reader__number-badge" data-reader-public-number title="Ваш ID: по нему открывается публичный профиль" hidden></a>'
		. '<span class="mc-reader__social-marks">' . hs_manacost_reader_author_mark( 'twitch' ) . hs_manacost_reader_author_mark( 'youtube' ) . '</span></div>'
		. '<p class="mc-reader__bio" data-reader-preview-bio></p><p class="mc-reader__draft-note" data-reader-preview-label hidden role="status" aria-live="polite"></p></div>'
		. '<div class="mc-reader__profile-controls"><button class="mc-reader__button mc-reader__edit-button mc-ui-button" data-reader-open-editor type="button">' . hs_manacost_reader_account_icon( 'edit' ) . '<span>Изменить профиль</span></button></div></div>'
		. '<dl class="mc-reader__stats" data-reader-stats hidden><div><dt>закладок</dt><dd data-reader-stat="favorites">0</dd></div><div><dt>комментариев</dt><dd data-reader-stat="comments">0</dd></div><div><dt>реакций</dt><dd data-reader-stat="reactions">0</dd></div></dl></section>'
		. '<section class="mc-reader__favorites" aria-labelledby="mc-reader-sections-title" data-reader-favorites hidden><h2 id="mc-reader-sections-title" class="mc-reader__sr">Закладки и комментарии</h2><div class="mc-reader__sections"><div class="mc-reader__seg" role="tablist" aria-label="Разделы кабинета">'
		. hs_manacost_reader_account_tab( 'favorites', 'saved', 'Закладки' ) . hs_manacost_reader_account_tab( 'comments', 'discuss', 'Комментарии' ) . '</div>'
		. '<label class="mc-reader__search" data-reader-search>' . hs_manacost_reader_account_icon( 'search' ) . '<input type="search" data-reader-favorites-search placeholder="Поиск по закладкам" aria-label="Поиск по закладкам" autocomplete="off"></label></div>'
		. '<div id="mc-reader-panel-favorites" role="tabpanel" aria-labelledby="mc-reader-tab-favorites" data-reader-panel="favorites"><span class="mc-reader__favorites-sentinel" data-reader-favorites-sentinel aria-hidden="true"></span><p class="mc-reader__favorites-status" data-reader-favorites-status role="status" aria-live="polite"></p><ul class="mc-reader__favorites-list" data-reader-favorites-list></ul><button class="mc-reader__button mc-ui-button mc-ui-button--secondary" data-reader-favorites-more type="button" hidden>Показать ещё</button></div>'
		. '<div id="mc-reader-panel-comments" role="tabpanel" aria-labelledby="mc-reader-tab-comments" data-reader-panel="comments" hidden><section class="mc-reader__activity" data-reader-replies-block hidden><h3>' . hs_manacost_reader_account_icon( 'reply' ) . 'Вам ответили</h3><ul data-reader-replies></ul></section>'
		. '<section class="mc-reader__activity" data-reader-mine-block hidden><h3>' . hs_manacost_reader_account_icon( 'discuss' ) . 'Мои комментарии</h3><ul data-reader-mine></ul></section><p class="mc-reader__favorites-status" data-reader-activity-status role="status" aria-live="polite"></p></div></section>'
		. '<form class="mc-reader__workspace" data-reader-profile-editor hidden aria-labelledby="mc-reader-editor-title">'
		. '<div class="mc-reader__editor-head"><div><h2 id="mc-reader-editor-title">Настройки профиля</h2><p class="mc-reader__editor-lead mc-ui-help">Профиль публичный: имя, аватар, описание, класс и ссылки видны всем читателям.</p></div><button class="mc-reader__button mc-ui-button mc-ui-button--text" data-reader-cancel-editor type="button">' . hs_manacost_reader_account_icon( 'close' ) . '<span>Закрыть</span></button></div>'
		. '<p class="mc-reader__editor-status" data-reader-editor-status role="status" aria-live="polite"></p>'
		. '<div class="mc-reader__editor-grid"><section class="mc-reader__preview" aria-label="Фото профиля">'
		. '<span class="mc-ui-label">Аватар</span><div class="mc-reader__avatar mc-reader__avatar--editor" data-reader-editor-avatar role="img" aria-label="Предпросмотр фото">'
		. '<img data-reader-editor-avatar-image alt="" hidden><span data-reader-editor-avatar-placeholder aria-hidden="true">М</span></div>'
		. '<div class="mc-reader__avatar-controls"><label class="mc-reader__upload mc-ui-button mc-ui-button--secondary" for="mc-reader-avatar">' . hs_manacost_reader_account_icon( 'camera' ) . '<span>Загрузить фото</span>'
		. '<input id="mc-reader-avatar" data-reader-avatar-input type="file" accept="image/jpeg,image/png,image/webp" aria-describedby="mc-reader-avatar-help"></label>'
		. '<p id="mc-reader-avatar-help" class="mc-reader__help mc-ui-help">До 4 МБ · JPEG, PNG, WebP. Сохраняется сразу.</p>'
		. '<button class="mc-reader__text-button mc-ui-button mc-ui-button--text" data-reader-remove-avatar type="button" hidden>' . hs_manacost_reader_account_icon( 'trash' ) . '<span>Удалить фото</span></button></div>'
		. hs_manacost_reader_avatar_preset_picker() . '</section>'
		. '<div class="mc-reader__fields" aria-label="Данные профиля">'
		. '<label class="mc-reader__field" for="mc-reader-display-name"><span class="mc-ui-label">Имя в Манакосте</span>'
		. '<input class="mc-ui-control" id="mc-reader-display-name" data-reader-display-name type="text" autocomplete="nickname" required aria-describedby="mc-reader-name-count"></label>'
		. '<span id="mc-reader-name-count" class="mc-reader__counter" data-reader-name-count>0 / 40</span>'
		. '<label class="mc-reader__field" for="mc-reader-bio"><span class="mc-ui-label">О себе</span>'
		. '<textarea class="mc-ui-control" id="mc-reader-bio" data-reader-bio rows="3" aria-describedby="mc-reader-bio-count"></textarea></label>'
		. '<span id="mc-reader-bio-count" class="mc-reader__counter" data-reader-bio-count>0 / 280</span>'
		. '<fieldset class="mc-reader__social-fields"><legend class="mc-ui-label">Где меня найти</legend><p class="mc-reader__social-help mc-ui-help" data-reader-social-help>Необязательно.</p><div class="mc-reader__social-grid">'
		. '<label class="mc-reader__field" for="mc-reader-twitch"><span class="mc-reader__social-label">' . hs_manacost_reader_account_icon( 'twitch' ) . '<span>Twitch</span></span><input class="mc-ui-control" id="mc-reader-twitch" data-reader-twitch type="url" inputmode="url" autocomplete="url" placeholder="https://twitch.tv/your_channel"></label>'
		. '<label class="mc-reader__field" for="mc-reader-youtube"><span class="mc-reader__social-label">' . hs_manacost_reader_account_icon( 'youtube' ) . '<span>YouTube</span></span><input class="mc-ui-control" id="mc-reader-youtube" data-reader-youtube type="url" inputmode="url" autocomplete="url" placeholder="https://youtube.com/@your_channel" aria-describedby="mc-reader-youtube-help"></label>'
		. '</div><p id="mc-reader-youtube-help" class="mc-reader__social-help mc-ui-help">YouTube: канал вида @имя или /channel/UC…</p></fieldset>'
		. '<label class="mc-reader__field" for="mc-reader-favorite-class"><span class="mc-ui-label">Любимый класс</span>'
		. '<select class="mc-ui-control" id="mc-reader-favorite-class" data-reader-favorite-class><option value="">Не выбран</option>'
		. '<option value="death-knight">Рыцарь смерти</option><option value="demon-hunter">Охотник на демонов</option>'
		. '<option value="druid">Друид</option><option value="hunter">Охотник</option><option value="mage">Маг</option>'
		. '<option value="paladin">Паладин</option><option value="priest">Жрец</option><option value="rogue">Разбойник</option>'
		. '<option value="shaman">Шаман</option><option value="warlock">Чернокнижник</option><option value="warrior">Воин</option></select></label>'
		. '<div class="mc-reader__form-actions"><button class="mc-reader__button mc-ui-button" data-reader-save-profile type="submit">' . hs_manacost_reader_account_icon( 'check' ) . '<span>Сохранить изменения</span></button>'
		. '<button class="mc-reader__button mc-ui-button mc-ui-button--secondary" data-reader-retry-profile type="button" hidden>' . hs_manacost_reader_account_icon( 'retry' ) . '<span>Повторить</span></button>'
		. '<button class="mc-reader__button mc-ui-button mc-ui-button--secondary" data-reader-reload-version type="button" hidden>' . hs_manacost_reader_account_icon( 'retry' ) . '<span>Обновить версию</span></button></div>'
		. '<fieldset class="mc-reader__social-fields"><legend class="mc-ui-label">История чтения</legend>'
		. '<p class="mc-reader__social-help mc-ui-help">Для рекомендаций на главной сохраняем до 100 прочитанных статей за 45 дней. История видна только вам.</p>'
		. '<label><input type="checkbox" data-reading-paused> Не сохранять историю на этом устройстве</label>'
		. '<button type="button" class="mc-reader__text-button mc-ui-button mc-ui-button--text" data-reading-clear>Очистить историю чтения</button>'
		. '<p class="mc-ui-help" data-reading-status role="status"></p></fieldset>'
		. '</div></div></form><footer class="mc-reader__footer"><a class="mc-reader__back" href="/">'
		. hs_manacost_reader_account_icon( 'back' ) . '<span>' . esc_html__( 'Вернуться к материалам', 'hs-manacost-reader' ) . '</span></a></footer></div></section>';
}
