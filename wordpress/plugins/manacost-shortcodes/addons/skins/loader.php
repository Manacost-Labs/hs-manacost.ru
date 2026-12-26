<?php
/**
 * Additional Skins 1.6.1 integration: 65 styles for heading, spoiler, tabs and quote.
 * Same hooks as the original add-on; license key, updater and admin notices are not included.
 */

defined( 'ABSPATH' ) || exit;

define( 'MCS_SKINS_VERSION', '1.6.1.1' );

add_action(
	'init',
	function () {
		load_textdomain( 'shortcodes-ultimate-skins', plugin_dir_path( MCS_FILE ) . 'languages/shortcodes-ultimate-skins-' . determine_locale() . '.mo' );
	},
	0
);

add_action(
	'su/assets/register',
	function () {
		wp_register_style(
			'shortcodes-ultimate-skins',
			plugins_url( 'includes/css/shortcodes.css', __FILE__ ),
			array( 'su-shortcodes' ),
			MCS_SKINS_VERSION,
			'all'
		);
	}
);

/**
 * Enqueue skins stylesheet when a non-default style is used.
 */
function mcs_skins_add_skin_css( $out, $pairs, $atts, $shortcode ) {
	if ( isset( $out['style'] ) && 'default' !== $out['style'] ) {
		su_query_asset( 'css', 'shortcodes-ultimate-skins' );
	}
	return $out;
}
foreach ( array( 'heading', 'tabs', 'spoiler', 'quote' ) as $mcs_skins_shortcode ) {
	add_filter( "shortcode_atts_{$mcs_skins_shortcode}", 'mcs_skins_add_skin_css', 10, 4 );
}
unset( $mcs_skins_shortcode );

/**
 * Add skin names to the style selects of the shortcode generator.
 */
