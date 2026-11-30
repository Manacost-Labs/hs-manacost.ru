<?php
/**
 * Application records for the admin screens and the WordPress privacy tools.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Reads, updates and deletes rows of the applications table. Used by HS_Jobs_Applications.
 */
trait HS_Jobs_Application_Records {

	/**
	 * Applications page for the admin list.
	 *
	 * @param array{status?: string, vacancy?: int|null, search?: string, order?: string, per_page?: int, page?: int} $args Filters.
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
		if ( isset( $args['vacancy'] ) ) {
			$where[]  = 'vacancy_id = %d';
			$params[] = (int) $args['vacancy'];
		}
		$search = trim( (string) ( $args['search'] ?? '' ) );
		if ( '' !== $search ) {
			$like    = '%' . $wpdb->esc_like( $search ) . '%';
			$where[] = '( name LIKE %s OR telegram LIKE %s OR email LIKE %s OR about LIKE %s OR note LIKE %s )';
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
	 * One application.
	 *
	 * @param int $id Application ID.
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
	 * Change status and/or the internal note.
	 *
	 * @param array<int|string, mixed> $ids    Application IDs.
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
	 * Delete applications.
	 *
	 * @param array<int|string, mixed> $ids Application IDs.
	 * @return int Deleted rows.
	 */
	public static function delete( array $ids ): int {
		global $wpdb;
		$deleted = 0;
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			return 0;
		}
		foreach ( array_values( array_filter( array_map( 'intval', $ids ) ) ) as $id ) {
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

	/**
	 * Applications per vacancy: total (without spam) and new.
	 *
	 * @return array<int, array{total: int, new: int}>
	 */
	public static function vacancy_counts(): array {
		global $wpdb;
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$cache = array();
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			return $cache;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- owned table, small grouped count.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT vacancy_id, COUNT(*) AS total, SUM(status = %s) AS fresh FROM %i WHERE status <> %s GROUP BY vacancy_id', 'new', self::table(), 'spam' ), ARRAY_A );
		foreach ( (array) $rows as $row ) {
			$cache[ (int) $row['vacancy_id'] ] = array(
				'total' => (int) $row['total'],
				'new'   => (int) $row['fresh'],
			);
		}
		return $cache;
	}

	/** Suggested text for «Settings → Privacy». */
	public static function privacy_policy(): void {
		if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
			wp_add_privacy_policy_content(
				'Вакансии Манакоста',
				'<p>Когда вы откликаетесь на вакансию, мы сохраняем имя или ник, Telegram, а также e-mail, ссылку на работы и рассказ о себе, если вы их указали. Эти данные видят только администраторы сайта, чтобы связаться с вами по отклику. Отклик хранится не дольше ' . self::RETENTION_DAYS . ' дней, затем удаляется автоматически. Удалить отклик раньше можно по запросу.</p>'
			);
		}
	}

	/**
	 * Register the personal data exporter.
	 *
	 * @param array<string, mixed> $exporters Exporters.
	 * @return array<string, mixed>
	 */
	public static function exporters( array $exporters ): array {
		$exporters['hs-manacost-jobs'] = array(
			'exporter_friendly_name' => 'Отклики на вакансии',
			'callback'               => array( self::class, 'export' ),
		);
		return $exporters;
	}

	/**
	 * Register the personal data eraser.
	 *
	 * @param array<string, mixed> $erasers Erasers.
	 * @return array<string, mixed>
	 */
	public static function erasers( array $erasers ): array {
		$erasers['hs-manacost-jobs'] = array(
			'eraser_friendly_name' => 'Отклики на вакансии',
			'callback'             => array( self::class, 'erase' ),
		);
		return $erasers;
	}

	/**
	 * Rows that belong to an e-mail address.
	 *
	 * @param string $email Address.
	 * @return list<array<string, mixed>>
	 */
	private static function by_email( string $email ): array {
		global $wpdb;
		$email = strtolower( sanitize_email( $email ) );
		if ( '' === $email || self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			return array();
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- owned table, privacy request.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE email = %s ORDER BY id', self::table(), $email ), ARRAY_A );
		return is_array( $rows ) ? array_values( $rows ) : array();
	}

	/**
	 * Personal data export.
	 *
	 * @param string $email Address.
	 * @return array{data: list<array<string, mixed>>, done: bool}
	 */
	public static function export( string $email ): array {
		$items = array();
		foreach ( self::by_email( $email ) as $row ) {
			$fields = array();
			foreach ( array(
				'vacancy_title' => 'Вакансия',
				'name'          => 'Имя',
				'telegram'      => 'Telegram',
				'email'         => 'E-mail',
				'portfolio'     => 'Ссылка на работы',
				'about'         => 'О себе',
				'created_at'    => 'Отправлен (UTC)',
			) as $key => $label ) {
				if ( '' !== (string) $row[ $key ] ) {
					$fields[] = array(
						'name'  => $label,
						'value' => (string) $row[ $key ],
					);
				}
			}
			$items[] = array(
				'group_id'    => 'hs-jobs-applications',
				'group_label' => 'Отклики на вакансии',
				'item_id'     => 'hs-jobs-application-' . $row['id'],
				'data'        => $fields,
			);
		}
		return array(
			'data' => $items,
			'done' => true,
		);
	}

	/**
	 * Personal data erasure.
	 *
	 * @param string $email Address.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase( string $email ): array {
		$removed = self::delete( array_map( 'intval', array_column( self::by_email( $email ), 'id' ) ) );
		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
