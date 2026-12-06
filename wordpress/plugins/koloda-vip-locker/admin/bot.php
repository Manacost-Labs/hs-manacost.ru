<?php
/**
 * VIP → Telegram-бот (slug svl-bot): API secret, link lifetime and the bot's numbers.
 *
 * The REST bridge itself stays in svl-bot.php. The secret is never printed into the page:
 * the field starts empty, an empty submit keeps the stored value, and a new secret is
 * generated in the browser so only the administrator who creates it ever sees it.
 *
 * @package KolodaVipLocker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_init', 'svl_bot_register_settings' );

/**
 * Options saved by the bot form through options.php (group svl_bot_opts, as before).
 */
function svl_bot_register_settings(): void {
	register_setting( 'svl_bot_opts', SVL_BOT_OPT_SECRET, array( 'sanitize_callback' => 'svl_bot_sanitize_secret' ) );
	register_setting( 'svl_bot_opts', SVL_BOT_OPT_TTL );
}

/**
 * Keeps the stored secret when the masked field is submitted empty.
 *
 * Switching the bot off deletes the option instead (svl_bot_handle_post), so an empty
 * field can never clear the secret by accident.
 *
 * @param mixed $value Submitted value.
 * @return string
 */
function svl_bot_sanitize_secret( $value ): string {
	$value = trim( is_scalar( $value ) ? (string) $value : '' );
	if ( '' === $value ) {
		return (string) get_option( SVL_BOT_OPT_SECRET, '' );
	}
	return $value;
}

/**
 * Handles «Отключить бота» before output, then redirects (Post/Redirect/Get).
 */
function svl_bot_handle_post(): void {
	if ( ! svl_admin_is_post() ) {
		return;
	}
	svl_admin_require_cap();
	if ( isset( $_POST['svl_bot_disable'] ) ) {
		check_admin_referer( 'svl_bot_disable', 'svl_bot_disable_nonce' );
		delete_option( SVL_BOT_OPT_SECRET );
		svl_admin_flash( 'success', 'Бот отключён: секрет удалён. Запросы бота теперь получают ответ 503.' );
		svl_admin_redirect( 'svl-bot' );
	}
}

/**
 * Counts of links the bot issued.
 *
 * @return array{total: int, active: int, used: int, expired: int}
 */
function svl_bot_link_counts(): array {
	$now    = time();
	$counts = array(
		'active'  => 0,
		'used'    => 0,
		'expired' => 0,
	);
	foreach ( svl_magic_get_all() as $link ) {
		$link = (array) $link;
		if ( empty( $link['note'] ) || 0 !== strpos( (string) $link['note'], 'tg-bot:' ) ) {
			continue;
		}
		++$counts[ svl_links_status( $link, $now ) ];
	}
	return array(
		'total'   => $counts['active'] + $counts['used'] + $counts['expired'],
		'active'  => $counts['active'],
		'used'    => $counts['used'],
		'expired' => $counts['expired'],
	);
}

/**
 * The Telegram bot screen.
 */
