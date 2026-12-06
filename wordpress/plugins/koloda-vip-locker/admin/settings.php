<?php
/**
 * VIP → Настройки (slug svl-settings): defaults every VIP lock uses.
 *
 * Option names, sanitising and the save nonce are the ones the screen always used; every
 * field is still submitted on each save, so a save changes only what was edited.
 *
 * @package KolodaVipLocker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Saves the settings before output, then redirects (Post/Redirect/Get).
 */
function svl_settings_handle_post(): void {
	if ( ! svl_admin_is_post() ) {
		return;
	}
	svl_admin_require_cap();
	if ( ! isset( $_POST['svl_settings_save'] ) ) {
		return;
	}
	check_admin_referer( 'svl_settings', 'svl_settings_nonce' );

	update_option( 'svl_telegram_url', esc_url_raw( wp_unslash( $_POST['svl_telegram_url'] ?? '' ) ) );
	update_option( 'svl_boosty_url', esc_url_raw( wp_unslash( $_POST['svl_boosty_url'] ?? '' ) ) );
	update_option( 'svl_default_code', sanitize_text_field( wp_unslash( $_POST['svl_default_code'] ?? '' ) ) );
	update_option( 'svl_default_message', sanitize_textarea_field( wp_unslash( $_POST['svl_default_message'] ?? '' ) ) );
	update_option( 'svl_default_banner', esc_url_raw( wp_unslash( $_POST['svl_default_banner'] ?? '' ) ) );
	update_option( 'svl_cookie_days', max( 1, min( 365, intval( $_POST['svl_cookie_days'] ?? 7 ) ) ) );
	$theme = sanitize_text_field( wp_unslash( $_POST['svl_theme'] ?? 'cream' ) );
	update_option( 'svl_theme', in_array( $theme, array_keys( svl_settings_themes() ), true ) ? $theme : 'cream' );
	update_option( 'svl_garland_enabled', ! empty( $_POST['svl_garland_enabled'] ) ? 1 : 0 );
	update_option( 'svl_geo_external', ! empty( $_POST['svl_geo_external'] ) ? 1 : 0 );

	svl_admin_flash( 'success', 'Настройки сохранены.' );
	svl_admin_redirect( 'svl-settings' );
}

/**
 * Lock themes: key => name and swatch colour (from svl_pro_themes()).
 *
 * @return array<string, array{name: string, preview: string}>
 */
function svl_settings_themes(): array {
	$themes = function_exists( 'svl_pro_themes' ) ? (array) svl_pro_themes() : array();
	$out    = array();
	foreach ( $themes as $key => $info ) {
		$info                 = (array) $info;
		$out[ (string) $key ] = array(
			'name'    => isset( $info['name'] ) ? (string) $info['name'] : (string) $key,
			'preview' => isset( $info['preview'] ) ? (string) $info['preview'] : '',
		);
	}
	if ( ! $out ) {
		$out['cream'] = array(
			'name'    => 'Кремовая',
			'preview' => '#fbf5e6',
		);
	}
	return $out;
}

/**
 * The settings screen.
 */
