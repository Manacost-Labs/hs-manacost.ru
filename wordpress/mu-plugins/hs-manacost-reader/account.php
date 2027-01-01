<?php
/**
 * Cache-safe account shell; loader owns hooks and no WP identity is read.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/platform-icons.php';
// A release copies this file a moment before the new one.
if ( is_readable( __DIR__ . '/profile-look.php' ) ) {
	require_once __DIR__ . '/profile-look.php';
}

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
		'edit'   => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="m4 16.75-.75 4 4-.75L19 8.25a2.83 2.83 0 0 0-4-4L3.25 16.75Z"></path><path d="m13.75 5.5 4.75 4.75"></path></svg>',
		'camera' => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M4 7.5h3l1.25-2h7.5L17 7.5h3A1.5 1.5 0 0 1 21.5 9v9A1.5 1.5 0 0 1 20 19.5H4A1.5 1.5 0 0 1 2.5 18V9A1.5 1.5 0 0 1 4 7.5Z"></path><circle cx="12" cy="13.25" r="3.25"></circle></svg>',
		'trash'  => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M4.5 7.5h15M9 7.5v-2h6v2M7 7.5l.75 12h8.5l.75-12M10 11v5M14 11v5"></path></svg>',
		'check'  => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="m5 12.5 4.25 4.25L19.5 6.5"></path></svg>',
		'retry'  => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M19.5 8.5V4.75L22 7.25A8 8 0 1 0 20 17.5"></path></svg>',
		'exit'   => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M14 4h5v16h-5M10 8l-4 4 4 4M6 12h9"></path></svg>',
		'dice'   => '<svg class="mc-reader__icon mc-reader__icon--solid" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><path d="M19 3H5a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h14a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2Zm0 16H5V5h14v14Z"></path><circle cx="7.5" cy="7.5" r="1.5"></circle><circle cx="16.5" cy="7.5" r="1.5"></circle><circle cx="12" cy="12" r="1.5"></circle><circle cx="7.5" cy="16.5" r="1.5"></circle><circle cx="16.5" cy="16.5" r="1.5"></circle></svg>',
		'search' => '<svg class="mc-reader__icon" viewBox="0 0 24 24" focusable="false" aria-hidden="true"><circle cx="11" cy="11" r="6"></circle><path d="m20 20-4.5-4.5"></path></svg>',
	);

	return $icons[ $name ] ?? '';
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
	return '<fieldset class="mc-reader__presets"><legend class="mc-ui-label">Герои Hearthstone</legend>'
		. '<div class="mc-reader__preset-grid">' . $buttons . '</div></fieldset>';
}

/**
 * Render one account section tab; the reader script owns selection and counts.
 *
 * @param string $name  Panel identifier.
 * @param string $label Visible tab name.
 */
function hs_manacost_reader_account_tab( string $name, string $label ): string {
	$selected = 'favorites' === $name;
	return '<button class="mc-profile__tab" type="button" role="tab" id="mc-reader-tab-' . esc_attr( $name ) . '" aria-controls="mc-reader-panel-' . esc_attr( $name ) . '" aria-selected="' . ( $selected ? 'true' : 'false' ) . '" data-reader-tab="' . esc_attr( $name ) . '"' . ( $selected ? '' : ' tabindex="-1"' ) . '>'
		. '<span>' . esc_html( $label ) . '</span>' . ( 'settings' === $name ? '' : '<em data-reader-count="' . esc_attr( $name ) . '"></em>' ) . ( 'comments' === $name ? '<i class="mc-reader__new" data-reader-new role="img" aria-label="есть новые ответы" hidden></i>' : '' ) . '</button>';
}

