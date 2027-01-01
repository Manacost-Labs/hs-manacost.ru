<?php
/**
 * Plugin Name: HS Battlegrounds Strategies
 * Description: Тир-лист стратегий Полей сражений и примеры столов.
 * Text Domain: hs-bg-strategies
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/hs-bg-strategies/sync.php';
require_once __DIR__ . '/hs-bg-strategies/sources.php';
require_once __DIR__ . '/hs-bg-strategies/library.php';
require_once __DIR__ . '/hs-bg-strategies/writer.php';
require_once __DIR__ . '/hs-bg-strategies/examples.php';
require_once __DIR__ . '/hs-bg-strategies/automation.php';
require_once __DIR__ . '/hs-bg-strategies/editor.php';
add_action( 'init', array( Manacost\BGStrategies\Automation::class, 'schedule' ) );
add_action( Manacost\BGStrategies\Automation::HOOK, array( Manacost\BGStrategies\Automation::class, 'run' ) );
HS_BG_Strategies_Sync::register();
require_once __DIR__ . '/hs-bg-strategies/seo.php';
require_once __DIR__ . '/hs-bg-strategies/embed.php';

/** A virtual archive and its finite set of strategy pages. */
final class HS_BG_Strategies {
	public const PATH      = '/battleground/strategies/';
	private const VAR_NAME = 'hs_bg_strategies';
	// Blizzard Entertainment, https://hearthstone.blizzard.com/en-us/news/24302091/.
	// Social cards and schema take the JPEG, the page its lighter WebP.
	public const BANNER       = 'banner/aberrations.jpg';
	public const BANNER_LIGHT = 'banner/aberrations.webp';

	/**
	 * Empty on the listing.
	 *
	 * @var string
	 */
	private static $slug = '';

	/**
	 * Request-local, loaded only for a matching path or shortcode.
	 *
	 * @var array<string, mixed>|null
	 */
	private static $catalog;

	/**
	 * Replace WordPress's guessed attachment or category query only for known URLs.
	 *
	 * @param array<string, mixed> $vars Parsed request.
	 * @return array<string, mixed>
	 */
	public static function request( array $vars ): array {
		unset( $vars[ self::VAR_NAME ] );
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$path = explode( '?', $uri, 2 )[0];
		if ( ! preg_match( '#^/battleground/strategies/(?:([a-z0-9-]+)\.html)?$#D', $path, $match ) ) {
			return $vars;
		}
		$slug = $match[1] ?? '';
		$data = self::catalog();
		if ( empty( $data['rows'] ) || ( '' !== $slug && ! isset( $data['rows'][ $slug ] ) ) ) {
			return $vars;
		}
		self::$slug = $slug;
		return array( self::VAR_NAME => 1 );
	}

	/**
	 * Overlay cached statistics on the editorial catalog without a network request.
	 *
	 * @return array<string, mixed>
	 */
	public static function catalog(): array {
		if ( null === self::$catalog ) {
			self::$catalog = HS_BG_Strategies_Sync::apply( Manacost\BGStrategies\Automation::apply( self::bundled() ) );
		}
		return self::$catalog;
	}

	/**
	 * Read the editorial fallback independently of mutable overlays.
	 *
	 * @return array<string,mixed>
	 */
	public static function bundled(): array {
		$file = __DIR__ . '/hs-bg-strategies/catalog.json';
		$data = is_readable( $file ) ? wp_json_file_decode( $file, array( 'associative' => true ) ) : null;
		return is_array( $data ) ? $data : array(
			'rows'  => array(),
			'cards' => array(),
		);
	}

	/** First bundled cover for the guides tile, independent of live overlays. */
	public static function cover(): string {
		$data = self::bundled();
		foreach ( (array) ( $data['rows'] ?? array() ) as $row ) {
			$art = is_array( $row ) && is_string( $row['cover'] ?? null ) ? $row['cover'] : '';
			if ( 1 === preg_match( '#^assets/[a-z0-9]+\.webp$#D', $art ) ) {
				return plugin_dir_url( __DIR__ . '/hs-bg-strategies/embed.php' ) . $art;
			}
		}
		return '';
	}

