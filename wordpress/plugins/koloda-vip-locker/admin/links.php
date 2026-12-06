<?php
/**
 * VIP → Ссылки доступа (slug svl-magic): one-time links that open locked content without a code.
 *
 * Storage and redemption stay in svl-magic.php; this file only lists, creates and removes links.
 *
 * @package KolodaVipLocker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Links per page. */
const SVL_LINKS_PER_PAGE = 50;

/**
 * Handles create / remove / clean-up before output, then redirects (Post/Redirect/Get).
 * Nonce actions, field names and token generation are unchanged.
 */
function svl_magic_handle_post(): void {
	if ( ! svl_admin_is_post() ) {
		return;
	}
	svl_admin_require_cap();

	if ( isset( $_POST['svl_magic_create'] ) ) {
		check_admin_referer( 'svl_magic', 'svl_magic_nonce' );
		$code   = sanitize_text_field( wp_unslash( $_POST['code'] ?? '' ) );
		$exp    = max( 0, intval( $_POST['expires_days'] ?? 30 ) );
		$note   = sanitize_text_field( wp_unslash( $_POST['note'] ?? '' ) );
		$count  = max( 1, min( 100, intval( $_POST['count'] ?? 1 ) ) );
		$tokens = array();
		for ( $i = 0; $i < $count; $i++ ) {
			$token = svl_magic_create_token( $code, $exp, $note );
			if ( $token ) {
				$tokens[] = $token;
			}
		}
		if ( ! $tokens ) {
			svl_admin_flash(
				'error',
				'Ссылки не созданы: укажите код доступа.',
				array(
					'form' => array(
						'code'         => $code,
						'expires_days' => $exp,
						'count'        => $count,
						'note'         => $note,
					),
				)
			);
			svl_admin_redirect( 'svl-magic' );
		}
		svl_admin_flash(
			'success',
			sprintf( 'Создано %1$s %2$s для кода %3$s.', number_format_i18n( count( $tokens ) ), svl_admin_plural( count( $tokens ), array( 'ссылка', 'ссылки', 'ссылок' ) ), $code ),
			array( 'new_links' => $tokens )
		);
		svl_admin_redirect( 'svl-magic' );
	}

	if ( isset( $_POST['svl_magic_revoke'] ) ) {
		check_admin_referer( 'svl_magic_revoke', 'svl_magic_revoke_nonce' );
		$token = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) );
		$all   = svl_magic_get_all();
		if ( isset( $all[ $token ] ) ) {
			unset( $all[ $token ] );
			svl_magic_save_all( $all );
		}
		svl_admin_flash( 'success', 'Ссылка удалена.' );
		svl_admin_redirect( 'svl-magic', svl_links_view_args() );
	}

	if ( isset( $_POST['svl_magic_purge_used'] ) ) {
		check_admin_referer( 'svl_magic_purge', 'svl_magic_purge_nonce' );
		$all = array_filter(
			svl_magic_get_all(),
			static function ( $link ) {
				return empty( $link['used_at'] );
			}
		);
		svl_magic_save_all( $all );
		svl_admin_flash( 'success', 'Использованные ссылки удалены.' );
		svl_admin_redirect( 'svl-magic' );
	}
}

/**
 * Status of a link: active, used or expired.
 *
 * @param array<string, mixed> $link Stored link.
 * @param int                  $now  Current time.
 */
function svl_links_status( $link, $now ): string {
	if ( ! empty( $link['used_at'] ) ) {
		return 'used';
	}
	if ( ! empty( $link['expires'] ) && (int) $link['expires'] < $now ) {
		return 'expired';
	}
	return 'active';
}

/**
 * Status filters: key => label.
 *
 * @return array<string, string>
 */
function svl_links_views(): array {
	return array(
		'all'     => 'Все',
		'active'  => 'Активные',
		'used'    => 'Использованные',
		'expired' => 'Истёкшие',
	);
}

/**
 * Current status filter from the URL.
 */
function svl_links_current_view(): string {
	$view = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : 'all'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
	return array_key_exists( $view, svl_links_views() ) ? $view : 'all';
}

/**
 * URL state to keep after a write on the list (filter and page).
 *
 * @return array<string, string|int>
 */
function svl_links_view_args(): array {
	$args = array();
	$view = svl_links_current_view();
	if ( 'all' !== $view ) {
		$args['status'] = $view;
	}
	$paged = svl_admin_paged();
	if ( $paged > 1 ) {
		$args['paged'] = $paged;
	}
	return $args;
}

