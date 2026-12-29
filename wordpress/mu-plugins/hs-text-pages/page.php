<?php
/**
 * Template, masthead and content of the text pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-static-assets/version.php';
require_once __DIR__ . '/../common-virtual-page/links.php';

/**
 * Takes over only the published pages of HS_Text_Pages_List.
 *
 * @phpstan-import-type Page from HS_Text_Pages_List
 */
final class HS_Text_Pages {

	/** Masthead shared by the sections; without its renderer the theme template stays. */
	private const HEAD_HOOK = 'hs_render_section_head';

	/** Fallback for an unavailable stylesheet. */
	private const STYLE_VERSION = '1.0.0';

	/**
	 * Settings of the page being shown.
	 *
	 * @var array<string, mixed>|null
	 * @phpstan-var Page|null
	 */
	private static ?array $page = null;

	/** Hook registration. */
	public static function register(): void {
		// After tdc_template_include (99), which hands pages to the Standard Pack.
		add_filter( 'template_include', array( self::class, 'template' ), 100 );
	}

	/**
	 * Own template for a listed page.
	 *
	 * @param mixed $template Theme template.
	 * @return mixed
	 */
	public static function template( $template ) {
		if ( ! is_page() || is_preview() || is_embed() || ! has_action( self::HEAD_HOOK ) || ! is_readable( __DIR__ . '/template.php' ) ) {
			return $template;
		}
		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return $template;
		}
		self::$page = HS_Text_Pages_List::find( (string) get_page_uri( $post ) );
		if ( null === self::$page ) {
			return $template;
		}
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 20 );
		// Before the blocks, shortcodes and the card links of other modules, which work on the clean text.
		add_filter( 'the_content', array( self::class, 'content' ), 1 );
		// After the walkthrough titles of the class archives (35).
		add_filter( 'the_content', array( self::class, 'titles' ), 40 );
		add_filter( 'get_post_metadata', array( self::class, 'theme_settings' ), 10, 3 );
		return __DIR__ . '/template.php';
	}

	/**
	 * Theme settings that no longer fit the page: the logo is an H1 on a page of latest posts, and an old page names a sidebar that is empty now.
	 *
	 * @param mixed  $value Value from an earlier filter, null for the stored one.
	 * @param int    $id    Post.
	 * @param string $key   Meta key.
	 * @return mixed
	 */
	public static function theme_settings( $value, $id, $key ) {
		if ( ! in_array( $key, array( '_wp_page_template', 'td_page' ), true ) || get_queried_object_id() !== (int) $id ) {
			return $value;
		}
		if ( '_wp_page_template' === $key ) {
			return array( 'page-pagebuilder-title.php' );
		}
		remove_filter( 'get_post_metadata', array( self::class, 'theme_settings' ), 10 );
		$settings = get_post_meta( $id, $key, true );
		add_filter( 'get_post_metadata', array( self::class, 'theme_settings' ), 10, 3 );
		return array( is_array( $settings ) ? array_diff_key( $settings, array( 'td_sidebar' => true ) ) : $settings );
	}

	/** Section styles, the common titles and links, and the few rules of the text itself. */
	public static function enqueue(): void {
		do_action( 'hs_enqueue_section_style' );
		if ( class_exists( 'HS_Article_Cards_Render' ) ) {
			HS_Article_Cards_Render::component_assets();
		}
		$file = __DIR__ . '/text-pages.css';
		wp_enqueue_style( 'hs-text-pages', plugin_dir_url( $file ) . basename( $file ), array(), hs_static_asset_version( $file, self::STYLE_VERSION ) );
		do_action( 'hs_enqueue_tool_controls', 'hs-text-pages' );
	}

	/** Masthead: art, trail through the parent pages, title, one line and the facts. */
	public static function head(): void {
		$post = get_queried_object();
		if ( null === self::$page || ! $post instanceof WP_Post ) {
			return;
		}
		$trail = array( array( 'Главная', home_url( '/' ) ) );
		foreach ( array_reverse( get_post_ancestors( $post ) ) as $parent ) {
			if ( 'publish' === get_post_status( $parent ) ) {
				$trail[] = array( get_the_title( $parent ), (string) get_permalink( $parent ) );
			}
		}
		$title   = get_the_title( $post );
		$trail[] = array( $title, '' );
		do_action( self::HEAD_HOOK, $title, self::$page['art'], $trail, self::$page['desc'] ?? '', self::facts( self::$page ) );
	}

	/**
	 * Facts of the masthead. An archive page says its year and where the current data is.
	 *
	 * @param array<string, mixed> $page Settings.
	 * @phpstan-param Page $page
	 * @return array<int, string|array{text: string, before?: string, url?: string}>
	 */
	public static function facts( array $page ): array {
		if ( isset( $page['facts'] ) ) {
			return is_callable( $page['facts'] ) ? call_user_func( $page['facts'] ) : array();
		}
		if ( ! isset( $page['year'] ) ) {
			return array();
		}
		$facts = array( 'страница ' . $page['year'] . ' года' );
		if ( isset( $page['now'] ) ) {
			$facts[] = array(
				'before' => 'сейчас — ',
				'text'   => $page['now'][1],
				'url'    => home_url( $page['now'][0] ),
			);
		}
		return $facts;
	}

	/** Whether the page has the theme sidebar. An archive page always has one, so its lines stay readable; the wide rating never. */
	public static function has_sidebar(): bool {
		if ( 'rating' === ( self::$page['body'] ?? '' ) ) {
			return false;
		}
		$settings = get_post_meta( get_queried_object_id(), 'td_page', true );
		return isset( self::$page['year'] ) || ! is_array( $settings ) || 'no_sidebar' !== ( $settings['td_sidebar_position'] ?? '' );
	}

	/** Lists of links under the text. */
	public static function links(): string {
		$html = '';
		foreach ( self::$page['links'] ?? array() as $title => $links ) {
			$html .= HS_Section_Links::html( $title, $links );
		}
		return $html;
	}

	/**
	 * Displayed content of the page.
	 *
	 * @param mixed $content Stored content.
	 * @return mixed
	 */
	public static function content( $content ) {
		if ( null === self::$page || ! is_string( $content ) || ! in_the_loop() || get_the_ID() !== get_queried_object_id() ) {
			return $content;
		}
		return 'stored' === self::$page['body'] ? $content : self::text( self::$page, $content, get_the_title() );
	}

	/**
	 * Section titles of the text in the common look.
	 *
	 * @param mixed $html Displayed content.
	 * @return mixed
	 */
	public static function titles( $html ) {
		return is_string( $html ) ? preg_replace( '/<h2(?![^>]*\sclass=)/', '<h2 class="hs-article-component hs-v-section"', $html ) ?? $html : $html;
	}

	/**
	 * Text of a page by its settings.
	 *
	 * @param array<string, mixed> $page    Settings.
	 * @param string               $content Stored content.
	 * @param string               $title   Page title.
	 * @phpstan-param Page $page
	 */
	public static function text( array $page, string $content, string $title ): string {
		$lead = isset( $page['lead'] ) ? '<p>' . esc_html( $page['lead'] ) . '</p>' : '';
		if ( 'none' === $page['body'] ) {
			return $lead;
		}
		if ( 'rating' === $page['body'] ) {
			return $lead . HS_Text_Pages_Clean::rating( $content );
		}
		foreach ( $page['edit'] ?? array() as $pattern => $replacement ) {
			$content = preg_replace( $pattern, $replacement, $content ) ?? $content;
		}
		return $lead . HS_Text_Pages_Clean::html( $content, html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ), HS_Text_Pages_List::LOST );
	}
}
