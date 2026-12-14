<?php
/**
 * Granting and revoking full HearthPulse access from «Пользователи → HearthPulse».
 *
 * The only code in WordPress that writes to the HearthPulse database, and only what the HearthPulse
 * admin itself writes for the same action (PATCH /api/admin/users/:id with manualAccess): one row of
 * manual_subscription_grants per account and a user.updated line in admin_audit_log, in one
 * BEGIN IMMEDIATE transaction. Accounts, roles, blocks and sessions are never touched.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manual access writer.
 */
final class HS_HearthPulse_Users_Access {

	/** Why nothing changed when the database cannot be written. */
	private const BUSY = 'База HearthPulse сейчас занята или недоступна для записи. Ничего не изменилось — повторите через минуту.';

	/** Most accounts one action may change: one list page. */
	public const MAX_USERS = 50;

	/** Terms offered to the operator: days, «forever» or an end date. */
	public const TERMS = array(
		'7'       => '7 дней',
		'30'      => '30 дней',
		'90'      => '90 дней',
		'365'     => 'Год',
		'forever' => 'Бессрочно',
		'date'    => 'До даты',
	);

	/**
	 * What HearthPulse stores with a manual grant (allEntitlements()). It decides access from the row
	 * itself and grants everything, so this copy only keeps the stored row identical to its own.
	 */
	private const ENTITLEMENTS = '{"arena":true,"battlegrounds":true,"standard":true,"contests":true,"guidesArchive":true,"arenaArticles":true,"battlegroundsArticles":true}';

	/**
	 * Absolute database path.
	 *
	 * @var string
	 */
	private string $path;

	/**
	 * Constructor.
	 *
	 * @param string $path Absolute database path from HS_HearthPulse_Users_Store::configured_path().
	 */
	public function __construct( string $path ) {
		$this->path = $path;
	}

