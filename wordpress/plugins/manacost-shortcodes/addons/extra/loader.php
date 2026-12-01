<?php
/**
 * Extra Shortcodes 1.8.2 integration (17 Pro shortcodes).
 *
 * The original add-on checked function_exists( 'su_add_shortcode' ) on plugins_loaded, but SU 7.x defines it
 * only on init:1, so the add-on silently registered nothing. Here the shortcodes are added on init:30, once the
 * core exists (su/ready) and its default shortcodes are added (init:20), before registration (init:40).
 * License key, updater and admin notices of the original add-on are not included.
 */

defined( 'ABSPATH' ) || exit;

define( 'MCS_EXTRA_VERSION', '1.8.2' );

add_action(
	'init',
	function () {
		load_textdomain( 'shortcodes-ultimate-extra', plugin_dir_path( MCS_FILE ) . 'languages/shortcodes-ultimate-extra-' . determine_locale() . '.mo' );
	},
	0
);

add_action(
	'su/ready',
	function () {
		require_once __DIR__ . '/includes/functions.php';
		// After the core shortcodes (init:20) and before registration (init:40): the same order as with
		// SU 6.x, so the generator lists Extra shortcodes after the core ones.
		add_action(
			'init',
			function () {
				require_once __DIR__ . '/includes/shortcodes/0-all.php';
				do_action( 'su/extra/ready', null );
			},
			30
		);
	}
);

add_action(
	'init',
	function () {
		$base = __DIR__ . '/includes/';
		wp_register_style(
			'shortcodes-ultimate-extra',
			plugins_url( 'includes/css/shortcodes.css', __FILE__ ),
			false,
			filemtime( $base . 'css/shortcodes.css' ),
			'all'
		);
		wp_register_style(
			'mcs-extra-additions',
			plugins_url( 'includes/css/mcs-additions.css', __FILE__ ),
			array( 'shortcodes-ultimate-extra' ),
			filemtime( $base . 'css/mcs-additions.css' ),
			'all'
		);
		wp_register_script(
			'shortcodes-ultimate-extra',
			plugins_url( 'includes/js/shortcodes/index.js', __FILE__ ),
			array( 'jquery' ),
			filemtime( $base . 'js/shortcodes/index.js' ),
			true
		);
	}
);

/**
 * Hardening: Extra 1.8.2 prints attribute values into HTML attributes and inline styles without escaping
 * (a contributor could inject markup with an attribute like url='x" onclick="…'). Escape every attribute
 * right after shortcode_atts(): URLs with esc_url(), everything else with esc_attr(). Plain values
 * (colors, sizes, text without quotes or angle brackets) are not changed, so the output stays identical.
 */
function mcs_extra_escape_atts( $out ) {
	$urls = array( 'url', 'photo', 'image', 'btn_url', 'icon_1_url', 'icon_2_url', 'icon_3_url' );
	foreach ( $out as $key => $value ) {
		if ( ! is_scalar( $value ) || '' === $value ) {
			continue;
		}
		$out[ $key ] = in_array( $key, $urls, true ) ? esc_url( (string) $value ) : esc_attr( (string) $value );
	}
	return $out;
}
foreach ( array( 'panel', 'icon_panel', 'photo_panel', 'icon', 'icon_text', 'progress_bar', 'progress_pie', 'pricing_table', 'plan', 'member', 'testimonial', 'section', 'shadow', 'content_slider', 'content_slide', 'splash', 'exit_popup' ) as $mcs_extra_tag ) {
	add_filter( "shortcode_atts_{$mcs_extra_tag}", 'mcs_extra_escape_atts', 5 );
}
unset( $mcs_extra_tag );

add_filter(
	'su/data/groups',
	function ( $groups ) {
		$groups['extra'] = _x( 'Extra Shortcodes', 'Custom shortcodes group name', 'shortcodes-ultimate-extra' );
		return $groups;
	}
);
