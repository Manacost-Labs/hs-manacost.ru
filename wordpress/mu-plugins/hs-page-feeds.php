<?php
/**
 * Plugin Name: HS Page Feeds
 * Description: Front page shortcuts and request-local exclusions for Newspaper blocks.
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

	/** Load shortcuts only on the front page. */
	public static function enqueue(): void {
		if ( is_front_page() ) {
			wp_enqueue_style( 'hs-page-feeds', plugin_dir_url( __FILE__ ) . 'hs-page-feeds/home.css', array(), '1.0.0' );
		}
	}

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
		if ( array( 'td_global_blocks', 'proxy_function' ) === ( $shortcode_tags['td_flex_block_1'] ?? null ) ) {
			add_shortcode( 'td_flex_block_1', array( __CLASS__, 'home_block' ) );
		}
		?>
		<div class="hs-home-start">
			<h1>Новости и гайды Hearthstone</h1>
			<nav aria-label="Быстрые ссылки">
				<a href="<?php echo esc_url( home_url( '/meta/' ) ); ?>">Мета</a>
				<a href="<?php echo esc_url( home_url( '/library/' ) ); ?>">Библиотека</a>
				<a href="<?php echo esc_url( home_url( '/hearthstone-top-decks/' ) ); ?>">Колоды</a>
			</nav>
		</div>
		<?php
	}

	/**
	 * Freeze exclusions before tagDiv builds both the first query and the
	 * serialized attributes for next/previous pages and category switches.
	 * Negative post_ids are native tagDiv exclusions. Leave curated lists,
	 * offsets and custom sorts alone.
	 *
	 * @param array|string $atts    Block attributes.
	 * @param string|null  $content Shortcode body.
	 * @param string       $tag     Registered shortcode.
	 * @return string
	 */
	public static function home_block( $atts, $content, $tag ) {
		if ( self::$seen && 'next_prev' === ( $atts['ajax_pagination'] ?? '' )
			&& ( ! empty( $atts['category_id'] ) || ! empty( $atts['category_ids'] ) )
			&& empty( $atts['post_ids'] ) && empty( $atts['offset'] ) && empty( $atts['sort'] )
			&& empty( $atts['installed_post_types'] ) ) {
			$atts['post_ids'] = '-' . implode( ',-', self::$seen );
		}
		return td_global_blocks::proxy_function( $atts, $content, $tag );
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
		if ( ! empty( $atts['ajax_pagination'] ) ) {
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

add_action( 'wp_enqueue_scripts', array( HS_Page_Feeds::class, 'enqueue' ) );
add_action( 'td_wp_booster_after_header', array( HS_Page_Feeds::class, 'start' ), 30 );