function svl_bot_admin_page(): void {
	svl_admin_require_cap();
	$has_secret = '' !== trim( (string) get_option( SVL_BOT_OPT_SECRET, '' ) );
	$ttl        = intval( get_option( SVL_BOT_OPT_TTL, SVL_BOT_DEFAULT_TTL ) );
	$counts     = svl_bot_link_counts();

	svl_admin_open( 'svl-bot' );
	settings_errors();

	ob_start();
	?>
	<a class="button" href="<?php echo esc_url( admin_url( 'admin.php?page=svl-magic' ) ); ?>">Все ссылки</a>
	<?php
	$action = (string) ob_get_clean();
	svl_admin_section_open( 'svl-bot-state', 'Состояние', '', $action );
	if ( $has_secret ) {
		echo '<p class="svl-state"><span class="svl-status is-active">Бот подключён</span> Секрет задан, сайт принимает запросы бота с этим секретом.</p>';
	} else {
		echo '<p class="svl-state"><span class="svl-status is-off">Бот отключён</span> Секрет не задан, поэтому API отвечает боту ошибкой 503. Задайте секрет ниже.</p>';
	}
	svl_admin_kpis(
		array(
			array(
				'label' => 'Выдано ботом',
				'value' => number_format_i18n( $counts['total'] ),
				'note'  => 'ссылок за всё время',
			),
			array(
				'label' => 'Активных',
				'value' => number_format_i18n( $counts['active'] ),
			),
			array(
				'label' => 'Использовано',
				'value' => number_format_i18n( $counts['used'] ),
			),
			array(
				'label' => 'Истекло',
				'value' => number_format_i18n( $counts['expired'] ),
				'note'  => 'не открыты вовремя',
			),
		)
	);
	svl_admin_section_close();

	svl_admin_section_open( 'svl-bot-settings', 'Настройки бота', 'Эти значения должны совпадать с настройками самого бота.' );
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>">
		<?php settings_fields( 'svl_bot_opts' ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="svl_bot_secret">Секрет API</label></th>
				<td>
					<div class="svl-secret">
						<input type="password" id="svl_bot_secret" name="<?php echo esc_attr( SVL_BOT_OPT_SECRET ); ?>" value="" class="regular-text code" autocomplete="new-password" spellcheck="false" aria-describedby="svl-bot-secret-help" placeholder="<?php echo esc_attr( $has_secret ? 'Секрет задан — оставьте пустым' : 'Секрет не задан' ); ?>">
						<button type="button" class="button" data-svl-secret-toggle="svl_bot_secret" aria-pressed="false">Показать</button>
						<button type="button" class="button" data-svl-secret-generate="svl_bot_secret">Создать новый</button>
						<button type="button" class="button" data-svl-copy-target="svl_bot_secret" data-svl-copy-empty="Поле пустое: сохранённый секрет не показывается. Создайте новый, чтобы скопировать его в бота.">Копировать</button>
					</div>
					<p class="description" id="svl-bot-secret-help">
						Сохранённый секрет не показывается; пустое поле оставляет его как есть. Бот отправляет его в заголовке <code>Authorization: Bearer …</code>.<br>
						Новый секрет начинает действовать после сохранения, старый сразу перестаёт работать — вставьте новый и в настройки бота.
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="svl_bot_token_ttl">Срок жизни ссылки</label></th>
				<td>
					<input type="number" id="svl_bot_token_ttl" name="<?php echo esc_attr( SVL_BOT_OPT_TTL ); ?>" value="<?php echo esc_attr( (string) $ttl ); ?>" min="60" max="86400" class="small-text" aria-describedby="svl-bot-ttl-help"> секунд
					<p class="description" id="svl-bot-ttl-help">
						Сейчас: <?php echo esc_html( svl_bot_duration( $ttl ) ); ?>. Можно от 60 секунд до 86 400 (сутки); по умолчанию 900 — 15 минут.
					</p>
				</td>
			</tr>
		</table>
		<p class="svl-form-actions">
			<button type="submit" class="button svl-button-primary">Сохранить настройки бота</button>
		</p>
	</form>
	<?php
	svl_admin_section_close();

	svl_bot_api_section();

	if ( $has_secret ) :
		?>
		<details class="svl-more">
			<summary>Дополнительно</summary>
			<div class="svl-more__body">
				<h3 class="svl-subtitle">Отключить бота</h3>
				<p>Удаляет секрет: бот сразу перестанет выдавать ссылки, уже выданные продолжат работать до конца срока. Чтобы включить бота снова, задайте новый секрет.</p>
				<form method="post" data-svl-confirm="Отключить бота? Секрет будет удалён, бот перестанет выдавать ссылки.">
					<?php wp_nonce_field( 'svl_bot_disable', 'svl_bot_disable_nonce' ); ?>
					<button type="submit" name="svl_bot_disable" value="1" class="button svl-button-danger">Отключить бота</button>
				</form>
			</div>
		</details>
		<?php
	endif;
	svl_admin_close();
}

/**
 * Addresses the bot calls (public URLs, no secrets).
 */
function svl_bot_api_section(): void {
	$rows = array(
		array(
			'what'   => 'Список статей с замками',
			'method' => 'GET',
			'url'    => rest_url( 'vip/v1/lockers' ),
			'note'   => 'С секретом.',
		),
		array(
			'what'   => 'Выдать ссылку',
			'method' => 'POST',
			'url'    => rest_url( 'vip/v1/issue' ),
			'note'   => 'С секретом. Поля: code, post_id, telegram_user_id, ttl (необязательно).',
		),
		array(
			'what'   => 'Открыть ссылку',
			'method' => 'GET',
			'url'    => rest_url( 'vip/v1/redeem/{token}/{post_id}' ),
			'note'   => 'Для читателя, без секрета. Этот адрес бот получает в ответе на «Выдать ссылку».',
		),
		array(
			'what'   => 'Ссылка на сайте',
			'method' => 'GET',
			'url'    => home_url( '/?vip_token={token}' ),
			'note'   => 'Тот же доступ через страницу сайта, так выглядят ссылки из раздела «Ссылки доступа».',
		),
	);
	svl_admin_section_open( 'svl-bot-api', 'Адреса API', 'Для разработчика бота.' );
	?>
	<table class="svl-table">
		<thead>
			<tr>
				<th scope="col">Назначение</th>
				<th scope="col">Метод</th>
				<th scope="col">Адрес</th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $rows as $row ) : ?>
				<tr>
					<td data-colname="Назначение" class="is-primary">
						<?php echo esc_html( $row['what'] ); ?>
						<span class="svl-muted svl-block"><?php echo esc_html( $row['note'] ); ?></span>
					</td>
					<td data-colname="Метод"><code><?php echo esc_html( $row['method'] ); ?></code></td>
					<td data-colname="Адрес" class="svl-url"><code><?php echo esc_html( $row['url'] ); ?></code></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
	svl_admin_section_close();
}

/**
 * «15 минут», «1 час 30 минут», «45 секунд».
 *
 * @param int $seconds Duration.
 */
function svl_bot_duration( $seconds ): string {
	$seconds = max( 0, (int) $seconds );
	$hours   = intdiv( $seconds, HOUR_IN_SECONDS );
	$minutes = intdiv( $seconds % HOUR_IN_SECONDS, MINUTE_IN_SECONDS );
	$rest    = $seconds % MINUTE_IN_SECONDS;
	$parts   = array();
	if ( $hours > 0 ) {
		$parts[] = $hours . ' ' . svl_admin_plural( $hours, array( 'час', 'часа', 'часов' ) );
	}
	if ( $minutes > 0 ) {
		$parts[] = $minutes . ' ' . svl_admin_plural( $minutes, array( 'минута', 'минуты', 'минут' ) );
	}
	if ( $rest > 0 || ! $parts ) {
		$parts[] = $rest . ' ' . svl_admin_plural( $rest, array( 'секунда', 'секунды', 'секунд' ) );
	}
	return implode( ' ', $parts );
}