/**
 * Codes an editor is likely to need (known from articles, statistics and the default code).
 *
 * @return array<int, string>
 */
function svl_links_known_codes(): array {
	$codes = array();
	foreach ( array( 'svl_code_posts', 'svl_locker_stats' ) as $option ) {
		$value = get_option( $option, array() );
		if ( is_array( $value ) ) {
			$codes = array_merge( $codes, array_map( 'strval', array_keys( $value ) ) );
		}
	}
	$default = function_exists( 'svl_opt' ) ? (string) svl_opt( 'svl_default_code' ) : '';
	if ( '' !== $default ) {
		$codes[] = $default;
	}
	$codes = array_values(
		array_unique(
			array_filter(
				$codes,
				static function ( $code ) {
					return '' !== $code;
				}
			)
		)
	);
	sort( $codes, SORT_NATURAL | SORT_FLAG_CASE );
	return $codes;
}

/**
 * Who made the link: the Telegram bot or an editor (with the editor's note).
 *
 * @param array<string, mixed> $link Stored link.
 * @return array{source: string, detail: string}
 */
function svl_links_source( $link ): array {
	$note = isset( $link['note'] ) ? (string) $link['note'] : '';
	if ( 0 === strpos( $note, 'tg-bot:' ) ) {
		$user = substr( $note, 7 );
		return array(
			'source' => 'Telegram-бот',
			'detail' => '' !== $user ? 'пользователь ' . $user : '',
		);
	}
	return array(
		'source' => 'Вручную',
		'detail' => $note,
	);
}

/**
 * The links screen.
 */
function svl_magic_admin_page(): void {
	svl_admin_require_cap();
	$now   = time();
	$links = svl_magic_get_all();
	uasort(
		$links,
		static function ( $a, $b ) {
			return ( isset( $b['created'] ) ? (int) $b['created'] : 0 ) - ( isset( $a['created'] ) ? (int) $a['created'] : 0 );
		}
	);
	$counts = array_fill_keys( array_keys( svl_links_views() ), 0 );
	foreach ( $links as $link ) {
		++$counts['all'];
		++$counts[ svl_links_status( (array) $link, $now ) ];
	}

	svl_admin_open( 'svl-magic' );
	svl_links_create_section();
	svl_links_new_section();
	svl_links_list_section( $links, $counts, $now );
	svl_admin_close();
}

/**
 * Form that creates one or more links for a code.
 */
function svl_links_create_section(): void {
	$form  = svl_admin_flash_extra( 'form' );
	$form  = is_array( $form ) ? $form : array();
	$val   = static function ( $key, $fallback ) use ( $form ) {
		return isset( $form[ $key ] ) ? (string) $form[ $key ] : $fallback;
	};
	$codes = svl_links_known_codes();
	svl_admin_section_open( 'svl-create', 'Создать ссылки', 'Ссылка открывает все замки с этим кодом. После первого открытия она перестаёт работать.' );
	?>
	<form method="post" class="svl-create-form">
		<?php wp_nonce_field( 'svl_magic', 'svl_magic_nonce' ); ?>
		<div class="svl-fields">
			<p class="svl-field">
				<label for="svl-link-code">Код доступа</label>
				<input type="text" id="svl-link-code" name="code" required maxlength="64" autocomplete="off" spellcheck="false" list="svl-link-codes" value="<?php echo esc_attr( $val( 'code', '' ) ); ?>" aria-describedby="svl-link-code-help">
				<span class="description" id="svl-link-code-help">Тот же код, что стоит в замке статьи.</span>
			</p>
			<p class="svl-field">
				<label for="svl-link-days">Срок действия, дней</label>
				<input type="number" id="svl-link-days" name="expires_days" min="0" max="365" value="<?php echo esc_attr( $val( 'expires_days', '30' ) ); ?>" aria-describedby="svl-link-days-help">
				<span class="description" id="svl-link-days-help">0 — без срока, пока ссылку не откроют.</span>
			</p>
			<p class="svl-field">
				<label for="svl-link-count">Сколько ссылок</label>
				<input type="number" id="svl-link-count" name="count" min="1" max="100" value="<?php echo esc_attr( $val( 'count', '1' ) ); ?>" aria-describedby="svl-link-count-help">
				<span class="description" id="svl-link-count-help">От 1 до 100, каждая на одного читателя.</span>
			</p>
			<p class="svl-field">
				<label for="svl-link-note">Заметка</label>
				<input type="text" id="svl-link-note" name="note" maxlength="200" value="<?php echo esc_attr( $val( 'note', '' ) ); ?>" aria-describedby="svl-link-note-help">
				<span class="description" id="svl-link-note-help">Для себя: кому или для чего ссылки.</span>
			</p>
		</div>
		<?php if ( $codes ) : ?>
			<datalist id="svl-link-codes">
				<?php foreach ( $codes as $code ) : ?>
					<option value="<?php echo esc_attr( $code ); ?>"></option>
				<?php endforeach; ?>
			</datalist>
		<?php endif; ?>
		<p class="svl-form-actions">
			<button type="submit" name="svl_magic_create" value="1" class="button svl-button-primary">Создать ссылки</button>
		</p>
	</form>
	<?php
	svl_admin_section_close();
}

