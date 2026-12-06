<?php
/**
 * Admin controller for «Пользователи → Статистика».
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the statistics submenu screen, gathers period/author datasets and delegates rendering.
 *
 * @phpstan-type EditorStatsRow array{
 *     user_id: int,
 *     display_name: string,
 *     user_login: string,
 *     role_label: string,
 *     active_days: int,
 *     total_seconds: int,
 *     avg_per_active_day: int,
 *     avg_per_calendar_day: int,
 *     today_seconds: int,
 *     last_ping_ts: int,
 *     daily_breakdown: array<string, int>,
 *     published_count: int
 * }
 */
final class HS_Editor_Activity_Stats_Admin {

	public const PAGE_SLUG = 'hs-editor-stats';
	public const PER_PAGE  = 25;

	/**
	 * Admin screen hook suffix.
	 *
	 * @var string
	 */
	private static string $hook_suffix = '';

	/**
	 * Registers admin menu and asset hooks.
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_menu' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
	}

	/**
	 * Registers «Статистика» under «Пользователи» (or «Профиль» for authors without edit_users).
	 */
	public static function add_menu(): void {
		self::$hook_suffix = (string) add_users_page(
			'Статистика работы и публикаций',
			'Статистика',
			'edit_posts',
			self::PAGE_SLUG,
			array( self::class, 'render_page' )
		);
	}

	/**
	 * Builds a canonical URL to the statistics screen with preserved filters.
	 *
	 * @param int $days    Period in days.
	 * @param int $user_id Selected user ID, or 0 for all users.
	 * @param int $paged   Page number for the published articles list.
	 */
	public static function page_url( int $days = 30, int $user_id = 0, int $paged = 1 ): string {
		$parent = current_user_can( 'edit_users' ) ? 'users.php' : 'profile.php';
		$args   = array(
			'page' => self::PAGE_SLUG,
			'days' => HS_Editor_Activity_Store::normalize_period( $days ),
		);
		if ( $user_id > 0 ) {
			$args['user_id'] = $user_id;
		}
		if ( $paged > 1 ) {
			$args['paged'] = $paged;
		}
		return add_query_arg( $args, admin_url( $parent ) );
	}

	/**
	 * Enqueues scoped stylesheet only on the statistics screen.
	 *
	 * @param string $hook_suffix Current admin screen hook suffix.
	 */
	public static function enqueue_assets( string $hook_suffix ): void {
		if ( '' === self::$hook_suffix || self::$hook_suffix !== $hook_suffix ) {
			return;
		}
		$file    = __DIR__ . '/stats.css';
		$version = file_exists( $file ) ? (string) filemtime( $file ) : '1.0.0';
		wp_enqueue_style( 'hs-editor-activity-stats', plugins_url( 'stats.css', __FILE__ ), array(), $version );
	}

	/**
	 * Renders the statistics page.
	 */
	public static function render_page(): void {
		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_die( esc_html( 'Недостаточно прав для просмотра статистики.' ), '', array( 'response' => 403 ) );
		}

		$can_list_all = current_user_can( 'list_users' );
		$days         = HS_Editor_Activity_Store::normalize_period( self::read_query_int( 'days', 30 ) );
		$paged        = max( 1, self::read_query_int( 'paged', 1 ) );
		$selected_id  = $can_list_all ? self::read_query_int( 'user_id', 0 ) : get_current_user_id();

		$users     = $can_list_all ? self::list_editorial_users() : self::single_user_list( get_current_user_id() );
		$valid_ids = array_map(
			static function ( WP_User $user ): int {
				return (int) $user->ID;
			},
			$users
		);

		if ( $selected_id > 0 && ! in_array( $selected_id, $valid_ids, true ) ) {
			$fallback_user = get_userdata( $selected_id );
			if ( $can_list_all && $fallback_user instanceof WP_User ) {
				$users[]     = $fallback_user;
				$valid_ids[] = $selected_id;
			} else {
				$selected_id = $can_list_all ? 0 : get_current_user_id();
			}
		}

		$row_users = $users;
		if ( $selected_id > 0 ) {
			$row_users = array_values(
				array_filter(
					$users,
					static function ( WP_User $user ) use ( $selected_id ): bool {
						return (int) $user->ID === $selected_id;
					}
				)
			);
		}
		$filtered     = self::build_user_rows( $row_users, $days );
		$kpis         = self::build_kpis( $filtered );
		$author_scope = ( 0 === $selected_id && $can_list_all ) ? $valid_ids : array();
		$articles     = HS_Editor_Activity_Store::get_published_posts( $selected_id, $days, self::PER_PAGE, $paged, null, $author_scope );
		$base_file    = current_user_can( 'edit_users' ) ? 'users.php' : 'profile.php';

