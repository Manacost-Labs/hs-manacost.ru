<?php
/**
 * Plugin Name: Manacost Shortcodes
 * Description: Собственная копия Shortcodes Ultimate 7.9.3 вместе с дополнениями Extra Shortcodes 1.8.2 и Additional Skins 1.6.1. Те же шорткоды [su_*], та же разметка и тот же внешний вид. Только для hs-manacost.ru.
 * Version: 1.2.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Manacost
 * License: GPLv3 (PHP-код). CSS, изображения и дизайн Extra/Skins — по лицензии getshortcodes.com, только для собственного сайта.
 * Text Domain: shortcodes-ultimate
 *
 * Based on Shortcodes Ultimate by Vladimir Anokhin (https://getshortcodes.com/), GPLv3.
 * Changes against upstream are listed in readme.md.
 */

defined( 'ABSPATH' ) || exit;

define( 'MCS_FILE', __FILE__ );
define( 'MCS_VERSION', '1.2.0' );

/**
 * Original plugins that must be inactive: they declare the same classes, functions and shortcodes.
 *
 * @return string[] Names of active conflicting plugins.
 */
function mcs_conflicts() {
	$conflicts = array();
	if ( defined( 'SU_PLUGIN_FILE' ) && SU_PLUGIN_FILE !== MCS_FILE ) {
		$conflicts[] = 'Shortcodes Ultimate';
	}
	if ( function_exists( 'run_shortcodes_ultimate_extra' ) ) {
		$conflicts[] = 'Shortcodes Ultimate: Extra Shortcodes';
	}
	if ( function_exists( 'run_shortcodes_ultimate_skins' ) ) {
		$conflicts[] = 'Shortcodes Ultimate: Additional Skins';
	}
	return $conflicts;
}

function mcs_conflict_message( array $conflicts ) {
	return 'Manacost Shortcodes не запущен: сначала отключите ' . implode( ', ', $conflicts ) . '. Плагины заменяют друг друга и не могут работать одновременно.';
}

function mcs_define_su_constants() {
	if ( ! defined( 'SU_PLUGIN_FILE' ) ) {
		define( 'SU_PLUGIN_FILE', MCS_FILE );
	}
	if ( ! defined( 'SU_PLUGIN_VERSION' ) ) {
		define( 'SU_PLUGIN_VERSION', '7.9.3' );
	}
}

/**
 * Same start sequence as Shortcodes Ultimate 7.9.3 plugin.php, without Freemius.
 */
function mcs_bootstrap() {
	$conflicts = mcs_conflicts();
	if ( $conflicts ) {
		add_action(
			'admin_notices',
			function () use ( $conflicts ) {
				printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( mcs_conflict_message( $conflicts ) ) );
			}
		);
		return;
	}

	mcs_define_su_constants();

	require_once __DIR__ . '/includes/compat-freemius.php';
	require_once __DIR__ . '/includes/mcs-helpers.php';
	require_once __DIR__ . '/includes/class-shortcodes-ultimate-activator.php';
	require_once __DIR__ . '/includes/class-shortcodes-ultimate.php';

	add_action(
		'init',
		function () {
			$plugin = new Shortcodes_Ultimate( SU_PLUGIN_FILE, SU_PLUGIN_VERSION, 'shortcodes-ultimate-' );
			do_action( 'su/ready', $plugin );
		},
		1
	);

	require_once __DIR__ . '/admin/class-shortcodes-ultimate-widget.php';
	$custom_widget = new Shortcodes_Ultimate_Widget( 'shortcodes-ultimate-' );
	add_action( 'widgets_init', array( $custom_widget, 'register' ) );

	require_once __DIR__ . '/addons/extra/loader.php';
	require_once __DIR__ . '/addons/skins/loader.php';
	// Shortcodes the original SU 7.5.3 did not have go last (init:35, after core and Extra), so the
	// generator list keeps the original order: [su_conditional] (SU 7.9.x), [su_countdown], [su_posts_grid].
	add_action(
		'init',
		function () {
			require_once __DIR__ . '/includes/shortcodes/conditional.php';
		},
		35
	);
	require_once __DIR__ . '/modules/countdown/countdown.php';
	require_once __DIR__ . '/modules/posts-grid/posts-grid.php';

	// «Шорткоды → Все шорткоды»: gallery of every registered shortcode and its preview endpoint.
	require_once __DIR__ . '/gallery/class-mcs-gallery-sources.php';
	require_once __DIR__ . '/gallery/class-mcs-gallery-su.php';
	require_once __DIR__ . '/gallery/class-mcs-gallery-fixtures.php';
	require_once __DIR__ . '/gallery/class-mcs-gallery-catalog.php';
	require_once __DIR__ . '/gallery/class-mcs-gallery-preview.php';
	MCS_Gallery_Preview::register();
}
add_action( 'plugins_loaded', 'mcs_bootstrap', 0 );

function mcs_activate() {
	$conflicts = mcs_conflicts();
	if ( $conflicts ) {
		deactivate_plugins( plugin_basename( MCS_FILE ) );
		wp_die( esc_html( mcs_conflict_message( $conflicts ) ), '', array( 'back_link' => true ) );
	}
	mcs_define_su_constants();
	require_once __DIR__ . '/includes/class-shortcodes-ultimate-activator.php';
	Shortcodes_Ultimate_Activator::activate();
}
register_activation_hook( __FILE__, 'mcs_activate' );
