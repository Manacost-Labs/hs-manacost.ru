<?php
/**
 * Reduce white first paint and keep wallpaper requests below LCP priority.
 *
 * @package Manacost
 */

add_action(
	'wp_enqueue_scripts',
	function () {
		wp_dequeue_style( 'font_awesome' );
		wp_deregister_style( 'font_awesome' );
	},
	100
);

add_action(
	'wp_head',
	function () {
		echo '<style id="hs-fontawesome-fallback">.tdc-font-fa-check:before{content:"\2713";font-family:Arial,sans-serif;font-weight:700;line-height:1}.tdc-font-fa{font-family:Arial,sans-serif}</style>' . "\n";
	},
	1
);

/**
 * Resolve a local upload to its existing WebP sibling.
 *
 * @param string $url Original upload URL.
 */
function hs_manacost_webp_url_for_upload( string $url ): string|false {
	if ( ! preg_match( '/\.(?:jpe?g|png)(?:[?#].*)?$/i', $url ) ) {
		return false;
	}

	$parts     = wp_parse_url( $url );
	$site_host = wp_parse_url( home_url(), PHP_URL_HOST );
	if ( ! is_string( $site_host ) || empty( $parts['host'] ) || strcasecmp( $parts['host'], $site_host ) !== 0 || empty( $parts['path'] ) ) {
		return false;
	}

	$uploads   = wp_get_upload_dir();
	$base_path = wp_parse_url( $uploads['baseurl'], PHP_URL_PATH );
	if ( ! $base_path || ! str_starts_with( $parts['path'], $base_path . '/' ) ) {
		return false;
	}

	$relative_path = rawurldecode( substr( $parts['path'], strlen( $base_path ) ) );
	$source_path   = $uploads['basedir'] . $relative_path;
	$webp_path     = preg_replace( '/\.(?:jpe?g|png)$/i', '.webp', $source_path );
	if ( $webp_path && is_readable( $webp_path ) ) {
		return preg_replace( '/\.(?:jpe?g|png)([?#].*)?$/i', '.webp$1', $url ) ?? false;
	}

	$webp_path = $source_path . '.webp';
	if ( is_readable( $webp_path ) ) {
		return preg_replace( '/([?#].*)?$/', '.webp$1', $url ) ?? false;
	}

	return false;
}

/**
 * Prefer available WebP files for Newspaper thumbnail backgrounds.
 *
 * @param string $html Rendered document.
 */
