<?php
/**
 * «Пользователи → HearthPulse»: list and detail of HearthPulse accounts, plus granting and revoking full access.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Screen controller and rendering. The only change it makes is manual full access (access.php);
 * roles, blocks and account data stay in the HearthPulse admin.
 */
final class HS_HearthPulse_Users_Admin {

	public const PAGE = 'hs-hearthpulse-users';

	/** Administrators only: the screen shows email addresses and login methods. */
	public const ACCESS = 'manage_options';

	/** Asset version. */
	private const ASSETS = '1.1.0';

	/** Nonce action of the access forms. */
	public const NONCE = 'hs_hp_users_access';

	/** Bulk actions of the list (GET): each opens a confirmation screen, nothing changes before its POST. */
	public const BULK = array(
		'hp-grant'  => 'Выдать доступ…',
		'hp-revoke' => 'Отозвать доступ, выданный вручную',
	);

	/** Result arguments of the redirect after a change, dropped from later links. */
	private const RESULT_ARGS = array( 'hp_done', 'hp_changed', 'hp_kept', 'hp_missing', 'hp_error' );

	/** Public profile on HearthPulse. */
	private const PROFILE_BASE = 'https://hearthpulse.net/id/';

	/** Hook registration. */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_filter( 'removable_query_args', array( self::class, 'removable_args' ) );
	}

	/**
	 * Result arguments leave the address bar and the list links once shown.
	 *
	 * @param array<int, string> $args Core list.
	 * @return array<int, string>
	 */
	public static function removable_args( $args ): array {
		return array_merge( (array) $args, self::RESULT_ARGS );
	}

	/**
	 * URL of the screen.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'users.php' ) );
	}

	/** Submenu under «Пользователи». */
	public static function menu(): void {
		$hook = add_users_page( 'Пользователи HearthPulse', 'HearthPulse', self::ACCESS, self::PAGE, array( self::class, 'render' ) );
		if ( false !== $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/** Before output: capability, a posted access change, and the screen stylesheet. */
	public static function load(): void {
		if ( ! current_user_can( self::ACCESS ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] && isset( $_POST['hp_access'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- checked in handle_post().
			self::handle_post();
		}
		wp_enqueue_style( 'hs-hearthpulse-users', plugins_url( 'admin.css', __FILE__ ), array(), self::ASSETS );
	}

	/**
	 * Grant or revoke, then redirect back with the result (POST, redirect, GET).
	 */
	public static function handle_post(): void {
		if ( ! current_user_can( self::ACCESS ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		check_admin_referer( self::NONCE );
		$path = HS_HearthPulse_Users_Store::configured_path();
		if ( '' === $path ) {
			wp_die( 'Выдавать доступ можно только в админке основного сайта hs-manacost.ru.', 403 );
		}
		$action = isset( $_POST['hp_access'] ) ? sanitize_key( wp_unslash( $_POST['hp_access'] ) ) : '';
		$ids    = self::ids( isset( $_POST['users'] ) ? wp_unslash( $_POST['users'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each id is checked in ids().
		$back   = 1 === count( $ids ) ? array( 'hp_user' => $ids[0] ) : array();
		if ( ! $ids ) {
			self::redirect( array( 'hp_error' => 'empty' ) );
		}
		$term  = isset( $_POST['hp_term'] ) ? sanitize_key( wp_unslash( $_POST['hp_term'] ) ) : '';
		$until = self::until( isset( $_POST['hp_until'] ) ? sanitize_text_field( wp_unslash( $_POST['hp_until'] ) ) : '' );
		$error = self::refusal( $action, $term, $until );
		if ( '' !== $error ) {
			self::redirect( $back + array( 'hp_error' => $error ) );
		}
		$note    = isset( $_POST['hp_note'] ) ? mb_substr( sanitize_text_field( wp_unslash( $_POST['hp_note'] ) ), 0, 200 ) : '';
		$current = wp_get_current_user();
		// Shown in the HearthPulse admin as is: the public display name and the account number, never the login.
		$actor  = 'WordPress: ' . trim( (string) $current->display_name ) . ' (#' . (int) $current->ID . ')';
		$access = new HS_HearthPulse_Users_Access( $path );
		try {
			$result = 'grant' === $action
				? $access->grant( $ids, $term, $until, $note, $actor, time() )
				: $access->revoke( $ids, $actor, time() );
		} catch ( Exception $error ) { // SQLite3 throws plain Exception (SQLite3Exception on PHP 8.3+), the writer RuntimeException.
			self::redirect( $back + array( 'hp_error' => 'busy' ) );
		}
		self::redirect(
			$back + array(
				'hp_done'    => $action,
				'hp_changed' => $result['changed'],
				'hp_kept'    => $result['kept'],
				'hp_missing' => $result['missing'],
			)
		);
	}

	/**
	 * Why a posted change cannot run, as a result code, or ''.
	 *
	 * @param string $action grant or revoke.
	 * @param string $term   Key of HS_HearthPulse_Users_Access::TERMS (grant only).
	 * @param int    $until  End for the «date» term, 0 when missing or out of range.
	 */
	private static function refusal( string $action, string $term, int $until ): string {
		if ( 'revoke' === $action ) {
			return '';
		}
		if ( 'grant' !== $action || ! isset( HS_HearthPulse_Users_Access::TERMS[ $term ] ) ) {
			return 'term';
		}
		return 'date' === $term && 0 === $until ? 'date' : '';
	}

	/**
	 * Valid HearthPulse ids from a request, at most one list page of them.
	 *
	 * @param mixed $raw Submitted value.
	 * @return list<string>
	 */
	public static function ids( $raw ): array {
		$ids = array();
		foreach ( is_array( $raw ) ? $raw : array() as $value ) {
			$id = is_string( $value ) ? trim( $value ) : '';
			if ( 1 === preg_match( '/^[A-Za-z0-9_-]{1,80}$/', $id ) ) {
				$ids[ $id ] = $id;
			}
		}
		return array_slice( array_values( $ids ), 0, HS_HearthPulse_Users_Access::MAX_USERS );
	}

	/**
	 * End of the chosen day in the site timezone, or 0 unless the day is after today and within ten years.
	 *
	 * @param string $day Y-m-d from the date field.
	 */
	public static function until( string $day ): int {
		if ( 1 !== preg_match( '/^\d{4}-\d{2}-\d{2}$/', $day ) ) {
			return 0;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $day . ' 23:59:59', wp_timezone() );
		if ( false === $date || $date->format( 'Y-m-d' ) !== $day ) {
			return 0;
		}
		$end = $date->getTimestamp();
		return $day > wp_date( 'Y-m-d' ) && $end < time() + 10 * YEAR_IN_SECONDS ? $end : 0;
	}

	/**
	 * Back to the screen with result arguments, and stop.
	 *
	 * @param array<string, string|int> $args Query arguments.
	 */
	private static function redirect( array $args ): never {
		wp_safe_redirect( self::url( $args ) );
		exit;
	}

	/**
	 * Filters from the URL, each checked against its allowed values.
	 *
	 * @return array<string, string|int>
	 */
	public static function filters(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only list filters.
		$get    = static fn( string $key ): string => isset( $_GET[ $key ] ) ? trim( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) ) : '';
		$view   = $get( 'view' );
		$source = $get( 'source' );
		$prov   = $get( 'provider' );
		$order  = $get( 'orderby' );
		$paged  = isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1;
		// phpcs:enable
		return array(
			'search'     => mb_substr( $get( 's' ), 0, 100 ),
			'view'       => in_array( $view, array( 'paid', 'unpaid', 'admins', 'manual', 'expiring' ), true ) ? $view : '',
			'source'     => isset( HS_HearthPulse_Users_Store::SOURCES[ $source ] ) ? $source : '',
			'provider'   => isset( HS_HearthPulse_Users_Store::PROVIDERS[ $prov ] ) ? $prov : '',
			'newsletter' => '1' === $get( 'newsletter' ) ? '1' : '',
			'orderby'    => in_array( $order, array( 'created', 'seen', 'name' ), true ) ? $order : 'created',
			'order'      => 'asc' === $get( 'order' ) ? 'asc' : 'desc',
			'paged'      => max( 1, $paged ),
		);
	}

	/**
	 * Whether anything narrows the list.
	 *
	 * @param array<string, string|int> $filters Filters.
	 */
	public static function has_filters( array $filters ): bool {
		return '' !== $filters['search'] || '' !== $filters['view'] || '' !== $filters['source'] || '' !== $filters['provider'] || '' !== $filters['newsletter'];
	}

	/** Route: ?hp_user=… detail, otherwise the list. */
	public static function render(): void {
		if ( ! current_user_can( self::ACCESS ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display routing only.
		$user = isset( $_GET['hp_user'] ) ? sanitize_text_field( wp_unslash( $_GET['hp_user'] ) ) : '';
		echo '<div class="wrap hs-hp-users">';
		$path = HS_HearthPulse_Users_Store::configured_path();
		if ( '' === $path ) {
			echo '<h1>Пользователи HearthPulse</h1>';
			echo '<div class="notice notice-info inline"><p>Список доступен только в админке основного сайта hs-manacost.ru. Здесь реальные аккаунты не показываются.</p></div>';
			echo '</div>';
			return;
		}
		$store = new HS_HearthPulse_Users_Store( $path );
		$bulk  = self::bulk();
		self::result_notice();
		try {
			if ( '' !== $bulk['action'] ) {
				self::render_confirm( $store, $bulk['action'], $bulk['ids'] );
			} elseif ( '' !== $user ) {
				self::render_user( $store, $user );
			} else {
				self::render_list( $store );
			}
		} catch ( RuntimeException $error ) {
			self::failure( $error->getMessage() );
		} catch ( Exception $error ) {
			self::failure( 'База HearthPulse сейчас занята или недоступна. Обновите страницу через минуту.' );
		}
		echo '</div>';
	}

	/**
	 * Bulk action picked in the list: the select above or below the table, unless «Фильтр» was pressed.
	 *
	 * @return array{action: string, ids: list<string>}
	 */
	private static function bulk(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- only opens a confirmation screen.
		// As WP_List_Table::current_action(): the select above the table wins, the one below is the fallback.
		$action = '';
		foreach ( array( 'action2', 'action' ) as $key ) {
			$value = isset( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
			if ( isset( self::BULK[ $value ] ) ) {
				$action = $value;
			}
		}
		if ( ! empty( $_GET['filter_action'] ) ) {
			$action = '';
		}
		$ids = self::ids( isset( $_GET['users'] ) ? wp_unslash( $_GET['users'] ) : array() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each id is checked in ids().
		// phpcs:enable
		return array(
			'action' => $action,
			'ids'    => $ids,
		);
	}

	/** Result of the last change, from the redirect arguments. */
	private static function result_notice(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display of a finished action.
		$errors = array(
			'empty' => 'Отметьте хотя бы одного пользователя.',
			'term'  => 'Выберите срок доступа.',
			'date'  => 'Укажите дату окончания позже сегодняшней и не дальше чем через 10 лет.',
			'busy'  => 'База HearthPulse сейчас занята или недоступна для записи. Ничего не изменилось — повторите через минуту.',
		);
		$error  = isset( $_GET['hp_error'] ) ? sanitize_key( wp_unslash( $_GET['hp_error'] ) ) : '';
		$done   = isset( $_GET['hp_done'] ) ? sanitize_key( wp_unslash( $_GET['hp_done'] ) ) : '';
		$count  = static fn( string $key ): int => isset( $_GET[ $key ] ) ? absint( $_GET[ $key ] ) : 0;
		// phpcs:enable
		if ( isset( $errors[ $error ] ) ) {
			echo '<div class="notice notice-error" role="alert"><p>' . esc_html( $errors[ $error ] ) . '</p></div>';
			return;
		}
		if ( 'grant' !== $done && 'revoke' !== $done ) {
			return;
		}
		$parts = array( ( 'grant' === $done ? 'Доступ выдан' : 'Доступ отозван' ) . ': ' . $count( 'hp_changed' ) . '.' );
		if ( $count( 'hp_kept' ) > 0 ) {
			$parts[] = 'grant' === $done
				? 'Без изменений у ' . $count( 'hp_kept' ) . ': у них уже бессрочный доступ.'
				: 'Без изменений у ' . $count( 'hp_kept' ) . ': доступа, выданного вручную, у них не было.';
		}
		if ( $count( 'hp_missing' ) > 0 ) {
			$parts[] = 'Не нашли в базе: ' . $count( 'hp_missing' ) . '.';
		}
		$class = $count( 'hp_changed' ) > 0 ? 'notice-success' : 'notice-warning';
		echo '<div class="notice ' . esc_attr( $class ) . '" role="status"><p>' . esc_html( implode( ' ', $parts ) ) . '</p></div>';
	}

	/**
	 * Error state.
	 *
	 * @param string $message Safe message without paths or data.
	 */
	private static function failure( string $message ): void {
		echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( $message ) . '</p></div>';
		echo '<p><a class="button" href="' . esc_url( self::url() ) . '">Попробовать снова</a></p>';
	}

	/**
	 * The list.
	 *
	 * @param HS_HearthPulse_Users_Store $store Store.
	 */
	private static function render_list( HS_HearthPulse_Users_Store $store ): void {
		require_once __DIR__ . '/table.php';
		$filters = self::filters();
		$summary = $store->summary();
		$table   = new HS_HearthPulse_Users_Table( $filters, $summary );
		$table->load( $store );

		echo '<h1 class="wp-heading-inline">Пользователи HearthPulse</h1>';
		if ( '' !== $filters['search'] ) {
			echo '<span class="subtitle">Результаты поиска: «' . esc_html( (string) $filters['search'] ) . '»</span>';
		}
		echo '<hr class="wp-header-end">';
		echo '<p class="hs-hp-users-lead">Аккаунты hearthpulse.net. Здесь можно выдать и отозвать полный доступ: отметьте людей и выберите действие или откройте карточку. Роль и блокировку меняют в админке HearthPulse.</p>';

		$facts = array(
			'Новых за 7 дней'         => $summary['new_week'],
			'Заходили за 30 дней'     => $summary['active'],
			'Подписка через Boosty'   => $summary['boosty'],
			'Подписка через Telegram' => $summary['telegram'],
			'Подписка выдана вручную' => $summary['manual'],
			'Истекает за 7 дней'      => $summary['expiring'],
			'Подписаны на рассылку'   => $summary['newsletter'],
		);
		echo '<ul class="hs-hp-users-facts">';
		foreach ( $facts as $label => $value ) {
			echo '<li>' . esc_html( $label ) . ': <strong>' . esc_html( number_format_i18n( $value ) ) . '</strong></li>';
		}
		echo '</ul>';

		$table->views();
		echo '<form method="get" class="hs-hp-users-form">';
		echo '<input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		// search_box() keeps orderby and order; the filters are inside the form.
		if ( '' !== $filters['view'] ) {
			echo '<input type="hidden" name="view" value="' . esc_attr( (string) $filters['view'] ) . '">';
		}
		$table->search_box( 'Найти', 'hs-hp-users-search' );
		$table->display();
		echo '</form>';
		echo '<p class="hs-hp-users-hint">Поиск ищет по почте, имени, нику, ID и имени пользователя в Telegram. «Последний вход» — по сессиям, которые ещё хранятся в HearthPulse. Действия с отмеченными пользователями сначала показывают, кого они затронут.</p>';
	}

	/**
	 * Detail of one account.
	 *
	 * @param HS_HearthPulse_Users_Store $store Store.
	 * @param string                     $id    HearthPulse user id from the URL.
	 */
	private static function render_user( HS_HearthPulse_Users_Store $store, string $id ): void {
		echo '<p class="hs-hp-users-back"><a href="' . esc_url( self::url() ) . '">← Все пользователи HearthPulse</a></p>';
		$data = 1 === preg_match( '/^[A-Za-z0-9_-]{1,80}$/', $id ) ? $store->user( $id ) : null;
		if ( null === $data ) {
			echo '<h1>Пользователь не найден</h1>';
			echo '<div class="notice notice-warning inline"><p>Такого аккаунта нет в базе HearthPulse. Возможно, его удалили; вернитесь к списку и найдите пользователя поиском.</p></div>';
			return;
		}
		$user    = $data['user'];
		$sub     = $data['subscription'];
		$active  = array_values( array_filter( $data['grants'], static fn( array $grant ): bool => 1 === (int) $grant['is_active'] ) );
		$until   = $active ? $active[0]['expires_at'] : null;
		$profile = self::profile_url( $user );

		echo '<h1>' . esc_html( self::display_name( $user ) ) . '</h1>';

		self::section( 'Аккаунт', self::account_rows( $user ), $profile );

		self::section(
			'Контакты в профиле',
			array(
				'ВКонтакте' => self::text( $user['contact_vk_url'] ),
				'Telegram'  => self::text( $user['contact_telegram'] ),
				'Почта'     => self::text( $user['contact_email'] ),
			)
		);

		$sub_rows = array( 'Статус' => self::subscription_text( $sub ?? array(), (bool) $active, $until ) );
		if ( null !== $sub ) {
			$sub_rows['Проверена'] = self::date( $sub['checked_at'] ) . ( 1 === (int) $sub['stale'] ? ' (данные устарели)' : '' );
			$sub_rows['Сообщение'] = self::text( $sub['message'] );
		}
		self::section( 'Подписка', $sub_rows );

		echo '<h2 id="hp-access">Полный доступ</h2>';
		echo '<p class="hs-hp-users-state">' . esc_html( self::manual_state( (bool) $active, $until ) ) . '</p>';
		self::access_form( array( (string) $user['id'] ), $active ? 'Продлить доступ' : 'Выдать доступ' );
		if ( $active ) {
			$revoke = self::url(
				array(
					'action' => 'hp-revoke',
					'users'  => array( (string) $user['id'] ),
				)
			);
			echo '<p><a class="button hs-hp-users-revoke" href="' . esc_url( $revoke ) . '">Отозвать доступ…</a></p>';
		}

		self::render_lists( $data );
	}

	/**
	 * Confirmation of a bulk action: who it touches, then a POST form.
	 *
	 * @param HS_HearthPulse_Users_Store $store  Store.
	 * @param string                     $action Key of BULK.
	 * @param array<int, string>         $ids    Picked ids.
	 */
	private static function render_confirm( HS_HearthPulse_Users_Store $store, string $action, array $ids ): void {
		echo '<p class="hs-hp-users-back"><a href="' . esc_url( self::url() ) . '">← Все пользователи HearthPulse</a></p>';
		$grant    = 'hp-grant' === $action;
		$accounts = $store->accounts( $ids );
		echo '<h1>' . esc_html( $grant ? 'Выдать полный доступ' : 'Отозвать доступ, выданный вручную' ) . '</h1>';
		if ( ! $accounts ) {
			echo '<div class="notice notice-warning inline"><p>Никто не выбран. Вернитесь к списку, отметьте пользователей и снова выберите действие.</p></div>';
			return;
		}
		$with_manual = count( array_filter( $accounts, static fn( array $row ): bool => (int) $row['manual'] > 0 ) );
		echo '<p>Выбрано: <strong>' . esc_html( (string) count( $accounts ) ) . '</strong>.</p>';
		echo '<ul class="hs-hp-users-picked">';
		foreach ( $accounts as $row ) {
			$state = self::manual_state( (int) $row['manual'] > 0, $row['manual_until'] );
			echo '<li><strong>' . esc_html( self::display_name( $row ) ) . '</strong> <span>' . esc_html( (string) $row['email'] ) . '</span> <span>' . esc_html( $state ) . '</span></li>';
		}
		echo '</ul>';
		$ids = array_map( static fn( array $row ): string => (string) $row['id'], $accounts );
		if ( $grant ) {
			self::access_form( $ids, 'Выдать доступ' );
		} elseif ( 0 === $with_manual ) {
			echo '<div class="notice notice-info inline"><p>Ни у кого из выбранных нет доступа, выданного вручную. Подписку через Boosty или Telegram отсюда не отозвать.</p></div>';
		} else {
			echo '<form method="post" action="' . esc_url( self::url( 1 === count( $ids ) ? array( 'hp_user' => $ids[0] ) : array() ) ) . '" class="hs-hp-users-access">';
			wp_nonce_field( self::NONCE );
			echo '<input type="hidden" name="hp_access" value="revoke">';
			self::hidden_ids( $ids );
			echo '<p>Доступ, выданный вручную, пропадёт у <strong>' . esc_html( (string) $with_manual ) . '</strong>. Подписка через Boosty или Telegram останется. Доступ можно выдать снова.</p>';
			echo '<p class="hs-hp-users-actions"><button type="submit" class="button button-primary">Отозвать доступ</button> <a class="button-link" href="' . esc_url( self::url() ) . '">Отмена</a></p>';
			echo '</form>';
		}
	}

	/**
	 * Grant form for one or several accounts.
	 *
	 * @param array<int, string> $ids    Account ids.
	 * @param string             $submit Button text.
	 */
	private static function access_form( array $ids, string $submit ): void {
		$min = wp_date( 'Y-m-d', time() + DAY_IN_SECONDS );
		echo '<form method="post" action="' . esc_url( self::url( 1 === count( $ids ) ? array( 'hp_user' => $ids[0] ) : array() ) ) . '" class="hs-hp-users-access">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="hp_access" value="grant">';
		self::hidden_ids( $ids );
		echo '<fieldset class="hs-hp-users-terms"><legend>Срок</legend>';
		foreach ( HS_HearthPulse_Users_Access::TERMS as $key => $label ) {
			$term = (string) $key; // PHP turns the day keys ('7', '30'…) into integers.
			printf(
				'<label><input type="radio" name="hp_term" value="%s"%s> %s</label>',
				esc_attr( $term ),
				checked( '30', $term, false ),
				esc_html( $label )
			);
		}
		echo '<label class="hs-hp-users-until"><span>Дата окончания для «До даты»</span><input type="date" name="hp_until" min="' . esc_attr( (string) $min ) . '"></label>';
		echo '</fieldset>';
		echo '<p><label for="hp-note-' . esc_attr( md5( implode( ',', $ids ) ) ) . '">Комментарий, необязательно</label><br>';
		echo '<input type="text" class="regular-text" maxlength="200" name="hp_note" id="hp-note-' . esc_attr( md5( implode( ',', $ids ) ) ) . '" placeholder="Например: победитель конкурса"></p>';
		echo '<p class="description">Если доступ уже выдан на срок, дни прибавятся к нему, а «До даты» поставит ровно выбранный день. Бессрочный доступ не сокращается: чтобы задать срок, сначала отзовите его.</p>';
		echo '<p class="hs-hp-users-actions"><button type="submit" class="button button-primary">' . esc_html( $submit ) . '</button>';
		if ( count( $ids ) > 1 ) {
			echo ' <a class="button-link" href="' . esc_url( self::url() ) . '">Отмена</a>';
		}
		echo '</p></form>';
	}

	/**
	 * Hidden account ids of a form.
	 *
	 * @param array<int, string> $ids Ids.
	 */
	private static function hidden_ids( array $ids ): void {
		foreach ( $ids as $id ) {
			echo '<input type="hidden" name="users[]" value="' . esc_attr( $id ) . '">';
		}
	}

	/**
	 * Manual access in words.
	 *
	 * @param bool  $active Running manual access.
	 * @param mixed $until  Its end (ISO) or null for forever.
	 */
	public static function manual_state( bool $active, $until ): string {
		if ( ! $active ) {
			return 'Доступа, выданного вручную, нет';
		}
		return null === $until || '' === (string) $until ? 'Доступ выдан вручную бессрочно' : 'Доступ выдан вручную до ' . self::date( $until );
	}

	/**
	 * Account fields.
	 *
	 * @param array<string, mixed> $user Users row.
	 * @return array<string, string>
	 */
	private static function account_rows( array $user ): array {
		return array(
			'Почта'                => (string) $user['email'],
			'Имя'                  => (string) $user['name'],
			'Ник'                  => self::text( $user['nickname'] ),
			'ID в HearthPulse'     => (string) $user['id'],
			'Номер профиля'        => (int) $user['public_numeric_id'] > 0 ? (string) $user['public_numeric_id'] : '—',
			'Роль'                 => 'admin' === $user['role'] ? 'Администратор' : 'Пользователь',
			'Страна'               => self::text( $user['country'] ),
			'Рассылка'             => 1 === (int) $user['newsletter_opt_in'] ? 'Подписан' : 'Не подписан',
			'Статистика в профиле' => 1 === (int) $user['public_stats_visible'] ? 'Открыта' : 'Скрыта',
			'Регистрация'          => self::date( $user['created_at'] ),
			'Изменён'              => self::date( $user['updated_at'] ),
			'Блокировка'           => '' !== (string) $user['blocked_at'] ? 'Заблокирован ' . self::date( $user['blocked_at'] ) : 'Нет',
		);
	}

	/**
	 * Login methods, manual grants, sessions, subscription checks and tracker events.
	 *
	 * @param array<string, mixed> $data Result of HS_HearthPulse_Users_Store::user().
	 */
	private static function render_lists( array $data ): void {
		self::table(
			'Способы входа',
			array( 'Способ', 'Имя пользователя', 'Почта', 'Подтверждён', 'Добавлен' ),
			array_map(
				static fn( array $row ): array => array(
					self::provider_label( (string) $row['provider'] ),
					self::text( $row['username'] ),
					self::text( $row['email'] ),
					self::date( $row['verified_at'], 'Нет' ),
					self::date( $row['created_at'] ),
				),
				$data['identities']
			),
			'Способов входа нет.'
		);

		self::table(
			'Подписка, выданная вручную',
			array( 'Статус', 'Кто выдал', 'Выдана', 'До', 'Комментарий' ),
			array_map(
				static fn( array $row ): array => array(
					self::grant_status( $row ),
					(string) $row['granted_by'],
					self::date( $row['granted_at'] ),
					self::date( $row['expires_at'], 'Бессрочно' ),
					self::text( $row['note'] ),
				),
				$data['grants']
			),
			'Вручную подписку не выдавали.'
		);

		self::table(
			'Сессии',
			array( 'Устройство', 'Регион', 'Вход', 'Последняя активность', 'Истекает' ),
			array_map(
				static fn( array $row ): array => array(
					self::text( $row['client'] ),
					self::text( $row['region'] ),
					self::date( $row['created_at'] ),
					self::date( $row['last_seen_at'] ),
					self::date( $row['expires_at'] ),
				),
				$data['sessions']
			),
			'Активных сессий нет.'
		);

		self::table(
			'Последние проверки подписки',
			array( 'Когда', 'Источник', 'Доступ' ),
			array_map(
				static fn( array $row ): array => array(
					self::date( $row['checked_at'] ),
					self::source_label( (string) $row['source'] ),
					1 === (int) $row['has_access'] ? 'Есть' : 'Нет',
				),
				$data['checks']
			),
			'Проверок ещё не было.'
		);

		self::table(
			'Активность в трекере',
			array( 'Событие', 'Сколько раз', 'Последнее' ),
			array_map(
				static fn( array $row ): array => array(
					(string) $row['event_type'],
					number_format_i18n( (int) $row['total'] ),
					self::date( $row['last'] ),
				),
				$data['events']
			),
			'Трекер событий от этого аккаунта не присылал.'
		);
	}

	/**
	 * Status of a manual grant.
	 *
	 * @param array<string, mixed> $grant Grant row with is_active.
	 */
	private static function grant_status( array $grant ): string {
		if ( 1 === (int) $grant['is_active'] ) {
			return 'Действует';
		}
		return '' !== (string) $grant['revoked_at'] ? 'Отозвана ' . self::date( $grant['revoked_at'] ) : 'Истекла';
	}

	/**
	 * Stored text, or a dash when empty.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function text( $value ): string {
		return null === $value || '' === (string) $value ? '—' : (string) $value;
	}

	/**
	 * Key-value section.
	 *
	 * @param string                $title      Heading.
	 * @param array<string, string> $rows    Label => value.
	 * @param string                $profile Optional public profile link.
	 */
	private static function section( string $title, array $rows, string $profile = '' ): void {
		echo '<h2>' . esc_html( $title ) . '</h2>';
		echo '<table class="form-table hs-hp-users-fields" role="presentation"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $value ) . '</td></tr>';
		}
		if ( '' !== $profile ) {
			echo '<tr><th scope="row">Профиль</th><td><a href="' . esc_url( $profile ) . '" target="_blank" rel="noopener noreferrer">' . esc_html( $profile ) . '<span class="screen-reader-text"> (откроется в новой вкладке)</span></a></td></tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Small list table; on phones each row becomes a labelled block.
	 *
	 * @param string                         $title      Heading.
	 * @param array<int, string>             $columns    Column labels.
	 * @param array<int, array<int, string>> $rows       Cell values.
	 * @param string                         $empty_text Empty state.
	 */
	private static function table( string $title, array $columns, array $rows, string $empty_text ): void {
		echo '<h2>' . esc_html( $title ) . '</h2>';
		if ( ! $rows ) {
			echo '<p class="hs-hp-users-empty">' . esc_html( $empty_text ) . '</p>';
			return;
		}
		echo '<table class="widefat striped hs-hp-users-list"><thead><tr>';
		foreach ( $columns as $column ) {
			echo '<th scope="col">' . esc_html( $column ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $row ) {
			echo '<tr>';
			foreach ( $row as $index => $cell ) {
				echo '<td data-label="' . esc_attr( $columns[ $index ] ) . '">' . esc_html( $cell ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	/**
	 * Name shown for an account: nickname, then name, then email.
	 *
	 * @param array<string, mixed> $user Row.
	 */
	public static function display_name( array $user ): string {
		foreach ( array( 'nickname', 'name', 'email' ) as $key ) {
			$value = trim( (string) ( $user[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				return $value;
			}
		}
		return (string) ( $user['id'] ?? '' );
	}

	/**
	 * Public profile URL, or '' when the account has no number.
	 *
	 * @param array<string, mixed> $user Row.
	 */
	public static function profile_url( array $user ): string {
		$number = (int) ( $user['public_numeric_id'] ?? 0 );
		return $number > 0 && $number <= 2147483647 ? self::PROFILE_BASE . $number : '';
	}

	/**
	 * Label of a login provider.
	 *
	 * @param string $provider Stored provider.
	 */
	public static function provider_label( string $provider ): string {
		return HS_HearthPulse_Users_Store::PROVIDERS[ $provider ] ?? $provider;
	}

	/**
	 * Label of a subscription source.
	 *
	 * @param string $source Stored source.
	 */
	private static function source_label( string $source ): string {
		return HS_HearthPulse_Users_Store::SOURCES[ $source ] ?? ( 'none' === $source || '' === $source ? '—' : $source );
	}

	/**
	 * Subscription status in words.
	 *
	 * @param array<string, mixed> $row    Subscription row (or list row with has_access, source, stale).
	 * @param bool                 $manual Has an active manual grant.
	 * @param mixed                $until  End of that grant (ISO), null for forever.
	 */
	public static function subscription_text( array $row, bool $manual, $until = null ): string {
		$sources = array();
		foreach ( explode( ',', (string) ( $row['source'] ?? '' ) ) as $source ) {
			$source = trim( $source );
			if ( isset( HS_HearthPulse_Users_Store::SOURCES[ $source ] ) ) {
				$sources[] = HS_HearthPulse_Users_Store::SOURCES[ $source ];
			}
		}
		if ( $manual ) {
			$sources[] = null === $until || '' === (string) $until ? 'выдана вручную' : 'выдана вручную до ' . self::date( $until, '', 'd.m.Y' );
		}
		$text = 1 === (int) ( $row['has_access'] ?? 0 ) || $manual ? 'Есть' : 'Нет';
		if ( $sources ) {
			$text .= ' · ' . implode( ', ', array_unique( $sources ) );
		}
		if ( 1 === (int) ( $row['stale'] ?? 0 ) ) {
			$text .= ' (устарело)';
		}
		return $text;
	}

	/**
	 * Date in the site timezone. HearthPulse stores ISO text or milliseconds since the epoch.
	 *
	 * @param mixed  $value    Stored value.
	 * @param string $fallback Text for an empty value.
	 * @param string $format   Date format.
	 */
	public static function date( $value, string $fallback = '—', string $format = 'd.m.Y H:i' ): string {
		if ( null === $value || '' === $value || 0 === $value ) {
			return $fallback;
		}
		$timestamp = is_int( $value ) || ctype_digit( (string) $value ) ? intdiv( (int) $value, 1000 ) : strtotime( (string) $value );
		return false === $timestamp || $timestamp <= 0 ? $fallback : (string) wp_date( $format, $timestamp );
	}
}
