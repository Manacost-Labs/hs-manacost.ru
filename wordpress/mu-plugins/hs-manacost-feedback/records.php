<?php
/**
 * Feedback records for the admin screens, retention and the privacy policy text.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads, updates and deletes rows of the feedback table. Used by HS_Feedback.
 */
trait HS_Feedback_Records {

	/**
	 * Page of messages for the admin list.
	 *
	 * @param array{status?: string, kind?: string, search?: string, order?: string, per_page?: int, page?: int} $args Filters.
	 * @return array{items: list<array<string, mixed>>, total: int}
	 */
	public static function query( array $args ): array {
		global $wpdb;
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			return array(
				'items' => array(),
				'total' => 0,
			);
		}
		$where  = array( '1=1' );
		$params = array( self::table() );
		$status = (string) ( $args['status'] ?? '' );
		if ( isset( self::STATUSES[ $status ] ) ) {
			$where[]  = 'status = %s';
			$params[] = $status;
		} else {
			$where[]  = 'status <> %s';
			$params[] = 'spam';
		}
		$kind = (string) ( $args['kind'] ?? '' );
		if ( isset( self::KINDS[ $kind ] ) ) {
			$where[]  = 'kind = %s';
			$params[] = $kind;
		}
		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '( title LIKE %s OR body LIKE %s OR telegram LIKE %s OR page_url LIKE %s OR note LIKE %s )';
			$params  = array_merge( $params, array( $like, $like, $like, $like, $like ) );
		}
		$per_page = max( 1, min( 100, (int) ( $args['per_page'] ?? 20 ) ) );
		$page     = max( 1, (int) ( $args['page'] ?? 1 ) );
		$order    = 'asc' === strtolower( (string) ( $args['order'] ?? 'desc' ) ) ? 'ASC' : 'DESC';
		$sql      = implode( ' AND ', $where );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- owned table; $sql holds only placeholders passed as an array, $order is a safelisted keyword.
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE $sql", $params ) );
		$rows  = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM %i WHERE $sql ORDER BY created_at $order, id $order LIMIT %d OFFSET %d", array_merge( $params, array( $per_page, ( $page - 1 ) * $per_page ) ) ),
			ARRAY_A
		);
		// phpcs:enable
		return array(
			'items' => is_array( $rows ) ? array_values( $rows ) : array(),
			'total' => $total,
		);
	}

	/**
	 * One message.
	 *
	 * @param int $id Message ID.
	 * @return array<string, mixed>|null
	 */
	public static function get( int $id ): ?array {
		global $wpdb;
		if ( $id < 1 || self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			return null;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- owned table, fresh read.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ), ARRAY_A );
		return is_array( $row ) ? $row : null;
	}

	/**
	 * Attachments of a row.
	 *
	 * @param array<string, mixed> $row Message.
	 * @return list<array<string, mixed>>
	 */
	public static function files_of( array $row ): array {
		$files = json_decode( (string) ( $row['files'] ?? '' ), true );
		return is_array( $files ) ? array_values( array_filter( $files, 'is_array' ) ) : array();
	}

	/**
	 * Change status and/or the internal note.
	 *
	 * @param array<int|string, mixed> $ids    Message IDs.
	 * @param array<string, string>    $fields status and/or note.
	 * @return int Updated rows.
	 */
	public static function update( array $ids, array $fields ): int {
		global $wpdb;
		$ids  = array_values( array_filter( array_map( 'intval', $ids ) ) );
		$data = array();
		if ( isset( $fields['status'] ) && isset( self::STATUSES[ $fields['status'] ] ) ) {
			$data['status'] = $fields['status'];
		}
		if ( isset( $fields['note'] ) ) {
			$data['note'] = mb_substr( sanitize_textarea_field( $fields['note'] ), 0, 2000 );
		}
		if ( ! $ids || ! $data || self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			return 0;
		}
		$data['updated_at'] = gmdate( 'Y-m-d H:i:s' );
		$updated            = 0;
		foreach ( $ids as $id ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- owned table.
			$updated += (int) $wpdb->update( self::table(), $data, array( 'id' => $id ), null, array( '%d' ) );
		}
		return $updated;
	}

	/**
	 * Delete messages together with their files.
	 *
	 * @param array<int|string, mixed> $ids Message IDs.
	 * @return int Deleted rows.
	 */
	public static function delete( array $ids ): int {
		global $wpdb;
		$deleted = 0;
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			return 0;
		}
		foreach ( array_values( array_filter( array_map( 'intval', $ids ) ) ) as $id ) {
			$row = self::get( $id );
			if ( ! $row ) {
				continue;
			}
			HS_Feedback_Files::delete( self::files_of( $row ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- owned table.
			$deleted += (int) $wpdb->delete( self::table(), array( 'id' => $id ), array( '%d' ) );
		}
		return $deleted;
	}

	/**
	 * Count by status.
	 *
	 * @return array<string, int>
	 */
	public static function status_counts(): array {
		global $wpdb;
		$counts = array_fill_keys( array_keys( self::STATUSES ), 0 );
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			return $counts;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- owned table, small grouped count.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', self::table() ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			if ( isset( $counts[ $row['status'] ] ) ) {
				$counts[ $row['status'] ] = (int) $row['n'];
			}
		}
		return $counts;
	}

	/** Bytes of all stored attachments, for the quota. */
	public static function stored_bytes(): int {
		global $wpdb;
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- owned table, fresh sum for the quota.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(SUM(files_bytes), 0) FROM %i', self::table() ) );
	}

	/**
	 * Daily retention: drop old messages and spam, and remove attachments past their own, shorter period.
	 *
	 * @return int Messages deleted.
	 */
	public static function expire(): int {
		global $wpdb;
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			return 0;
		}
		$now = time();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- owned table retention.
		$old     = $wpdb->get_col(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE created_at < %s OR ( status = %s AND created_at < %s ) LIMIT 500',
				self::table(),
				gmdate( 'Y-m-d H:i:s', $now - self::RETENTION_DAYS * DAY_IN_SECONDS ),
				'spam',
				gmdate( 'Y-m-d H:i:s', $now - self::SPAM_DAYS * DAY_IN_SECONDS )
			)
		);
		$deleted = self::delete( (array) $old );
		$stale   = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM %i WHERE files_bytes > 0 AND created_at < %s LIMIT 500',
				self::table(),
				gmdate( 'Y-m-d H:i:s', $now - HS_Feedback_Files::RETENTION_DAYS * DAY_IN_SECONDS )
			),
			ARRAY_A
		);
		foreach ( (array) $stale as $row ) {
			$files = self::files_of( $row );
			HS_Feedback_Files::delete( $files );
			foreach ( $files as $i => $file ) {
				$files[ $i ]['expired'] = true;
			}
			$wpdb->update(
				self::table(),
				array(
					'files'       => (string) wp_json_encode( $files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
					'files_bytes' => 0,
				),
				array( 'id' => (int) $row['id'] ),
				array( '%s', '%d' ),
				array( '%d' )
			);
		}
		// phpcs:enable
		return $deleted;
	}

	/** Suggested text for «Settings → Privacy». */
	public static function privacy_policy(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				'Обратная связь Манакоста',
				'<p>Когда вы сообщаете об ошибке или предлагаете идею, мы сохраняем текст сообщения, ссылку на страницу, прикреплённые файлы и Telegram, если вы его указали. Для сообщений об ошибке с вашего согласия мы также сохраняем название браузера и размер экрана. Эти данные видят только администраторы сайта. Файлы удаляются через ' . HS_Feedback_Files::RETENTION_DAYS . ' дней, сообщение — через ' . self::RETENTION_DAYS . ' дней. Удалить сообщение раньше можно по запросу.</p>'
			);
		}
	}
}
