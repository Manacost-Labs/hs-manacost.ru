<?php
/**
 * On-page SEO, Schema.org freshness, content image alt enrichment, and AdSense CLS reservation.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Handles post-level schema/title hygiene, card/content image alt enrichment, and AdSense CLS guard.
 */
final class HS_Manacost_SEO_Content {

	/**
	 * Maximum age in days for a post to keep schema.org NewsArticle instead of Article.
	 */
	public const NEWS_MAX_AGE_DAYS = 30;

	/**
	 * Minimum UTF-8 length below which a singular post title without game/brand gets the suffix.
	 */
	public const SHORT_TITLE_LIMIT = 40;

	/**
	 * Cached card-ID to Russian card-name map for the current request.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $card_names = null;

	/**
	 * Registers schema, content alt and AdSense CLS hooks.
	 */
	public static function register(): void {
		add_filter( 'indexpilot_robots', array( self::class, 'library_robots' ), 30, 2 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'filter_schema_graph' ), 20, 2 );
		add_action( 'template_redirect', array( self::class, 'send_feed_robots_header' ), 20 );
		add_filter( 'the_content', array( self::class, 'fill_content_image_alts' ), 95 );
		add_action( 'wp_head', array( self::class, 'render_adsense_cls_css' ), 5 );
	}

	/**
	 * Sends X-Robots-Tag: noindex, follow on public RSS/Atom feeds so feed XML is not indexed.
	 * Preserves stricter staging/direct/mirror policies without overriding them.
	 */
	public static function send_feed_robots_header(): void {
		if ( ! is_feed() || headers_sent() || ! self::should_send_feed_robots_header() ) {
			return;
		}
		header( 'X-Robots-Tag: noindex, follow', true );
	}

	/**
	 * Determines whether the current primary site feed should emit X-Robots-Tag: noindex, follow.
	 *
	 * @return bool
	 */
	public static function should_send_feed_robots_header(): bool {
		if ( '0' === (string) get_option( 'blog_public', '1' ) ) {
			return false;
		}
		if ( class_exists( 'Manacost_Domain_Mirror' )
			&& ( Manacost_Domain_Mirror::is_mirror() || Manacost_Domain_Mirror::is_direct_host() ) ) {
			return false;
		}
		return true;
	}

	/**
	 * IndexPilot builds post and page sitemaps separately. Only the page owns
	 * this shared URL. Stop excluding the post if the permalinks diverge.
	 *
	 * @param mixed $robots  Existing robots directives.
	 * @param mixed $context IndexPilot resolver context.
	 * @return mixed
	 */
	public static function library_robots( $robots, $context ) {
		if ( 298279 !== ( $context->object_id ?? null ) || 'post' !== ( $context->type ?? null )
			|| 'post' !== ( $context->subtype ?? null ) || ! is_array( $robots ) || in_array( 'noindex', $robots, true ) ) {
			return $robots;
		}

		$page = get_post( 295404 );
		$post = get_post( 298279 );
		$url  = home_url( '/biblioteka-kart/' );
		if ( ! ( $page instanceof WP_Post ) || ! ( $post instanceof WP_Post )
			|| 'page' !== $page->post_type || 'post' !== $post->post_type
			|| 'publish' !== $page->post_status || '' !== $page->post_password
			|| get_permalink( $page ) !== $url || get_permalink( $post ) !== $url
			|| url_to_postid( $url ) !== $page->ID ) {
			return $robots;
		}

		$robots   = array_diff( $robots, array( 'index' ) );
		$robots[] = 'noindex';
		return array_values( $robots );
	}

	/**
	 * Enriches a short singular post title (< 40 UTF-8 chars without Hearthstone/Манакост).
	 *
	 * @param string $title Resolved title.
	 * @return string
	 */
	public static function enrich_short_title( string $title ): string {
		$clean = trim( $title );
		if ( '' === $clean ) {
			return $title;
		}

		$length = function_exists( 'mb_strlen' ) ? mb_strlen( $clean, 'UTF-8' ) : strlen( $clean );
		if ( $length >= self::SHORT_TITLE_LIMIT ) {
			return $title;
		}

		if ( 1 === preg_match( '/hearthstone|манакост|manacost/iu', $clean ) ) {
			return $title;
		}

		return $clean . ' — Hearthstone | Манакост';
	}

	/**
	 * Downgrades NewsArticle to Article for posts published more than 30 days ago.
	 *
	 * @param mixed $graph   IndexPilot schema graph instance.
	 * @param mixed $context IndexPilot context object.
	 */
	public static function filter_schema_graph( $graph, $context ): void {
		if ( ! is_object( $graph ) || ! method_exists( $graph, 'first' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}

		$node = $graph->first( 'NewsArticle' );
		if ( ! is_array( $node ) ) {
			return;
		}

		$published_ts = 0;
		if ( ! empty( $node['datePublished'] ) && is_string( $node['datePublished'] ) ) {
			$parsed       = strtotime( $node['datePublished'] );
			$published_ts = false !== $parsed ? $parsed : 0;
		}

		if ( 0 === $published_ts && is_object( $context ) && ! empty( $context->object_id ) && function_exists( 'get_post_time' ) ) {
			$published_ts = (int) get_post_time( 'U', true, (int) $context->object_id );
		}

		if ( $published_ts > 0 && self::should_downgrade_news_article( $published_ts, time() ) ) {
			$node['@type'] = 'Article';
			$graph->add( $node );
		}
	}

	/**
	 * Checks whether a NewsArticle timestamp is older than the allowed freshness window.
	 *
	 * @param int $published_ts Publish Unix timestamp.
	 * @param int $now          Current Unix timestamp.
	 * @return bool
	 */
	public static function should_downgrade_news_article( int $published_ts, int $now ): bool {
		return $published_ts > 0 && ( $now - $published_ts ) > ( self::NEWS_MAX_AGE_DAYS * DAY_IN_SECONDS );
	}

	/**
	 * Fills empty or missing alt attributes on content images using the HS card dictionary,
	 * attachment metadata, or the post title as a safe fallback.
	 *
	 * @param string $content Rendered post HTML.
	 * @return string
	 */
	public static function fill_content_image_alts( string $content ): string {
		if ( '' === $content || false === stripos( $content, '<img' ) || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $content;
		}

		$fallback_title = '';
		if ( function_exists( 'get_the_title' ) ) {
			$fallback_title = trim( html_entity_decode( wp_strip_all_tags( (string) get_the_title() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		}

		return self::enrich_img_alts_in_html( $content, self::card_name_map(), $fallback_title );
	}

	/**
	 * Pure helper that populates missing/empty alt attributes in HTML img tags.
	 *
	 * @param string                $html           HTML fragment.
	 * @param array<string, string> $card_names     Uppercase card ID => Russian card name.
	 * @param string                $fallback_title Post title fallback.
	 * @return string
	 */
	public static function enrich_img_alts_in_html( string $html, array $card_names, string $fallback_title = '' ): string {
		if ( '' === $html || false === stripos( $html, '<img' ) || ! class_exists( 'WP_HTML_Tag_Processor' ) ) {
			return $html;
		}

		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag( array( 'tag_name' => 'IMG' ) ) ) {
			$existing_alt = $processor->get_attribute( 'alt' );
			if ( is_string( $existing_alt ) && '' !== trim( $existing_alt ) ) {
				continue;
			}

			if ( 'true' === strtolower( (string) $processor->get_attribute( 'aria-hidden' ) ) ) {
				continue;
			}

			$classes = (string) $processor->get_attribute( 'class' );
			if ( 1 === preg_match( '/(?:^|\s)(?:deck-chip-icon|hs-chip-icon|deck-class-icon|hs-mi-deck-icon|deck-archetype-link-logo)(?:\s|$)/', $classes ) ) {
				continue;
			}

			$src      = (string) ( $processor->get_attribute( 'data-lazy-src' ) ?? $processor->get_attribute( 'src' ) ?? '' );
			$resolved = self::resolve_card_alt_from_src( $src, $card_names );

			if ( '' === $resolved && 1 === preg_match( '/\bwp-image-(\d+)\b/', $classes, $att_match ) ) {
				$resolved = self::resolve_attachment_alt( (int) $att_match[1] );
			}

			if ( '' === $resolved && '' !== $fallback_title ) {
				$resolved = $fallback_title;
			}

			if ( '' !== $resolved ) {
				$processor->set_attribute( 'alt', $resolved );
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Attempts to resolve a Hearthstone card name from a card image URL.
	 *
	 * @param string                $src        Image URL.
	 * @param array<string, string> $card_names Uppercase card ID => Russian card name.
	 * @return string
	 */
	public static function resolve_card_alt_from_src( string $src, array $card_names ): string {
		if ( '' === $src || empty( $card_names ) ) {
			return '';
		}

		$decoded = rawurldecode( $src );
		if ( 1 !== preg_match( '#(?:/|=)([A-Z0-9]{2,12}_[A-Z0-9_]{2,24})\.(?:png|webp|jpe?g)(?:\?|$)#i', $decoded, $matches ) ) {
			return '';
		}

		$card_id = strtoupper( $matches[1] );
		return $card_names[ $card_id ] ?? '';
	}

	/**
	 * Reserves minimal vertical space for filled AdSense blocks to reduce CLS.
	 */
	public static function render_adsense_cls_css(): void {
		if ( is_admin() ) {
			return;
		}

		echo "<style id=\"hs-adsense-cls-guard\">.code-block ins.adsbygoogle:not([data-ad-status=\"unfilled\"]){display:block;min-height:90px}</style>\n";
	}

	/**
	 * Resolves a meaningful attachment alt or title for wp-image-{ID} images.
	 *
	 * @param int $attachment_id Attachment post ID.
	 * @return string
	 */
	private static function resolve_attachment_alt( int $attachment_id ): string {
		if ( $attachment_id <= 0 || ! function_exists( 'get_post_meta' ) ) {
			return '';
		}

		$meta_alt = trim( (string) get_post_meta( $attachment_id, '_wp_attachment_image_alt', true ) );
		if ( '' !== $meta_alt ) {
			return $meta_alt;
		}

		if ( ! function_exists( 'get_the_title' ) ) {
			return '';
		}

		$title = trim( html_entity_decode( wp_strip_all_tags( (string) get_the_title( $attachment_id ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		if ( '' === $title || 1 === preg_match( '/^(?:img|image|photo|unnamed|screenshot|deck-[a-f0-9]+|\d+[\d_\-x]*)$/i', $title ) ) {
			return '';
		}

		return $title;
	}

	/**
	 * Loads the card-ID to Russian display-name map from hs-tooltip if available.
	 *
	 * @return array<string, string>
	 */
	private static function card_name_map(): array {
		if ( null !== self::$card_names ) {
			return self::$card_names;
		}

		self::$card_names = array();
		if ( ! function_exists( 'hs_smart_tooltip_get_dictionary' ) ) {
			return self::$card_names;
		}

		$dict  = hs_smart_tooltip_get_dictionary();
		$by_id = is_array( $dict ) && isset( $dict['by_id'] ) && is_array( $dict['by_id'] ) ? $dict['by_id'] : array();
		foreach ( $by_id as $card_id => $entry ) {
			if ( is_array( $entry ) && ! empty( $entry['name'] ) && is_string( $entry['name'] ) ) {
				self::$card_names[ strtoupper( (string) $card_id ) ] = trim( $entry['name'] );
			}
		}

		return self::$card_names;
	}
}