	/**
	 * Give full access to each account. Days add to an access that is still running; an account that
	 * already has access forever keeps it (to shorten it, revoke first).
	 *
	 * @param array<int, string> $ids   Validated HearthPulse user ids.
	 * @param string             $term  Key of TERMS.
	 * @param int                $until End of access for the «date» term (Unix time, already checked to be ahead);
	 *                                  it replaces a running end, as in HearthPulse, even when earlier.
	 * @param string             $note  Operator comment, or ''.
	 * @param string             $actor Who grants, as HearthPulse shows it.
	 * @param int                $now   Current time.
	 * @return array{changed: int, kept: int, missing: int}
	 * @throws RuntimeException When the database cannot be written; nothing is changed then.
	 */
	public function grant( array $ids, string $term, int $until, string $note, string $actor, int $now ): array {
		return $this->change(
			$ids,
			$now,
			function ( SQLite3 $db, string $id, ?string $current ) use ( $term, $until, $note, $actor, $now ): bool {
				if ( 'forever' === $current ) {
					return false;
				}
				$expires = $this->expiry( $term, $until, $current, $now );
				$stamp   = HS_HearthPulse_Users_Store::iso( $now );
				$text    = '' !== $note ? $note : ( null === $expires ? 'Бессрочный доступ из админки WordPress' : 'Полный доступ до ' . $expires . ' из админки WordPress' );
				self::run(
					$db,
					'INSERT INTO manual_subscription_grants (
						user_id, active, entitlements_json, granted_by, granted_at, expires_at, revoked_by, revoked_at, note, updated_at
					) VALUES (?, 1, ?, ?, ?, ?, NULL, NULL, ?, ?)
					ON CONFLICT(user_id) DO UPDATE SET
						active = 1, entitlements_json = excluded.entitlements_json, granted_by = excluded.granted_by,
						granted_at = excluded.granted_at, expires_at = excluded.expires_at, revoked_by = NULL, revoked_at = NULL,
						note = excluded.note, updated_at = excluded.updated_at',
					array( $id, self::ENTITLEMENTS, $actor, $stamp, $expires, $text, $stamp )
				);
				self::audit( $db, $actor, $id, $current, true, $expires, $stamp );
				return true;
			}
		);
	}

	/**
	 * Revoke the manual access of each account. Boosty, Telegram and Patreon access is not affected.
	 *
	 * @param array<int, string> $ids   Validated HearthPulse user ids.
	 * @param string             $actor Who revokes.
	 * @param int                $now   Current time.
	 * @return array{changed: int, kept: int, missing: int}
	 * @throws RuntimeException When the database cannot be written; nothing is changed then.
	 */
	public function revoke( array $ids, string $actor, int $now ): array {
		return $this->change(
			$ids,
			$now,
			static function ( SQLite3 $db, string $id, ?string $current ) use ( $actor, $now ): bool {
				if ( null === $current ) {
					return false;
				}
				$stamp = HS_HearthPulse_Users_Store::iso( $now );
				self::run(
					$db,
					'UPDATE manual_subscription_grants SET active = 0, revoked_by = ?, revoked_at = ?, updated_at = ? WHERE user_id = ?',
					array( $actor, $stamp, $stamp, $id )
				);
				self::audit( $db, $actor, $id, $current, false, null, $stamp );
				return true;
			}
		);
	}

	/**
	 * End of access for a grant, or null for «forever».
	 *
	 * @param string      $term    Key of TERMS.
	 * @param int         $until   End for the «date» term.
	 * @param string|null $current Running access end (ISO), or null.
	 * @param int         $now     Current time.
	 * @throws InvalidArgumentException For an unknown term.
	 */
	private function expiry( string $term, int $until, ?string $current, int $now ): ?string {
		if ( 'forever' === $term ) {
			return null;
		}
		if ( 'date' === $term ) {
			return HS_HearthPulse_Users_Store::iso( $until );
		}
		if ( ! isset( self::TERMS[ $term ] ) ) {
			throw new InvalidArgumentException( 'Unknown term' );
		}
		$from = null === $current ? $now : max( $now, (int) strtotime( $current ) );
		return HS_HearthPulse_Users_Store::iso( $from + (int) $term * DAY_IN_SECONDS );
	}

	/**
	 * Apply one change per account in a single write transaction.
	 *
	 * @param array<int, string> $ids  Validated ids.
	 * @param int                $now  Current time.
	 * @param callable           $work fn( SQLite3, id, current ): bool — current is null (no running manual access),
	 *                                 'forever' or the ISO end; returns whether it changed the account.
	 * @return array{changed: int, kept: int, missing: int}
	 * @throws RuntimeException When the database cannot be written.
	 */
	private function change( array $ids, int $now, callable $work ): array {
		$result = array(
			'changed' => 0,
			'kept'    => 0,
			'missing' => 0,
		);
		try {
			$db = $this->open();
		} catch ( Exception $error ) { // SQLite3 throws plain Exception (SQLite3Exception on PHP 8.3+).
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fixed text; the caller only reads its type.
			throw new RuntimeException( self::BUSY, 0, $error );
		}
		try {
			$db->exec( 'BEGIN IMMEDIATE' );
			foreach ( array_slice( array_values( array_unique( $ids ) ), 0, self::MAX_USERS ) as $id ) {
				if ( ! self::first( $db, 'SELECT id FROM users WHERE id = ?', array( $id ) ) ) {
					++$result['missing'];
					continue;
				}
				$row     = self::first(
					$db,
					'SELECT expires_at FROM manual_subscription_grants WHERE user_id = ? AND active = 1 AND (expires_at IS NULL OR expires_at > ?)',
					array( $id, HS_HearthPulse_Users_Store::iso( $now ) )
				);
				$current = $row ? ( null === $row['expires_at'] ? 'forever' : (string) $row['expires_at'] ) : null;
				++$result[ $work( $db, $id, $current ) ? 'changed' : 'kept' ];
			}
			$db->exec( 'COMMIT' );
		} catch ( Exception $error ) {
			try {
				$db->exec( 'ROLLBACK' );
			} catch ( Exception $ignored ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch -- BEGIN itself may have failed.
			}
			$db->close();
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- fixed text; the caller only reads its type.
			throw new RuntimeException( self::BUSY, 0, $error );
		}
		$db->close();
		return $result;
	}

	/**
	 * Audit line in the shape HearthPulse's own user mutation writes.
	 *
	 * @param SQLite3     $db      Connection inside the transaction.
	 * @param string      $actor   Who.
	 * @param string      $id      Account.
	 * @param string|null $current Access before: null, 'forever' or ISO end.
	 * @param bool        $enabled Access after.
	 * @param string|null $expires End after, null for none or forever.
	 * @param string      $stamp   ISO time.
	 */
	private static function audit( SQLite3 $db, string $actor, string $id, ?string $current, bool $enabled, ?string $expires, string $stamp ): void {
		$details = array(
			'manualAccess' => array(
				'from' => array(
					'enabled'   => null !== $current,
					'expiresAt' => null === $current || 'forever' === $current ? null : $current,
				),
				'to'   => array(
					'enabled'   => $enabled,
					'expiresAt' => $expires,
				),
			),
			'via'          => 'wordpress',
		);
		self::run(
			$db,
			"INSERT INTO admin_audit_log (actor_user_id, action, entity_type, entity_id, details_json, created_at) VALUES (?, 'user.updated', 'user', ?, ?, ?)",
			array( $actor, $id, (string) wp_json_encode( $details ), $stamp )
		);
	}

	/**
	 * Read-write connection for one action. Never creates the file or changes its journal mode.
	 *
	 * @throws RuntimeException When the file cannot be written.
	 */
	private function open(): SQLite3 {
		if ( ! class_exists( 'SQLite3' ) ) {
			throw new RuntimeException( 'В PHP нет модуля SQLite3.' );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_is_writable -- SQLite opens the file itself; WP_Filesystem cannot.
		if ( ! is_file( $this->path ) || ! is_writable( $this->path ) ) {
			throw new RuntimeException( 'Нет доступа на запись к базе HearthPulse. Ничего не изменилось.' );
		}
		$db = new SQLite3( $this->path, SQLITE3_OPEN_READWRITE );
		$db->enableExceptions( true );
		// HearthPulse waits for locks too; a busy database fails the action instead of hanging the page.
		$db->busyTimeout( 5000 );
		$db->exec( 'PRAGMA foreign_keys = ON' );
		return $db;
	}

	/**
	 * Run a prepared statement.
	 *
	 * @param SQLite3                     $db     Connection.
	 * @param string                      $sql    SQL with ? placeholders.
	 * @param array<int, int|string|null> $params Values in order.
	 * @return SQLite3Result
	 * @throws RuntimeException When SQLite refuses the statement.
	 */
	private static function run( SQLite3 $db, string $sql, array $params ): SQLite3Result {
		$statement = $db->prepare( $sql );
		if ( false === $statement ) {
			throw new RuntimeException( 'Не удалось подготовить запрос к базе HearthPulse.' );
		}
		foreach ( array_values( $params ) as $index => $value ) {
			$type = null === $value ? SQLITE3_NULL : ( is_int( $value ) ? SQLITE3_INTEGER : SQLITE3_TEXT );
			$statement->bindValue( $index + 1, $value, $type );
		}
		$result = $statement->execute();
		if ( false === $result ) {
			throw new RuntimeException( 'База HearthPulse отклонила изменение.' );
		}
		return $result;
	}

	/**
	 * First row of a query, or null.
	 *
	 * @param SQLite3                $db     Connection.
	 * @param string                 $sql    SQL.
	 * @param array<int, int|string> $params Values.
	 * @return array<string, mixed>|null
	 */
	private static function first( SQLite3 $db, string $sql, array $params ): ?array {
		$row = self::run( $db, $sql, $params )->fetchArray( SQLITE3_ASSOC );
		return false === $row ? null : $row;
	}
}
