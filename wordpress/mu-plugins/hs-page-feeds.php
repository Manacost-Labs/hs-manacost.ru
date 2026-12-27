<?php
/**
 * Plugin Name: HS Page Feeds
 * Description: Request-local exclusions for Newspaper blocks.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Track articles actually emitted by tagDiv modules, starting after the mega menu. */
final class HS_Page_Feeds {
	/**
	 * Article IDs in this response.
	 *
	 * @var array<int, int>
	 */
	private static array $seen = array();

	/** Start after header modules and leave subsequent AJAX requests independent. */
	public static function start(): void {
		if ( is_admin() || wp_doing_ajax() || ! ( is_front_page() || is_singular( 'post' ) ) ) {
			return;
		}

		add_filter( 'td_wp_booster_module_constructor', array( __CLASS__, 'remember' ), 20, 2 );
		add_filter( 'td_data_source_blocks_query_args', array( __CLASS__, 'exclude' ), 30, 2 );

		if ( ! is_front_page() ) {
			$id                = get_queried_object_id();
			self::$seen[ $id ] = $id;
			return;
		}
		global $shortcode_tags;
		$render = $shortcode_tags['td_flex_block_1'] ?? null;
		if ( is_callable( $render ) ) {
			add_shortcode(
				'td_flex_block_1',
				static function ( $atts, $content, $tag ) use ( $render ) {
					return $render( self::home_block( $atts ), $content, $tag );
				}
			);
		}
		add_filter( 'td_data_source_blocks_query_args', array( __CLASS__, 'home_grid' ), 31, 2 );
	}

	/** Load Composer layout corrections only on the front page. */
	public static function home_styles(): void {
		if ( is_front_page() ) {
			wp_enqueue_style( 'hs-home-feeds', plugin_dir_url( __FILE__ ) . 'hs-page-feeds/home.css', array(), '1.0.0' );
		}
	}

	/**
	 * The standalone VIP grid used an offset of one as a guess at how many
	 * VIP stories appeared above. Keep the offsets of the successive lead rows.
	 *
	 * @param mixed $args Query built by Newspaper.
	 * @param mixed $atts Grid attributes.
	 * @return mixed
	 */
	public static function home_grid( $args, $atts ) {
		if ( ! is_array( $args ) || empty( $atts['grid_layout'] ) || empty( $atts['category_id'] )
			|| 1 !== (int) ( $atts['offset'] ?? 0 ) || ! empty( $atts['installed_post_types'] )
			|| ! empty( $atts['ajax_pagination'] ) || ! empty( $atts['post_ids'] ) || ! empty( $atts['sort'] )
			|| 'vip' !== ( get_category( (int) $atts['category_id'] )->slug ?? '' ) ) {
			return $args;
		}
		unset( $args['offset'] );
		return self::exclude( $args );
	}

	/**
	 * Freeze exclusions before tagDiv builds both the first query and the
	 * serialized attributes for next/previous pages and category switches.
	 * Negative post_ids are native tagDiv exclusions. Leave curated lists,
	 * offsets and custom sorts alone.
	 *
	 * @param array<array-key, mixed>|string $atts Block attributes.
	 * @return array<array-key, mixed>|string
	 */
	private static function home_block( $atts ) {
		if ( 'td_category_ids_filter' === ( $atts['td_ajax_filter_type'] ?? '' )
			&& 'Все классы' === trim( (string) ( $atts['td_filter_default_txt'] ?? '' ) )
			&& 'Сортировка:' === ( $atts['custom_title'] ?? '' ) ) {
			$atts['custom_title'] = 'Класс:';
		}
		if ( self::$seen && 'next_prev' === ( $atts['ajax_pagination'] ?? '' )
			&& ( ! empty( $atts['category_id'] ) || ! empty( $atts['category_ids'] ) )
			&& empty( $atts['post_ids'] ) && empty( $atts['offset'] ) && empty( $atts['sort'] )
			&& empty( $atts['installed_post_types'] ) ) {
			$atts['post_ids'] = '-' . implode( ',-', self::$seen );
		}
		return $atts;
	}

	/**
	 * Preserve the filter value even when an earlier tagDiv callback returned null.
	 *
	 * @param mixed $module Module filter value.
	 * @param mixed $post   Rendered item.
	 * @return mixed
	 */
	public static function remember( $module, $post ) {
		if ( $post instanceof WP_Post && 'post' === $post->post_type && $post->ID > 0 ) {
			self::$seen[ $post->ID ] = $post->ID;
		}
		return $module;
	}

	/**
	 * Narrow explicit selections in place. WP_Query ignores exclusions with post__in.
	 *
	 * @param mixed $args Block query arguments.
	 * @param mixed $atts Original tagDiv shortcode attributes.
	 * @return mixed
	 */
	public static function exclude( $args, $atts = array() ) {
		// AJAX uses the original shortcode attributes. Keep page one on that same dataset.
		// Offset grids continue an earlier block on the same source; exclusions would skip articles.
		if ( ! empty( $atts['ajax_pagination'] ) || ! empty( $atts['offset'] ) || ! empty( $args['offset'] ) ) {
			return $args;
		}
		if ( ! self::$seen || ! is_array( $args ) || array( 'post' ) !== (array) ( $args['post_type'] ?? 'post' ) ) {
			return $args;
		}
		$skip = array_unique( array_merge( (array) ( $args['post__not_in'] ?? array() ), self::$seen ) );
		if ( ! empty( $args['post__in'] ) ) {
			$keep             = array_diff( (array) $args['post__in'], $skip );
			$args['post__in'] = $keep ? array_values( $keep ) : array( 0 );
		} else {
			$args['post__not_in'] = array_values( $skip );
		}
		return $args;
	}
}

add_action( 'td_wp_booster_after_header', array( HS_Page_Feeds::class, 'start' ), 30 );
add_action( 'wp_enqueue_scripts', array( HS_Page_Feeds::class, 'home_styles' ), 20 );