/**
 * Links created by the previous request, ready to copy at once.
 */
function svl_links_new_section(): void {
	$tokens = svl_admin_flash_extra( 'new_links' );
	if ( ! is_array( $tokens ) || ! $tokens ) {
		return;
	}
	$urls = array();
	foreach ( $tokens as $token ) {
		if ( is_string( $token ) && preg_match( '/^[a-f0-9]{32}$/', $token ) ) {
			$urls[] = home_url( '/?vip_token=' . $token );
		}
	}
	if ( ! $urls ) {
		return;
	}
	ob_start();
	?>
	<button type="button" class="button svl-button-primary" data-svl-copy-target="svl-new-links">Скопировать все</button>
	<?php
	$action = (string) ob_get_clean();
	svl_admin_section_open( 'svl-new', 'Новые ссылки', 'Скопируйте их сейчас: каждая строка — одна ссылка для одного читателя.', $action );
	?>
	<label class="screen-reader-text" for="svl-new-links">Новые ссылки</label>
	<textarea id="svl-new-links" class="svl-new-links large-text code" rows="<?php echo esc_attr( (string) min( 10, max( 2, count( $urls ) ) ) ); ?>" readonly><?php echo esc_textarea( implode( "\n", $urls ) ); ?></textarea>
	<?php
	svl_admin_section_close();
}

/**
 * All links with a status filter, server-side pages and per-row actions.
 *
 * @param array<string, array<string, mixed>> $links  Links, newest first.
 * @param array<string, int>                  $counts Count per status.
 * @param int                                 $now    Current time.
 */
