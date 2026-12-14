<?php
/**
 * Read-only queries against the HearthPulse user database (SQLite, owned by HearthPulse).
 *
 * This connection never writes: it is opened read-only with query_only, and no query selects
 * password or token hashes. Granting and revoking access lives in access.php.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queries behind «Пользователи → HearthPulse».
 */
final class HS_HearthPulse_Users_Store {

	/** Production location, written by the HearthPulse service (see its DEPLOYMENT.md). */
	public const PRODUCTION_PATH = '/var/lib/manacost-ecosystem/users.sqlite';

	/** Hosts of the production site (the .com mirror shares its runtime). */
	public const PRODUCTION_HOSTS = array( 'hs-manacost.ru', 'hs-manacost.com' );

	/** Rows per page. */
	public const PER_PAGE = 50;

	/** Login providers as HearthPulse stores them, with Russian labels. */
	public const PROVIDERS = array(
		'email'         => 'Почта',
		'telegram'      => 'Telegram',
		'telegram_oidc' => 'Telegram ID',
		'google_oauth'  => 'Google',
		'yandex_oauth'  => 'Яндекс',
		'discord_oauth' => 'Discord',
		'patreon_oauth' => 'Patreon',
		'boosty-email'  => 'Почта Boosty',
	);

	/** Subscription source filters. */
	public const SOURCES = array(
		'boosty'   => 'Boosty',
		'telegram' => 'Telegram',
		'manual'   => 'Выдана вручную',
	);

	/**
	 * Open connection, or null before the first query.
	 *
	 * @var SQLite3|null
	 */
	private ?SQLite3 $db = null;

	/**
	 * Absolute database path.
	 *
	 * @var string
	 */
	private string $path;

	/**
	 * Constructor.
	 *
	 * @param string $path Absolute database path.
	 */
	public function __construct( string $path ) {
		$this->path = $path;
	}

	/**
	 * Database path for this site, or '' where the screen must stay empty.
	 *
	 * Only the production site reads the real file. Staging runs as the same system user and could open
	 * it, but must not show production personal data, so both the environment and the site host must
	 * be production's; a disposable local stack passes a fixture through the filter.
	 */
	public static function configured_path(): string {
		$environment = function_exists( 'wp_get_environment_type' ) ? wp_get_environment_type() : '';
		$path        = '';
		if ( 'production' === $environment && in_array( (string) wp_parse_url( home_url(), PHP_URL_HOST ), self::PRODUCTION_HOSTS, true ) ) {
			$path = (string) apply_filters( 'hs_hearthpulse_users_db_path', self::PRODUCTION_PATH );
		} elseif ( 'local' === $environment ) {
			$path = (string) apply_filters( 'hs_hearthpulse_users_db_path', '' );
		}
		return '' !== $path && str_starts_with( $path, '/' ) && ! str_contains( $path, "\0" ) ? $path : '';
	}

	/**
	 * Read-only connection; Cyrillic-aware lower() for search.
	 *
	 * @throws RuntimeException When the file is missing or unreadable.
	 */
	private function db(): SQLite3 {
		if ( null !== $this->db ) {
			return $this->db;
		}
		if ( ! class_exists( 'SQLite3' ) ) {
			throw new RuntimeException( 'В PHP нет модуля SQLite3.' );
		}
		if ( ! is_readable( $this->path ) ) {
			throw new RuntimeException( 'Файл базы HearthPulse не найден или недоступен для чтения.' );
		}
		$db = new SQLite3( $this->path, SQLITE3_OPEN_READONLY );
		$db->enableExceptions( true );
		$db->busyTimeout( 1500 );
		$db->exec( 'PRAGMA query_only = 1' );
		$db->createFunction(
			'hs_lower',
			static fn( $value ): string => mb_strtolower( (string) $value, 'UTF-8' ),
			1,
			SQLITE3_DETERMINISTIC
		);
		$this->db = $db;
		return $db;
	}

	/**
	 * Run a prepared query and return every row.
	 *
	 * @param string                 $sql    SQL with ? placeholders.
	 * @param array<int, int|string> $params Values in order.
	 * @return list<array<string, mixed>>
	 * @throws RuntimeException When SQLite refuses the query.
	 */
	private function all( string $sql, array $params = array() ): array {
		$statement = $this->db()->prepare( $sql );
		if ( false === $statement ) {
			throw new RuntimeException( 'Не удалось подготовить запрос к базе HearthPulse.' );
		}
		foreach ( array_values( $params ) as $index => $value ) {
			$statement->bindValue( $index + 1, $value, is_int( $value ) ? SQLITE3_INTEGER : SQLITE3_TEXT );
		}
		$result = $statement->execute();
		if ( false === $result ) {
			throw new RuntimeException( 'Не удалось прочитать базу HearthPulse.' );
		}
		$rows = array();
		$row  = $result->fetchArray( SQLITE3_ASSOC );
		while ( false !== $row ) {
			$rows[] = $row;
			$row    = $result->fetchArray( SQLITE3_ASSOC );
		}
		$result->finalize();
		$statement->close();
		return $rows;
	}

