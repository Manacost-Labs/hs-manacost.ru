<?php
/**
 * Plugin Name: HS Manacost Jobs
 * Description: Вакансии Манакоста: тип записей «Вакансия», категории, страница /jobs и страницы вакансий.
 * Version: 1.0.0
 * Text Domain: hs-manacost-jobs
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-manacost-jobs/model.php';
require_once __DIR__ . '/hs-manacost-jobs/render.php';
require_once __DIR__ . '/hs-manacost-jobs/list.php';
require_once __DIR__ . '/hs-manacost-jobs/single.php';

HS_Jobs_Model::register();
HS_Jobs_Render::register();

if ( is_admin() ) {
	require_once __DIR__ . '/hs-manacost-jobs/admin.php';
	HS_Jobs_Admin::register();
}
