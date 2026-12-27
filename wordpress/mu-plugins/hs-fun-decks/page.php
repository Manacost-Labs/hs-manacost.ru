<?php
/**
 * Curated decks in the site's shared feed.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/route.php';
require_once __DIR__ . '/../common-virtual-page/list-seo.php';
require_once __DIR__ . '/render.php';

/** Main query, import and filters for the public catalogue. */
final class HS_Fun_Decks_Page extends HS_Archetypes_Render_Parts {
	use HS_Virtual_Page_Route;
	use HS_Virtual_List_Seo;

	public const PATH      = '/fun-decks/';
	public const QUERY_VAR = 'hs_fun_decks';
	public const SORTS     = array(
		'score'   => 'Сначала необычные',
		'games'   => 'По играм',
		'winrate' => 'По винрейту',
	);
	public const TRAIL     = array(
		array( 'Главная', '/' ),
		array( 'Колоды', '/hearthstone-top-decks/' ),
		array( 'Фан-колоды', self::PATH ),
	);

	private const STYLE_PATH  = '/wp-content/mu-plugins/hs-fun-decks/page.css';
	private const SCRIPT_PATH = '/wp-content/mu-plugins/hs-fun-decks/page.js';

	/**
	 * Escaped page content.
	 *
	 * @var string
	 */
	private static string $content = '';

