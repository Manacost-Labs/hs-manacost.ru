<?php
/**
 * Role editor: name and capabilities grouped by area, with a filter box.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Capability editor of one role.
 */
final class HS_Roles_View_Edit {

	/**
	 * Editor screen.
	 *
	 * @param string $slug Role.
	 */
	public static function render( string $slug ): void {
		$role    = wp_roles()->roles[ $slug ];
		$posted  = HS_Roles_Admin::$posted;
		$name    = isset( $posted['name'] ) ? (string) $posted['name'] : HS_Roles_View::role_name( $slug );
		$stored  = (array) $role['capabilities'];
		$caps    = isset( $posted['granted'] ) ? array_fill_keys( (array) $posted['granted'], true ) + array_filter( $stored, static fn( $grant ) => false === $grant ) : $stored;
		$groups  = HS_Roles_Caps::catalogue( $caps, $slug );
		$total   = array_sum( array_map( 'count', $groups ) );
		$granted = count( array_filter( $stored ) );
		$users   = HS_Roles_Store::counts()[ $slug ] ?? 0;

		HS_Roles_View::back_link();
		echo '<h1 class="wp-heading-inline">' . esc_html( 'Роль «' . HS_Roles_View::role_name( $slug ) . '»' ) . '</h1>';
		echo ' <a class="page-title-action" href="' . esc_url(
			HS_Roles_Admin::url(
				array(
					'action' => 'new',
					'from'   => $slug,
				)
			)
		) . '">Клонировать</a>';
		echo '<hr class="wp-header-end">';
		HS_Roles_View::result_notice( $slug );
		HS_Roles_View::error_notice();
		self::summary( $slug, $users, $granted, $total );

		echo '<form method="post" class="hs-roles-edit" data-hs-roles-form>';
		wp_nonce_field( 'hs_roles_save_' . $slug );
		echo '<input type="hidden" name="hs_roles_action" value="save"><input type="hidden" name="role" value="' . esc_attr( $slug ) . '">';
		echo '<table class="form-table" role="presentation"><tbody><tr><th scope="row"><label for="hs-roles-name">Название</label></th><td>';
		echo '<input type="text" id="hs-roles-name" name="role_name" class="regular-text" required maxlength="60" value="' . esc_attr( $name ) . '" aria-describedby="hs-roles-name-help">';
		echo '<p class="description" id="hs-roles-name-help">Идентификатор <code>' . esc_html( $slug ) . '</code> не меняется.</p></td></tr></tbody></table>';

		echo '<h2 class="hs-roles-heading">Права</h2>';
		self::toolbar( $total );
		echo '<div class="hs-roles-groups" id="hs-roles-groups-list">';
		foreach ( $groups as $group => $rows ) {
			self::group( (string) $group, $rows );
		}
		echo '<p class="hs-roles-empty" hidden data-hs-roles-empty>Ничего не найдено. Измените запрос или снимите «Только включённые».</p>';
		echo '</div>';

		$typed = isset( $posted['typed'] ) ? (string) $posted['typed'] : '';
		echo '<div class="hs-roles-typed"><label for="hs-roles-new-caps">Добавить право, которого нет в списке</label>';
		echo '<input type="text" id="hs-roles-new-caps" name="new_caps" class="regular-text code" value="' . esc_attr( $typed ) . '" spellcheck="false" autocomplete="off" aria-describedby="hs-roles-new-caps-help">';
		echo '<p class="description" id="hs-roles-new-caps-help">Техническое имя, например <code>view_reports</code>. Несколько — через пробел или запятую.</p></div>';

		echo '<div class="hs-roles-savebar"><button type="submit" class="button hs-roles-primary">Сохранить роль</button>';
		echo '<span class="hs-roles-dirty" data-hs-roles-dirty hidden>Есть несохранённые изменения</span></div>';
		echo '</form>';
	}

