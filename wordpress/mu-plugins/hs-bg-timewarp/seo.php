<?php
/**
 * Battlegrounds timewarp: title, description, canonical, robots, social tags, schema and sitemap.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meta of the page for core, AIOSEO and IndexPilot (which prints them on production), following
 * HS_BG_Games_Seo. Only the default slice is indexable; other slices point to it.
 */
final class HS_BG_Timewarp_Seo {

	public const SITEMAP_PATH = '/sitemap-timewarp.xml';

	private const TITLE       = 'Хрономальные карты на Полях сражений — тир-лист и статистика | Манакост';
	private const DESCRIPTION = 'Тир-лист хрономальных карт Полей сражений Hearthstone: среднее место, топ-1 и частота выбора для малой и большой хрономалии.';
	private const IMAGE_ALT   = 'Хрономальные карты на Полях сражений — тир-лист';

	/** Social tags whose content is replaced in the head of the page. */
	private const SOCIAL = '/(<meta\s+(?:property|name)="(og:title|og:description|og:image|og:image:secure_url|og:image:width|og:image:height|og:image:alt|twitter:title|twitter:description|twitter:image|twitter:card)"\s+content=")[^"]*(")/i';

	/**
	 * Whether head_start() opened a buffer.
	 *
	 * @var bool
	 */
	private static $buffering = false;

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'pre_get_document_title', array( self::class, 'document_title' ), 1000 );
		add_filter( 'aioseo_title', array( self::class, 'title' ), 1000 );
		add_filter( 'aioseo_description', array( self::class, 'description' ), 1000 );
		add_filter( 'indexpilot_title', array( self::class, 'indexpilot' ), 20, 2 );
		add_filter( 'indexpilot_description', array( self::class, 'indexpilot_description' ), 20, 2 );
		add_filter( 'indexpilot_canonical', array( self::class, 'indexpilot_canonical' ), 20, 2 );
		add_filter( 'indexpilot_own_url', array( self::class, 'indexpilot_canonical' ), 20, 2 );
		// Before the mirror filter (1000), which maps the mirror host back to the primary one.
		add_filter( 'aioseo_canonical_url', array( self::class, 'canonical' ), 20 );
		add_filter( 'aioseo_facebook_tags', array( self::class, 'social' ), 20 );
		add_filter( 'aioseo_twitter_tags', array( self::class, 'social' ), 20 );
		// After IndexPilot (999), which replaces the whole directive set.
		add_filter( 'wp_robots', array( self::class, 'robots' ), 1000 );
		add_filter( 'aioseo_robots_meta', array( self::class, 'aioseo_robots' ), 1000 );
		// IndexPilot resolves a virtual page as the home page and has no filter for its social tags: they are
		// corrected in the printed head, inside its own dedupe buffer (PHP_INT_MIN … PHP_INT_MAX).
		add_action( 'wp_head', array( self::class, 'head_start' ), PHP_INT_MIN + 1 );
		add_action( 'wp_head', array( self::class, 'head_finish' ), PHP_INT_MAX - 1 );
		add_action( 'indexpilot_schema_graph', array( self::class, 'graph' ), 20, 2 );
		// After Manacost_Domain_Mirror::redirect_mirror_sitemaps (-1000), which redirects .com sitemaps to .ru.
		add_action( 'parse_request', array( self::class, 'serve_sitemap' ), 10 );
		// After AIOSEO (10000), which rebuilds robots.txt and drops every Sitemap line but its own. This runs
		// after Manacost_Domain_Mirror (1000) too, so robots_txt() is the first guard keeping the line off the
		// mirror (the mirror's output buffer strips Sitemap lines as well).
		add_filter( 'robots_txt', array( self::class, 'robots_txt' ), 10010, 2 );
	}

	/** Buffer the head of the page. */
	public static function head_start(): void {
		if ( HS_BG_Timewarp_Page::current() && ! self::$buffering ) {
			self::$buffering = ob_start();
		}
	}

	/** Print the buffered head with the page's social title, description and share image. */
	public static function head_finish(): void {
		if ( ! self::$buffering ) {
			return;
		}
		self::$buffering = false;
		$html            = ob_get_clean();
		echo self::social_head( false === $html ? '' : $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head printed by WordPress and plugins; only attribute values are replaced, escaped.
	}

	/**
	 * Head markup with the Open Graph and Twitter title, description and banner image of the page.
	 *
	 * @param string $html Head markup.
	 */
	public static function social_head( string $html ): string {
		$tags = self::social( array() );
		if ( ! is_array( $tags ) || ! isset( $tags['og:title'] ) ) {
			return $html;
		}
		$html = (string) preg_replace_callback(
			self::SOCIAL,
			static fn( array $tag ): string => isset( $tags[ strtolower( $tag[2] ) ] ) ? $tag[1] . esc_attr( (string) $tags[ strtolower( $tag[2] ) ] ) . $tag[3] : $tag[0],
			$html
		);
		if ( ! isset( $tags['og:image'] ) ) {
			return $html;
		}
		if ( 1 === preg_match( '/<meta\s+property="og:image"/i', $html ) ) {
			$alt = '<meta property="og:image:alt" content="' . esc_attr( (string) $tags['og:image:alt'] ) . '">';
			return 1 === preg_match( '/property="og:image:alt"/i', $html ) ? $html : (string) preg_replace_callback( '/<meta\s+property="og:image"\s+content="[^"]*"\s*\/?>/i', static fn( array $tag ): string => $tag[0] . "\n" . $alt, $html, 1 );
		}
		$added = '';
		foreach ( array( 'og:image', 'og:image:width', 'og:image:height', 'og:image:alt' ) as $key ) {
			$added .= '<meta property="' . $key . '" content="' . esc_attr( (string) $tags[ $key ] ) . '">' . "\n";
		}
		$added .= '<meta name="twitter:image" content="' . esc_attr( (string) $tags['twitter:image'] ) . '">' . "\n";
		$close  = strpos( $html, '<!-- /IndexPilot' );
		return false === $close ? $html . $added : substr( $html, 0, $close ) . $added . substr( $html, $close );
	}

	/**
	 * Enrich IndexPilot's schema graph with the canonical URL, breadcrumbs, banner image,
	 * update timestamp and S-tier ItemList.
	 *
	 * @param mixed $graph   IndexPilot schema graph.
	 * @param mixed $context IndexPilot page context (unused: the route decides).
	 */
	public static function graph( $graph, $context = null ): void {
		unset( $context );
		if ( ! HS_BG_Timewarp_Page::current() || ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$home      = home_url( '/' );
		$canonical = HS_BG_Timewarp_Page::url();
		$crumb     = $canonical . '#breadcrumb';
		$image_id  = $canonical . '#primaryimage';
		$nodes     = (array) $graph->nodes();
		foreach ( $nodes as $node ) {
			if ( is_array( $node ) && ( $home . '#primaryimage' ) === (string) ( $node['@id'] ?? '' ) ) {
				// Replace IndexPilot's home primaryImage node in place so no orphaned logo ImageObject remains.
				$image_id = $home . '#primaryimage';
				break;
			}
		}
		$graph->add( self::breadcrumbs( $crumb ) );
		$graph->add( self::primary_image( $image_id ) );

		$slice   = HS_BG_Timewarp_Data::slice( HS_BG_Timewarp_Data::DEFAULT_MMR, HS_BG_Timewarp_Data::DEFAULT_PERIOD );
		$list_id = '';
		if ( HS_BG_Timewarp_Page::is_default() && null !== $slice ) {
			$list = self::tier_list_schema( $canonical . '#tierlist', $slice['cards'] );
			if ( null !== $list ) {
				$list_id = $canonical . '#tierlist';
				$graph->add( $list );
			}
		}

		foreach ( $nodes as $node ) {
			if ( is_array( $node ) && in_array( $node['url'] ?? '', array( $canonical, $home ), true ) && str_ends_with( (string) ( $node['@id'] ?? '' ), '#webpage' ) ) {
				$node['url']                = $canonical;
				$node['breadcrumb']         = array( '@id' => $crumb );
				$node['primaryImageOfPage'] = array( '@id' => $image_id );
				if ( null !== $slice && $slice['fetched'] > 0 ) {
					$node['dateModified'] = gmdate( 'c', (int) $slice['fetched'] );
				}
				if ( '' !== $list_id ) {
					$node['mainEntity'] = array( '@id' => $list_id );
				}
				$graph->add( $node );
			}
		}
	}

	/**
	 * Breadcrumbs shown in the banner and described in the schema: home, the Battlegrounds
	 * category and the page.
	 *
	 * @return list<array{0: string, 1: string}>
	 */
	public static function trail(): array {
		$category = function_exists( 'get_category_by_slug' ) ? get_category_by_slug( 'polya-srazhenij' ) : false;
		return array(
			array( 'Главная', home_url( '/' ) ),
			$category instanceof WP_Term ? array( $category->name, (string) get_category_link( $category ) ) : array( 'Поля сражений', home_url( '/category/polya-srazhenij/' ) ),
			array( 'Хрономальные карты', HS_BG_Timewarp_Page::url() ),
		);
	}

	/**
	 * BreadcrumbList matching the visible banner breadcrumbs.
	 *
	 * @param string $id Node id.
	 * @return array<string, mixed>
	 */
	public static function breadcrumbs( string $id ): array {
		$items = array();
		foreach ( self::trail() as $index => list( $name, $url ) ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'name'     => $name,
				'item'     => $url,
			);
		}
		return array(
			'@type'           => 'BreadcrumbList',
			'@id'             => $id,
			'itemListElement' => $items,
		);
	}

	/**
	 * Primary ImageObject node for the Battlegrounds banner.
	 *
	 * @param string $id Node id.
	 * @return array<string, mixed>
	 */
	private static function primary_image( string $id ): array {
		$url = HS_BG_Timewarp_Page::asset( 'banner-1640.webp' );
		return array(
			'@type'      => 'ImageObject',
			'@id'        => $id,
			'url'        => $url,
			'contentUrl' => $url,
			'width'      => 1640,
			'height'     => 630,
			'caption'    => self::IMAGE_ALT,
		);
	}

	/**
	 * Compact ItemList of S-tier cards backed by the visible top tier rows.
	 *
	 * @param string                     $id    Node id.
	 * @param list<array<string, mixed>> $cards Cards of the default slice.
	 * @return array<string, mixed>|null
	 */
	private static function tier_list_schema( string $id, array $cards ): ?array {
		$top = array();
		foreach ( array_keys( HS_BG_Timewarp_Render::WARPS ) as $warp ) {
			$group = array_values( array_filter( $cards, static fn( array $card ): bool => $warp === $card['warp'] ) );
			$tiers = HS_BG_Timewarp_Data::by_tier( $group );
			foreach ( $tiers['S'] ?? array() as $card ) {
				$top[] = $card;
			}
		}
		$top = array_slice( HS_BG_Timewarp_Data::sort( $top ), 0, 24 );
		if ( array() === $top ) {
			return null;
		}
		$items = array();
		foreach ( $top as $index => $card ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => $index + 1,
				'name'     => (string) $card['name'],
				'image'    => HS_BG_Timewarp_Render::art( (string) $card['id'], 256 ),
			);
		}
		return array(
			'@type'           => 'ItemList',
			'@id'             => $id,
			'name'            => 'Лучшие хрономальные карты Полей сражений (тир S)',
			'itemListOrder'   => 'https://schema.org/ItemListOrderAscending',
			'numberOfItems'   => count( $items ),
			'itemListElement' => $items,
		);
	}

	/**
	 * Serve /sitemap-timewarp.xml on the primary public host once the default slice has data.
	 */
	public static function serve_sitemap(): void {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) wp_unslash( $_SERVER['REQUEST_URI'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- compared strictly against the constant sitemap path.
		$path = wp_parse_url( $uri, PHP_URL_PATH );
		if ( self::SITEMAP_PATH !== $path ) {
			return;
		}
		if ( ! self::sitemap_enabled() ) {
			return;
		}
		status_header( 200 );
		header( 'Content-Type: application/xml; charset=UTF-8' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Robots-Tag: noindex, follow' );
		echo self::sitemap_xml(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- XML built from esc_url() and gmdate().
		exit;
	}

	/**
	 * Build the XML sitemap for the canonical timewarp URL with its latest upstream timestamp.
	 */
	public static function sitemap_xml(): string {
		$key     = HS_BG_Timewarp_Data::key( HS_BG_Timewarp_Data::DEFAULT_MMR, HS_BG_Timewarp_Data::DEFAULT_PERIOD );
		$slice   = HS_BG_Timewarp_Data::snapshot()['slices'][ $key ] ?? null;
		$fetched = is_array( $slice ) ? (int) ( $slice['fetched'] ?? 0 ) : 0;
		$lastmod = $fetched > 0 ? "\n\t\t<lastmod>" . gmdate( 'c', $fetched ) . '</lastmod>' : '';
		return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
			. '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n"
			. "\t<url>\n"
			. "\t\t<loc>" . esc_url( HS_BG_Timewarp_Page::url() ) . '</loc>' . $lastmod . "\n"
			. "\t</url>\n"
			. "</urlset>\n";
	}

	/**
	 * Advertise /sitemap-timewarp.xml in robots.txt on the canonical public host only.
	 *
	 * @param mixed $output    Robots.txt content.
	 * @param mixed $is_public Whether search engines are allowed.
	 */
	public static function robots_txt( $output, $is_public ): string {
		$output = is_string( $output ) ? $output : '';
		if ( ! $is_public || ! self::sitemap_enabled() ) {
			return $output;
		}
		$line = 'Sitemap: ' . home_url( self::SITEMAP_PATH );
		if ( str_contains( $output, $line ) ) {
			return $output;
		}
		return rtrim( $output ) . "\n" . $line . "\n";
	}

	/**
	 * Document title.
	 *
	 * @param mixed $title Title from WordPress or AIOSEO.
	 * @return mixed
	 */
	public static function title( $title ) {
		return HS_BG_Timewarp_Page::current() ? self::TITLE : $title;
	}

	/**
	 * Escaped title for core's title tag.
	 *
	 * @param mixed $title Title from WordPress.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		return HS_BG_Timewarp_Page::current() ? esc_html( self::TITLE ) : $title;
	}

	/**
	 * IndexPilot title; IndexPilot escapes it when printing.
	 *
	 * @param mixed $title   Resolved title.
	 * @param mixed $context IndexPilot page context (unused).
	 * @return mixed
	 */
	public static function indexpilot( $title, $context = null ) {
		unset( $context );
		return self::title( $title );
	}

	/**
	 * IndexPilot description.
	 *
	 * @param mixed $description Resolved description.
	 * @param mixed $context     IndexPilot page context (unused).
	 * @return mixed
	 */
	public static function indexpilot_description( $description, $context = null ) {
		unset( $context );
		return self::description( $description );
	}

	/**
	 * IndexPilot canonical.
	 *
	 * @param mixed $canonical Resolved canonical.
	 * @param mixed $context   IndexPilot page context (unused).
	 * @return mixed
	 */
	public static function indexpilot_canonical( $canonical, $context = null ) {
		unset( $context );
		return self::canonical( $canonical );
	}

	/**
	 * Meta description (kept under 150 characters so search engines and IndexPilot never truncate it).
	 *
	 * @param mixed $description AIOSEO description.
	 * @return mixed
	 */
	public static function description( $description ) {
		if ( ! HS_BG_Timewarp_Page::current() ) {
			return $description;
		}
		$key   = HS_BG_Timewarp_Data::key( HS_BG_Timewarp_Data::DEFAULT_MMR, HS_BG_Timewarp_Data::DEFAULT_PERIOD );
		$slice = HS_BG_Timewarp_Data::snapshot()['slices'][ $key ] ?? null;
		$count = is_array( $slice ) && is_array( $slice['rows'] ?? null ) ? count( $slice['rows'] ) : 0;
		if ( $count < 1 ) {
			return self::DESCRIPTION;
		}
		$word = HS_BG_Timewarp_Render::plural( $count, 'карты', 'карт', 'карт' );
		return 'Тир-лист хрономальных карт Полей сражений Hearthstone: среднее место, топ-1 и частота выбора для ' . $count . ' ' . $word . ' малой и большой хрономалии.';
	}

	/**
	 * Every slice points to the default one.
	 *
	 * @param mixed $url AIOSEO canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		return HS_BG_Timewarp_Page::current() ? HS_BG_Timewarp_Page::url() : $url;
	}

	/**
	 * Open Graph and Twitter fields with the Battlegrounds banner image.
	 *
	 * @param mixed $tags AIOSEO social tags.
	 * @return mixed
	 */
	public static function social( $tags ) {
		if ( ! HS_BG_Timewarp_Page::current() || ! is_array( $tags ) ) {
			return $tags;
		}
		$description = (string) self::description( self::DESCRIPTION );
		foreach ( array( 'og:title', 'twitter:title' ) as $key ) {
			$tags[ $key ] = self::TITLE;
		}
		foreach ( array( 'og:description', 'twitter:description' ) as $key ) {
			$tags[ $key ] = $description;
		}
		$image                       = HS_BG_Timewarp_Page::asset( 'banner-1640.webp' );
		$tags['og:url']              = HS_BG_Timewarp_Page::url();
		$tags['og:type']             = 'website';
		$tags['og:image']            = $image;
		$tags['og:image:secure_url'] = $image;
		$tags['og:image:width']      = '1640';
		$tags['og:image:height']     = '630';
		$tags['og:image:alt']        = self::IMAGE_ALT;
		$tags['twitter:image']       = $image;
		$tags['twitter:card']        = 'summary_large_image';
		return $tags;
	}

	/**
	 * Core robots: the default slice is indexable once it has statistics, the others are followed only.
	 *
	 * @param mixed $robots Directives.
	 * @return mixed
	 */
	public static function robots( $robots ) {
		if ( ! HS_BG_Timewarp_Page::current() || ! is_array( $robots ) || self::indexable() ) {
			return $robots;
		}
		unset( $robots['index'], $robots['nofollow'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
		$robots['noindex'] = true;
		$robots['follow']  = true;
		return $robots;
	}

	/**
	 * Only the default slice with statistics is indexable: before the first import (or with the
	 * provider switched off) the page holds nothing but a loading note.
	 */
	private static function indexable(): bool {
		return HS_BG_Timewarp_Page::is_default() && self::has_default_slice();
	}

	/** Whether the default slice has been imported. */
	private static function has_default_slice(): bool {
		$key = HS_BG_Timewarp_Data::key( HS_BG_Timewarp_Data::DEFAULT_MMR, HS_BG_Timewarp_Data::DEFAULT_PERIOD );
		return isset( HS_BG_Timewarp_Data::snapshot()['slices'][ $key ] );
	}

	/** Whether the sitemap may be served and advertised on the current host. */
	private static function sitemap_enabled(): bool {
		if ( HS_BG_Timewarp_Page::disabled() || ! self::has_default_slice() || self::is_mirror() ) {
			return false;
		}
		return '0' !== (string) get_option( 'blog_public', '1' );
	}

	/** Whether the current request is served on the noindex mirror domain. */
	private static function is_mirror(): bool {
		return class_exists( 'Manacost_Domain_Mirror' ) && Manacost_Domain_Mirror::is_mirror();
	}

	/**
	 * Same rule for All in One SEO.
	 *
	 * @param mixed $meta AIOSEO robots attributes.
	 * @return mixed
	 */
	public static function aioseo_robots( $meta ) {
		if ( ! HS_BG_Timewarp_Page::current() || ! is_array( $meta ) || self::indexable() ) {
			return $meta;
		}
		$meta['noindex']  = 'noindex';
		$meta['nofollow'] = '';
		return $meta;
	}
}