function mcs_skins_register_skins( $shortcodes ) {

	/**
	 * Heading skins.
	 */
	$shortcodes['heading']['atts']['style']['values']['modern-1-dark']      = sprintf( '%s 1: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Dark', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['modern-1-light']     = sprintf( '%s 1: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Light', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['modern-1-blue']      = sprintf( '%s 1: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Blue', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['modern-1-orange']    = sprintf( '%s 1: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Orange', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['modern-1-violet']    = sprintf( '%s 1: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Violet', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['modern-2-dark']      = sprintf( '%s 2: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Dark', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['modern-2-light']     = sprintf( '%s 2: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Light', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['modern-2-blue']      = sprintf( '%s 2: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Blue', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['modern-2-orange']    = sprintf( '%s 2: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Orange', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['modern-2-violet']    = sprintf( '%s 2: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Violet', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['line-dark']          = sprintf( '%s: %s', __( 'Line', 'shortcodes-ultimate-skins' ), __( 'Dark', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['line-light']         = sprintf( '%s: %s', __( 'Line', 'shortcodes-ultimate-skins' ), __( 'Light', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['line-blue']          = sprintf( '%s: %s', __( 'Line', 'shortcodes-ultimate-skins' ), __( 'Blue', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['line-orange']        = sprintf( '%s: %s', __( 'Line', 'shortcodes-ultimate-skins' ), __( 'Orange', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['line-violet']        = sprintf( '%s: %s', __( 'Line', 'shortcodes-ultimate-skins' ), __( 'Violet', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['dotted-line-dark']   = sprintf( '%s: %s', __( 'Dotted line', 'shortcodes-ultimate-skins' ), __( 'Dark', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['dotted-line-light']  = sprintf( '%s: %s', __( 'Dotted line', 'shortcodes-ultimate-skins' ), __( 'Light', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['dotted-line-blue']   = sprintf( '%s: %s', __( 'Dotted line', 'shortcodes-ultimate-skins' ), __( 'Blue', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['dotted-line-orange'] = sprintf( '%s: %s', __( 'Dotted line', 'shortcodes-ultimate-skins' ), __( 'Orange', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['dotted-line-violet'] = sprintf( '%s: %s', __( 'Dotted line', 'shortcodes-ultimate-skins' ), __( 'Violet', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['flat-dark']          = sprintf( '%s: %s', __( 'Flat', 'shortcodes-ultimate-skins' ), __( 'Dark', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['flat-light']         = sprintf( '%s: %s', __( 'Flat', 'shortcodes-ultimate-skins' ), __( 'Light', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['flat-blue']          = sprintf( '%s: %s', __( 'Flat', 'shortcodes-ultimate-skins' ), __( 'Blue', 'shortcodes-ultimate-skins' ) );
	$shortcodes['heading']['atts']['style']['values']['flat-green']         = sprintf( '%s: %s', __( 'Flat', 'shortcodes-ultimate-skins' ), __( 'Green', 'shortcodes-ultimate-skins' ) );

	/**
	 * Spoiler skins.
	 */
	$shortcodes['spoiler']['atts']['style']['values']['carbon']        = __( 'Carbon', 'shortcodes-ultimate-skins' );
	$shortcodes['spoiler']['atts']['style']['values']['sharp']         = __( 'Sharp', 'shortcodes-ultimate-skins' );
	$shortcodes['spoiler']['atts']['style']['values']['grid']          = __( 'Grid', 'shortcodes-ultimate-skins' );
	$shortcodes['spoiler']['atts']['style']['values']['wood']          = __( 'Wood', 'shortcodes-ultimate-skins' );
	$shortcodes['spoiler']['atts']['style']['values']['fabric']        = __( 'Fabric', 'shortcodes-ultimate-skins' );
	$shortcodes['spoiler']['atts']['style']['values']['modern-dark']   = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Dark', 'shortcodes-ultimate-skins' ) );
	$shortcodes['spoiler']['atts']['style']['values']['modern-light']  = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Light', 'shortcodes-ultimate-skins' ) );
	$shortcodes['spoiler']['atts']['style']['values']['modern-violet'] = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Violet', 'shortcodes-ultimate-skins' ) );
	$shortcodes['spoiler']['atts']['style']['values']['modern-orange'] = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Orange', 'shortcodes-ultimate-skins' ) );
	$shortcodes['spoiler']['atts']['style']['values']['glass-dark']    = sprintf( '%s: %s', __( 'Glass', 'shortcodes-ultimate-skins' ), __( 'Dark', 'shortcodes-ultimate-skins' ) );
	$shortcodes['spoiler']['atts']['style']['values']['glass-light']   = sprintf( '%s: %s', __( 'Glass', 'shortcodes-ultimate-skins' ), __( 'Light', 'shortcodes-ultimate-skins' ) );
	$shortcodes['spoiler']['atts']['style']['values']['glass-blue']    = sprintf( '%s: %s', __( 'Glass', 'shortcodes-ultimate-skins' ), __( 'Blue', 'shortcodes-ultimate-skins' ) );
	$shortcodes['spoiler']['atts']['style']['values']['glass-green']   = sprintf( '%s: %s', __( 'Glass', 'shortcodes-ultimate-skins' ), __( 'Green', 'shortcodes-ultimate-skins' ) );
	$shortcodes['spoiler']['atts']['style']['values']['glass-gold']    = sprintf( '%s: %s', __( 'Glass', 'shortcodes-ultimate-skins' ), __( 'Gold', 'shortcodes-ultimate-skins' ) );

	/**
	 * Tabs skins.
	 */
	$shortcodes['tabs']['atts']['style']['values']['carbon']        = __( 'Carbon', 'shortcodes-ultimate-skins' );
	$shortcodes['tabs']['atts']['style']['values']['sharp']         = __( 'Sharp', 'shortcodes-ultimate-skins' );
	$shortcodes['tabs']['atts']['style']['values']['grid']          = __( 'Grid', 'shortcodes-ultimate-skins' );
	$shortcodes['tabs']['atts']['style']['values']['wood']          = __( 'Wood', 'shortcodes-ultimate-skins' );
	$shortcodes['tabs']['atts']['style']['values']['fabric']        = __( 'Fabric', 'shortcodes-ultimate-skins' );
	$shortcodes['tabs']['atts']['style']['values']['modern-dark']   = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Dark', 'shortcodes-ultimate-skins' ) );
	$shortcodes['tabs']['atts']['style']['values']['modern-light']  = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Light', 'shortcodes-ultimate-skins' ) );
	$shortcodes['tabs']['atts']['style']['values']['modern-blue']   = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Blue', 'shortcodes-ultimate-skins' ) );
	$shortcodes['tabs']['atts']['style']['values']['modern-orange'] = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Orange', 'shortcodes-ultimate-skins' ) );
	$shortcodes['tabs']['atts']['style']['values']['flat-dark']     = sprintf( '%s: %s', __( 'Flat', 'shortcodes-ultimate-skins' ), __( 'Dark', 'shortcodes-ultimate-skins' ) );
	$shortcodes['tabs']['atts']['style']['values']['flat-light']    = sprintf( '%s: %s', __( 'Flat', 'shortcodes-ultimate-skins' ), __( 'Light', 'shortcodes-ultimate-skins' ) );
	$shortcodes['tabs']['atts']['style']['values']['flat-blue']     = sprintf( '%s: %s', __( 'Flat', 'shortcodes-ultimate-skins' ), __( 'Blue', 'shortcodes-ultimate-skins' ) );
	$shortcodes['tabs']['atts']['style']['values']['flat-green']    = sprintf( '%s: %s', __( 'Flat', 'shortcodes-ultimate-skins' ), __( 'Green', 'shortcodes-ultimate-skins' ) );

	/**
	 * Quote skins.
	 */
	$shortcodes['quote']['atts']['style']['values']['carbon']        = __( 'Carbon', 'shortcodes-ultimate-skins' );
	$shortcodes['quote']['atts']['style']['values']['sharp']         = __( 'Sharp', 'shortcodes-ultimate-skins' );
	$shortcodes['quote']['atts']['style']['values']['grid']          = __( 'Grid', 'shortcodes-ultimate-skins' );
	$shortcodes['quote']['atts']['style']['values']['wood']          = __( 'Wood', 'shortcodes-ultimate-skins' );
	$shortcodes['quote']['atts']['style']['values']['fabric']        = __( 'Fabric', 'shortcodes-ultimate-skins' );
	$shortcodes['quote']['atts']['style']['values']['modern-dark']   = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Dark', 'shortcodes-ultimate-skins' ) );
	$shortcodes['quote']['atts']['style']['values']['modern-light']  = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Light', 'shortcodes-ultimate-skins' ) );
	$shortcodes['quote']['atts']['style']['values']['modern-blue']   = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Blue', 'shortcodes-ultimate-skins' ) );
	$shortcodes['quote']['atts']['style']['values']['modern-orange'] = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Orange', 'shortcodes-ultimate-skins' ) );
	$shortcodes['quote']['atts']['style']['values']['modern-violet'] = sprintf( '%s: %s', __( 'Modern', 'shortcodes-ultimate-skins' ), __( 'Violet', 'shortcodes-ultimate-skins' ) );
	$shortcodes['quote']['atts']['style']['values']['flat-dark']     = sprintf( '%s: %s', __( 'Flat', 'shortcodes-ultimate-skins' ), __( 'Dark', 'shortcodes-ultimate-skins' ) );
	$shortcodes['quote']['atts']['style']['values']['flat-light']    = sprintf( '%s: %s', __( 'Flat', 'shortcodes-ultimate-skins' ), __( 'Light', 'shortcodes-ultimate-skins' ) );
	$shortcodes['quote']['atts']['style']['values']['flat-blue']     = sprintf( '%s: %s', __( 'Flat', 'shortcodes-ultimate-skins' ), __( 'Blue', 'shortcodes-ultimate-skins' ) );
	$shortcodes['quote']['atts']['style']['values']['flat-green']    = sprintf( '%s: %s', __( 'Flat', 'shortcodes-ultimate-skins' ), __( 'Green', 'shortcodes-ultimate-skins' ) );

	return $shortcodes;
}
add_filter( 'su/data/shortcodes', 'mcs_skins_register_skins' );
