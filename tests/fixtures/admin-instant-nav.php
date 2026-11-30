<?php
// Admin instant navigation: prints the speculation rules and the printed tag as JSON.
define( 'ABSPATH', '/' );
$logged_in = true;
function add_action( ...$args ) {
	return true;
}
function is_user_logged_in() {
	return $GLOBALS['logged_in'];
}
function wp_json_encode( $data, $flags = 0 ) {
	return json_encode( $data, $flags );
}
function wp_print_inline_script_tag( $data, $attributes ) {
	echo '<script type="' . $attributes['type'] . '">' . $data . '</script>';
}
require dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-admin-instant-nav.php';
ob_start();
HS_Admin_Instant_Nav::print_rules();
$printed   = ob_get_clean();
$logged_in = false;
ob_start();
HS_Admin_Instant_Nav::print_rules();
echo json_encode(
	array(
		'rules'     => HS_Admin_Instant_Nav::rules(),
		'printed'   => $printed,
		'anonymous' => ob_get_clean(),
	)
);