function hs_manacost_rewrite_backgrounds_to_webp( string $html ): string {
	return preg_replace_callback(
		'/<span\b(?=[^>]+class=["\'][^"\']*entry-thumb[^"\']*["\'])[^>]*>/i',
		function ( $matches ) {
			return preg_replace_callback(
				'/background-image:\s*url\((?:&quot;|["\']?)(https?:\/\/[^)"\']+\.(?:jpe?g|png))(?:&quot;|["\']?)\)/i',
				function ( $url_matches ) {
					$webp_url = hs_manacost_webp_url_for_upload( html_entity_decode( $url_matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					if ( ! $webp_url ) {
						return $url_matches[0];
					}
					return 'background-image: url(&quot;' . esc_url( $webp_url ) . '&quot;)';
				},
				$matches[0]
			) ?? $matches[0];
		},
		$html
	) ?? $html;
}

/**
 * Prefer available WebP files in CSS background declarations.
 *
 * @param string $html Rendered document.
 */
function hs_manacost_rewrite_css_backgrounds_to_webp( string $html ): string {
	return preg_replace_callback(
		'/background-image:\s*url\((&quot;|["\']?)(https?:\/\/[^)"\'&]+?\.(?:jpe?g|png)(?:[?#][^)"\'&]*)?)\1?\)/i',
		function ( $matches ) {
			$webp_url = hs_manacost_webp_url_for_upload( html_entity_decode( $matches[2], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( ! $webp_url ) {
				return $matches[0];
			}

			return 'background-image: url(' . $matches[1] . esc_url( $webp_url ) . $matches[1] . ')';
		},
		$html
	) ?? $html;
}

/**
 * Use available WebP files for high-density image attributes.
 *
 * @param string $html Rendered document.
 */
function hs_manacost_rewrite_retina_uploads_to_webp( string $html ): string {
	return preg_replace_callback(
		'/\b(data-retina)=(["\'])(https?:\/\/[^"\']+?\.(?:jpe?g|png)(?:[?#][^"\']*)?)\2/i',
		function ( $matches ) {
			$webp_url = hs_manacost_webp_url_for_upload( html_entity_decode( $matches[3], ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			if ( ! $webp_url ) {
				return $matches[0];
			}

			return $matches[1] . '=' . $matches[2] . esc_url( $webp_url ) . $matches[2];
		},
		$html
	) ?? $html;
}

/**
 * Fit the Neverest artwork to the gutters of Newspaper's 1164px boxed layout.
 * Use the theme's rendered body rule so category backgrounds and later campaigns
 * retain their own styling, including when a signed-in visitor opens the page.
 *
 * @param string $html Rendered document.
 */
function hs_manacost_partner_wallpaper_css( string $html ): string {
	$head_end = stripos( $html, '</head>' );
	if ( false === $head_end || strpos( $html, 'id="manacost-partner-wallpaper"' ) !== false ) {
		return '';
	}
	// Artwork uploaded in «Реклама → Рекламные места» replaces the theme background.
	$wallpaper = hs_manacost_partner_wallpaper();
	if ( null !== $wallpaper && '' !== $wallpaper['image'] ) {
		return hs_manacost_partner_wallpaper_style( $wallpaper['image'], '' !== $wallpaper['compact'] ? $wallpaper['compact'] : $wallpaper['image'] );
	}
	$asset  = 'neverest_manacost_wallpaper_2400x1500';
	$offset = strpos( $html, $asset );
	if ( false === $offset || $offset >= $head_end ) {
		return '';
	}

	$head = new WP_HTML_Tag_Processor( substr( $html, 0, $head_end ) );
	while ( $head->next_tag( array( 'tag_name' => 'STYLE' ) ) ) {
		$css = $head->get_modifiable_text();
		if ( strpos( $css, $asset ) === false ) {
			continue;
		}
		// Match only a body background declaration, never a thumbnail or preload.
		$pattern = '~(?:^|\}|\*/)\s*body\s*\{[^{}]*?\bbackground-image\s*:\s*url\(\s*(["\']?)'
			. '((?:https?://[^"\'()<>\s\\\\]+)?/wp-content/uploads/\d{4}/\d{2}/'
			. $asset . '\.(?:png(?:\.webp)?|webp)(?:\?[^"\'()<>\s\\\\]*)?)\1\s*\)~i';
		if ( ! preg_match( $pattern, $css, $match ) ) {
			continue;
		}
		$image = $match[2];
		// Use the smaller derivative for the portraits in the masthead of a tablet.
		$compact = preg_replace( '~' . $asset . '\.(?:png(?:\.webp)?|webp)(?=\?|$)~', $asset . '-768x480.png.webp', $image, 1 ) ?? $image;
		// Only hint the known boxed campaign, at the widths where the CSS shows the full poster.
		$hints = '';
		$body  = new WP_HTML_Tag_Processor( substr( $html, $head_end ) );
		if ( ! is_user_logged_in() && $body->next_tag( array( 'tag_name' => 'BODY' ) ) && $body->has_class( 'td-boxed-layout' ) ) {
			$hints = '<link data-mc-wallpaper-preload rel="preload" as="image" fetchpriority="low" media="screen and (min-width: 1165px)" href="' . esc_url( $image ) . '">';
		}
		return $hints . hs_manacost_partner_wallpaper_style( $image, $compact, 'neverest' );
	}
	return '';
}

/**
 * Wallpaper style element for one artwork.
 *
 * @param string $image   Full 2400×1500 artwork URL.
 * @param string $compact 768px derivative URL.
 * @param string $scene   Composition of the artwork: the built-in 'neverest' poster or any 'uploaded' one.
 */
function hs_manacost_partner_wallpaper_style( string $image, string $compact, string $scene = 'uploaded' ): string {
	$layout = '';
	// Up to this width the subjects stand in the masthead: the gutters of the column are too narrow for them.
	$masthead = 'neverest' === $scene ? '1439.98px' : '1319.98px';
	foreach ( array( 'wallpaper-masthead', 'neverest-wallpaper', 'wallpaper-scene-' . $scene ) as $name ) {
		$file = __DIR__ . '/manacost-partner-placements/' . $name . '.css';
		if ( ! is_readable( $file ) ) {
			return '';
		}
		$css     = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bundled local stylesheet.
		$layout .= 'wallpaper-masthead' === $name ? '@media screen and (min-width: 768px) and (max-width: ' . $masthead . ') {' . $css . '}' : $css;
	}
	$css_url = static fn( string $url ): string => str_replace( array( '"', '\\', '<', '>', "\n", "\r" ), '', esc_url_raw( $url ) );
	return '<style id="manacost-partner-wallpaper">body.td-boxed-layout{--mc-full-art:url("' . $css_url( $image )
		. '");--mc-compact-src:url("' . $css_url( $compact ) . '");--mc-compact-art:image-set(var(--mc-compact-src) 1x,var(--mc-full-art) 2x)}'
		. $layout . '</style>';
}

/**
 * Built-in wallpaper link, which the «Рекламные места» admin may replace.
 *
 * @return array{link: string, label: string, image: string, compact: string, id: int}
 */
function hs_manacost_partner_wallpaper_defaults(): array {
	return array(
		'link'    => 'https://sirus.cc/hsmanacost',
		'label'   => 'Регистрация на Sirus — откроется в новой вкладке',
		'image'   => '',
		'compact' => '',
		'id'      => 0,
	);
}

/**
 * Wallpaper after the admin overrides; null keeps the artwork without a link.
 *
 * @return array{link: string, label: string, image: string, compact: string, id: int}|null
 */
function hs_manacost_partner_wallpaper(): ?array {
	static $memo = false;
	if ( false !== $memo ) {
		return $memo;
	}
	$default = hs_manacost_partner_wallpaper_defaults();
	$value   = apply_filters( 'manacost_partner_wallpaper', $default );
	$memo    = null;
	if ( is_array( $value ) ) {
		$memo = $default;
		foreach ( array( 'link', 'label', 'image', 'compact' ) as $field ) {
			$memo[ $field ] = is_string( $value[ $field ] ?? null ) ? $value[ $field ] : '';
		}
		$memo['id'] = is_int( $value['id'] ?? null ) ? $value['id'] : 0;
	}
	return $memo;
}

/**
 * Keep the original framing of the Battlegrounds category artwork (attachment 317129).
 * Only these two uncropped derivatives were verified on all delivery nodes.
 *
 * @param string $html Rendered document without an active partner wallpaper.
 */
function hs_manacost_category_wallpaper( string $html ): string {
	$asset = '/wp-content/uploads/2026/09/polya-srazhenij-v2';
	if ( ! str_contains( $html, $asset . '.png' ) || str_contains( $html, $asset . '-1536x960.png' ) ) {
		return $html;
	}
	$end = stripos( $html, '</head>' );
	if ( false === $end ) {
		return $html;
	}
	$head = new WP_HTML_Tag_Processor( substr( $html, 0, $end ) );
	while ( $head->next_tag( array( 'tag_name' => 'STYLE' ) ) ) {
		$css = $head->get_modifiable_text();
		if ( ! str_contains( $css, $asset ) || ! preg_match(
			'~(?:^|\}|\*/)\s*body\s*\{[^{}]*?\bbackground-image\s*:\s*url\(\s*(["\']?)(?:https://hs-manacost\.(?:ru|com))?'
			. preg_quote( $asset, '~' ) . '\.png(?:\.webp)?\1\s*\)~i',
			$css
		) ) {
			continue;
		}
		// The theme uses background-size:auto. Preserve the crop and let nginx negotiate the format.
		$css .= '@media screen and (min-width:768px) and (max-width:1920px) and (max-resolution:1dppx){body{background-image:url("' . $asset . '-1920x1200.png");background-size:2400px 1500px}}'
			. '@media screen and (min-width:768px) and (max-width:1536px) and (max-resolution:1dppx){body{background-image:url("' . $asset . '-1536x960.png")}}';
		$head->set_modifiable_text( $css );
		return $head->get_updated_html() . substr( $html, $end );
	}
	return $html;
}

/**
 * Attach one native sponsored link to the active Newspaper wallpaper.
 *
 * @param string $html Rendered document.
 */
function hs_manacost_apply_partner_wallpaper( string $html ): string {
	$css = hs_manacost_partner_wallpaper_css( $html );
	if ( '' === $css ) {
		return hs_manacost_category_wallpaper( $html );
	}
	// Administrators see the artwork without the sponsored link. WP Rocket does not cache signed-in pages.
	$wallpaper = hs_manacost_partner_wallpaper();
	$linked    = null !== $wallpaper && '' !== $wallpaper['link'] && ! current_user_can( 'manage_options' );
	$id        = $linked ? $wallpaper['id'] : 0;
	$tracking  = $id > 0 ? ' data-hs-ad="' . esc_attr( (string) $id ) . '" data-hs-ad-wallpaper' : '';
	$parts     = '<span class="mc-wallpaper-gutter mc-wallpaper-gutter-left"' . $tracking . '></span><span class="mc-wallpaper-gutter mc-wallpaper-gutter-right"' . $tracking . '></span>'
		. '<span class="mc-wallpaper-wing mc-wallpaper-wing-left"' . $tracking . '></span><span class="mc-wallpaper-wing mc-wallpaper-wing-right"' . $tracking . '></span>';
	$link      = ! $linked
		? '<span class="mc-wallpaper-link" aria-hidden="true">' . $parts . '</span>'
		: '<a class="mc-wallpaper-link" href="' . esc_url( $wallpaper['link'] ) . '"'
			. ' target="_blank" rel="sponsored noopener noreferrer" aria-label="' . esc_attr( $wallpaper['label'] ) . '">' . $parts . '</a>';
	$head_end  = stripos( $html, '</head>' );
	if ( false === $head_end ) {
		return $html;
	}
	$body = substr( $html, $head_end );
	$tags = new WP_HTML_Tag_Processor( $body );
	while ( $tags->next_tag( array( 'tag_name' => 'DIV' ) ) ) {
		if ( $tags->get_attribute( 'id' ) === 'td-outer-wrap' ) {
			$tags->set_bookmark( 'boxed-layout' );
			break;
		}
	}
	if ( ! $tags->has_bookmark( 'boxed-layout' ) ) {
		return $html;
	}
	// Keep the portraits in the header's own stacking context, below its menu.
	if ( ! $tags->next_tag(
		array(
			'tag_name'   => 'DIV',
			'class_name' => 'td-header-wrap',
		)
	) ) {
		$tags->seek( 'boxed-layout' );
	}
	// The HTML API can mark the actual tag but cannot append a child element.
	$marker = 'data-mc-wallpaper-mount';
	if ( stripos( $body, $marker ) !== false || ! $tags->set_attribute( $marker, true ) ) {
		return $html;
	}
	$attributes = '(?:[^"\'<>]|"[^"]*"|\'[^\']*\')*';
	$updated    = preg_replace_callback( '~ ' . $marker . '(' . $attributes . '>)~', static fn( $m ) => $m[1] . $link, $tags->get_updated_html(), 1, $count );
	if ( 1 !== $count || null === $updated ) {
		return $html;
	}
	return substr( $html, 0, $head_end ) . $css . $updated;
}

/**
 * Remove redundant image preload hints generated by WP Rocket.
 *
 * @param string $html Rendered document.
 */
function hs_manacost_remove_rocket_image_preloads( string $html ): string {
	return preg_replace( '/<link(?=[^>]+\bdata-rocket-preload\b)(?=[^>]+\bas=["\']image["\'])[^>]*>\s*/i', '', $html ) ?? $html;
}

add_action(
	'template_redirect',
	function () {
		if ( is_admin() || wp_doing_ajax() || is_feed() || is_robots() || is_trackback() ) {
			return;
		}

		$preload_home_thumbs = is_front_page() || is_home();

		ob_start(
			function ( $html ) use ( $preload_home_thumbs ) {
				if ( stripos( $html, '<html' ) === false || stripos( $html, '</head>' ) === false ) {
					return $html;
				}

				$html = hs_manacost_rewrite_backgrounds_to_webp( $html );
				$html = hs_manacost_rewrite_css_backgrounds_to_webp( $html );
				$html = hs_manacost_rewrite_retina_uploads_to_webp( $html );
				if ( $preload_home_thumbs ) {
					$html = hs_manacost_remove_rocket_image_preloads( $html );
				}
				$html = preg_replace( '/<link(?=[^>]+rel=["\'](?:preconnect|dns-prefetch)["\'])(?=[^>]+href=["\'](?:https?:)?\/\/fonts\.(?:gstatic|googleapis)\.com["\'])[^>]*>\s*/i', '', $html ) ?? $html;

				$html = hs_manacost_apply_partner_wallpaper( $html );
				$head = '';

				if ( stripos( $html, 'id="hs-early-paint"' ) === false && stripos( $html, "id='hs-early-paint'" ) === false ) {
					$head .= '<style id="hs-early-paint">html{background:#010101;}body{background-color:#010101;}</style>' . "\n";
				}

				if ( $preload_home_thumbs && preg_match_all( '/<span[^>]+class=["\'][^"\']*entry-thumb[^"\']*["\'][^>]+style=["\'][^"\']*background-image:\s*url\((?:&quot;|["\']?)(https?:\/\/[^)"\']+?\.(?:jpe?g|png|webp))(?:&quot;|["\']?)\)/i', $html, $matches ) ) {
					$urls = array();
					foreach ( $matches[1] as $url ) {
						$url = html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
						if ( isset( $urls[ $url ] ) ) {
							continue;
						}
						$urls[ $url ] = true;
						break;
					}

					$i = 0;
					foreach ( array_keys( $urls ) as $url ) {
						if ( strpos( $html, 'href="' . esc_url( $url ) . '"' ) !== false || strpos( $html, "href='" . esc_url( $url ) . "'" ) !== false ) {
							$i++;
							continue;
						}
						$head .= '<link rel="preload" as="image" href="' . esc_url( $url ) . '"' . ( 0 === $i ? ' fetchpriority="high"' : '' ) . '>' . "\n";
						$i++;
					}
				}

				if ( '' === $head ) {
					return $html;
				}

				return preg_replace_callback( '/<head(?:\s[^>]*)?>/i', static fn( $head_match ) => $head_match[0] . $head, $html, 1 ) ?? $html;
			}
		);
	},
	0
);