	/**
	 * One line about the role and the rules that apply to it.
	 *
	 * @param string $slug    Role.
	 * @param int    $users   Users with the role.
	 * @param int    $granted Granted capabilities.
	 * @param int    $total   Capabilities in the catalogue.
	 */
	private static function summary( string $slug, int $users, int $granted, int $total ): void {
		echo '<p class="hs-roles-meta">' . esc_html( sprintf( 'Пользователей: %d · Включено прав: %d из %d', $users, $granted, $total ) ) . '</p>';
		if ( 'administrator' === $slug ) {
			echo '<div class="notice notice-info inline"><p>Права ' . esc_html( implode( ', ', HS_Roles_Caps::ADMIN_LOCKED ) ) . ' у администратора не снимаются: без них никто не сможет управлять пользователями и ролями, а колоды администраторов перестанут попадать в ленту.</p></div>';
		}
		if ( 'author' === $slug ) {
			echo '<div class="notice notice-info inline"><p>«Кабинет автора» оставляет в меню только Записи, Колоды, Медиафайлы и Шорткоды, показывает только свои материалы и запрещает удаление. Без права «Публиковать колоды в ленту» колоды автора попадают только в скрытый пул.</p></div>';
		}
	}

	/**
	 * Filter box with a live count.
	 *
	 * @param int $total Capabilities in the catalogue.
	 */
	private static function toolbar( int $total ): void {
		echo '<div class="hs-roles-toolbar" role="search">';
		echo '<label class="hs-roles-toolbar__search" for="hs-roles-filter"><span>Найти право</span><input type="search" id="hs-roles-filter" placeholder="Например, колод или upload" autocomplete="off" spellcheck="false" aria-controls="hs-roles-groups-list"></label>';
		echo '<label class="hs-roles-toolbar__only"><input type="checkbox" id="hs-roles-only-on"> Только включённые</label>';
		echo '<span class="hs-roles-toolbar__count" aria-live="polite" data-hs-roles-count>' . esc_html( sprintf( 'Показано прав: %d', $total ) ) . '</span>';
		echo '</div>';
	}

	/**
	 * One area as a disclosure with its capabilities.
	 *
	 * @param string                                                                        $group Area key.
	 * @param list<array{cap: string, label: string, on: bool, denied: bool, locked: bool}> $rows  Capabilities.
	 */
	private static function group( string $group, array $rows ): void {
		list( $title, $open ) = HS_Roles_Labels::GROUPS[ $group ];
		$on                   = count( array_filter( array_column( $rows, 'on' ) ) );
		echo '<details class="hs-roles-group" data-hs-roles-group' . ( $open ? ' open' : '' ) . ' id="hs-roles-group-' . esc_attr( $group ) . '">';
		echo '<summary><span class="hs-roles-group__title">' . esc_html( $title ) . '</span> <span class="hs-roles-group__count" data-hs-roles-group-count>' . esc_html( sprintf( '%d из %d', $on, count( $rows ) ) ) . '</span></summary>';
		echo '<div class="hs-roles-group__body"><p class="hs-roles-group__actions"><button type="button" class="button-link" data-hs-roles-all>Включить все</button><span aria-hidden="true"> · </span><button type="button" class="button-link" data-hs-roles-none>Снять все</button></p>';
		echo '<ul class="hs-roles-caps">';
		foreach ( $rows as $row ) {
			self::row( $row );
		}
		echo '</ul></div></details>';
	}

	/**
	 * One capability: checkbox, Russian name, technical name.
	 *
	 * @param array{cap: string, label: string, on: bool, denied: bool, locked: bool} $row Capability.
	 */
	private static function row( array $row ): void {
		$id   = 'hs-roles-cap-' . substr( md5( $row['cap'] ), 0, 12 );
		$text = mb_strtolower( $row['label'] . ' ' . $row['cap'] );
		echo '<li class="hs-roles-cap' . ( $row['locked'] ? ' is-locked' : '' ) . '" data-hs-roles-text="' . esc_attr( $text ) . '">';
		if ( $row['locked'] ) {
			echo '<input type="hidden" name="caps[]" value="' . esc_attr( $row['cap'] ) . '">';
		}
		echo '<input type="checkbox" id="' . esc_attr( $id ) . '"' . ( $row['locked'] ? '' : ' name="caps[]"' ) . ' value="' . esc_attr( $row['cap'] ) . '"' . checked( $row['on'] || $row['locked'], true, false ) . disabled( $row['locked'], true, false ) . '>';
		echo '<label for="' . esc_attr( $id ) . '"><span class="hs-roles-cap__label">' . esc_html( $row['label'] ) . '</span> <code>' . esc_html( $row['cap'] ) . '</code>';
		if ( $row['denied'] ) {
			echo ' <span class="hs-roles-cap__note">явно запрещено</span>';
		}
		if ( $row['locked'] ) {
			echo ' <span class="hs-roles-cap__note">нельзя снять</span>';
		}
		echo '</label></li>';
	}
}
