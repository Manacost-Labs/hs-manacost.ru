<?php
/**
 * «Пользователи → Роли» screens: list, new role (or clone) and delete confirmation.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Server-rendered screens. Values are escaped at output.
 */
final class HS_Roles_View {

	/** Route by the query: ?role=… edit, ?action=new, ?action=delete&role=…, otherwise the list. */
	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display routing only.
		$action = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
		$role   = isset( $_GET['role'] ) ? sanitize_key( wp_unslash( $_GET['role'] ) ) : '';
		// phpcs:enable
		echo '<div class="wrap hs-roles">';
		if ( 'new' === $action ) {
			self::new_form();
		} elseif ( 'delete' === $action && wp_roles()->is_role( $role ) ) {
			self::delete_form( $role );
		} elseif ( '' !== $role && wp_roles()->is_role( $role ) ) {
			HS_Roles_View_Edit::render( $role );
		} else {
			self::roles_list( '' !== $role );
		}
		echo '</div>';
	}

	/**
	 * Display name of a role.
	 *
	 * @param string $slug Role.
	 */
	public static function role_name( string $slug ): string {
		return translate_user_role( (string) ( wp_roles()->roles[ $slug ]['name'] ?? $slug ) );
	}

	/** Back link to the list. */
	public static function back_link(): void {
		echo '<p class="hs-roles-back"><a href="' . esc_url( HS_Roles_Admin::url() ) . '">← Все роли</a></p>';
	}

	/** Error of a refused write. */
	public static function error_notice(): void {
		if ( '' !== HS_Roles_Admin::$error ) {
			echo '<div class="notice notice-error" role="alert"><p>' . esc_html( HS_Roles_Admin::$error ) . '</p></div>';
		}
	}

	/**
	 * Success notice after a redirect.
	 *
	 * @param string $slug Role on screen.
	 */
	public static function result_notice( string $slug ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only result of the previous write.
		$notice = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		$texts  = array(
			'created'  => sprintf( 'Роль «%s» создана. Проверьте права и сохраните.', self::role_name( $slug ) ),
			'saved'    => sprintf(
				'Роль сохранена. Добавлено прав: %d, снято: %d.',
				isset( $_GET['added'] ) ? absint( $_GET['added'] ) : 0,
				isset( $_GET['removed'] ) ? absint( $_GET['removed'] ) : 0
			),
			'deleted'  => sprintf( 'Роль «%s» удалена.', isset( $_GET['deleted'] ) ? sanitize_text_field( wp_unslash( $_GET['deleted'] ) ) : '' ),
			'pruned'   => sprintf( 'Удалено неиспользуемых ролей: %d. Резервная копия сохранена для восстановления.', isset( $_GET['count'] ) ? absint( $_GET['count'] ) : 0 ),
			'restored' => sprintf( 'Восстановлено ролей из резервной копии: %d.', isset( $_GET['count'] ) ? absint( $_GET['count'] ) : 0 ),
		);
		// phpcs:enable
		if ( isset( $texts[ $notice ] ) ) {
			echo '<div class="notice notice-success is-dismissible" role="status"><p>' . esc_html( $texts[ $notice ] ) . '</p></div>';
		}
	}

	/**
	 * Roles list.
	 *
	 * @param bool $missing A role from the URL no longer exists.
	 */
	private static function roles_list( bool $missing ): void {
		require_once __DIR__ . '/table.php';
		echo '<h1 class="wp-heading-inline">Роли</h1>';
		echo ' <a href="' . esc_url( HS_Roles_Admin::url( array( 'action' => 'new' ) ) ) . '" class="page-title-action hs-roles-primary">Добавить роль</a>';
		echo '<hr class="wp-header-end">';
		self::result_notice( '' );
		self::error_notice();
		if ( $missing ) {
			echo '<div class="notice notice-warning"><p>Такой роли нет: возможно, её уже удалили.</p></div>';
		}
		echo '<p class="hs-roles-intro">Роль определяет, какие разделы админки и действия доступны пользователю. Обязательные роли сайта и роли с пользователями удалить нельзя; неиспользуемые роли можно удалить или очистить одним нажатием.</p>';
		$table = new HS_Roles_Table();
		$table->prepare_items();
		$table->display();
		self::maintenance_panel();
	}

	/** Optional prune / 1-click restore controls for unused roles. */
	private static function maintenance_panel(): void {
		$prunable = HS_Roles_Migration::prunable_roles();
		$backup   = HS_Roles_Migration::pruned_backup();
		if ( empty( $prunable ) && empty( $backup ) ) {
			return;
		}
		echo '<div class="hs-roles-maintenance">';
		if ( ! empty( $prunable ) ) {
			echo '<form method="post" class="hs-roles-maintenance__form">';
			wp_nonce_field( 'hs_roles_prune' );
			echo '<input type="hidden" name="hs_roles_action" value="prune">';
			echo '<button type="submit" class="button">' . esc_html( sprintf( 'Очистить неиспользуемые роли (%d)', count( $prunable ) ) ) . '</button>';
			echo '</form>';
		}
		if ( ! empty( $backup ) ) {
			echo '<form method="post" class="hs-roles-maintenance__form">';
			wp_nonce_field( 'hs_roles_restore_pruned' );
			echo '<input type="hidden" name="hs_roles_action" value="restore_pruned">';
			echo '<button type="submit" class="button">' . esc_html( sprintf( 'Восстановить удалённые роли (%d)', count( $backup ) ) ) . '</button>';
			echo '</form>';
		}
		echo '</div>';
	}

	/** New role or clone. */
	private static function new_form(): void {
		$posted = HS_Roles_Admin::$posted;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- preselects the source role only.
		$from = isset( $posted['from'] ) ? (string) $posted['from'] : ( isset( $_GET['from'] ) ? sanitize_key( wp_unslash( $_GET['from'] ) ) : '' );
		$from = wp_roles()->is_role( $from ) ? $from : '';
		$name = isset( $posted['name'] ) ? (string) $posted['name'] : ( '' === $from ? '' : self::role_name( $from ) . ' (копия)' );
		$slug = isset( $posted['slug'] ) ? (string) $posted['slug'] : '';
		self::back_link();
		echo '<h1>' . esc_html( '' === $from ? 'Новая роль' : 'Клонировать роль «' . self::role_name( $from ) . '»' ) . '</h1>';
		self::error_notice();
		echo '<form method="post" class="hs-roles-new" novalidate>';
		wp_nonce_field( 'hs_roles_create' );
		echo '<input type="hidden" name="hs_roles_action" value="create">';
		echo '<table class="form-table" role="presentation"><tbody>';
		echo '<tr><th scope="row"><label for="hs-roles-name">Название</label></th><td><input type="text" id="hs-roles-name" name="role_name" class="regular-text" required maxlength="60" autocomplete="off" value="' . esc_attr( $name ) . '" aria-describedby="hs-roles-name-help"><p class="description" id="hs-roles-name-help">Так роль называется в списке пользователей, например «Автор колод».</p></td></tr>';
		echo '<tr><th scope="row"><label for="hs-roles-slug">Идентификатор</label></th><td><input type="text" id="hs-roles-slug" name="role_slug" class="regular-text code" required maxlength="50" pattern="[a-z][a-z0-9_\-]{1,49}" autocomplete="off" spellcheck="false" value="' . esc_attr( $slug ) . '" aria-describedby="hs-roles-slug-help" data-hs-roles-slug><p class="description" id="hs-roles-slug-help">Латинские строчные буквы, цифры, дефис и подчёркивание. После создания не меняется.</p></td></tr>';
		echo '<tr><th scope="row"><label for="hs-roles-from">Права</label></th><td><select id="hs-roles-from" name="role_from"><option value="">Только вход в админку</option>';
		foreach ( array_keys( wp_roles()->roles ) as $role ) {
			echo '<option value="' . esc_attr( (string) $role ) . '"' . selected( $from, $role, false ) . '>' . esc_html( 'Скопировать права роли «' . self::role_name( (string) $role ) . '»' ) . '</option>';
		}
		echo '</select><p class="description">Права можно изменить сразу после создания.</p></td></tr>';
		echo '</tbody></table>';
		echo '<p class="submit"><button type="submit" class="button hs-roles-primary">Создать роль</button></p>';
		echo '</form>';
	}

	/**
	 * Delete confirmation with the exact consequence.
	 *
	 * @param string $slug Role.
	 */
	private static function delete_form( string $slug ): void {
		$name    = self::role_name( $slug );
		$blocker = HS_Roles_Store::delete_blocker( $slug );
		self::back_link();
		echo '<h1>' . esc_html( 'Удалить роль «' . $name . '»?' ) . '</h1>';
		self::error_notice();
		if ( '' !== $blocker ) {
			echo '<div class="notice notice-warning"><p>' . esc_html( $blocker ) . '</p></div>';
			echo '<p><a class="button" href="' . esc_url( HS_Roles_Admin::url() ) . '">Вернуться к ролям</a></p>';
			return;
		}
		echo '<div class="card hs-roles-confirm"><p>Идентификатор: <code>' . esc_html( $slug ) . '</code>. Пользователей с этой ролью нет.</p><p>Роль и её права будут удалены без возможности восстановления. Пользователи и материалы не затрагиваются.</p>';
		echo '<form method="post">';
		wp_nonce_field( 'hs_roles_delete_' . $slug );
		echo '<input type="hidden" name="hs_roles_action" value="delete"><input type="hidden" name="role" value="' . esc_attr( $slug ) . '">';
		echo '<p class="hs-roles-confirm__actions"><button type="submit" class="button hs-roles-danger">Удалить роль</button> <a class="button" href="' . esc_url( HS_Roles_Admin::url() ) . '">Отмена</a></p>';
		echo '</form></div>';
	}
}
