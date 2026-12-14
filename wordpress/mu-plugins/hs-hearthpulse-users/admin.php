<?php
/**
 * «Пользователи → HearthPulse»: read-only list and detail of HearthPulse accounts.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Screen controller and rendering. Nothing here writes: changes to accounts stay in the HearthPulse admin.
 */
final class HS_HearthPulse_Users_Admin {

	public const PAGE = 'hs-hearthpulse-users';

	/** Administrators only: the screen shows email addresses and login methods. */
	public const ACCESS = 'manage_options';

	/** Asset version. */
	private const ASSETS = '1.0.0';

	/** Public profile on HearthPulse. */
	private const PROFILE_BASE = 'https://hearthpulse.net/id/';

	/** Hook registration. */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
	}

	/**
	 * URL of the screen.
	 *
	 * @param array<string, string|int> $args Query arguments.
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

	/** Before output: capability and the screen stylesheet. */
	public static function load(): void {
		if ( ! current_user_can( self::ACCESS ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		wp_enqueue_style( 'hs-hearthpulse-users', plugins_url( 'admin.css', __FILE__ ), array(), self::ASSETS );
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
			'view'       => in_array( $view, array( 'paid', 'unpaid', 'admins' ), true ) ? $view : '',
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
		try {
			if ( '' !== $user ) {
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
		echo '<p class="hs-hp-users-lead">Аккаунты hearthpulse.net, только просмотр. Изменить аккаунт, подписку или блокировку можно в админке HearthPulse.</p>';

		$facts = array(
			'Новых за 7 дней'         => $summary['new_week'],
			'Заходили за 30 дней'     => $summary['active'],
			'Подписка через Boosty'   => $summary['boosty'],
			'Подписка через Telegram' => $summary['telegram'],
			'Подписка выдана вручную' => $summary['manual'],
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
		echo '<p class="hs-hp-users-hint">Поиск ищет по почте, имени, нику, ID и имени пользователя в Telegram. «Последний вход» — по сессиям, которые ещё хранятся в HearthPulse.</p>';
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
		$active  = array_filter( $data['grants'], static fn( array $grant ): bool => 1 === (int) $grant['is_active'] );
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

		$sub_rows = array( 'Статус' => self::subscription_text( $sub ?? array(), (bool) $active ) );
		if ( null !== $sub ) {
			$sub_rows['Проверена'] = self::date( $sub['checked_at'] ) . ( 1 === (int) $sub['stale'] ? ' (данные устарели)' : '' );
			$sub_rows['Сообщение'] = self::text( $sub['message'] );
		}
		self::section( 'Подписка', $sub_rows );

		self::render_lists( $data );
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
	 */
	public static function subscription_text( array $row, bool $manual ): string {
		$sources = array();
		foreach ( explode( ',', (string) ( $row['source'] ?? '' ) ) as $source ) {
			$source = trim( $source );
			if ( isset( HS_HearthPulse_Users_Store::SOURCES[ $source ] ) ) {
				$sources[] = HS_HearthPulse_Users_Store::SOURCES[ $source ];
			}
		}
		if ( $manual ) {
			$sources[] = 'выдана вручную';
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
	 */
	public static function date( $value, string $fallback = '—' ): string {
		if ( null === $value || '' === $value || 0 === $value ) {
			return $fallback;
		}
		$timestamp = is_int( $value ) || ctype_digit( (string) $value ) ? intdiv( (int) $value, 1000 ) : strtotime( (string) $value );
		return false === $timestamp || $timestamp <= 0 ? $fallback : (string) wp_date( 'd.m.Y H:i', $timestamp );
	}
}