	/**
	 * One number from a query.
	 *
	 * @param string                 $sql    SQL with ? placeholders.
	 * @param array<int, int|string> $params Values in order.
	 */
	private function number( string $sql, array $params = array() ): int {
		$rows = $this->all( $sql, $params );
		return (int) ( $rows ? reset( $rows[0] ) : 0 );
	}

	/**
	 * SQL condition of a manual grant that still gives access, exactly as HearthPulse decides it
	 * (activeManualSubscriptionGrant): active, and either no end date or an end date still ahead.
	 * Revoking clears `active`; both sides store times as JavaScript ISO strings, so text order is time order.
	 *
	 * @param string $alias Table alias with a dot, or ''.
	 */
	public static function active_grant( string $alias ): string {
		return "{$alias}active = 1 AND ({$alias}expires_at IS NULL OR {$alias}expires_at > strftime('%Y-%m-%dT%H:%M:%fZ', 'now'))";
	}

	/**
	 * Time as HearthPulse writes it: JavaScript toISOString().
	 *
	 * @param int $timestamp Unix time.
	 */
	public static function iso( int $timestamp ): string {
		return gmdate( 'Y-m-d\TH:i:s.000\Z', $timestamp );
	}

	/** End of the «expiring soon» window. */
	private static function expiring_before(): string {
		return self::iso( time() + WEEK_IN_SECONDS );
	}

	/**
	 * Totals for the summary line and the status views.
	 *
	 * @return array<string, int>
	 */
	public function summary(): array {
		$week_ago  = self::iso( time() - WEEK_IN_SECONDS );
		$month_ago = ( time() - 30 * DAY_IN_SECONDS ) * 1000;
		return array(
			'total'      => $this->number( 'SELECT COUNT(*) FROM users' ),
			'paid'       => $this->number( 'SELECT COUNT(*) FROM subscriptions WHERE has_access = 1' ),
			'unpaid'     => $this->number( 'SELECT COUNT(*) FROM users u LEFT JOIN subscriptions s ON s.user_id = u.id WHERE COALESCE(s.has_access, 0) = 0' ),
			'boosty'     => $this->number( "SELECT COUNT(*) FROM subscriptions WHERE has_access = 1 AND (',' || source || ',') LIKE '%,boosty,%'" ),
			'telegram'   => $this->number( "SELECT COUNT(*) FROM subscriptions WHERE has_access = 1 AND (',' || source || ',') LIKE '%,telegram,%'" ),
			'manual'     => $this->number( 'SELECT COUNT(DISTINCT user_id) FROM manual_subscription_grants WHERE ' . self::active_grant( '' ) ),
			'expiring'   => $this->number( 'SELECT COUNT(DISTINCT user_id) FROM manual_subscription_grants WHERE ' . self::active_grant( '' ) . ' AND expires_at <= ?', array( self::expiring_before() ) ),
			'admins'     => $this->number( "SELECT COUNT(*) FROM users WHERE role = 'admin'" ),
			'new_week'   => $this->number( 'SELECT COUNT(*) FROM users WHERE created_at >= ?', array( $week_ago ) ),
			'active'     => $this->number( 'SELECT COUNT(DISTINCT user_id) FROM sessions WHERE last_seen_at >= ?', array( $month_ago ) ),
			'newsletter' => $this->number( 'SELECT COUNT(*) FROM users WHERE newsletter_opt_in = 1' ),
		);
	}

