<?php
/**
 * Plugin Name: Manacost Article Cover Loading
 * Description: Prioritizes the Newspaper article cover and keeps its title and article text legible.
 * Version: 1.5.0
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Prioritizes the public article cover without changing content image sources. */
final class Manacost_Article_Cover {
	private const COVER_VERSION     = '?mc-cover=1';
	private const MOBILE_MIN_WIDTH  = 640;
	private const MOBILE_MAX_WIDTH  = 768;
	private const SITE_MEDIA_PREFIX = 'https://(?:hs-manacost\.ru|hs-manacost\.com|test\.hs-manacost\.ru)/wp-content/uploads/';

	/** Registers a non-Rocket fallback and a final, cacheable Rocket pass. */
	public static function boot(): void {
		add_action( 'wp_head', array( __CLASS__, 'article_styles' ) );
		add_action( 'template_redirect', array( __CLASS__, 'start' ), -201 );
		add_filter( 'rocket_buffer', array( __CLASS__, 'filter_html' ), PHP_INT_MAX );
		add_filter( 'perfmatters_output_buffer', array( __CLASS__, 'align_prepared_cover_at_delivery' ), PHP_INT_MAX );
		add_filter( 'wp_lazy_loading_enabled', array( __CLASS__, 'preview_image_loading' ), PHP_INT_MAX, 3 );
	}

