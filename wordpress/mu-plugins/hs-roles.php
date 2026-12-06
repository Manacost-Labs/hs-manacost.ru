<?php
/**
 * Plugin Name: HS Roles
 * Description: «Пользователи → Роли»: собственный редактор ролей и прав вместо плагина Members, роль «Автор» с ограниченным кабинетом и колодами только в скрытом пуле.
 * Version: 1.0.0
 * Text Domain: hs-roles
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-roles/labels.php';
require_once __DIR__ . '/hs-roles/caps.php';
require_once __DIR__ . '/hs-roles/store.php';
require_once __DIR__ . '/hs-roles/migration.php';
require_once __DIR__ . '/hs-roles/feed.php';
require_once __DIR__ . '/hs-roles/author.php';
require_once __DIR__ . '/hs-roles/author-scope.php';

HS_Roles_Store::register();
HS_Roles_Migration::register();
HS_Roles_Feed::register();
HS_Roles_Author::register();
HS_Roles_Author_Scope::register();

if ( is_admin() ) {
	require_once __DIR__ . '/hs-roles/author-source.php';
	HS_Roles_Author_Source::register();
	require_once __DIR__ . '/hs-roles/admin.php';
	HS_Roles_Admin::register();
}
