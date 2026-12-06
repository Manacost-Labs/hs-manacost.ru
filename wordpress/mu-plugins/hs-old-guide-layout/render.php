<?php
/**
 * Scoped layout styles and 1-click deck code copy button for migrated archive guides.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers [hs_deck_copy] and enqueues scoped assets only on posts that use them.
 */
final class HS_Old_Guide_Layout {

	public const SHORTCODE       = 'hs_deck_copy';
	public const MARKER          = 'hsog';
	public const MEDIA_ORIGIN    = 'https://old.kolodahearthstone.ru';
	public const VERSION         = '1.2.0';
	private const MAX_CODE_LEN   = 2048;
	private const DEFAULT_WIDTH  = 170;
	private const DEFAULT_HEIGHT = 60;

	/** Hook registration. */
	public static function register(): void {
		add_shortcode( self::SHORTCODE, array( self::class, 'shortcode' ) );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
		add_filter( 'wp_resource_hints', array( self::class, 'resource_hints' ), 10, 2 );
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_from_delay_js' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_from_delay_js' ) );
		add_filter( 'rocket_lazyload_excluded_attributes', array( self::class, 'exclude_from_rocket_lazyload' ) );
	}

	/**
	 * Validate and normalize a Hearthstone deckstring.
	 *
	 * @param string $raw Raw deck code attribute.
	 * @return string Normalized deck code or empty string when invalid.
	 */
	public static function normalize_code( string $raw ): string {
		$code = preg_replace( '/\s+/', '', $raw );
		if ( ! is_string( $code ) || strlen( $code ) < 16 || strlen( $code ) > self::MAX_CODE_LEN ) {
			return '';
		}
		if ( 1 !== preg_match( '/^[A-Za-z0-9+\/=]+$/', $code ) ) {
			return '';
		}
		return $code;
	}

	/** Whether the current singular document uses archive guide layout or [hs_deck_copy]. */
	public static function is_guide_request(): bool {
		if ( ! is_singular() ) {
			return false;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post ) {
			return false;
		}
		$content = (string) $post->post_content;
		return str_contains( $content, self::MARKER ) || has_shortcode( $content, self::SHORTCODE );
	}

	/** Enqueue scoped CSS and copy handler only on matching singular posts. */
	public static function enqueue(): void {
		if ( ! self::is_guide_request() ) {
			return;
		}
		wp_enqueue_style(
			'hs-old-guide-layout',
			plugin_dir_url( __FILE__ ) . 'guide.css',
			array(),
			self::VERSION
		);
		wp_enqueue_script(
			'hs-old-guide-copy',
			plugin_dir_url( __FILE__ ) . 'copy.js',
			array(),
			self::VERSION,
			true
		);
		wp_script_add_data( 'hs-old-guide-copy', 'strategy', 'defer' );
	}

	/**
	 * Preconnect to the archive media origin on migrated guides that load images from it.
	 *
	 * @param mixed  $urls          Resource hint URLs.
	 * @param string $relation_type Hint relation type (preconnect, dns-prefetch, etc.).
	 * @return array<int, mixed>
	 */
	public static function resource_hints( $urls, string $relation_type ): array {
		if ( ! is_array( $urls ) ) {
			$urls = array();
		}
		if ( 'preconnect' !== $relation_type && 'dns-prefetch' !== $relation_type ) {
			return $urls;
		}
		if ( ! self::is_guide_request() ) {
			return $urls;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || ! str_contains( (string) $post->post_content, self::MEDIA_ORIGIN ) ) {
			return $urls;
		}
		if ( ! in_array( self::MEDIA_ORIGIN, $urls, true ) ) {
			$urls[] = self::MEDIA_ORIGIN;
		}
		return $urls;
	}

	/**
	 * Keep the 1-click deck copy handler out of delayed JS optimizers.
	 *
	 * @param mixed $excluded Current exclusion list.
	 * @return array<int, mixed>
	 */
	public static function exclude_from_delay_js( $excluded ): array {
		if ( ! is_array( $excluded ) ) {
			$excluded = array();
		}
		$needle = 'hs-old-guide-layout/copy.js';
		if ( ! in_array( $needle, $excluded, true ) ) {
			$excluded[] = $needle;
		}
		return $excluded;
	}

	/**
	 * Let archive guide images use native browser loading="lazy" instead of WP Rocket's
	 * JS SVG placeholder swap, which delays scrolling reveals and hides repeated inline icons.
	 *
	 * @param mixed $excluded Current excluded attribute fragments.
	 * @return array<int, mixed>
	 */
	public static function exclude_from_rocket_lazyload( $excluded ): array {
		if ( ! is_array( $excluded ) ) {
			$excluded = array();
		}
		$needle = 'hsog-';
		if ( ! in_array( $needle, $excluded, true ) ) {
			$excluded[] = $needle;
		}
		return $excluded;
	}

	/**
	 * Render a 1-click copy button using the archive deck-code badge image.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 * @return string
	 */
	public static function shortcode( $atts ): string {
		$raw_atts = is_array( $atts ) ? $atts : array();
		$parsed   = shortcode_atts(
			array(
				'code'     => '',
				'image_id' => 0,
				'width'    => self::DEFAULT_WIDTH,
				'label'    => 'Скопировать код колоды',
			),
			$raw_atts,
			self::SHORTCODE
		);

		$code = self::normalize_code( (string) $parsed['code'] );
		if ( '' === $code ) {
			return '';
		}

		$image_id = absint( $parsed['image_id'] );
		$width    = max( 80, min( 400, absint( $parsed['width'] ) ) );
		$label    = trim( wp_strip_all_tags( (string) $parsed['label'] ) );
		if ( '' === $label ) {
			$label = 'Скопировать код колоды';
		}

		$image_url = '';
		if ( $image_id > 0 ) {
			$resolved = wp_get_attachment_image_url( $image_id, 'full' );
			if ( is_string( $resolved ) ) {
				$image_url = $resolved;
			}
		}

		if ( '' !== $image_url ) {
			$height = (int) round( $width * ( self::DEFAULT_HEIGHT / self::DEFAULT_WIDTH ) );
			$inner  = sprintf(
				'<img class="hsog-copy-img" src="%1$s" alt="" width="%2$d" height="%3$d" style="width:%2$dpx;" loading="lazy" decoding="async" />',
				esc_url( $image_url ),
				$width,
				$height
			);
			$btn_cl = 'hsog-copy-btn hsog-copy-btn--img';
		} else {
			$inner  = '<span class="hsog-copy-fallback">' . esc_html( $label ) . '</span>';
			$btn_cl = 'hsog-copy-btn hsog-copy-btn--text';
		}

		return sprintf(
			'<span class="hsog-copy-wrap"><button type="button" class="%1$s" data-hsog-code="%2$s" aria-label="%3$s">%4$s<span class="hsog-copy-toast" aria-live="polite"></span></button></span>',
			esc_attr( $btn_cl ),
			esc_attr( $code ),
			esc_attr( $label ),
			$inner
		);
	}
}