function svl_links_list_section( $links, $counts, $now ): void {
	$view     = svl_links_current_view();
	$filtered = 'all' === $view ? $links : array_filter(
		$links,
		static function ( $link ) use ( $view, $now ) {
			return svl_links_status( (array) $link, $now ) === $view;
		}
	);
	$total    = count( $filtered );
	$pages    = max( 1, (int) ceil( $total / SVL_LINKS_PER_PAGE ) );
	$paged    = min( svl_admin_paged(), $pages );
	$shown    = array_slice( $filtered, ( $paged - 1 ) * SVL_LINKS_PER_PAGE, SVL_LINKS_PER_PAGE, true );
	$base_url = admin_url( 'admin.php?page=svl-magic' );

	svl_admin_section_open( 'svl-links', 'Все ссылки', 'Новые сверху. Ссылки Telegram-бота живут несколько минут и появляются здесь сами.' );
	?>
	<ul class="svl-views">
		<?php foreach ( svl_links_views() as $key => $label ) : ?>
			<li>
				<a href="<?php echo esc_url( 'all' === $key ? $base_url : add_query_arg( 'status', $key, $base_url ) ); ?>"<?php echo $key === $view ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?> <span class="svl-views__count">(<?php echo esc_html( number_format_i18n( $counts[ $key ] ) ); ?>)</span></a>
			</li>
		<?php endforeach; ?>
	</ul>
	<?php if ( 0 === $total ) : ?>
		<div class="svl-empty">
			<?php if ( 'all' === $view ) : ?>
				<p><strong>Ссылок пока нет.</strong></p>
				<p>Создайте первую в форме выше или подключите Telegram-бота — его ссылки тоже появятся здесь.</p>
			<?php else : ?>
				<p>В этом списке пока ничего нет.</p>
			<?php endif; ?>
		</div>
		<?php
		svl_admin_section_close();
		return;
	endif;
	?>
	<table class="svl-table svl-links-table">
		<thead>
			<tr>
				<th scope="col">Ссылка</th>
				<th scope="col">Код</th>
				<th scope="col">Статус</th>
				<th scope="col">Создана</th>
				<th scope="col">Источник</th>
				<th scope="col"><span class="screen-reader-text">Действия</span></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $shown as $token => $link ) : ?>
				<?php
				$link   = (array) $link;
				$token  = (string) $token;
				$status = svl_links_status( $link, $now );
				$source = svl_links_source( $link );
				$url    = home_url( '/?vip_token=' . $token );
				$field  = 'svl-link-' . substr( $token, 0, 12 );
				?>
				<tr>
					<td data-colname="Ссылка" class="is-primary">
						<?php if ( 'active' === $status ) : ?>
							<span class="svl-copy">
								<label class="screen-reader-text" for="<?php echo esc_attr( $field ); ?>">Ссылка для кода <?php echo esc_html( (string) ( $link['code'] ?? '' ) ); ?></label>
								<input type="text" id="<?php echo esc_attr( $field ); ?>" class="code" value="<?php echo esc_attr( $url ); ?>" readonly>
								<button type="button" class="button" data-svl-copy-target="<?php echo esc_attr( $field ); ?>">Копировать</button>
							</span>
						<?php else : ?>
							<span class="svl-muted svl-token">…<?php echo esc_html( substr( $token, -8 ) ); ?></span>
						<?php endif; ?>
					</td>
					<td data-colname="Код"><code><?php echo esc_html( (string) ( $link['code'] ?? '' ) ); ?></code></td>
					<td data-colname="Статус"><?php svl_links_status_cell( $status, $link ); ?></td>
					<td data-colname="Создана"><?php echo esc_html( svl_admin_date( (int) ( $link['created'] ?? 0 ) ) ); ?></td>
					<td data-colname="Источник">
						<?php echo esc_html( $source['source'] ); ?>
						<?php if ( '' !== $source['detail'] ) : ?>
							<span class="svl-muted svl-block"><?php echo esc_html( $source['detail'] ); ?></span>
						<?php endif; ?>
					</td>
					<td data-colname="Действия" class="svl-row-action">
						<form method="post" data-svl-confirm="Удалить эту ссылку? Читатель больше не сможет ею воспользоваться.">
							<?php wp_nonce_field( 'svl_magic_revoke', 'svl_magic_revoke_nonce' ); ?>
							<input type="hidden" name="token" value="<?php echo esc_attr( $token ); ?>">
							<button type="submit" name="svl_magic_revoke" value="1" class="button-link button-link-delete">Удалить<span class="screen-reader-text"> ссылку …<?php echo esc_html( substr( $token, -8 ) ); ?></span></button>
						</form>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
	svl_admin_pagination( $paged, $pages, $total, array( 'ссылка', 'ссылки', 'ссылок' ) );
	if ( $counts['used'] > 0 ) :
		?>
		<form method="post" class="svl-list-footer" data-svl-confirm="Удалить все использованные ссылки? Они уже не работают, пропадёт только история.">
			<?php wp_nonce_field( 'svl_magic_purge', 'svl_magic_purge_nonce' ); ?>
			<button type="submit" name="svl_magic_purge_used" value="1" class="button">Удалить использованные (<?php echo esc_html( number_format_i18n( $counts['used'] ) ); ?>)</button>
			<span class="description">Они уже не работают; удаление только чистит список.</span>
		</form>
		<?php
	endif;
	svl_admin_section_close();
}

/**
 * Status text of one link (colour is a hint, the words carry the meaning).
 *
 * @param string               $status active|used|expired.
 * @param array<string, mixed> $link   Stored link.
 */
function svl_links_status_cell( $status, $link ): void {
	if ( 'used' === $status ) {
		echo '<span class="svl-status is-used">Использована</span>';
		echo '<span class="svl-muted svl-block">' . esc_html( svl_admin_date( (int) $link['used_at'] ) ) . '</span>';
		return;
	}
	if ( 'expired' === $status ) {
		echo '<span class="svl-status is-expired">Истекла</span>';
		echo '<span class="svl-muted svl-block">' . esc_html( svl_admin_date( (int) $link['expires'] ) ) . '</span>';
		return;
	}
	echo '<span class="svl-status is-active">Активна</span>';
	echo '<span class="svl-muted svl-block">' . esc_html( empty( $link['expires'] ) ? 'без срока' : 'до ' . svl_admin_date( (int) $link['expires'] ) ) . '</span>';
}