	/** Keep the shade attached to the full headline, including when it wraps above the theme's gradient. */
	public static function article_styles(): void {
		if ( ! is_singular( 'post' ) ) {
			return;
		}
		?>
		<style id="manacost-article-reading">
			@media (min-width: 768px) {
				.single-post .td-post-template-3 .td-image-gradient > .td-post-title::before {
					content: "";
					position: absolute;
					inset: -72px -25% 0 0;
					z-index: -1;
					background: linear-gradient(transparent, rgba(3, 10, 16, .64) 72px, rgba(3, 10, 16, .4));
					pointer-events: none;
				}
				.single-post .td-post-template-3 .td-image-gradient .entry-title {
					font-weight: 700;
					text-shadow: 0 2px 6px rgba(0, 0, 0, .7);
				}
			}
			@media (max-width: 767px) {
				.single-post .td-post-content :is(p, li):is([align="justify" i], [style*="text-align: justify" i], [style*="text-align:justify" i]) {
					text-align: start !important;
				}
			}
			/* Legacy editor highlights on light paper. Leave custom backgrounds and the dark theme alone. */
			html:not([data-hs-theme="dark"]) .single-post .td-post-content :is(span, a)[style="color: #00ccff;" i] { color: #00617a !important; }
			html:not([data-hs-theme="dark"]) .single-post .td-post-content :is(span, a)[style="color: #ffcc00;" i] { color: #805100 !important; }
			html:not([data-hs-theme="dark"]) .single-post .td-post-content :is(span, a)[style="color: #999999;" i] { color: #585858 !important; }
		</style>
		<?php
	}

	/**
	 * Let core choose eager and lazy images in a preview where Rocket skips its loader.
	 *
	 * @param bool   $enabled Existing loading policy.
	 * @param string $tag     Element name.
	 * @param string $context WordPress rendering context.
	 * @return bool
	 */
	public static function preview_image_loading( bool $enabled, string $tag, string $context ): bool {
		if ( $enabled || 'img' !== $tag || 'the_content' !== $context || ! is_preview() ) {
			return $enabled;
		}

		return ( ! defined( 'MANACOST_ARTICLE_COVER_ENABLED' ) || MANACOST_ARTICLE_COVER_ENABLED )
			&& is_singular( 'post' ) && is_user_logged_in() && ! is_admin()
			&& ! is_feed() && ! is_embed() && ! wp_doing_ajax()
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST )
			&& get_the_ID() === get_queried_object_id();
	}

	/** Starts the public article buffer before the other first-view optimizers. */
	public static function start(): void {
		if ( self::is_eligible() ) {
			ob_start( array( __CLASS__, 'optimize_html' ) );
		}
	}

	/**
	 * Corrects Rocket's final HTML before it is written to page cache.
	 *
	 * @param string $html Rendered HTML.
	 * @return string
	 */
	public static function filter_html( string $html ): string {
		return self::is_eligible() ? self::optimize_html( $html ) : $html;
	}

	/**
	 * Reconciles a prepared cover if the final optimizer changed a preload again.
	 *
	 * @param string $html Final Perfmatters HTML.
	 */
	public static function align_prepared_cover_at_delivery( string $html ): string {
		if ( ! str_contains( $html, '.manacost-mobile-v1.png' ) || ! wp_is_mobile() ) {
			return $html;
		}

		return self::filter_html( $html );
	}

	/** Limit the shared Newspaper cover pass to public articles and individual decks. */
	private static function is_eligible(): bool {
		if ( defined( 'MANACOST_ARTICLE_COVER_ENABLED' ) && ! MANACOST_ARTICLE_COVER_ENABLED ) {
			return false;
		}

		return is_singular( array( 'post', 'hs_deck' ) )
			&& ! is_admin()
			&& ! is_user_logged_in()
			&& ! wp_doing_ajax()
			&& ! is_feed()
			&& ! is_preview()
			&& ! is_embed()
			&& ! ( defined( 'REST_REQUEST' ) && REST_REQUEST );
	}

	/**
	 * Restores responsive attributes and promotes only the supported cover IMG.
	 *
	 * @param string $html Rendered HTML, possibly already processed by Rocket.
	 * @return string
	 */
	public static function optimize_html( string $html ): string {
		if ( false === stripos( $html, '</head>' ) ) {
			return $html;
		}

		$cover = self::find_cover( $html );
		if ( null === $cover ) {
			return $html;
		}

		$attributes = array();
		foreach ( array( 'src', 'srcset', 'sizes' ) as $name ) {
			$value               = $cover->get_attribute( 'data-lazy-' . $name ) ?? $cover->get_attribute( $name );
			$attributes[ $name ] = is_string( $value ) ? $value : '';
		}

		if ( ! preg_match( '#^(?:https?:)?//#i', $attributes['src'] ) ) {
			return $html;
		}
		$source_url = $attributes['src'];
		$attributes = self::archive_cover( $cover, $attributes );
		$attributes = self::bound_mobile_candidates( $attributes );

		$attributes['src']    = self::negotiated_cover_url( $attributes['src'] );
		$attributes['srcset'] = preg_replace_callback(
			'~(^|,\s*)(https://[^,\s]+)(?=\s+\d+w(?:,|$))~i',
			static fn( array $candidate ): string => $candidate[1] . self::negotiated_cover_url( $candidate[2] ),
			$attributes['srcset'],
			12
		) ?? $attributes['srcset'];

		foreach ( $attributes as $name => $value ) {
			if ( '' !== $value ) {
				$cover->set_attribute( $name, $value );
			}
			$cover->remove_attribute( 'data-lazy-' . $name );
		}
		$cover->set_attribute( 'loading', 'eager' );
		$cover->set_attribute( 'fetchpriority', 'high' );
		$cover->set_attribute( 'data-no-lazy', '1' );
		if ( '' === trim( (string) $cover->get_attribute( 'alt' ) ) && function_exists( 'get_the_title' ) ) {
			$cover_title = trim( html_entity_decode( wp_strip_all_tags( (string) get_the_title() ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( '' !== $cover_title ) {
				$cover->set_attribute( 'alt', $cover_title );
			}
		}

		$html = $cover->get_updated_html();
		// The deck renderer owns the rest of the images, including its interactive list.
		if ( is_singular( 'hs_deck' ) ) {
			$end  = (int) stripos( $html, '</head>' );
			$head = substr( $html, 0, $end );
			return self::align_preload( $head, $attributes, $source_url ) . substr( $html, $end );
		}
		$html = self::align_preload( $html, $attributes, $source_url );
		$html = self::align_frame( $html, $attributes );
		return self::defer_mobile_module_thumbnails( $html );
	}

	/**
	 * Let the browser use the same responsive candidate for both clipped edges.
	 * A CSS background fixed at medium_large otherwise starts a second request.
	 *
	 * @param string                $html       Rendered article.
	 * @param array<string, string> $attributes Final cover sources.
	 */
	private static function align_frame( string $html, array $attributes ): string {
		if ( ! str_contains( $html, 'mc-cover-hero mc-frame--auto' ) ) {
			return $html;
		}

		$sources = ' src="' . esc_url( $attributes['src'] ) . '"';
		foreach ( array( 'srcset', 'sizes' ) as $name ) {
			if ( '' !== $attributes[ $name ] ) {
				$sources .= ' ' . $name . '="' . esc_attr( $attributes[ $name ] ) . '"';
			}
		}
		foreach ( array( 'sides', 'bottom' ) as $edge ) {
			$frame = 'class="mc-cover-frame mc-cover-frame--' . $edge . '" aria-hidden="true"';
			$html  = str_replace(
				'<span ' . $frame . '></span>',
				'<img ' . $frame . ' alt="" data-no-lazy="1" style="background:none"' . $sources . '>',
				$html
			);
		}
		return $html;
	}

	/**
	 * Skip confirmed 404s before the browser selects a preload. Remove these
	 * exceptions if the legacy uploads return. Never discard new editorial sizes.
	 *
	 * @param WP_HTML_Tag_Processor $cover      Active featured image.
	 * @param array<string,string>  $attributes Original image sources.
	 * @return array<string,string>
	 */
	private static function archive_cover( WP_HTML_Tag_Processor $cover, array $attributes ): array {
		if ( ! preg_match( '~^' . self::SITE_MEDIA_PREFIX . '(2016/08/vse-karti-karazan|2018/08/prohogdenie-golovolomky-doktora-buma)\.jpg$~D', $attributes['src'], $parts ) ) {
			return $attributes;
		}
		$lost = '2016/08/vse-karti-karazan' === $parts[1];
		$stem = preg_quote( substr( $attributes['src'], 0, -4 ), '~' );
		foreach ( explode( ',', $attributes['srcset'] ) as $candidate ) {
			if ( '' !== $candidate && ! preg_match( '~^' . $stem . '(?:-198x101|-300x152|-696x353|-1068x542|-827x420' . ( $lost ? '' : '|-768x390' ) . ')?\.jpg\s+\d+w$~D', trim( $candidate ) ) ) {
				return $attributes;
			}
		}
		if ( $lost ) {
			// The same transparent spacer and section artwork as the normal Lost Images fallback.
			if ( ! class_exists( HS_Lost_Images::class ) || '1176' !== $cover->get_attribute( 'width' ) || '597' !== $cover->get_attribute( 'height' ) ) {
				return $attributes;
			}
			$cover->add_class( 'hs-lost-cover' );
			$attributes['src'] = '/wp-content/mu-plugins/hs-lost-images/cover.svg';
		}
		foreach ( array( 'srcset', 'sizes' ) as $name ) {
			$cover->remove_attribute( $name );
			$attributes[ $name ] = '';
		}
		return $attributes;
	}

	/**
	 * Keeps content loading bounded even before Rocket builds its cached HTML.
	 *
	 * Rocket placeholders retain their loader. Plain attachment images use native
	 * lazy loading, so a cold response cannot start every image in a long article.
	 * Article card thumbnails follow the same rule. Covers, ads, eager images and
	 * explicit lazy-load exclusions remain intact.
	 *
	 * @param WP_HTML_Tag_Processor $processor Parser positioned at an active IMG.
	 * @param bool                  $mobile    Whether this is the mobile cache variant.
	 * @return void
	 */
	private static function normalize_content_loading( WP_HTML_Tag_Processor $processor, bool $mobile ): void {
		$classes = $processor->get_attribute( 'class' );
		if ( ! is_string( $classes ) || ! preg_match( '/(?:^|\s)(?:wp-image-\d+|hs-article-card__image)(?:\s|$)/', $classes )
			|| preg_match( '/(?:^|\s)(?:skip-lazy|no-lazy|nolazyload)(?:\s|$)/', $classes )
			|| 'eager' === strtolower( (string) $processor->get_attribute( 'loading' ) )
			|| null !== $processor->get_attribute( 'data-no-lazy' ) ) {
			return;
		}
		if ( 'high' === strtolower( (string) $processor->get_attribute( 'fetchpriority' ) ) ) {
			$processor->remove_attribute( 'fetchpriority' );
		}
		if ( ! is_string( $processor->get_attribute( 'data-lazy-src' ) ) ) {
			$processor->set_attribute( 'loading', 'lazy' );
			$processor->set_attribute( 'decoding', 'async' );
		}
		if ( $mobile && preg_match( '/(?:^|\s)wp-image-\d+(?:\s|$)/', $classes ) ) {
			self::compact_inline_image( $processor );
		}
	}

	/**
	 * Uses an existing 1.5–2x candidate for small, fixed-width article illustrations.
	 *
	 * @param WP_HTML_Tag_Processor $processor Parser positioned at a lazy content IMG.
	 */
	private static function compact_inline_image( WP_HTML_Tag_Processor $processor ): void {
		$width = (int) $processor->get_attribute( 'width' );
		if ( $width < 1 || $width > 192 ) {
			return;
		}

		$prefix = is_string( $processor->get_attribute( 'data-lazy-src' ) ) ? 'data-lazy-' : '';
		$sizes  = $processor->get_attribute( $prefix . 'sizes' );
		$srcset = $processor->get_attribute( $prefix . 'srcset' );
		if ( '(max-width: ' . $width . 'px) 100vw, ' . $width . 'px' !== $sizes || ! is_string( $srcset ) ) {
			return;
		}

		$chosen_url   = '';
		$chosen_width = $width * 2 + 1;
		foreach ( explode( ',', $srcset ) as $candidate ) {
			if ( ! preg_match( '~^(https?://\S+)\s+(\d+)w$~i', trim( $candidate ), $match ) ) {
				continue;
			}
			$pixels = (int) $match[2];
			if ( $pixels >= $width * 1.5 && $pixels < $chosen_width ) {
				$chosen_url   = $match[1];
				$chosen_width = $pixels;
			}
		}

		if ( '' !== $chosen_url ) {
			$processor->set_attribute( $prefix . 'src', $chosen_url );
			$processor->set_attribute( $prefix . 'srcset', $chosen_url . ' ' . $chosen_width . 'w' );
			$processor->set_attribute( 'fetchpriority', 'low' );
		}
	}

	/**
	 * Defers article module thumbnails that sit outside the mobile first view.
	 *
	 * @param string $html Rendered article HTML.
	 * @return string
	 */
	private static function defer_mobile_module_thumbnails( string $html ): string {
		if ( ! wp_is_mobile() ) {
			return $html;
		}

		$processor = new WP_HTML_Tag_Processor( $html );
		while ( $processor->next_tag(
			array(
				'tag_name'   => 'DIV',
				'class_name' => 'td-module-thumb',
			)
		) ) {
			while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
				$tag = $processor->get_tag();
				if ( 'DIV' === $tag ) {
					break;
				}
				if ( 'IMG' !== $tag ) {
					continue;
				}
				$processor->set_attribute( 'loading', 'lazy' );
				$processor->set_attribute( 'decoding', 'async' );
				$processor->remove_attribute( 'data-no-lazy' );
				break;
			}
		}

		return $processor->get_updated_html();
	}

	/**
	 * Caps Retina mobile covers at a generated size without changing desktop.
	 *
	 * @param array<string, string> $attributes Responsive cover attributes.
	 * @return array<string, string>
	 */
	private static function bound_mobile_candidates( array $attributes ): array {
		if ( ! wp_is_mobile() || '' === $attributes['srcset'] ) {
			return $attributes;
		}

		$candidates = preg_split( '/\s*,\s*/', $attributes['srcset'], -1, PREG_SPLIT_NO_EMPTY );
		if ( false === $candidates ) {
			return $attributes;
		}

		$bounded     = array();
		$largest_url = '';
		$largest     = 0;
		foreach ( $candidates as $candidate ) {
			if ( ! preg_match( '/^(\S+)\s+(\d+)w$/', trim( $candidate ), $matches ) ) {
				continue;
			}
			$width = (int) $matches[2];
			if ( $width < self::MOBILE_MIN_WIDTH || $width > self::MOBILE_MAX_WIDTH ) {
				continue;
			}
			$optimized = 696 === $width ? self::compact_cover_url( $matches[1] ) : '';
			if ( '' !== $optimized ) {
				$attributes['src']    = $optimized;
				$attributes['srcset'] = $optimized . ' ' . $width . 'w';
				return $attributes;
			}
			$bounded[] = $matches[1] . ' ' . $width . 'w';
			if ( $width > $largest ) {
				$largest     = $width;
				$largest_url = $matches[1];
			}
		}

		if ( '' === $largest_url ) {
			return $attributes;
		}

		$attributes['src']    = $largest_url;
		$attributes['srcset'] = implode( ', ', $bounded );
		return $attributes;
	}

	/**
	 * Use a fresh Accept-aware cache key only for a smaller, ready AVIF.
	 * Rocket can force .webp and edges may still hold the pre-conversion JPEG.
	 *
	 * @param string $url Cover or responsive candidate.
	 */
	public static function negotiated_cover_url( string $url ): string {
		$pattern = '~^(' . self::SITE_MEDIA_PREFIX . ')(20(?:2[1-9]|[3-9][0-9])/(?:0[1-9]|1[0-2])/[a-z0-9_-]+\.(?:jpe?g|png))(?:\.webp(?:\?mc-cover=1)?)?$~iD';
		if ( ! preg_match( $pattern, $url, $parts ) ) {
			return $url;
		}

		$uploads = wp_get_upload_dir();
		$path    = trailingslashit( $uploads['basedir'] ) . $parts[2];
		$avif    = $path . '.avif';
		if ( ! is_readable( $avif ) || ! is_readable( $path ) ) {
			return $url;
		}

		$bytes = filesize( $avif );
		if ( ! $bytes || $bytes >= filesize( $path ) || ( is_readable( $path . '.webp' ) && $bytes >= filesize( $path . '.webp' ) ) ) {
			return $url;
		}
		return $parts[1] . $parts[2] . self::COVER_VERSION;
	}

	/**
	 * Resolves a prepared mobile crop shared by article covers and the homepage grid.
	 *
	 * Requires both the original-format fallback and the negotiated WebP sidecar.
	 *
	 * @param string $url A generated 696w cover candidate.
	 */
	public static function compact_cover_url( string $url ): string {
		if ( ! preg_match( '~^(' . self::SITE_MEDIA_PREFIX . ')(\d{4}/\d{2}/[a-z0-9_-]+-696x\d{1,4})\.png(?:\.webp)?$~i', $url, $parts ) ) {
			return '';
		}

		$uploads  = wp_get_upload_dir();
		$relative = $parts[2] . '.manacost-mobile-v1.png';
		$path     = trailingslashit( $uploads['basedir'] ) . $relative;
		if ( ! is_readable( $path ) || ! is_readable( $path . '.webp' ) ) {
			return '';
		}

		return $parts[1] . $relative;
	}

	/**
	 * Finds the first standard featured image without crossing its container.
	 *
	 * @param string $html Rendered HTML.
	 * @return WP_HTML_Tag_Processor|null
	 */
	private static function find_cover( string $html ): ?WP_HTML_Tag_Processor {
		$processor = new WP_HTML_Tag_Processor( $html );
		if ( ! $processor->next_tag(
			array(
				'tag_name'   => 'DIV',
				'class_name' => 'td-post-featured-image',
			)
		) ) {
			return null;
		}

		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $processor->get_tag();
			// Unknown nested layouts/art direction retain their existing policy.
			if ( in_array( $tag, array( 'DIV', 'PICTURE', 'NOSCRIPT' ), true ) ) {
				return null;
			}
			if ( 'IMG' === $tag ) {
				return $processor;
			}
		}

		return null;
	}

	/**
	 * Aligns only matching preloads, preserving unrelated banners and hints.
	 *
	 * @param string                $html       Rendered HTML with eager cover.
	 * @param array<string, string> $attributes The cover's final responsive attributes.
	 * @param string                $source_url The cover URL before mobile candidate selection.
	 * @return string
	 */
	private static function align_preload( string $html, array $attributes, string $source_url ): string {
		$processor      = new WP_HTML_Tag_Processor( $html );
		$template_depth = 0;
		$in_noscript    = false;
		$mobile         = wp_is_mobile();
		$menu_card      = false;
		while ( $processor->next_tag( array( 'tag_closers' => 'visit' ) ) ) {
			$tag = $processor->get_tag();
			// With scripting enabled, NOSCRIPT remains inert until its own closer.
			if ( $in_noscript || 'NOSCRIPT' === $tag ) {
				$in_noscript = 'NOSCRIPT' === $tag ? ! $processor->is_tag_closer() : true;
				continue;
			}
			if ( 'TEMPLATE' === $tag ) {
				$template_depth = max( 0, $template_depth + ( $processor->is_tag_closer() ? -1 : 1 ) );
				continue;
			}
			if ( $template_depth ) {
				continue;
			}
			if ( 'IMG' === $tag ) {
				if ( $menu_card ) {
					self::reuse_menu_cover( $processor, $attributes['src'] );
				}
				self::normalize_content_loading( $processor, $mobile );
			} elseif ( 'LINK' === $tag ) {
				self::align_preload_tag( $processor, $attributes, $source_url );
			}
			$menu_card = 'SPAN' === $tag && ! $processor->is_tag_closer() && $processor->has_class( 'hs-hdr__card-media' );
		}
		return $processor->get_updated_html();
	}

	/**
	 * Rocket can promote the same cover inside a hidden navigation card.
	 *
	 * @param WP_HTML_Tag_Processor $image Menu card image.
	 * @param string                $cover Selected cover URL.
	 */
	private static function reuse_menu_cover( WP_HTML_Tag_Processor $image, string $cover ): void {
		if ( ! str_ends_with( $cover, self::COVER_VERSION ) ) {
			return;
		}
		$original = substr( $cover, 0, -strlen( self::COVER_VERSION ) );
		if ( in_array( $image->get_attribute( 'src' ), array( $original, $original . '.webp', $cover ), true ) ) {
			$image->set_attribute( 'src', $cover );
			$image->set_attribute( 'loading', 'lazy' );
			$image->remove_attribute( 'fetchpriority' );
		}
	}

	/**
	 * Aligns one matching preload during the same pass as image priorities.
	 *
	 * @param WP_HTML_Tag_Processor $processor  Parser positioned at a LINK.
	 * @param array<string, string> $attributes Final responsive cover attributes.
	 * @param string                $source_url Original cover URL.
	 * @return void
	 */
	private static function align_preload_tag( WP_HTML_Tag_Processor $processor, array $attributes, string $source_url ): void {
		if ( 'preload' !== $processor->get_attribute( 'rel' ) || 'image' !== $processor->get_attribute( 'as' ) ) {
			return;
		}
		$href = $processor->get_attribute( 'href' );
		if ( ! is_string( $href ) ) {
			return;
		}
		// Nginx negotiates formats on the original URL; do not force a sidecar.
		$original   = preg_replace( '/(\.(?:jpe?g|png))\.(?:webp|avif)(?=[?#]|$)/i', '$1', $href );
		$sources    = array( $source_url, $attributes['src'] );
		$negotiated = str_ends_with( $attributes['src'], self::COVER_VERSION );
		if ( $negotiated ) {
			$sources[] = substr( $attributes['src'], 0, -strlen( self::COVER_VERSION ) );
			$sources[] = preg_replace( '/\.webp$/i', '', $source_url );
		}
		if ( ! in_array( $href, $sources, true ) && ! in_array( $original, $sources, true )
			&& ! self::is_original_for_prepared_cover( $attributes['src'], $href ) ) {
			return;
		}
		if ( $negotiated ) {
			$processor->remove_attribute( 'type' );
		}
		$preload_attributes = array(
			'href'        => 'src',
			'imagesrcset' => 'srcset',
			'imagesizes'  => 'sizes',
		);
		foreach ( $preload_attributes as $name => $source ) {
			if ( '' === $attributes[ $source ] ) {
				$processor->remove_attribute( $name );
			} else {
				$processor->set_attribute( $name, $attributes[ $source ] );
			}
		}
		$processor->set_attribute( 'fetchpriority', 'high' );
	}

	/**
	 * Identifies stale hints for the original or another size of a prepared cover.
	 *
	 * @param string $compact The selected compact URL.
	 * @param string $href    The image preload on the document.
	 */
	private static function is_original_for_prepared_cover( string $compact, string $href ): bool {
		$stem = '~^' . self::SITE_MEDIA_PREFIX . '(\d{4}/\d{2}/[a-z0-9_-]+)-696x\d{1,4}\.manacost-mobile-v1\.png$~i';
		if ( ! preg_match( $stem, $compact, $match ) ) {
			return false;
		}

		$original = '~^' . self::SITE_MEDIA_PREFIX . preg_quote( $match[1], '~' ) . '(?:-\d{1,5}x\d{1,5})?\.png(?:\.(?:webp|avif))?(?:[?#].*)?$~i';
		return 1 === preg_match( $original, $href );
	}
}

Manacost_Article_Cover::boot();
