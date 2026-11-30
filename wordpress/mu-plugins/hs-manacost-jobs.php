<?php
/**
 * Plugin Name: HS Manacost Jobs
 * Description: Вакансии Манакоста: тип записей «Вакансия», категории, страница /jobs, страницы вакансий, приём откликов и раздел «Отклики».
 * Version: 1.2.0
 * Text Domain: hs-manacost-jobs
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-manacost-jobs/examples.php';
require_once __DIR__ . '/hs-manacost-jobs/model.php';
require_once __DIR__ . '/hs-manacost-jobs/render.php';
require_once __DIR__ . '/hs-manacost-jobs/list.php';
require_once __DIR__ . '/hs-manacost-jobs/single.php';
require_once __DIR__ . '/hs-manacost-jobs/applications-records.php';
require_once __DIR__ . '/hs-manacost-jobs/applications.php';
require_once __DIR__ . '/hs-manacost-jobs/applications-admin.php';
require_once __DIR__ . '/hs-manacost-jobs/seo.php';

HS_Jobs_Model::register();
HS_Jobs_Render::register();
HS_Jobs_Applications::register();
HS_Jobs_Seo::register();

if ( is_admin() ) {
	require_once __DIR__ . '/hs-manacost-jobs/admin.php';
	HS_Jobs_Admin::register();
	HS_Jobs_Applications_Admin::register();
}
