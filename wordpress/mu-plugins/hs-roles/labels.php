<?php
/**
 * Plain Russian names for capabilities and the areas they are grouped by on the roles screen.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Data only: labels, groups and plugin prefixes.
 */
final class HS_Roles_Labels {

	/**
	 * Areas in screen order. A group shown open on first load is marked true.
	 *
	 * @var array<string, array{0: string, 1: bool}>
	 */
	public const GROUPS = array(
		'base'     => array( 'Основное', true ),
		'posts'    => array( 'Записи', true ),
		'pages'    => array( 'Страницы', true ),
		'media'    => array( 'Медиафайлы', true ),
		'decks'    => array( 'Колоды', true ),
		'comments' => array( 'Комментарии', true ),
		'users'    => array( 'Пользователи', true ),
		'admin'    => array( 'Плагины, темы и настройки', false ),
		'seo'      => array( 'SEO', false ),
		'plugins'  => array( 'Другие плагины', false ),
		'composer' => array( 'Конструктор tagDiv: блоки', false ),
		'levels'   => array( 'Устаревшие уровни доступа', false ),
	);

	/**
	 * Core capabilities by area. Anything else is grouped by prefix.
	 *
	 * @var array<string, list<string>>
	 */
	public const CORE = array(
		'base'     => array( 'read', 'hs_author_workspace' ),
		'posts'    => array( 'edit_posts', 'edit_others_posts', 'edit_published_posts', 'edit_private_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_others_posts', 'delete_published_posts', 'delete_private_posts', 'manage_categories', 'create_posts' ),
		'pages'    => array( 'edit_pages', 'edit_others_pages', 'edit_published_pages', 'edit_private_pages', 'publish_pages', 'read_private_pages', 'delete_pages', 'delete_others_pages', 'delete_published_pages', 'delete_private_pages' ),
		'media'    => array( 'upload_files', 'unfiltered_upload' ),
		'comments' => array( 'moderate_comments' ),
		'users'    => array( 'list_users', 'create_users', 'add_users', 'edit_users', 'promote_users', 'remove_users', 'delete_users', 'list_roles', 'create_roles', 'edit_roles', 'delete_roles', 'restrict_content' ),
		'admin'    => array( 'manage_options', 'activate_plugins', 'install_plugins', 'update_plugins', 'delete_plugins', 'edit_plugins', 'resume_plugins', 'switch_themes', 'install_themes', 'update_themes', 'delete_themes', 'edit_themes', 'resume_themes', 'edit_theme_options', 'customize', 'update_core', 'install_languages', 'update_languages', 'export', 'import', 'manage_links', 'edit_dashboard', 'edit_files', 'unfiltered_html', 'view_site_health_checks' ),
	);

	/**
	 * Group of a capability by its prefix, checked in order.
	 *
	 * @var array<string, string>
	 */
	public const PREFIX_GROUPS = array(
		'level_'          => 'levels',
		'vc_access_rules' => 'composer',
		'aioseo_'         => 'seo',
		'aiosp_'          => 'seo',
		'rank_math_'      => 'seo',
		'wpseo_'          => 'seo',
	);

	/**
	 * Label prefix for third-party capabilities without an own name.
	 *
	 * @var array<string, string>
	 */
	public const PREFIXES = array(
		'aioseo_page_'                => 'AIOSEO в редакторе записи: ',
		'aioseo_blc_'                 => 'AIOSEO, проверка ссылок: ',
		'aioseo_'                     => 'AIOSEO: ',
		'aiosp_'                      => 'AIOSEO, старое право: ',
		'rank_math_'                  => 'Rank Math (плагин не установлен): ',
		'rocket_'                     => 'WP Rocket: ',
		'wfls_'                       => 'Wordfence, защита входа: ',
		'wf2fa_'                      => 'Wordfence, двухфакторный вход: ',
		'vc_access_rules_shortcodes/' => 'Блок конструктора: ',
		'vc_access_rules_post_types/' => 'Конструктор для типа записей: ',
		'vc_access_rules_'            => 'Конструктор tagDiv: ',
		'dlm_'                        => 'Download Monitor (плагин не установлен): ',
		'level_'                      => 'Устаревший уровень доступа ',
	);

