<?php
/**
 * Compact active-work and published-article columns on the «Пользователи» list table.
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Adds batch-loaded work-time and 30-day article count columns to `users.php`.
 */
final class HS_Editor_Activity_Columns {

	public const COL_WORK_TIME = 'hs_work_time';
	public const COL_ARTICLES  = 'hs_published_30d';

	/**
	 * Per-request batch cache of 30-day published post counts keyed by user ID.
	 *
	 * @var array<int, int>|null
	 */
	private static ?array $batch_counts = null;

	/**
	 * Registers list-table hooks for `users.php`.
	 */
	public static function register(): void {
		add_filter( 'manage_users_columns', array( self::class, 'add_columns' ) );
		add_filter( 'manage_users_custom_column', array( self::class, 'render_column' ), 10, 3 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_styles' ) );
	}

	/**
	 * Resets per-request cache (used by tests).
	 */
	public static function reset_cache(): void {
		self::$batch_counts = null;
	}

	/**
	 * Appends the two columns when the viewer has `list_users`.
	 *
	 * @param array<string, string> $columns Existing columns.
	 * @return array<string, string>
	 */
	public static function add_columns( array $columns ): array {
		if ( ! current_user_can( 'list_users' ) ) {
			return $columns;
		}

		$columns[ self::COL_WORK_TIME ] = 'Работа в WP (≈/день)';
		$columns[ self::COL_ARTICLES ]  = 'Статьи (30 дн.)';
		return $columns;
	}

	/**
	 * Renders custom column cell HTML for a user row.
	 *
	 * @param string $output      Existing output.
	 * @param string $column_name Column identifier.
	 * @param int    $user_id     Row user ID.
	 */
	public static function render_column( string $output, string $column_name, int $user_id ): string {
		if ( ! current_user_can( 'list_users' ) ) {
			return $output;
		}
		if ( self::COL_WORK_TIME !== $column_name && self::COL_ARTICLES !== $column_name ) {
			return $output;
		}

		self::prime_batch_cache( $user_id );

		if ( self::COL_WORK_TIME === $column_name ) {
			return self::render_work_time_cell( $user_id );
		}

		return self::render_articles_cell( $user_id );
	}

	/**
	 * Enqueues scoped column styles on `users.php` only.
	 *
	 * @param string $hook_suffix Current admin screen hook.
	 */
	public static function enqueue_styles( string $hook_suffix ): void {
		if ( 'users.php' !== $hook_suffix || ! current_user_can( 'list_users' ) ) {
			return;
		}
		$file    = __DIR__ . '/stats.css';
		$version = file_exists( $file ) ? (string) filemtime( $file ) : '1.0.0';
		wp_enqueue_style( 'hs-editor-activity-stats', plugins_url( 'stats.css', __FILE__ ), array(), $version );
	}

	/**
	 * Primes user meta cache and 30-day article counts for all visible rows in ONE query.
	 *
	 * @param int $fallback_user_id Current row user ID when list table is unavailable.
	 */
	private static function prime_batch_cache( int $fallback_user_id ): void {
		if ( null !== self::$batch_counts ) {
			return;
		}

		$user_ids = self::visible_list_table_user_ids();
		if ( empty( $user_ids ) && $fallback_user_id > 0 ) {
			$user_ids = array( $fallback_user_id );
		}

		if ( ! empty( $user_ids ) ) {
			update_meta_cache( 'user', $user_ids );
		}

		self::$batch_counts = HS_Editor_Activity_Store::batch_published_counts( $user_ids, 30 );
	}

	/**
	 * Extracts all user IDs currently loaded in WP_Users_List_Table.
	 *
	 * @return list<int>
	 */
	private static function visible_list_table_user_ids(): array {
		global $wp_list_table;

		if ( ! is_object( $wp_list_table ) || ! isset( $wp_list_table->items ) || ! is_array( $wp_list_table->items ) ) {
			return array();
		}

		$ids = array();
		foreach ( $wp_list_table->items as $item ) {
			if ( $item instanceof WP_User && $item->ID > 0 ) {
				$ids[] = (int) $item->ID;
			}
		}
		return $ids;
	}

	/**
	 * Formats the active work-time cell for one user.
	 *
	 * @param int $user_id User ID.
	 */
	private static function render_work_time_cell( int $user_id ): string {
		$summary = HS_Editor_Activity_Store::summarize_days( HS_Editor_Activity_Store::get_days( $user_id ), 30 );
		if ( $summary['active_days'] <= 0 && $summary['today_seconds'] <= 0 ) {
			return '<span class="hs-editor-col-empty">—</span>';
		}

		$avg   = HS_Editor_Activity_Store::format_duration( $summary['avg_per_active_day'] );
		$today = HS_Editor_Activity_Store::format_duration( $summary['today_seconds'] );

		$html  = '<span class="hs-editor-col-primary">' . esc_html( $avg ) . ' / дн</span>';
		$html .= '<span class="hs-editor-col-sub">сегодня: ' . esc_html( $today ) . '</span>';
		return $html;
	}

	/**
	 * Formats the 30-day published articles cell linking to «Пользователи → Статистика».
	 *
	 * @param int $user_id User ID.
	 */
	private static function render_articles_cell( int $user_id ): string {
		$count = self::$batch_counts[ $user_id ] ?? 0;
		$url   = HS_Editor_Activity_Stats_Admin::page_url( 30, $user_id );
		$label = sprintf( 'Открыть статистику статей пользователя (опубликовано за 30 дней: %d)', $count );

		return '<a class="hs-editor-col-count" href="' . esc_url( $url ) . '" aria-label="' . esc_attr( $label ) . '">'
			. esc_html( (string) $count )
			. '</a>';
	}
}