	/** Register virtual page and hourly refresh. */
	public static function register(): void {
		add_filter( 'request', array( self::class, 'request' ) );
		add_action( 'parse_query', array( self::class, 'parse_query' ) );
		add_filter( 'posts_pre_query', array( self::class, 'posts_pre_query' ), 10, 2 );
		add_filter( 'pre_handle_404', array( self::class, 'pre_handle_404' ), 20, 2 );
		add_action( 'template_redirect', array( self::class, 'prepare' ), 1 );
		add_filter( 'template_include', static fn( string $file ): string => self::current() ? __DIR__ . '/template.php' : $file, 100 );
		add_action( 'hs_fun_decks_sync', array( HS_Fun_Decks_Data::class, 'sync' ) );
		add_action(
			'init',
			static function (): void {
				if ( ! wp_next_scheduled( 'hs_fun_decks_sync' ) && ! self::disabled() ) {
					wp_schedule_event( time(), 'hourly', 'hs_fun_decks_sync' );
				}
			}
		);
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . 'hs_fun_decks_disabled', array( self::class, 'switched' ) );
		}
		add_filter( 'rocket_rucss_external_exclusions', array( self::class, 'exclude_style' ) );
		add_filter( 'perfmatters_rucss_excluded_stylesheets', array( self::class, 'exclude_style' ) );
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_script' ) );
	}

	/** Operational switch. */
	public static function disabled(): bool {
		return (bool) get_option( 'hs_fun_decks_disabled' );
	}

	/** Stop scheduled refreshes when disabled and clear the cached route. */
	public static function switched(): void {
		if ( self::disabled() ) {
			wp_clear_scheduled_hook( 'hs_fun_decks_sync' );
		}
		HS_Archetypes_Page::purge( array( self::PATH ) );
	}

	/**
	 * Build a clean local URL omitting default parameter values.
	 *
	 * @param string $mode Format.
	 * @param string $hero Normalized class key or ''.
	 * @param string $sort Sort key.
	 */
	public static function url( string $mode, string $hero, string $sort ): string {
		$args = array_diff_assoc(
			array(
				'format' => $mode,
				'hero'   => $hero,
				'sort'   => $sort,
			),
			array(
				'format' => 'standard',
				'hero'   => '',
				'sort'   => 'score',
			)
		);
		return $args ? add_query_arg( $args, self::PATH ) : self::PATH;
	}

	/**
	 * Read-only filter from the address bar.
	 *
	 * @param string $key Filter name.
	 */
	private static function choice( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- public GET filters.
		return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? sanitize_key( wp_unslash( $_GET[ $key ] ) ) : '';
	}

	/** Build before wp_head so the deck feed can enqueue its assets. */
	public static function prepare(): void {
		if ( ! self::current() ) {
			return;
		}
		self::redirect_to_path( self::PATH );
		$mode       = 'wild' === self::choice( 'format' ) ? 'wild' : 'standard';
		$other_mode = 'wild' === $mode ? 'standard' : 'wild';
		$hero       = HS_Archetypes_Values::normalize_class( self::choice( 'hero' ) );
		$sort       = self::choice( 'sort' );
		$sort       = isset( self::SORTS[ $sort ] ) ? $sort : 'score';
		$rows       = HS_Fun_Decks_Data::rows( $mode, $hero, $sort );
		$has_rows   = array() !== $rows;
		$counts     = HS_Fun_Decks_Data::class_counts( $mode );
		$alt_counts = HS_Fun_Decks_Data::class_counts( $other_mode );

		self::metadata( $mode, ! $has_rows || ! empty( $_SERVER['QUERY_STRING'] ) );
		add_action(
			'wp_enqueue_scripts',
			static function () use ( $has_rows ): void {
				HS_Category_Archive::enqueue_style();
				HS_Card_Tile::enqueue();
				$css_ver = is_file( __DIR__ . '/page.css' ) ? (string) filemtime( __DIR__ . '/page.css' ) : '2';
				wp_enqueue_style( 'hs-fun-decks', plugin_dir_url( __FILE__ ) . 'page.css', array(), $css_ver );
				HS_Soft_Nav::enqueue_controls( 'hs-fun-decks' );
				$view_js = __DIR__ . '/../common-virtual-page/deck-view.js';
				wp_enqueue_script(
					'hs-embedded-deck-view',
					plugins_url( '../common-virtual-page/deck-view.js', __FILE__ ),
					array(),
					is_file( $view_js ) ? (string) filemtime( $view_js ) : '1',
					true
				);
				// A direct visit to an empty filter has no deck feed assets; keep normal links so they load on exit.
				$deps   = $has_rows && class_exists( 'HS_Soft_Nav' ) ? HS_Soft_Nav::dependency() : array();
				$js_ver = is_file( __DIR__ . '/page.js' ) ? (string) filemtime( __DIR__ . '/page.js' ) : '1';
				wp_enqueue_script(
					'hs-fun-decks',
					plugin_dir_url( __FILE__ ) . 'page.js',
					$deps,
					$js_ver,
					array(
						'in_footer' => true,
						'strategy'  => 'defer',
					)
				);
			}
		);
		add_filter( 'hs_manacost_lightbox_should_enqueue', '__return_true' );
		add_filter( 'rocket_use_native_lazyload_images', '__return_true' );

		self::$content = HS_Fun_Decks_Render::page(
			array(
				'mode'       => $mode,
				'hero'       => $hero,
				'sort'       => $sort,
				'rows'       => $rows,
				'counts'     => $counts,
				'alt_counts' => $alt_counts,
				'updated'    => HS_Fun_Decks_Data::updated_at(),
				'total_all'  => HS_Fun_Decks_Data::total_count(),
			)
		);
		status_header( 200 );
	}

	/** Escaped page content. */
	public static function body(): string {
		return self::$content;
	}

	/**
	 * Keep page styles intact across filter states under RUCSS.
	 *
	 * @param mixed $rules Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_style( $rules ) {
		if ( is_array( $rules ) ) {
			$rules[] = self::STYLE_PATH;
		}
		return $rules;
	}

	/**
	 * Keep view sync and copy accessibility immediate on first tap.
	 *
	 * @param mixed $rules Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_script( $rules ) {
		if ( is_array( $rules ) ) {
			$rules[] = self::SCRIPT_PATH;
			$rules[] = '/common-virtual-page/deck-view.js';
		}
		return $rules;
	}

	/**
	 * Keep query variants out of search and preserve the mirror policy.
	 *
	 * @param string $mode     Format.
	 * @param bool   $filtered Filtered or empty view.
	 */
	private static function metadata( string $mode, bool $filtered ): void {
		$canonical = 'https://hs-manacost.ru' . self::PATH;
		$title     = 'Фан-колоды Hearthstone — необычные сборки | Манакост';
		self::list_meta( $title, 'Необычные колоды Hearthstone для Стандарта и Вольного формата. Выберите класс, сравните винрейт и число игр, посмотрите состав и скопируйте код колоды.', $canonical, HS_Archetypes_Render::category_base() . 'art/' . ( self::LIST_ART[ $mode ] ) . '-1400.webp', $filtered );
		$trail = self::TRAIL;
		foreach ( $trail as $i => $step ) {
			$trail[ $i ][1] = 'https://hs-manacost.ru' . $step[1];
		}
		add_action(
			'indexpilot_schema_graph',
			static function ( $graph ) use ( $canonical, $title, $trail ): void {
				$crumb = HS_Archetypes_Seo::breadcrumbs( $canonical . '#breadcrumb', $trail );
				$graph->add( $crumb );
				$graph->add(
					array(
						'@id'        => $canonical . '#webpage',
						'@type'      => 'CollectionPage',
						'url'        => $canonical,
						'name'       => $title,
						'breadcrumb' => array( '@id' => $crumb['@id'] ),
					)
				);
			},
			20
		);
	}
}