function svl_settings_page_html(): void {
	svl_admin_require_cap();
	$theme  = (string) svl_opt( 'svl_theme' );
	$theme  = '' !== $theme ? $theme : 'cream';
	$banner = (string) svl_opt( 'svl_default_banner' );

	svl_admin_open( 'svl-settings' );
	?>
	<form method="post" class="svl-settings-form">
		<?php wp_nonce_field( 'svl_settings', 'svl_settings_nonce' ); ?>

		<?php svl_admin_section_open( 'svl-access', 'Код и доступ', 'Код замка, в котором код не указан, и сколько читатель не вводит его повторно.' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="svl_default_code">Код по умолчанию</label></th>
				<td>
					<input type="text" id="svl_default_code" name="svl_default_code" value="<?php echo esc_attr( (string) svl_opt( 'svl_default_code' ) ); ?>" maxlength="64" class="regular-text code" autocomplete="off" spellcheck="false" aria-describedby="svl-default-code-help">
					<p class="description" id="svl-default-code-help">Работает в замках без своего кода. Регистр букв не важен.</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="svl_cookie_days">Доступ после ввода кода</label></th>
				<td>
					<input type="number" id="svl_cookie_days" name="svl_cookie_days" value="<?php echo esc_attr( (string) svl_opt( 'svl_cookie_days' ) ); ?>" min="1" max="365" class="small-text" aria-describedby="svl-cookie-days-help"> дней
					<p class="description" id="svl-cookie-days-help">Столько дней читатель видит закрытые материалы с этим кодом без повторного ввода. Обычно 7.</p>
				</td>
			</tr>
		</table>
		<?php svl_admin_section_close(); ?>

		<?php svl_admin_section_open( 'svl-subscription', 'Подписка', 'Куда ведёт кнопка «Оформить подписку» в замке.' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="svl_boosty_url">Страница подписки</label></th>
				<td>
					<input type="url" id="svl_boosty_url" name="svl_boosty_url" value="<?php echo esc_attr( (string) svl_opt( 'svl_boosty_url' ) ); ?>" class="regular-text code" placeholder="https://boosty.to/…" aria-describedby="svl-boosty-help">
					<p class="description" id="svl-boosty-help">Boosty или другая платформа. Откроется в новой вкладке.</p>
				</td>
			</tr>
		</table>
		<?php svl_admin_section_close(); ?>

		<?php svl_admin_section_open( 'svl-look', 'Оформление замка', 'Тема для замков без своей темы. В статье её можно выбрать отдельно.' ); ?>
		<fieldset class="svl-choices">
			<legend class="screen-reader-text">Тема замка</legend>
			<?php foreach ( svl_settings_themes() as $key => $info ) : ?>
				<label class="svl-choice">
					<input type="radio" name="svl_theme" value="<?php echo esc_attr( $key ); ?>" <?php checked( $theme, $key ); ?>>
					<?php if ( '' !== $info['preview'] ) : ?>
						<span class="svl-swatch" style="background:<?php echo esc_attr( $info['preview'] ); ?>" aria-hidden="true"></span>
					<?php endif; ?>
					<span><?php echo esc_html( $info['name'] ); ?></span>
				</label>
			<?php endforeach; ?>
		</fieldset>
		<?php svl_admin_section_close(); ?>

		<details class="svl-more">
			<summary>Дополнительно</summary>
			<div class="svl-more__body">
				<h3 class="svl-subtitle">Страна читателя</h3>
				<label class="svl-check">
					<input type="checkbox" name="svl_geo_external" value="1" <?php checked( (int) svl_opt( 'svl_geo_external' ), 1 ); ?> aria-describedby="svl-geo-help">
					Определять страну через ip-api.com
				</label>
				<p class="description" id="svl-geo-help">
					Включайте, только если перед сайтом нет Cloudflare или другого CDN со страной в заголовках: тогда страна берётся из заголовков без внешних запросов.
					Сервис бесплатный (до 45 запросов в минуту). IP-адрес не сохраняется — только двухбуквенный код страны для статистики.
				</p>

				<h3 class="svl-subtitle">Поля прежнего вида замка</h3>
				<p class="description">Текущий замок их не показывает. Значения сохраняются, чтобы ничего не потерять, если они снова понадобятся.</p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="svl_telegram_url">Ссылка на Telegram</label></th>
						<td><input type="url" id="svl_telegram_url" name="svl_telegram_url" value="<?php echo esc_attr( (string) svl_opt( 'svl_telegram_url' ) ); ?>" class="regular-text code" placeholder="https://t.me/…"></td>
					</tr>
					<tr>
						<th scope="row"><label for="svl_default_message">Текст под баннером</label></th>
						<td><textarea id="svl_default_message" name="svl_default_message" rows="4" class="large-text"><?php echo esc_textarea( (string) svl_opt( 'svl_default_message' ) ); ?></textarea></td>
					</tr>
					<tr>
						<th scope="row"><label for="svl_default_banner">Баннер</label></th>
						<td>
							<div class="svl-media">
								<input type="url" id="svl_default_banner" name="svl_default_banner" value="<?php echo esc_attr( $banner ); ?>" class="regular-text code" placeholder="https://…" data-svl-media-input>
								<button type="button" class="button" data-svl-media-pick="svl_default_banner">Выбрать в медиатеке</button>
								<button type="button" class="button" data-svl-media-clear="svl_default_banner">Убрать</button>
							</div>
							<div class="svl-media__preview" data-svl-media-preview="svl_default_banner">
								<?php if ( '' !== $banner ) : ?>
									<img src="<?php echo esc_url( $banner ); ?>" alt="">
								<?php endif; ?>
							</div>
						</td>
					</tr>
					<tr>
						<th scope="row">Гирлянда</th>
						<td>
							<label class="svl-check">
								<input type="checkbox" name="svl_garland_enabled" value="1" <?php checked( (int) svl_opt( 'svl_garland_enabled' ), 1 ); ?>>
								Показывать гирлянду под замком
							</label>
							<p class="description">Сейчас гирлянду убирает только атрибут <code>garland="0"</code> в замке статьи.</p>
						</td>
					</tr>
				</table>

				<h3 class="svl-subtitle">Замок в тексте статьи</h3>
				<p class="description">Обычно замок ставят кнопкой «VIP» в редакторе. Вручную он выглядит так; все атрибуты необязательны:</p>
				<pre class="svl-code-sample"><code>[vip_locker code="КОД" teaser="Открытый текст перед замком" theme="dark"]
Закрытая часть статьи
[/vip_locker]</code></pre>
			</div>
		</details>

		<p class="svl-form-actions">
			<button type="submit" name="svl_settings_save" value="1" class="button svl-button-primary">Сохранить настройки</button>
		</p>
	</form>
	<?php
	svl_admin_close();
}