	/**
	 * Search over email, name, nickname, id, profile number and login usernames.
	 *
	 * @param string $search Trimmed query.
	 * @return array{0: string, 1: array<int, int|string>} SQL condition and its values.
	 */
	private function search_condition( string $search ): array {
		$handle = ltrim( $search, '@' );
		$like   = '%' . addcslashes( mb_strtolower( $search, 'UTF-8' ), '\\%_' ) . '%';
		$terms  = array(
			"hs_lower(u.email) LIKE ? ESCAPE '\\'",
			"hs_lower(u.name) LIKE ? ESCAPE '\\'",
			"hs_lower(COALESCE(u.nickname, '')) LIKE ? ESCAPE '\\'",
			'u.id = ?',
			"EXISTS (SELECT 1 FROM identities i WHERE i.user_id = u.id AND hs_lower(COALESCE(i.email, '')) LIKE ? ESCAPE '\\')",
		);
		$params = array( $like, $like, $like, $search, $like );
		if ( '' !== $handle ) {
			$terms[] = "EXISTS (SELECT 1 FROM identities i WHERE i.user_id = u.id AND (hs_lower(COALESCE(i.username, '')) LIKE ? ESCAPE '\\' OR i.provider_user_id = ?))";
			array_push( $params, '%' . addcslashes( mb_strtolower( $handle, 'UTF-8' ), '\\%_' ) . '%', $handle );
		}
		if ( ctype_digit( $search ) ) {
			$terms[]  = 'u.public_numeric_id = ?';
			$params[] = (int) $search;
		}
		return array( '(' . implode( ' OR ', $terms ) . ')', $params );
	}

	/**
	 * WHERE conditions for the list filters.
	 *
	 * @param array<string, string|int> $filters Normalised filters.
	 * @return array{0: list<string>, 1: array<int, int|string>} Conditions and their values in order.
	 */
	private function conditions( array $filters ): array {
		$where  = array();
		$params = array();
		$search = (string) ( $filters['search'] ?? '' );
		if ( '' !== $search ) {
			list( $where[], $params ) = $this->search_condition( $search );
		}
		$manual = 'EXISTS (SELECT 1 FROM manual_subscription_grants g WHERE g.user_id = u.id AND ' . self::active_grant( 'g.' );
		$views  = array(
			'paid'     => array( 'COALESCE(s.has_access, 0) = 1', array() ),
			'unpaid'   => array( 'COALESCE(s.has_access, 0) = 0', array() ),
			'admins'   => array( "u.role = 'admin'", array() ),
			'manual'   => array( $manual . ')', array() ),
			'expiring' => array( $manual . ' AND g.expires_at <= ?)', array( self::expiring_before() ) ),
		);
		$view   = (string) ( $filters['view'] ?? '' );
		if ( isset( $views[ $view ] ) ) {
			$where[] = $views[ $view ][0];
			$params  = array_merge( $params, $views[ $view ][1] );
		}

		$source = (string) ( $filters['source'] ?? '' );
		if ( 'manual' === $source ) {
			$where[] = $manual . ')';
		} elseif ( isset( self::SOURCES[ $source ] ) ) {
			$where[]  = "COALESCE(s.has_access, 0) = 1 AND (',' || COALESCE(s.source, '') || ',') LIKE ?";
			$params[] = '%,' . $source . ',%';
		}

		$provider = (string) ( $filters['provider'] ?? '' );
		if ( isset( self::PROVIDERS[ $provider ] ) ) {
			$where[]  = 'EXISTS (SELECT 1 FROM identities i WHERE i.user_id = u.id AND i.provider = ?)';
			$params[] = $provider;
		}

		if ( '1' === (string) ( $filters['newsletter'] ?? '' ) ) {
			$where[] = 'u.newsletter_opt_in = 1';
		}

		return array( $where, $params );
	}

