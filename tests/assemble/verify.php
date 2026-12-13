<?php
defined('ABSPATH') || exit;
function assemble_expect($ok, $why) {
    if (!$ok) WP_CLI::error($why);
}
delete_option('hs_assemble_disabled');
assemble_expect(wp_next_scheduled('hs_assemble_sync'), 'Missing background import');
$stats = HS_Assemble_Sync::run();
assemble_expect(!$stats['failed'] && count(HS_Assemble_Sync::catalog('wild'))===3, 'Import from stub via real WP HTTP client');
assemble_expect(!isset(wp_load_alloptions()['hs_assemble_index']), 'Catalog must not autoload');
$path = '/hs-assemble/v1/cards/standard/BE_044/';
$read = static function ($base) use ($path) {
    $request = new WP_REST_Request('GET', $path.$base);
    $request->set_query_params(['card'=>'INVALID', 'base'=>'1']);
    return rest_do_request($request);
};
assemble_expect($read('top')->get_status()===200, 'Valid public top selection');
assemble_expect($read('69621')->get_data()['base']===69621,'Serve only the requested base');
assemble_expect($read('1')->get_status()===404 && $read('01')->get_status()===404, 'Reject invalid bases');
update_option('hs_assemble_disabled',1);
assemble_expect($read('top')->get_status()===404, 'Disabled helper cannot be read');
$tree = require WPMU_PLUGIN_DIR.'/hs-manacost-site-header/tree.php';
assemble_expect(!str_contains(json_encode($tree, JSON_UNESCAPED_SLASHES), '/standard/assemble/'), 'Hide disabled menu link');
delete_option('hs_assemble_disabled');
WP_CLI::success('Imported both formats, checked routing and disabled state');
