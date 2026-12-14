<?php
/**
 * Clean fallback handlers for retired Visual Composer shortcodes on archived pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prevents unexpanded [vc_*] shortcodes from leaking into visible HTML, descriptions, and Open Graph
 * on legacy tournament/league archives without deleting archived pages.
 */
final class HS_Manacost_SEO_Legacy_Shortcodes {

	private const UNWRAP_TAGS = array(
		'vc_row',
		'vc_row_inner',
		'vc_column',
		'vc_column_inner',
		'vc_column_text',
		'vc_tta_tabs',
		'vc_tta_section',
	);

	private const STRIP_TAGS = array(
		'vc_empty_space',
		'vc_raw_js',
		'vc_raw_html',
		'vc_single_image',
		'vc_widget_sidebar',
		'vc_posts_slider',
		'ult_buttons',
		'quick-chat',
	);

	/** Registers fallback shortcode handlers after plugins register theirs. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_fallbacks' ), 99 );
		add_filter( 'indexpilot_description', array( self::class, 'clean_description' ), 25 );
	}

	/** Registers handlers only for tags that no active plugin registered. */
	public static function register_fallbacks(): void {
		if ( ! function_exists( 'shortcode_exists' ) || ! function_exists( 'add_shortcode' ) ) {
			return;
		}
		foreach ( self::UNWRAP_TAGS as $tag ) {
			if ( ! shortcode_exists( $tag ) ) {
				add_shortcode( $tag, array( self::class, 'unwrap' ) );
			}
		}
		foreach ( self::STRIP_TAGS as $tag ) {
			if ( ! shortcode_exists( $tag ) ) {
				add_shortcode( $tag, array( self::class, 'drop' ) );
			}
		}
		if ( ! shortcode_exists( 'vc_button' ) ) {
			add_shortcode( 'vc_button', array( self::class, 'button' ) );
		}
		if ( ! shortcode_exists( 'vc_text_separator' ) ) {
			add_shortcode( 'vc_text_separator', array( self::class, 'separator' ) );
		}
		if ( ! shortcode_exists( 'vc_message' ) ) {
			add_shortcode( 'vc_message', array( self::class, 'message' ) );
		}
	}

	/**
	 * Renders inner content of layout wrapper shortcodes.
	 *
	 * @param array<string, mixed>|string $atts    Shortcode attributes.
	 * @param string|null                 $content Enclosed content.
	 */
	public static function unwrap( $atts = array(), ?string $content = null ): string {
		unset( $atts );
		return null === $content ? '' : do_shortcode( $content );
	}

	/** Drops obsolete script/widget placeholders cleanly. */
	public static function drop(): string {
		return '';
	}

	/**
	 * Renders a retired [vc_button title="..." href="..."] as a plain safe link.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 */
	public static function button( $atts = array() ): string {
		$attrs = is_array( $atts ) ? $atts : array();
		$title = trim( wp_strip_all_tags( (string) ( $attrs['title'] ?? '' ) ) );
		$href  = trim( (string) ( $attrs['href'] ?? '' ) );
		if ( '' === $title ) {
			return '';
		}
		if ( '' === $href || 1 !== preg_match( '#^(?:https?://|/(?!/))#i', $href ) ) {
			return '<p class="hs-legacy-btn-label">' . esc_html( $title ) . '</p>';
		}
		return '<p class="hs-legacy-btn-wrap"><a class="hs-legacy-btn" href="' . esc_url( $href ) . '">' . esc_html( $title ) . '</a></p>';
	}

	/**
	 * Renders a retired [vc_text_separator title="..."] as a subheading or horizontal rule.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 */
	public static function separator( $atts = array() ): string {
		$attrs = is_array( $atts ) ? $atts : array();
		$title = trim( wp_strip_all_tags( (string) ( $attrs['title'] ?? '' ) ) );
		return '' === $title ? '<hr class="hs-legacy-sep">' : '<h3 class="hs-legacy-sep">' . esc_html( $title ) . '</h3>';
	}

	/**
	 * Renders a retired [vc_message]...[/vc_message] as a simple note box.
	 *
	 * @param array<string, mixed>|string $atts    Shortcode attributes.
	 * @param string|null                 $content Enclosed content.
	 */
	public static function message( $atts = array(), ?string $content = null ): string {
		unset( $atts );
		$inner = trim( null === $content ? '' : do_shortcode( $content ) );
		return '' === $inner ? '' : '<div class="hs-legacy-note">' . wp_kses_post( $inner ) . '</div>';
	}

	/**
	 * Removes unexpanded retired shortcode tokens if an auto-generated meta description captured them.
	 *
	 * @param mixed $description Meta description.
	 * @return mixed
	 */
	public static function clean_description( $description ) {
		if ( ! is_string( $description ) || ! str_contains( $description, '[' ) ) {
			return $description;
		}
		// Never expose paid VIP content inside [vip_locker] or legacy [panelVIP] in meta descriptions.
		$cleaned = preg_replace(
			array(
				'/\[(?:vip_locker|panelVIP)\b.*?\[\/(?:vip_locker|panelVIP)\]/isu',
				'/\[(?:vip_locker|panelVIP)\b.*$/isu',
				'/\[\/?(?:vc_[a-z0-9_]+|ult_buttons|quick-chat|firestone_stats|hs_deck_archetypes|hs_matchups|hs_cards_library|bg_strategy|panelVIP|arena_tier_list|decks)\b[^\]]*\]/iu',
			),
			' ',
			$description
		);
		if ( ! is_string( $cleaned ) ) {
			return $description;
		}
		return trim( (string) preg_replace( '/\s+/u', ' ', $cleaned ) );
	}
}
