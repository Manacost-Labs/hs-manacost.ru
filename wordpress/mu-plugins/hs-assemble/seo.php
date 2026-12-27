<?php
/**
 * Assemble: title, description, canonical, robots and social tags.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Meta of the page for core, AIOSEO and IndexPilot. The page is indexable once it has
 * assembly statistics; an empty page is followed only.
 */
final class HS_Assemble_Seo {

	private const TITLE       = 'Сборка в Hearthstone — какую способность выбрать | Манакост';
	private const DESCRIPTION = 'Выберите карту с механикой «Собирает» и существо в центре. Сравните условия, эффекты, частоту выбора и винрейт в Стандартном и Вольном форматах Hearthstone.';
	private const SITE        = 'https://hs-manacost.ru';
	private const CANONICAL   = self::SITE . HS_Assemble_Page::PATH;
	private const IMAGE       = self::SITE . '/wp-content/mu-plugins/' . HS_Assemble_Render::BANNER . '1400.webp';

	/** Relative paths keep the visible trail on the current host and the schema on the canonical host. */
	public const TRAIL = array(
		'/'                       => 'Главная',
		'/hearthstone-top-decks/' => 'Колоды',
		HS_Assemble_Page::PATH    => 'Сборка',
	);

	/**
	 * Whether head_start() opened a buffer.
	 *
	 * @var bool
	 */
	private static $buffering = false;

	/** Hook registration. */
	public static function register(): void {
		add_action( 'template_redirect', array( self::class, 'robots_header' ), 2 );
		add_filter( 'pre_get_document_title', array( self::class, 'document_title' ), 1000 );
		add_filter( 'aioseo_title', array( self::class, 'title' ), 1000 );
		add_filter( 'aioseo_description', array( self::class, 'description' ), 1000 );
		// IndexPilot prints title (also through wp_title for Newspaper), description, canonical and social tags.
		add_filter( 'indexpilot_title', array( self::class, 'indexpilot_title' ), 20, 2 );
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
		add_action( 'indexpilot_schema_graph', array( self::class, 'schema_graph' ), 20, 2 );
	}

	/** SEO plugins may suppress core robots on virtual pages. Keep stricter host policies intact. */
	public static function robots_header(): void {
		if ( HS_Assemble_Page::current() && ! self::indexable() && ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex', false );
		}
	}

	/** Buffer the head of the page. */
	public static function head_start(): void {
		if ( HS_Assemble_Page::current() && ! self::$buffering ) {
			self::$buffering = ob_start();
		}
	}

	/** Print the buffered head with this page's social title and description. */
	public static function head_finish(): void {
		if ( ! self::$buffering ) {
			return;
		}
		self::$buffering = false;
		$html            = ob_get_clean();
		echo self::social_head( false === $html ? '' : $html ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- head printed by WordPress and plugins; only attribute values are replaced, escaped.
	}

	/**
	 * Head markup with the Open Graph and Twitter fields of this page.
	 *
	 * @param string $html Head markup.
	 */
	public static function social_head( string $html ): string {
		$tags = self::social( array() );
		if ( ! is_array( $tags ) || ! isset( $tags['og:title'] ) ) {
			return $html;
		}
		$head = new WP_HTML_Tag_Processor( $html );
		$seen = array();
		while ( $head->next_tag( array( 'tag_name' => 'meta' ) ) ) {
			$key = strtolower( (string) ( $head->get_attribute( 'property' ) ?? $head->get_attribute( 'name' ) ) );
			if ( isset( $tags[ $key ] ) ) {
				$head->set_attribute( 'content', (string) $tags[ $key ] );
				$seen[ $key ] = true;
			}
		}
		$html = $head->get_updated_html();
		foreach ( array_diff_key( $tags, $seen ) as $key => $value ) {
			$attribute = str_starts_with( $key, 'og:' ) ? 'property' : 'name';
			$html     .= '<meta ' . $attribute . '="' . esc_attr( $key ) . '" content="' . esc_attr( (string) $value ) . '">' . "\n";
		}
		return $html;
	}

	/**
	 * Enrich the page node in place. IndexPilot can resolve this virtual route as the home page.
	 *
	 * @param mixed $graph   IndexPilot schema graph.
	 * @param mixed $context IndexPilot page context (unused: the route decides).
	 */
	public static function schema_graph( $graph, $context = null ): void {
		unset( $context );
		if ( ! HS_Assemble_Page::current() || ! is_object( $graph ) || ! method_exists( $graph, 'nodes' ) || ! method_exists( $graph, 'add' ) ) {
			return;
		}
		$urls = array( home_url( '/' ), HS_Assemble_Page::url(), self::CANONICAL );
		$page = null;
		foreach ( (array) $graph->nodes() as $node ) {
			if ( is_array( $node ) && in_array( $node['url'] ?? '', $urls, true ) && str_ends_with( (string) ( $node['@id'] ?? '' ), '#webpage' ) ) {
				$page = $node;
				break;
			}
		}

		// A virtual route may have only a site node. Keep existing page IDs so other references still resolve.
		if ( self::indexable() ) {
			$page ??= array( '@id' => self::CANONICAL . '#webpage' );
			$graph->add( self::breadcrumbs() );
			$graph->add( self::card_list() );
			$graph->add(
				array(
					'@id'    => self::CANONICAL . '#primaryimage',
					'@type'  => 'ImageObject',
					'url'    => self::IMAGE,
					'width'  => 1400,
					'height' => 467,
				)
			);
			$page['@type']              = 'CollectionPage';
			$page['breadcrumb']         = array( '@id' => self::CANONICAL . '#breadcrumb' );
			$page['primaryImageOfPage'] = array( '@id' => self::CANONICAL . '#primaryimage' );
			$page['mainEntity']         = array( '@id' => self::CANONICAL . '#cards' );
		}
		if ( null !== $page ) {
			$page['url']         = self::CANONICAL;
			$page['name']        = self::TITLE;
			$page['description'] = self::DESCRIPTION;
			$graph->add( $page );
		}
	}

	/**
	 * Visible heading trail in reading order.
	 *
	 * @return array<string, mixed>
	 */
	private static function breadcrumbs(): array {
		$items = array();
		foreach ( self::TRAIL as $path => $name ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => count( $items ) + 1,
				'name'     => $name,
				'item'     => self::SITE . $path,
			);
		}
		return array(
			'@id'             => self::CANONICAL . '#breadcrumb',
			'@type'           => 'BreadcrumbList',
			'itemListElement' => $items,
		);
	}

