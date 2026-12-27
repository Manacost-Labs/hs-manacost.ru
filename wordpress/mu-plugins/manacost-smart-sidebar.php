<?php
/**
 * Plugin Name: Manacost Smart Sidebar
 * Description: Keeps Newspaper's public sidebar stable when scroll direction changes.
 * Version: 1.3.1
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Enables native markup and stable public article/Composer sidebar positioning. */
final class Manacost_Smart_Sidebar {
	/** Loads positioning and keyboard support after the native library. */
	public static function enqueue_styles(): void {
		if ( is_admin() || 'Newspaper_new' !== get_template() ) {
			return;
		}

		wp_enqueue_style(
			'manacost-smart-sidebar',
			plugin_dir_url( __FILE__ ) . 'manacost-smart-sidebar.css',
			array(),
			'1.3.1'
		);

		wp_enqueue_script(
			'manacost-smart-sidebar',
			plugin_dir_url( __FILE__ ) . 'manacost-smart-sidebar.js',
			array( 'tdSmartSidebar' ),
			'1.2.0',
			true
		);
	}

	/**
	 * Correct the old widget title in the public render, preserving editor changes.
	 *
	 * @param array<string, mixed>|false $instance Widget settings, or false to skip.
	 * @param WP_Widget                  $widget   Sidebar widget.
	 * @return array<string, mixed>|false
	 */
	public static function widget_labels( $instance, WP_Widget $widget ) {
		if ( ! is_array( $instance ) || is_admin() || is_front_page() || 'Newspaper_new' !== get_template() ) {
			return $instance;
		}
		if ( 'td_block_8_widget' === $widget->id_base && 'Последнии статьи' === ( $instance['custom_title'] ?? '' ) ) {
			$instance['custom_title'] = 'Последние статьи';
		}
		if ( 'td_block_popular_categories_widget' === $widget->id_base && class_exists( HS_Category_Archive_Data::class ) ) {
			add_filter( 'get_terms', array( __CLASS__, 'category_labels' ), 10, 3 );
		}
		return $instance;
	}

	/**
	 * Newspaper prints the names returned by get_categories() directly.
	 * Rename only the widget's copy, leaving cached terms intact.
	 *
	 * @param array<mixed>         $terms      Query results.
	 * @param string[]|null        $taxonomies Requested taxonomies when known.
	 * @param array<string, mixed> $args       Term query.
	 * @return array<mixed>
	 */
	public static function category_labels( array $terms, ?array $taxonomies, array $args ): array {
		if ( array( 'category' ) !== $taxonomies || empty( $args['show_count'] ) || 'count' !== ( $args['orderby'] ?? '' ) ) {
			return $terms;
		}
		remove_filter( 'get_terms', array( __CLASS__, 'category_labels' ) );
		foreach ( $terms as $index => $term ) {
			if ( $term instanceof WP_Term && HS_Category_Archive_Data::VIP_SLUG === $term->slug ) {
				$terms[ $index ]       = clone $term;
				$terms[ $index ]->name = HS_Category_Archive_Data::heading_name( $term );
			}
		}
		return $terms;
	}

	/**
	 * Enables native asset loading and initialization through the same setting.
	 *
	 * Newspaper reads td_011 before the main query, so register this as an MU
	 * plugin rather than waiting for conditional tags or the enqueue hook.
	 *
	 * @param mixed $settings Stored Newspaper options.
	 * @return mixed Public options or the untouched value outside Newspaper.
	 */
	public static function enable_public_sidebar( $settings ) {
		if ( is_admin() || 'Newspaper_new' !== get_template() || ! is_array( $settings ) ) {
			return $settings;
		}

		$settings['tds_smart_sidebar'] = 'enabled';

		return $settings;
	}
}

add_filter( 'option_td_011', array( Manacost_Smart_Sidebar::class, 'enable_public_sidebar' ) );
add_filter( 'widget_display_callback', array( Manacost_Smart_Sidebar::class, 'widget_labels' ), 20, 2 );
add_action( 'wp_enqueue_scripts', array( Manacost_Smart_Sidebar::class, 'enqueue_styles' ), 20 );