	/**
	 * One page of users.
	 *
	 * @param array<string, string|int> $filters Normalised filters: search, view, source, provider, newsletter, orderby, order, paged.
	 * @return array{rows: list<array<string, mixed>>, total: int}
	 */
	public function users( array $filters ): array {
		list( $where, $params ) = $this->conditions( $filters );
		$where_sql              = $where ? 'WHERE ' . implode( ' AND ', $where ) : '';
		$from                   = 'FROM users u LEFT JOIN subscriptions s ON s.user_id = u.id';
		$total                  = $this->number( "SELECT COUNT(*) {$from} {$where_sql}", $params );

		$direction = 'asc' === ( $filters['order'] ?? '' ) ? 'ASC' : 'DESC';
		$orders    = array(
			'created' => "u.created_at {$direction}",
			'seen'    => "last_seen IS NULL, last_seen {$direction}, u.created_at DESC",
			'name'    => "hs_lower(COALESCE(NULLIF(u.nickname, ''), u.name, u.email)) {$direction}",
		);
		$order_sql = $orders[ (string) ( $filters['orderby'] ?? '' ) ] ?? $orders['created'];
		$pages     = max( 1, (int) ceil( $total / self::PER_PAGE ) );
		$page      = min( $pages, max( 1, (int) ( $filters['paged'] ?? 1 ) ) );
		$grant     = self::active_grant( 'g.' );

		$rows = $this->all(
			"SELECT u.id, u.email, u.name, u.nickname, u.role, u.country, u.created_at, u.public_numeric_id,
				u.newsletter_opt_in, u.blocked_at, s.has_access, s.source, s.stale,
				(SELECT group_concat(provider, ',') FROM (SELECT DISTINCT i.provider FROM identities i WHERE i.user_id = u.id)) AS providers,
				(SELECT MAX(se.last_seen_at) FROM sessions se WHERE se.user_id = u.id) AS last_seen,
				(SELECT COUNT(*) FROM manual_subscription_grants g WHERE g.user_id = u.id AND {$grant}) AS manual,
				(SELECT g.expires_at FROM manual_subscription_grants g WHERE g.user_id = u.id AND {$grant}) AS manual_until
			{$from} {$where_sql} ORDER BY {$order_sql} LIMIT ? OFFSET ?",
			array_merge( $params, array( self::PER_PAGE, ( $page - 1 ) * self::PER_PAGE ) )
		);
		return array(
			'rows'  => $rows,
			'total' => $total,
		);
	}

	/**
	 * Accounts picked for a bulk action, with their manual access, newest first.
	 *
	 * @param array<int, string> $ids HearthPulse user ids, already validated.
	 * @return list<array<string, mixed>>
	 */
	public function accounts( array $ids ): array {
		if ( ! $ids ) {
			return array();
		}
		$grant = self::active_grant( 'g.' );
		return $this->all(
			"SELECT u.id, u.email, u.name, u.nickname,
				(SELECT COUNT(*) FROM manual_subscription_grants g WHERE g.user_id = u.id AND {$grant}) AS manual,
				(SELECT g.expires_at FROM manual_subscription_grants g WHERE g.user_id = u.id AND {$grant}) AS manual_until
			FROM users u WHERE u.id IN (" . implode( ', ', array_fill( 0, count( $ids ), '?' ) ) . ') ORDER BY u.created_at DESC',
			array_values( $ids )
		);
	}

	/**
	 * Everything the detail view shows for one user, or null when the id is unknown.
	 *
	 * @param string $id HearthPulse user id.
	 * @return array<string, mixed>|null
	 */
	public function user( string $id ): ?array {
		$users = $this->all(
			'SELECT id, email, name, nickname, role, country, newsletter_opt_in, created_at, updated_at, blocked_at,
				public_numeric_id, nickname_changed_at, public_stats_visible, contact_vk_url, contact_telegram, contact_email
			FROM users WHERE id = ?',
			array( $id )
		);
		if ( ! $users ) {
			return null;
		}
		$subscription = $this->all( 'SELECT has_access, source, message, checked_at, stale, updated_at FROM subscriptions WHERE user_id = ?', array( $id ) );
		return array(
			'user'         => $users[0],
			'identities'   => $this->all( 'SELECT provider, username, email, verified_at, created_at FROM identities WHERE user_id = ? ORDER BY created_at', array( $id ) ),
			'subscription' => $subscription[0] ?? null,
			'grants'       => $this->all(
				'SELECT ' . self::active_grant( 'g.' ) . " AS is_active, COALESCE(NULLIF(gb.nickname, ''), gb.name, g.granted_by) AS granted_by,
					g.granted_at, g.revoked_at, g.expires_at, g.note
				FROM manual_subscription_grants g LEFT JOIN users gb ON gb.id = g.granted_by WHERE g.user_id = ? ORDER BY g.granted_at DESC",
				array( $id )
			),
			'sessions'     => $this->all( 'SELECT client, region, created_at, last_seen_at, expires_at FROM sessions WHERE user_id = ? ORDER BY COALESCE(last_seen_at, 0) DESC LIMIT 20', array( $id ) ),
			// Millions of rows: without its index this would scan them all, so a missing index fails fast instead.
			'checks'       => $this->all( 'SELECT source, has_access, checked_at FROM subscription_checks INDEXED BY idx_subscription_checks_user_time WHERE user_id = ? ORDER BY checked_at DESC LIMIT 10', array( $id ) ),
			'events'       => $this->all( 'SELECT event_type, COUNT(*) AS total, MAX(occurred_at) AS last FROM tracker_profile_events WHERE user_id = ? GROUP BY event_type ORDER BY total DESC', array( $id ) ),
		);
	}
}