	/** Selected strategy, or the listing. */
	public static function slug(): string {
		return self::$slug;
	}

	/** One canonical across hosts and filter states. */
	public static function canonical(): string {
		return 'https://hs-manacost.ru' . self::PATH . ( '' === self::$slug ? '' : self::$slug . '.html' );
	}

	/**
	 * Check the private marker on the main query only.
	 *
	 * @param WP_Query $query WordPress query.
	 */
	public static function matches( WP_Query $query ): bool {
		return $query->is_main_query() && (bool) $query->get( self::VAR_NAME );
	}

	/**
	 * Avoid home, archive and singular treatment by the theme.
	 *
	 * @param WP_Query $query WordPress query.
	 */
	public static function parse( WP_Query $query ): void {
		if ( self::matches( $query ) ) {
			$query->is_home     = false;
			$query->is_archive  = false;
			$query->is_page     = false;
			$query->is_singular = false;
			$query->is_404      = false;
		}
	}

	/** Attach metadata and assets only after matching the main query. */
	public static function prepare(): void {
		global $wp_query;
		if ( ! $wp_query instanceof WP_Query || ! self::matches( $wp_query ) ) {
			return;
		}
		$data        = self::catalog();
		$row         = $data['rows'][ self::$slug ] ?? null;
		$title       = $row ? $row['title'] . ' — сборка и тактика | Поля сражений' : HS_BG_Strategies_SEO::listing_title( $data['dates'] ?? array() );
		$description = $row ? $row['desc'] . ' Ключевые карты, примеры столов и план игры для сборки «' . $row['title'] . '».' : 'Мета Полей сражений по данным HSReplay и Firestone. Сравните сборки по среднему месту и числу партий, посмотрите ключевые карты и примеры финальных столов.';
		foreach ( array( 'pre_get_document_title', 'wp_title', 'indexpilot_title', 'aioseo_title' ) as $hook ) {
			add_filter( $hook, static fn() => $title, 100000 );
		}
		foreach ( array( 'indexpilot_description', 'aioseo_description' ) as $hook ) {
			add_filter( $hook, static fn() => $description, 1000 );
		}
		foreach ( array( 'indexpilot_canonical', 'aioseo_canonical_url' ) as $hook ) {
			add_filter( $hook, array( self::class, 'canonical' ), 20 );
		}
		self::social_preview( $title, $description );
		add_filter( 'redirect_canonical', '__return_false' );
		add_filter( 'template_include', static fn() => __DIR__ . '/hs-bg-strategies/template.php', 100 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ) );
		// Keep the first tap responsive and preserve styles for initially hidden tiers.
		foreach ( array( 'rocket_delay_js_exclusions', 'perfmatters_delay_js_exclusions', 'rocket_rucss_external_exclusions', 'perfmatters_rucss_excluded_stylesheets' ) as $hook ) {
			add_filter( $hook, array( self::class, 'exclude_asset' ) );
		}
		add_filter( 'rocket_use_native_lazyload_images', '__return_true' );
		status_header( 200 );
	}

	/**
	 * Preserve other optimizer rules on this page.
	 *
	 * @param mixed $rules Asset exclusions.
	 * @return mixed
	 */
	public static function exclude_asset( $rules ) {
		if ( is_array( $rules ) && ! in_array( '/wp-content/mu-plugins/hs-bg-strategies/', $rules, true ) ) {
			$rules[] = '/wp-content/mu-plugins/hs-bg-strategies/';
		}
		return $rules;
	}

	/**
	 * IndexPilot defaults to the home preview for a virtual page. Correct social tags
	 * and the fallback graph, inside its head buffer, leaving robots and other metadata intact.
	 *
	 * @param string $title       Page title.
	 * @param string $description Page summary.
	 */
	private static function social_preview( string $title, string $description ): void {
		$image = 'https://hs-manacost.ru/wp-content/mu-plugins/hs-bg-strategies/' . self::BANNER;
		$tags  = array(
			'og:title'            => $title,
			'og:description'      => $description,
			'og:url'              => self::canonical(),
			'og:type'             => 'website',
			'og:image'            => $image,
			'og:image:secure_url' => $image,
			'og:image:width'      => '1520',
			'og:image:height'     => '540',
			'og:image:alt'        => 'Стратегии Полей сражений',
			'twitter:card'        => 'summary_large_image',
			'twitter:title'       => $title,
			'twitter:description' => $description,
			'twitter:image'       => $image,
		);
		$level = null;
		add_action(
			'wp_head',
			static function () use ( &$level, $tags ): void {
				if ( ob_start( static fn( string $html ): string => self::social_head( $html, $tags ) ) ) {
					$level = ob_get_level();
				}
			},
			PHP_INT_MIN + 1
		);
		add_action(
			'wp_head',
			static function () use ( &$level ): void {
				if ( ob_get_level() === $level ) {
					ob_end_flush();
					$level = null;
				}
			},
			PHP_INT_MAX - 1
		);
	}

	/**
	 * Keep missing social fields inside the IndexPilot block when present.
	 *
	 * @param string                $html WordPress head markup.
	 * @param array<string, string> $tags Social fields.
	 */
	private static function social_head( string $html, array $tags ): string {
		$head    = new WP_HTML_Tag_Processor( $html );
		$missing = $tags;
		while ( $head->next_tag() ) {
			if ( 'SCRIPT' === $head->get_tag() && 'application/ld+json' === $head->get_attribute( 'type' ) ) {
				HS_BG_Strategies_SEO::schema( $head );
			}
			if ( 'META' !== $head->get_tag() ) {
				continue;
			}
			$key = strtolower( (string) ( $head->get_attribute( 'property' ) ?? $head->get_attribute( 'name' ) ) );
			if ( isset( $tags[ $key ] ) ) {
				$head->set_attribute( 'content', $tags[ $key ] );
				unset( $missing[ $key ] );
			}
		}
		$html  = $head->get_updated_html();
		$added = '';
		foreach ( $missing as $key => $value ) {
			$attribute = str_starts_with( $key, 'og:' ) ? 'property' : 'name';
			$added    .= '<meta ' . $attribute . '="' . esc_attr( $key ) . '" content="' . esc_attr( $value ) . '">' . "\n";
		}
		$close = strpos( $html, '<!-- /IndexPilot' );
		return false === $close ? $html . $added : substr_replace( $html, $added, $close, 0 );
	}

	/** Use the category masthead and the strategy component, without theme overrides. */
	public static function enqueue(): void {
		HS_Category_Archive::enqueue_style();
		$base = plugin_dir_url( __FILE__ ) . 'hs-bg-strategies/strategies.';
		$file = __DIR__ . '/hs-bg-strategies/strategies.';
		wp_enqueue_style( 'hs-bg-strategies', $base . 'css', array( 'hs-category-archive' ), (string) filemtime( $file . 'css' ) );
		wp_enqueue_script(
			'hs-bg-strategies',
			$base . 'js',
			array(),
			(string) filemtime( $file . 'js' ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}
}

add_filter( 'hs_bg_strategy_cover', array( HS_BG_Strategies::class, 'cover' ), 10, 0 );
add_filter( 'request', array( HS_BG_Strategies::class, 'request' ) );
add_action( 'parse_query', array( HS_BG_Strategies::class, 'parse' ) );
add_filter( 'posts_pre_query', static fn( $posts, WP_Query $query ) => HS_BG_Strategies::matches( $query ) ? array() : $posts, 10, 2 );
add_filter( 'pre_handle_404', static fn( $handled, WP_Query $query ) => HS_BG_Strategies::matches( $query ) ? true : $handled, 20, 2 );
add_action( 'template_redirect', array( HS_BG_Strategies::class, 'prepare' ), 1 );
