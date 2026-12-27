<?php
/**
 * Plugin Name: HS Soft Navigation
 * Description: Общий помощник страниц-инструментов: переключатели (класс, выборка) меняют только изменяемую часть страницы без перезагрузки — с адресом в истории, кнопкой «Назад», плавной сменой и без сдвига вёрстки. Без JavaScript ссылки работают как обычно.
 * Version: 1.0.0
 * Text Domain: hs-soft-nav
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pages mark the changing part with region() and add the script handle to their own script's dependencies through
 * dependency(); the script then loads, deferred, only on those pages. hs-soft-nav/soft-nav.js documents the client.
 */
final class HS_Soft_Nav {

	public const HANDLE  = 'hs-soft-nav';
	public const VERSION = '1.0.0';
	private const SCRIPT = '/wp-content/mu-plugins/hs-soft-nav/soft-nav.js';

	/** Hook registration. */
	public static function register(): void {
		// Before the pages enqueue their scripts (priority 10).
		add_action( 'wp_enqueue_scripts', array( self::class, 'register_script' ), 1 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'tool_styles' ), 100 );
		add_action( 'hs_enqueue_tool_controls', array( self::class, 'enqueue_controls' ) );
		add_filter( 'hs_tool_class_list', array( self::class, 'class_list' ), 10, 2 );
		// A switch must answer the first tap, not wait for optimizer-delayed scripts.
		add_filter( 'rocket_delay_js_exclusions', array( self::class, 'exclude_script' ) );
		add_filter( 'perfmatters_delay_js_exclusions', array( self::class, 'exclude_script' ) );
	}

	/**
	 * Wrap a regular plugin's escaped class links in the standard navigation.
	 *
	 * @param string $items Escaped list items.
	 * @param string $label Navigation label.
	 */
	public static function class_list( string $items, string $label ): string {
		require_once __DIR__ . '/hs-soft-nav/controls.php';
		return HS_Tool_Controls::nav( 'class', $label, $items );
	}

	/** Load the common controls only alongside a tool that owns the page. */
	public static function tool_styles(): void {
		$handles = array(
			'hs-archetypes',
			'hs-card-library',
			'hs-meta',
			'hs-matchups',
			'hs-assemble',
			'hs-bg-heroes',
			'hs-bg-timewarp',
			'hs-bg-games',
			'hs-bg-strategies',
			'hs-bg-video',
			'hs-arena-hub',
			'hs-arena-class-tiers',
			'hs-arena-card-tiers',
			'hs-arena-legendaries',
			'hs-expansions',
		);
		foreach ( $handles as $handle ) {
			if ( wp_style_is( $handle, 'enqueued' ) ) {
				self::enqueue_controls( $handle );
				return;
			}
		}
	}

	/**
	 * New tools may opt in directly, including those enqueued by shortcodes.
	 *
	 * @param string $handle Registered stylesheet of the owning tool.
	 */
	public static function enqueue_controls( string $handle ): void {
		$file = 'hs-soft-nav/tools.css';
		wp_enqueue_style( 'hs-tool-controls', plugin_dir_url( __FILE__ ) . $file, array( $handle ), (string) filemtime( __DIR__ . '/' . $file ) );
	}

	/** The script, registered for the pages that depend on it. */
	public static function register_script(): void {
		$time = filemtime( __DIR__ . '/hs-soft-nav/soft-nav.js' );
		wp_register_script(
			self::HANDLE,
			plugin_dir_url( __FILE__ ) . 'hs-soft-nav/soft-nav.js',
			array(),
			self::VERSION . '.' . ( false === $time ? '0' : (string) $time ),
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Script dependencies of a page script: the helper when it is registered, nothing otherwise (a missing dependency
	 * would keep WordPress from printing the page script at all).
	 *
	 * @return array<int, string>
	 */
	public static function dependency(): array {
		return wp_script_is( self::HANDLE, 'registered' ) ? array( self::HANDLE ) : array();
	}

	/**
	 * The changing part of a page: a plain block wrapper and the end mark the client cuts an answer at.
	 *
	 * @param string $key  Part name, [a-z0-9-].
	 * @param string $html Escaped markup of the part.
	 */
	public static function region( string $key, string $html ): string {
		$key = sanitize_key( $key );
		return '<div class="hs-swap" data-hs-swap="' . esc_attr( $key ) . '">' . $html . '</div><template data-hs-swap-end="' . esc_attr( $key ) . '"></template>';
	}

	/**
	 * Optimizer exclusions with the helper added.
	 *
	 * @param mixed $exclusions Optimizer rules.
	 * @return mixed
	 */
	public static function exclude_script( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}
		$exclusions[] = self::SCRIPT;
		return array_values( array_unique( $exclusions ) );
	}
}

HS_Soft_Nav::register();