	/**
	 * Index only the visible default catalogue, without links to noindex selections.
	 *
	 * @return array<string, mixed>
	 */
	private static function card_list(): array {
		$items = array();
		foreach ( HS_Assemble_Render::cards( 'standard' ) as $card ) {
			$items[] = array(
				'@type'    => 'ListItem',
				'position' => count( $items ) + 1,
				'name'     => $card['name'],
			);
		}
		return array(
			'@id'             => self::CANONICAL . '#cards',
			'@type'           => 'ItemList',
			'numberOfItems'   => count( $items ),
			'itemListElement' => $items,
		);
	}

	/**
	 * Document title.
	 *
	 * @param mixed $title Title from WordPress or AIOSEO.
	 * @return mixed
	 */
	public static function title( $title ) {
		return HS_Assemble_Page::current() ? self::TITLE : $title;
	}

	/**
	 * Escaped title for core's title tag.
	 *
	 * @param mixed $title Title from WordPress.
	 * @return mixed
	 */
	public static function document_title( $title ) {
		return HS_Assemble_Page::current() ? esc_html( self::TITLE ) : $title;
	}

	/**
	 * IndexPilot title; IndexPilot escapes it when printing.
	 *
	 * @param mixed $title   Resolved title.
	 * @param mixed $context IndexPilot page context (unused: the route decides).
	 * @return mixed
	 */
	public static function indexpilot_title( $title, $context = null ) {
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
	 * Meta description.
	 *
	 * @param mixed $description AIOSEO description.
	 * @return mixed
	 */
	public static function description( $description ) {
		return HS_Assemble_Page::current() ? self::DESCRIPTION : $description;
	}

	/**
	 * Self-referencing canonical.
	 *
	 * @param mixed $url AIOSEO canonical.
	 * @return mixed
	 */
	public static function canonical( $url ) {
		return HS_Assemble_Page::current() ? self::CANONICAL : $url;
	}

	/**
	 * Open Graph and Twitter fields.
	 *
	 * @param mixed $tags AIOSEO social tags.
	 * @return mixed
	 */
	public static function social( $tags ) {
		if ( ! HS_Assemble_Page::current() || ! is_array( $tags ) ) {
			return $tags;
		}
		foreach ( array( 'og:title', 'twitter:title' ) as $key ) {
			$tags[ $key ] = self::TITLE;
		}
		foreach ( array( 'og:description', 'twitter:description' ) as $key ) {
			$tags[ $key ] = self::DESCRIPTION;
		}
		$tags['og:url']              = self::CANONICAL;
		$tags['og:type']             = 'website';
		$tags['og:image']            = self::IMAGE;
		$tags['og:image:secure_url'] = $tags['og:image'];
		$tags['og:image:width']      = '1400';
		$tags['og:image:height']     = '467';
		$tags['og:image:alt']        = 'Hearthstone — Власть Тёмной Империи';
		$tags['twitter:image']       = $tags['og:image'];
		$tags['twitter:image:alt']   = $tags['og:image:alt'];
		$tags['twitter:card']        = 'summary_large_image';
		return $tags;
	}

	/**
	 * Core robots: an empty page is followed only.
	 *
	 * @param mixed $robots Directives.
	 * @return mixed
	 */
	public static function robots( $robots ) {
		if ( ! HS_Assemble_Page::current() || ! is_array( $robots ) || self::indexable() ) {
			return $robots;
		}
		unset( $robots['index'], $robots['max-image-preview'], $robots['max-snippet'], $robots['max-video-preview'] );
		$robots['noindex'] = true;
		if ( empty( $robots['nofollow'] ) ) {
			$robots['follow'] = true;
		}
		return $robots;
	}

	/**
	 * Same rule for All in One SEO.
	 *
	 * @param mixed $meta AIOSEO robots attributes.
	 * @return mixed
	 */
	public static function aioseo_robots( $meta ) {
		if ( ! HS_Assemble_Page::current() || ! is_array( $meta ) || self::indexable() ) {
			return $meta;
		}
		$meta['noindex'] = 'noindex';
		return $meta;
	}

	/** The page is indexed once it has assembly statistics. */
	private static function indexable(): bool {
		return HS_Assemble_Render::indexable();
	}
}