		HS_Editor_Activity_Stats_View::render(
			array(
				'can_list_all' => $can_list_all,
				'days'         => $days,
				'selected_id'  => $selected_id,
				'paged'        => $paged,
				'users'        => $users,
				'rows'         => $filtered,
				'kpis'         => $kpis,
				'articles'     => $articles,
				'form_action'  => admin_url( $base_file ),
			)
		);
	}

	/**
	 * Builds sorted per-user summary rows with batch-loaded meta and article counts.
	 *
	 * @param array<int, WP_User> $users Users to include.
	 * @param int                 $days  Period in days.
	 * @return array<int, array<string, mixed>>
	 * @phpstan-return list<EditorStatsRow>
	 */
	public static function build_user_rows( array $users, int $days ): array {
		$user_ids = array_values(
			array_map(
				static function ( WP_User $user ): int {
					return (int) $user->ID;
				},
				$users
			)
		);
		if ( ! empty( $user_ids ) ) {
			update_meta_cache( 'user', $user_ids );
		}

		$counts = HS_Editor_Activity_Store::batch_published_counts( $user_ids, $days );
		$rows   = array();

		foreach ( $users as $user ) {
			$uid       = (int) $user->ID;
			$user_days = HS_Editor_Activity_Store::get_days( $uid );
			$summary   = HS_Editor_Activity_Store::summarize_days( $user_days, $days );
			$rows[]    = array(
				'user_id'              => $uid,
				'display_name'         => (string) $user->display_name,
				'user_login'           => (string) $user->user_login,
				'role_label'           => self::primary_role_label( $user ),
				'active_days'          => $summary['active_days'],
				'total_seconds'        => $summary['total_seconds'],
				'avg_per_active_day'   => $summary['avg_per_active_day'],
				'avg_per_calendar_day' => $summary['avg_per_calendar_day'],
				'today_seconds'        => $summary['today_seconds'],
				'last_ping_ts'         => HS_Editor_Activity_Store::get_last_ping_ts( $uid ),
				'daily_breakdown'      => HS_Editor_Activity_Store::get_period_days_breakdown( $user_days, $days ),
				'published_count'      => $counts[ $uid ] ?? 0,
			);
		}

		usort(
			$rows,
			static function ( array $a, array $b ): int {
				$by_time = $b['total_seconds'] <=> $a['total_seconds'];
				if ( 0 !== $by_time ) {
					return $by_time;
				}
				$by_posts = $b['published_count'] <=> $a['published_count'];
				if ( 0 !== $by_posts ) {
					return $by_posts;
				}
				return strcasecmp( $a['display_name'], $b['display_name'] );
			}
		);

		return $rows;
	}

	/**
	 * Aggregates summary KPI values across the displayed user rows.
	 *
	 * @param array<int, array<string, mixed>> $rows User rows.
	 * @phpstan-param list<EditorStatsRow> $rows
	 * @return array{active_authors: int, total_seconds: int, avg_per_active_day: int, published_count: int}
	 */
	public static function build_kpis( array $rows ): array {
		$active_authors    = 0;
		$total_seconds     = 0;
		$total_active_days = 0;
		$published_count   = 0;

		foreach ( $rows as $row ) {
			if ( $row['total_seconds'] > 0 || $row['published_count'] > 0 ) {
				++$active_authors;
			}
			$total_seconds     += $row['total_seconds'];
			$total_active_days += $row['active_days'];
			$published_count   += $row['published_count'];
		}

		return array(
			'active_authors'     => $active_authors,
			'total_seconds'      => $total_seconds,
			'avg_per_active_day' => $total_active_days > 0 ? (int) round( $total_seconds / $total_active_days ) : 0,
			'published_count'    => $published_count,
		);
	}

	/**
	 * Lists editorial users (`edit_posts`) for the report.
	 *
	 * @return list<WP_User>
	 */
	private static function list_editorial_users(): array {
		$query = new WP_User_Query(
			array(
				'capability' => array( 'edit_posts' ),
				'orderby'    => 'display_name',
				'order'      => 'ASC',
				'number'     => 200,
			)
		);

		$users = array();
		foreach ( $query->get_results() as $user ) {
			if ( $user instanceof WP_User ) {
				$users[] = $user;
			}
		}
		return $users;
	}

	/**
	 * Returns a one-element list for the current user.
	 *
	 * @param int $user_id User ID.
	 * @return list<WP_User>
	 */
	private static function single_user_list( int $user_id ): array {
		$user = get_userdata( $user_id );
		return $user instanceof WP_User ? array( $user ) : array();
	}

	/**
	 * Returns the localized display name of a user's primary WordPress role.
	 *
	 * @param WP_User $user WordPress user.
	 */
	private static function primary_role_label( WP_User $user ): string {
		$slug = isset( $user->roles[0] ) ? (string) $user->roles[0] : '';
		if ( '' === $slug ) {
			return '—';
		}
		$wp_roles = wp_roles();
		$name     = $wp_roles->roles[ $slug ]['name'] ?? $slug;
		return translate_user_role( (string) $name );
	}

	/**
	 * Reads a positive integer query parameter safely.
	 *
	 * @param string $key      Query key.
	 * @param int    $fallback Fallback value.
	 */
	private static function read_query_int( string $key, int $fallback ): int {
		$val = filter_input( INPUT_GET, $key, FILTER_VALIDATE_INT );
		return is_int( $val ) && $val > 0 ? $val : $fallback;
	}
}
