<?php
/**
 * Curated decks in the site's shared feed.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-virtual-page/route.php';
require_once __DIR__ . '/../common-virtual-page/list-seo.php';
require_once __DIR__ . '/../hs-soft-nav/controls.php';

/** Main query, import and filters for the public catalogue. */
final class HS_Fun_Decks_Page extends HS_Archetypes_Render_Parts {
	use HS_Virtual_Page_Route;
	use HS_Virtual_List_Seo;

	public const PATH      = '/fun-decks/';
	public const QUERY_VAR = 'hs_fun_decks';
	private const SORTS    = array(
		'score'   => 'Необычные',
		'games'   => 'По играм',
		'winrate' => 'По винрейту',
	);
	private const TRAIL    = array(
		array( 'Главная', '/' ),
		array( 'Колоды', '/hearthstone-top-decks/' ),
		array( 'Фан-колоды', self::PATH ),
	);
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
			add_action(
				$prefix . 'hs_fun_decks_disabled',
				static function (): void {
					HS_Archetypes_Page::purge( array( self::PATH ) );
				}
			);
		}
	}

	/** Operational switch. */
	public static function disabled(): bool {
		return (bool) get_option( 'hs_fun_decks_disabled' );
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
		$mode = 'wild' === self::choice( 'format' ) ? 'wild' : 'standard';
		$hero = HS_Archetypes_Values::normalize_class( self::choice( 'hero' ) );
		$sort = self::choice( 'sort' );
		$sort = isset( self::SORTS[ $sort ] ) ? $sort : 'score';
		$rows = HS_Fun_Decks_Data::rows( $mode, $hero, $sort );
		self::metadata( $mode, ! $rows || ! empty( $_SERVER['QUERY_STRING'] ) );
		add_action(
			'wp_enqueue_scripts',
			static function (): void {
				HS_Category_Archive::enqueue_style();
				HS_Card_Tile::enqueue();
				wp_enqueue_style( 'hs-fun-decks', plugin_dir_url( __FILE__ ) . 'page.css', array(), '1.0.0' );
				HS_Soft_Nav::enqueue_controls( 'hs-fun-decks' );
				wp_enqueue_script( 'hs-embedded-deck-view', plugins_url( '../common-virtual-page/deck-view.js', __FILE__ ), array(), (string) filemtime( __DIR__ . '/../common-virtual-page/deck-view.js' ), true );
			}
		);
		add_filter( 'hs_manacost_lightbox_should_enqueue', '__return_true' );
		self::$content = self::masthead( 'Фан-колоды Hearthstone', self::TRAIL, self::list_art( $mode ), '', 'Необычные сборки вне меты', array() )
			. '<div class="td-main-content-wrap td-container-wrap"><main class="td-container" id="hs-fun-decks">'
			. self::controls( $mode, $hero, $sort ) . self::builds( $rows )
			. '<p><a href="/category/gajdy-hearthstone/fun-kolodi/">Статьи о фан-колодах</a></p></main></div>';
		status_header( 200 );
	}

	/** Escaped page content. */
	public static function body(): string {
		return self::$content;
	}

	/**
	 * Build links preserving the other selections.
	 *
	 * @param string $mode Format.
	 * @param string $hero Class filter.
	 * @param string $sort Ranking metric.
	 */
	private static function controls( string $mode, string $hero, string $sort ): string {
		$params = array(
			'format' => $mode,
			'hero'   => $hero,
			'sort'   => $sort,
		);
		$url    = static fn( string $key, string $value ): string => add_query_arg(
			array_diff_assoc(
				array( $key => $value ) + $params,
				array(
					'format' => 'standard',
					'hero'   => '',
					'sort'   => 'score',
				)
			),
			self::PATH
		);
		$modes  = array(
			'standard' => $url( 'format', 'standard' ),
			'wild'     => $url( 'format', 'wild' ),
		);
		$items  = '';
		foreach ( array( '' => 'Все' ) + HS_Archetypes_Values::CLASSES as $key => $name ) {
			$items .= '<li><a href="' . esc_url( $url( 'hero', $key ) ) . '" aria-label="' . esc_attr( $name ) . '"'
				. ( $key === $hero ? ' aria-current="page"' : '' ) . '>' . ( $key ? self::crest( $key, 32 ) : esc_html( $name ) ) . '</a></li>';
		}
		$links = array();
		foreach ( self::SORTS as $key => $name ) {
			$links[ $key ] = array( $name, $url( 'sort', $key ) );
		}
		return '<div class="hs-tools">' . HS_Tool_Controls::nav( 'format', 'Формат', HS_Tool_Controls::modes( $modes, $mode ) )
			. HS_Tool_Controls::filter( 'sort', 'Сортировка', $links, $sort ) . HS_Tool_Controls::nav( 'class', 'Класс', $items ) . '</div>';
	}

	/**
	 * Render copyable deck codes even when the local dictionary lacks a card.
	 *
	 * @param list<array<string,mixed>> $rows Selected builds.
	 */
	private static function builds( array $rows ): string {
		if ( ! $rows ) {
			return '<p role="status">Для этой выборки пока нет колод.</p>';
		}
		foreach ( $rows as $i => $row ) {
			$deck                     = HS_Archetypes_Values::decode( $row['code'] );
			$cards                    = $deck ? HS_Archetypes_Data::deck_cards( $deck ) : null;
			$rows[ $i ]['cards_html'] = hs_deck_tiles( (array) $cards, $row['title'] );
			$rows[ $i ]['title']     .= $row['streamer'] ? ' · ' . $row['streamer'] : '';
		}
		$html = apply_filters(
			'hs_decks_embed',
			'',
			array(
				'rows' => $rows,
				'wrap' => 'hs-fun-builds',
			)
		);
		if ( $html ) {
			return hs_deck_view_switch( true ) . $html;
		}
		$html = '';
		foreach ( $rows as $row ) {
			$html .= '<p>' . esc_html( $row['title'] ) . ' <code>' . esc_html( $row['code'] ) . '</code></p>';
		}
		return $html;
	}

	/**
	 * Keep query variants out of search and preserve the mirror policy.
	 *
	 * @param string $mode Format.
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
