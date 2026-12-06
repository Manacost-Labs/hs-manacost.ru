<?php
/**
 * Roles list table. Loaded only on «Пользователи → Роли».
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Every role with its users, granted capabilities and the actions it allows.
 */
final class HS_Roles_Table extends WP_List_Table {

	/** Constructor. */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'role',
				'plural'   => 'roles',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'name'  => 'Роль',
			'users' => 'Пользователи',
			'caps'  => 'Права',
			'kind'  => 'Тип',
		);
	}

	/** Primary column. */
	protected function get_default_primary_column_name(): string {
		return 'name';
	}

	/** All roles, administrators first as WordPress stores them. */
	public function prepare_items(): void {
		$counts = HS_Roles_Store::counts();
		$rows   = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			$slug   = (string) $slug;
			$rows[] = array(
				'slug'  => $slug,
				'name'  => translate_user_role( (string) $role['name'] ),
				'users' => $counts[ $slug ] ?? 0,
				'caps'  => count( array_filter( (array) $role['capabilities'] ) ),
			);
		}
		$this->_column_headers = array( $this->get_columns(), array(), array(), 'name' );
		$this->items           = $rows;
	}

	/** Empty state. */
	public function no_items(): void {
		echo 'Ролей нет.';
	}

	/**
	 * Name, slug and row actions.
	 *
	 * @param array{slug: string, name: string, users: int, caps: int} $item Row.
	 */
	protected function column_name( $item ): string {
		$edit    = HS_Roles_Admin::url( array( 'role' => $item['slug'] ) );
		$actions = array(
			'edit'  => '<a href="' . esc_url( $edit ) . '">Изменить права</a>',
			'clone' => '<a href="' . esc_url(
				HS_Roles_Admin::url(
					array(
						'action' => 'new',
						'from'   => $item['slug'],
					)
				)
			) . '">Клонировать</a>',
		);
		if ( '' === HS_Roles_Store::delete_blocker( $item['slug'] ) ) {
			$actions['delete'] = '<a class="hs-roles-delete-link" href="' . esc_url(
				HS_Roles_Admin::url(
					array(
						'action' => 'delete',
						'role'   => $item['slug'],
					)
				)
			) . '">Удалить<span class="screen-reader-text"> роль «' . esc_html( $item['name'] ) . '»</span></a>';
		}
		return '<strong><a class="row-title" href="' . esc_url( $edit ) . '">' . esc_html( $item['name'] ) . '</a></strong>'
			. '<code class="hs-roles-slug">' . esc_html( $item['slug'] ) . '</code>'
			. $this->row_actions( $actions );
	}

	/**
	 * Users with the role, linked to the filtered users list.
	 *
	 * @param array{slug: string, users: int} $item Row.
	 */
	protected function column_users( $item ): string {
		if ( 0 === $item['users'] ) {
			return '<span class="hs-roles-muted">нет</span>';
		}
		return '<a href="' . esc_url( add_query_arg( 'role', $item['slug'], admin_url( 'users.php' ) ) ) . '">' . esc_html( number_format_i18n( $item['users'] ) ) . '</a>';
	}

	/**
	 * Granted capabilities.
	 *
	 * @param array{caps: int} $item Row.
	 */
	protected function column_caps( $item ): string {
		return esc_html( number_format_i18n( $item['caps'] ) );
	}

	/**
	 * Built-in, own, default for new users.
	 *
	 * @param array{slug: string} $item Row.
	 */
	protected function column_kind( $item ): string {
		if ( in_array( $item['slug'], HS_Roles_Caps::BUILTIN_ROLES, true ) ) {
			$kind = 'Встроенная';
		} elseif ( in_array( $item['slug'], HS_Roles_Caps::PROTECTED_ROLES, true ) ) {
			$kind = 'Обязательная';
		} else {
			$kind = 'Своя';
		}
		if ( ! empty( get_option( 'users_can_register' ) ) && get_option( 'default_role' ) === $item['slug'] ) {
			$kind .= '<br><span class="hs-roles-muted">для новых пользователей</span>';
		}
		return $kind;
	}
}