	/**
	 * Own names.
	 *
	 * @var array<string, string>
	 */
	public const LABELS = array(
		'read'                               => 'Входить в админку и читать сайт',
		'hs_author_workspace'                => 'Кабинет автора: в меню только Записи, Колоды, Медиафайлы и Шорткоды, видны только свои материалы, удалять ничего нельзя',
		'hs_deck_publish_to_feed'            => 'Публиковать колоды в ленту (без этого права колода попадает только в скрытый пул)',
		'edit_posts'                         => 'Писать и редактировать свои записи',
		'edit_others_posts'                  => 'Редактировать чужие записи',
		'edit_published_posts'               => 'Редактировать свои опубликованные записи',
		'edit_private_posts'                 => 'Редактировать личные записи',
		'publish_posts'                      => 'Публиковать записи',
		'read_private_posts'                 => 'Читать личные записи',
		'delete_posts'                       => 'Удалять свои записи',
		'delete_others_posts'                => 'Удалять чужие записи',
		'delete_published_posts'             => 'Удалять свои опубликованные записи',
		'delete_private_posts'               => 'Удалять личные записи',
		'manage_categories'                  => 'Управлять рубриками и метками',
		'create_posts'                       => 'Создавать записи (отдельное право для плагинов)',
		'edit_pages'                         => 'Создавать и редактировать свои страницы',
		'edit_others_pages'                  => 'Редактировать чужие страницы',
		'edit_published_pages'               => 'Редактировать опубликованные страницы',
		'edit_private_pages'                 => 'Редактировать личные страницы',
		'publish_pages'                      => 'Публиковать страницы',
		'read_private_pages'                 => 'Читать личные страницы',
		'delete_pages'                       => 'Удалять свои страницы',
		'delete_others_pages'                => 'Удалять чужие страницы',
		'delete_published_pages'             => 'Удалять опубликованные страницы',
		'delete_private_pages'               => 'Удалять личные страницы',
		'upload_files'                       => 'Загружать файлы в медиатеку',
		'unfiltered_upload'                  => 'Загружать файлы любого типа',
		'moderate_comments'                  => 'Модерировать комментарии',
		'list_users'                         => 'Видеть список пользователей',
		'create_users'                       => 'Создавать пользователей',
		'add_users'                          => 'Добавлять существующих пользователей',
		'edit_users'                         => 'Редактировать пользователей',
		'promote_users'                      => 'Менять роли пользователей',
		'remove_users'                       => 'Убирать пользователей с сайта',
		'delete_users'                       => 'Удалять пользователей',
		'list_roles'                         => 'Видеть роли (право удалённого плагина Members)',
		'create_roles'                       => 'Создавать роли (право удалённого плагина Members)',
		'edit_roles'                         => 'Изменять роли (право удалённого плагина Members)',
		'delete_roles'                       => 'Удалять роли (право удалённого плагина Members)',
		'restrict_content'                   => 'Ограничивать доступ к записям (право удалённого плагина Members)',
		'manage_options'                     => 'Менять настройки сайта и роли',
		'activate_plugins'                   => 'Включать и отключать плагины',
		'install_plugins'                    => 'Устанавливать плагины',
		'update_plugins'                     => 'Обновлять плагины',
		'delete_plugins'                     => 'Удалять плагины',
		'edit_plugins'                       => 'Редактировать код плагинов',
		'resume_plugins'                     => 'Возобновлять плагин после ошибки',
		'switch_themes'                      => 'Переключать тему',
		'install_themes'                     => 'Устанавливать темы',
		'update_themes'                      => 'Обновлять темы',
		'delete_themes'                      => 'Удалять темы',
		'edit_themes'                        => 'Редактировать код темы',
		'resume_themes'                      => 'Возобновлять тему после ошибки',
		'edit_theme_options'                 => 'Меню, виджеты и настройки темы',
		'customize'                          => 'Настраивать внешний вид',
		'update_core'                        => 'Обновлять WordPress',
		'install_languages'                  => 'Устанавливать переводы',
		'update_languages'                   => 'Обновлять переводы',
		'export'                             => 'Экспортировать содержимое',
		'import'                             => 'Импортировать содержимое',
		'manage_links'                       => 'Управлять ссылками (устаревшее)',
		'edit_dashboard'                     => 'Настраивать консоль',
		'edit_files'                         => 'Редактировать файлы сайта',
		'unfiltered_html'                    => 'Вставлять любой HTML и скрипты',
		'view_site_health_checks'            => 'Смотреть «Здоровье сайта»',
		'hs_deck_manage_access'              => 'Колоды, устаревшее право: доступ',
		'hs_deck_manage_ads'                 => 'Колоды, устаревшее право: реклама',
		'hs_deck_manage_announcements'       => 'Колоды, устаревшее право: объявления',
		'hs_deck_manage_tools'               => 'Колоды, устаревшее право: инструменты',
		'hs_deck_view_stats'                 => 'Колоды, устаревшее право: статистика',
		'aioseo_page_general_settings'       => 'AIOSEO в записи: заголовок и описание',
		'aioseo_page_social_settings'        => 'AIOSEO в записи: соцсети',
		'aioseo_page_analysis'               => 'AIOSEO в записи: анализ текста',
		'aioseo_page_advanced_settings'      => 'AIOSEO в записи: расширенные настройки',
		'aioseo_page_schema_settings'        => 'AIOSEO в записи: разметка Schema',
		'aioseo_page_redirects_manage'       => 'AIOSEO в записи: редиректы',
		'aioseo_page_seo_revisions_settings' => 'AIOSEO в записи: история SEO-правок',
		'rocket_purge_cache'                 => 'WP Rocket: очищать весь кэш',
		'rocket_preload_cache'               => 'WP Rocket: предзагружать кэш',
		'rocket_purge_cloudflare_cache'      => 'WP Rocket: очищать кэш Cloudflare',
		'rocket_purge_posts'                 => 'WP Rocket: очищать кэш записей',
		'rocket_purge_terms'                 => 'WP Rocket: очищать кэш рубрик',
		'rocket_purge_users'                 => 'WP Rocket: очищать кэш авторов',
		'rocket_manage_options'              => 'WP Rocket: настройки',
		'wfls_show_login_security'           => 'Wordfence: своя двухфакторная защита входа',
		'moderate_quick_chat'                => 'Модерировать быстрый чат (старый плагин)',
		'edit_ads_txt'                       => 'Редактировать ads.txt',
		'manage_admin_columns'               => 'Настраивать колонки списков (старый плагин)',
	);
}