/** Settings tab: the look saves on click, the text fields save with the button. */
function hs_manacost_reader_settings_form(): string {
	return '<form class="mc-reader__settings" data-reader-profile-editor hidden>'
		. hs_reader_profile_look_pickers()
		. '<section class="mc-reader__setting" aria-labelledby="mc-reader-avatar-title"><h2 class="mc-profile__heading" id="mc-reader-avatar-title">Аватар</h2><div class="mc-reader__avatar-setting"><div class="mc-reader__avatar-controls"><label class="mc-reader__upload mc-ui-button mc-ui-button--secondary" for="mc-reader-avatar">' . hs_manacost_reader_account_icon( 'camera' ) . '<span>Загрузить фото</span>'
		. '<input id="mc-reader-avatar" data-reader-avatar-input type="file" accept="image/jpeg,image/png,image/webp" aria-describedby="mc-reader-avatar-help"></label>'
		. '<p id="mc-reader-avatar-help" class="mc-reader__help mc-ui-help">JPEG, PNG или WebP</p>'
		. '<button class="mc-reader__text-button mc-ui-button mc-ui-button--text" data-reader-remove-avatar type="button" hidden>' . hs_manacost_reader_account_icon( 'trash' ) . '<span>Удалить фото</span></button></div>'
		. hs_manacost_reader_avatar_preset_picker() . '</div></section>'
		. '<section class="mc-reader__setting" aria-labelledby="mc-reader-about-title"><h2 class="mc-profile__heading" id="mc-reader-about-title">О себе</h2><div class="mc-reader__fields">'
		. '<div class="mc-reader__field"><label for="mc-reader-display-name" class="mc-ui-label">Имя в Манакосте</label>'
		. '<input class="mc-ui-control" id="mc-reader-display-name" data-reader-display-name type="text" autocomplete="nickname" required aria-describedby="mc-reader-name-count">'
		. '<span id="mc-reader-name-count" class="mc-reader__counter" data-reader-name-count>0 / 40</span></div>'
		. '<label class="mc-reader__field" for="mc-reader-favorite-class"><span class="mc-ui-label">Любимый класс</span>'
		. '<select class="mc-ui-control" id="mc-reader-favorite-class" data-reader-favorite-class><option value="">Не выбран</option>'
		. '<option value="death-knight">Рыцарь смерти</option><option value="demon-hunter">Охотник на демонов</option>'
		. '<option value="druid">Друид</option><option value="hunter">Охотник</option><option value="mage">Маг</option>'
		. '<option value="paladin">Паладин</option><option value="priest">Жрец</option><option value="rogue">Разбойник</option>'
		. '<option value="shaman">Шаман</option><option value="warlock">Чернокнижник</option><option value="warrior">Воин</option></select></label>'
		. '<div class="mc-reader__field mc-reader__field--wide"><label for="mc-reader-bio" class="mc-ui-label">Описание</label>'
		. '<textarea class="mc-ui-control" id="mc-reader-bio" data-reader-bio rows="3" aria-describedby="mc-reader-bio-count"></textarea>'
		. '<span id="mc-reader-bio-count" class="mc-reader__counter" data-reader-bio-count>0 / 280</span></div>'
		. '<label class="mc-reader__field" for="mc-reader-twitch"><span class="mc-ui-label mc-reader__social-label">' . hs_manacost_reader_account_icon( 'twitch' ) . 'Twitch</span><input class="mc-ui-control" id="mc-reader-twitch" data-reader-twitch type="text" inputmode="url" autocomplete="url" autocapitalize="off" spellcheck="false" placeholder="https://twitch.tv/your_channel" aria-describedby="mc-reader-social-help"></label>'
		. '<label class="mc-reader__field" for="mc-reader-youtube"><span class="mc-ui-label mc-reader__social-label">' . hs_manacost_reader_account_icon( 'youtube' ) . 'YouTube</span><input class="mc-ui-control" id="mc-reader-youtube" data-reader-youtube type="text" inputmode="url" autocomplete="url" autocapitalize="off" spellcheck="false" placeholder="https://youtube.com/@your_channel" aria-describedby="mc-reader-social-help"></label>'
		. '<p id="mc-reader-social-help" class="mc-reader__field--wide mc-ui-help" data-reader-social-help></p></div>'
		. '<div class="mc-reader__form-actions"><button class="mc-profile__button" data-reader-save-profile type="submit">' . hs_manacost_reader_account_icon( 'check' ) . '<span>Сохранить изменения</span></button>'
		. '<a class="mc-reader__hearthpulse" data-reader-hearthpulse target="_blank" rel="noopener" hidden>Профиль HearthPulse</a></div></section>'
		. '<section class="mc-reader__setting" aria-labelledby="mc-reader-history-title"><h2 class="mc-profile__heading" id="mc-reader-history-title">История чтения</h2>'
		. '<p class="mc-reader__help mc-ui-help">Для рекомендаций на главной сохраняем до 100 прочитанных статей за 45 дней. Список статей виден только вам. Отчёт об интересах можно отключить во вкладке «История».</p>'
		. '<label class="mc-reader__check"><input type="checkbox" data-reading-paused><span>Не сохранять историю на этом устройстве</span></label>'
		. '<button type="button" class="mc-reader__text-button mc-ui-button mc-ui-button--text" data-reading-clear>' . hs_manacost_reader_account_icon( 'trash' ) . '<span>Очистить историю чтения</span></button>'
		. '<p class="mc-ui-help" data-reading-status role="status"></p></section>'
		. '<div class="mc-reader__editor-bar"><p class="mc-reader__editor-status" data-reader-editor-status role="status" aria-live="polite"></p>'
		. '<button class="mc-ui-button mc-ui-button--secondary" data-reader-retry-profile type="button" hidden>' . hs_manacost_reader_account_icon( 'retry' ) . '<span>Повторить</span></button>'
		. '<button class="mc-ui-button mc-ui-button--secondary" data-reader-reload-version type="button" hidden>' . hs_manacost_reader_account_icon( 'retry' ) . '<span>Обновить версию</span></button></div></form>';
}

