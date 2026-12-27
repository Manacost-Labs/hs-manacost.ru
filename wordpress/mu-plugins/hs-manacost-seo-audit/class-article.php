<?php
/**
 * Align IndexPilot with Newspaper and the two registered VIP shortcodes.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Keep public headings and metadata consistent with the displayed content. */
final class HS_Manacost_SEO_Article {

	/** Exact public copy shared by Newspaper and, for the season guide, IndexPilot. */
	private const SUBTITLES = array(
		327522 => array( '<p class="td-post-sub-title">одами этот контроль переживал' => '<p class="td-post-sub-title">Годами этот контроль переживал' ),
		322301 => array( 'в новом 15-м сезоне Полей сражений «Искаженная таверна»' => 'в новом 15-м сезоне Полей сражений «Искаженная Империя»' ),
	);

	/** Run after IndexPilot's own paywall marker. */
	public static function register(): void {
		add_action( 'indexpilot_schema_graph', array( self::class, 'graph' ), 30, 2 );
		add_filter( 'indexpilot_news_sitemap_include_post', array( self::class, 'include_in_news_sitemap' ), 10, 2 );
		add_action( 'template_redirect', array( self::class, 'prepare' ), 99 );
	}

	/**
	 * Keep paywalled VIP posts out of /sitemap-news.xml while retaining them in post sitemaps.
	 *
	 * @param bool  $allowed Current decision.
	 * @param mixed $post    Candidate post.
	 */
	public static function include_in_news_sitemap( bool $allowed, $post ): bool {
		if ( ! $allowed || ! $post instanceof WP_Post ) {
			return $allowed;
		}
		$content = (string) $post->post_content;
		if ( has_shortcode( $content, 'panelVIP' ) || has_shortcode( $content, 'vip_locker' ) ) {
			return false;
		}
		if ( function_exists( 'has_category' ) && has_category( 'vip', $post ) ) {
			return false;
		}
		return true;
	}

	/**
	 * Use the stored UTC instants, including for historical timezone changes.
	 *
	 * @param mixed $graph   IndexPilot graph.
	 * @param mixed $context IndexPilot context.
	 */
	public static function graph( $graph, $context ): void {
		if ( 'post' !== ( $context->type ?? '' ) || empty( $context->object_id )
			|| ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$post = get_post( (int) $context->object_id );
		if ( ! $post instanceof WP_Post || 'post' !== $post->post_type || 'publish' !== $post->post_status || '' !== $post->post_password ) {
			return;
		}
		$published = get_post_datetime( $post, 'date', 'gmt' );
		$modified  = get_post_datetime( $post, 'modified', 'gmt' );
		foreach ( $graph->nodes() as $node ) {
			$id      = (string) ( $node['@id'] ?? '' );
			$article = str_ends_with( $id, '#article' );
			if ( ! $article && ! str_ends_with( $id, '#webpage' ) ) {
				continue;
			}
			if ( $published && $modified ) {
				$node['datePublished'] = $published->format( DATE_W3C );
				$node['dateModified']  = max( $published, $modified )->format( DATE_W3C );
			}
			if ( $article && ( has_shortcode( $post->post_content, 'panelVIP' )
				|| ( empty( $node['hasPart'] ) && has_shortcode( $post->post_content, 'vip_locker' ) ) ) ) {
				$node['isAccessibleForFree'] = false;
				$node['hasPart']             = array(
					'@type'               => 'WebPageElement',
					'isAccessibleForFree' => false,
					'cssSelector'         => '.svl-wrapper',
				);
			}
			$graph->add( $node );
		}
	}

	/**
	 * The theme calls get_the_time with the site's legacy English date format.
	 * Keep machine-readable dates, timestamps and other items unchanged.
	 *
	 * @param int|string $value  Original output.
	 * @param string     $format Requested format.
	 * @param WP_Post    $post   Post being displayed.
	 * @return int|string
	 */
	public static function display_date( $value, string $format, WP_Post $post ) {
		if ( 'M j, Y' === $format && get_queried_object_id() === $post->ID ) {
			$date = get_the_date( 'j F Y', $post );
			return false === $date ? $value : $date;
		}
		return $value;
	}

	/** Only buffer the two forms and articles with a reviewed correction. */
	public static function prepare(): void {
		if ( is_page( 'jobs' ) || is_page( 'feedback' ) ) {
			if ( ! is_preview() && ! is_customize_preview() && ! is_feed() && ! wp_doing_ajax() && ! wp_is_json_request() ) {
				ob_start( array( self::class, 'form_title' ) );
			}
			return;
		}
		$post = HS_Manacost_SEO_Archives::article();
		if ( $post || HS_Manacost_SEO_Archives::article( 'hs_deck' ) ) {
			add_filter( 'get_the_time', array( self::class, 'display_date' ), 10, 3 );
			add_action(
				'wp_enqueue_scripts',
				static function (): void {
					wp_enqueue_script(
						'hs-article-count-label',
						plugin_dir_url( __FILE__ ) . 'count-label.js',
						array(),
						'1.0.0',
						array(
							'strategy'  => 'defer',
							'in_footer' => true,
						)
					);
				}
			);
		}
		if ( $post && isset( self::SUBTITLES[ $post->ID ] ) ) {
			$copy = self::SUBTITLES[ $post->ID ];
			ob_start( static fn( string $html ): string => strtr( $html, $copy ) );
		}
		if ( ! $post || $post->post_modified_gmt >= $post->post_date_gmt ) {
			return;
		}
		$published = get_post_datetime( $post, 'date', 'gmt' );
		$modified  = get_post_datetime( $post, 'modified', 'gmt' );
		if ( $published && $modified && $modified < $published ) {
			ob_start( static fn( string $html ): string => self::repair_modified( $html, $modified->format( DATE_W3C ), $published->format( DATE_W3C ) ) );
		}
	}

	/**
	 * Drop the hidden Newspaper heading only when a form supplies the visible one.
	 *
	 * @param string $html Rendered document.
	 */
	public static function form_title( string $html ): string {
		return preg_replace(
			'~<div class="td-page-header">\s*<h1 class="entry-title td-page-title">\s*<span>[^<]+</span>\s*</h1>\s*</div>'
			. '(?=\s*<div class="td-page-content tagdiv-type">\s*<div id="mc-(?:jobs|feedback)"[^>]*>(?:\s*<(?:div|header)\b[^>]*>){1,2}\s*<h1>[^<]+</h1>)~',
			'',
			$html,
			1
		) ?? $html;
	}

	/**
	 * Replace only Newspaper's matching primary article metatag.
	 *
	 * @param string $html      Rendered document.
	 * @param string $modified  Original timestamp.
	 * @param string $published Publication timestamp.
	 */
	public static function repair_modified( string $html, string $modified, string $published ): string {
		$prefix = '<meta itemprop="dateModified" content="';
		$offset = strpos( $html, $prefix . $modified . '">' );
		return false === $offset ? $html : substr_replace( $html, $published, $offset + strlen( $prefix ), strlen( $modified ) );
	}
}