/**
 * Render anonymous public markup only.
 *
 * @param array<string, mixed> $config Public shortcode attributes.
 */
function hs_manacost_reader_account_shell( array $config = array() ): string {
	if ( ! function_exists( 'hs_reader_profile_hero' ) || ! function_exists( 'hs_manacost_reader_is_account_request' ) || ! hs_manacost_reader_is_account_request() ) {
		return '';
	}
	if ( function_exists( 'hs_reader_public_profile_request' ) && hs_reader_public_profile_request() ) {
		$id = hs_reader_public_profile_id();
		return '' !== $id ? hs_reader_public_profile_shell( $id )
			: '<section class="mc-reader-ui mc-profile"><h1>Профиль недоступен</h1><p><a href="/">К материалам</a></p></section>';
	}
	return hs_manacost_reader_account_workspace( $config );
}

/**
 * The reader's own account, printed at /account/ and behind every /account/id<number>/ page.
 *
 * @param array<string, mixed> $config Public shortcode attributes.
 */
function hs_manacost_reader_account_workspace( array $config = array() ): string {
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
	// Without the public route (comments switched off) the account keeps its plain address.
	$has_profile_pages = function_exists( 'hs_reader_comments_enabled' ) && hs_reader_comments_enabled();
	return '<section class="mc-reader mc-profile mc-reader-ui" aria-label="Личный кабинет" data-mc-reader-root'
		. ' data-me-endpoint="' . esc_attr( $public['me_endpoint'] ) . '"'
		. ' data-profile-endpoint="' . esc_attr( $public['profile_endpoint'] ) . '"'
		. ' data-avatar-endpoint="' . esc_attr( $public['avatar_endpoint'] ) . '"'
		. ' data-default-avatar-url="' . esc_attr( $default_avatar ) . '"'
		. ' data-class-icon-base="/wp-content/mu-plugins/hs-manacost-reader/class-icons/"'
		. ' data-logout-endpoint="' . esc_attr( $public['logout_endpoint'] ) . '"'
		. ( $has_profile_pages ? ' data-profile-pages' : '' ) . ' data-reader-checking>'
		. '<div class="mc-reader__shell"><div class="mc-reader__gate"><h1 class="mc-profile__sr">Личный кабинет</h1>' . hs_manacost_reader_guest_methods()
		. '<p class="mc-reader__status" data-reader-status role="status" aria-live="polite">Проверяем вход…</p>'
		. '<div class="mc-reader__actions" data-reader-actions></div></div>'
		. '<div data-reader-profile-overview hidden>'
		. hs_reader_profile_hero(
			'reader',
			'mc-reader-profile-title',
			'<p class="mc-reader__draft-note" data-reader-preview-label hidden>Есть несохранённые изменения.</p><div class="mc-profile__actions"><button class="mc-profile__button" data-reader-open-editor type="button">' . hs_manacost_reader_account_icon( 'edit' ) . '<span>Изменить профиль</span></button>'
			. '<button class="mc-profile__plain" data-reader-logout type="button">' . hs_manacost_reader_account_icon( 'exit' ) . '<span>Выйти</span></button></div>'
		) . '</div>'
		. '<div class="mc-reader__sections" data-reader-sections hidden><div class="mc-profile__tabs"><div class="mc-profile__tablist" role="tablist" aria-label="Разделы кабинета">'
		. hs_manacost_reader_account_tab( 'favorites', 'Закладки' ) . hs_manacost_reader_account_tab( 'history', 'История' ) . hs_manacost_reader_account_tab( 'comments', 'Комментарии' ) . hs_manacost_reader_account_tab( 'settings', 'Настройки' ) . '</div>'
		. '<label class="mc-reader__search" data-reader-search>' . hs_manacost_reader_account_icon( 'search' ) . '<input type="search" data-reader-favorites-search maxlength="120" placeholder="Поиск по закладкам" aria-label="Поиск по закладкам" autocomplete="off"></label></div>'
		. '<div id="mc-reader-panel-favorites" role="tabpanel" aria-labelledby="mc-reader-tab-favorites" data-reader-panel="favorites"><div data-reader-favorites hidden><span class="mc-reader__favorites-sentinel" data-reader-favorites-sentinel aria-hidden="true"></span><p class="mc-reader__favorites-status" data-reader-favorites-status role="status" aria-live="polite"></p><ul class="mc-reader__favorites-list" data-reader-favorites-list></ul><button class="mc-reader__button mc-ui-button mc-ui-button--secondary" data-reader-favorites-more type="button" hidden>Показать ещё</button></div></div>'
		. '<div id="mc-reader-panel-history" role="tabpanel" aria-labelledby="mc-reader-tab-history" data-reader-panel="history" hidden>'
		. '<section class="mc-reader__setting" aria-labelledby="mc-reader-interests-title"><h2 class="mc-profile__heading" id="mc-reader-interests-title">Отчёт об интересах</h2>'
		. '<p id="mc-reader-interests-notice"><strong>Теперь отчёт включён по умолчанию для всех, даже если раньше вы его отключали.</strong></p>'
		. '<p class="mc-ui-help" id="mc-reader-interests-help">В списке читателей администраторы видят по нику или номеру профиля сводку по дням для рекомендаций. В неё входят названия прочитанных статей, любимый класс, классы и темы статей, чтения от 15 и 60 секунд и закладки за последние 45 дней. Также учитываем активное время на сайте по дням. В фоновой вкладке и через минуту без действий счётчик останавливается. При отключении удаляем сводку, а историю сохраняем. После включения учитываем только новые чтения.</p>'
		. '<p role="status" data-interests-status></p>'
		. '<button type="button" class="mc-ui-button mc-ui-button--secondary" data-reading-interests aria-describedby="mc-reader-interests-notice mc-reader-interests-help" disabled>Проверить настройку</button></section>'
		. '<p class="mc-reader__favorites-status" data-reader-history-status role="status"></p><ul class="mc-profile__posts" data-reader-history-list></ul>'
		. '<button type="button" class="mc-ui-button mc-ui-button--secondary" data-reader-history-more hidden>Показать ещё</button></div>'
		. '<div id="mc-reader-panel-comments" role="tabpanel" aria-labelledby="mc-reader-tab-comments" data-reader-panel="comments" hidden><section data-reader-replies-block hidden><h2 class="mc-profile__heading">Вам ответили</h2><ul class="mc-profile__posts" data-reader-replies></ul></section>'
		. '<section data-reader-mine-block hidden><h2 class="mc-profile__heading">Мои комментарии</h2><ul class="mc-profile__posts" data-reader-mine></ul></section><p class="mc-reader__favorites-status" data-reader-activity-status role="status" aria-live="polite"></p></div>'
		. '<div id="mc-reader-panel-settings" role="tabpanel" aria-labelledby="mc-reader-tab-settings" data-reader-panel="settings" hidden>' . hs_manacost_reader_settings_form() . '</div></div></div></section>';
}
