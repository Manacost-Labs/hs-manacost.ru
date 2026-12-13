<?php
namespace AIOSEO\Plugin\Common\Standalone {
	class DetailsColumn {
		public function registerColumnHooks() {}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ );

	class WP_Hook {
		public $callbacks = [];
	}

	class WP_Admin_Bar {
		public $nodes = [];

		public function add_node( array $args ) {
			$id                 = (string) $args['id'];
			$this->nodes[ $id ] = (object) [
				'id'     => $id,
				'parent' => isset( $args['parent'] ) ? (string) $args['parent'] : '',
			];
		}

		public function get_nodes() {
			return $this->nodes;
		}

		public function remove_node( $id ) {
			unset( $this->nodes[ (string) $id ] );
		}
	}

	$GLOBALS['hs_test_hooks'] = [];
	$GLOBALS['wp_filter']     = [];

	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['hs_test_hooks'][ $hook ][ $priority ][] = $callback;

		if ( ! isset( $GLOBALS['wp_filter'][ $hook ] ) ) {
			$GLOBALS['wp_filter'][ $hook ] = new WP_Hook();
		}

		$GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][] = [ 'function' => $callback ];
	}

	function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
		add_filter( $hook, $callback, $priority, $accepted_args );
	}

	function remove_action( $hook, $callback, $priority = 10 ) {
		foreach ( $GLOBALS['hs_test_hooks'][ $hook ][ $priority ] ?? [] as $index => $registered ) {
			if ( $registered === $callback ) {
				unset( $GLOBALS['hs_test_hooks'][ $hook ][ $priority ][ $index ] );
				foreach ( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ] ?? [] as $wp_index => $item ) {
					if ( ( $item['function'] ?? null ) === $callback ) {
						unset( $GLOBALS['wp_filter'][ $hook ]->callbacks[ $priority ][ $wp_index ] );
					}
				}

				return true;
			}
		}

		return false;
	}

	function is_admin() {
		return $GLOBALS['hs_test_admin'] ?? true;
	}

	function wp_doing_ajax() {
		return $GLOBALS['hs_test_ajax'] ?? false;
	}

	function wp_prime_option_caches( $options ) {
		$GLOBALS['hs_test_primed'][] = $options;
	}

	function __return_false() {
		return false;
	}

	function __return_true() {
		return true;
	}

	function apply_test_filters( $hook, $value, ...$args ) {
		if ( empty( $GLOBALS['hs_test_hooks'][ $hook ] ) ) {
			return $value;
		}

		ksort( $GLOBALS['hs_test_hooks'][ $hook ] );
		foreach ( $GLOBALS['hs_test_hooks'][ $hook ] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$value = $callback( $value, ...$args );
			}
		}

		return $value;
	}

	function run_test_action( $hook, ...$args ) {
		if ( empty( $GLOBALS['hs_test_hooks'][ $hook ] ) ) {
			return;
		}

		ksort( $GLOBALS['hs_test_hooks'][ $hook ] );
		foreach ( $GLOBALS['hs_test_hooks'][ $hook ] as $callbacks ) {
			foreach ( $callbacks as $callback ) {
				$callback( ...$args );
			}
		}
	}

	// Minimal WP_Scripts data store: only localized `data` extras are modelled.
	class HS_Test_Scripts {
		public $data = [];

		public function get_data( $handle, $key ) {
			return 'data' === $key ? ( $this->data[ $handle ] ?? false ) : false;
		}

		public function add_data( $handle, $key, $value ) {
			$this->data[ $handle ] = $value;
			return true;
		}
	}

	function wp_scripts() {
		return $GLOBALS['hs_test_scripts'];
	}

	$plugin = $argv[1] ?? '';
	if ( ! is_file( $plugin ) ) {
		fwrite( STDERR, "Plugin not found\n" );
		exit( 2 );
	}

	$aioseo = new \AIOSEO\Plugin\Common\Standalone\DetailsColumn();
	add_action( 'current_screen', [ $aioseo, 'registerColumnHooks' ], 1 );

	// Each sync scheduler still calls get_option at the default init priority.
	$sync_flags = [ 'hs_arena_legendaries_disabled', 'hs_bg_games_disabled', 'hs_bg_timewarp_disabled', 'hs_bg_video_disabled' ];
	$GLOBALS['hs_test_primed'] = [];
	add_action( 'init', static function () use ( $sync_flags ) {
		$expected = is_admin() && ! wp_doing_ajax() ? [ $sync_flags ] : [];
		if ( $expected !== $GLOBALS['hs_test_primed'] ) {
			fwrite( STDERR, "Unexpected sync options primed before scheduling\n" );
			exit( 1 );
		}
	} );
	require $plugin;
	run_test_action( 'init' );
	$GLOBALS['hs_test_primed'] = [];
	$GLOBALS['hs_test_ajax'] = true;
	run_test_action( 'init' );
	$GLOBALS['hs_test_ajax'] = false;
	$GLOBALS['hs_test_admin'] = false;
	run_test_action( 'init' );
	$GLOBALS['hs_test_admin'] = true;

	$rocket_excluded = apply_test_filters( 'rocket_insights_excluded_post_type', false, 'post' );
	run_test_action( 'current_screen', (object) [ 'base' => 'edit', 'post_type' => 'post' ] );

	$aioseo_callbacks = $GLOBALS['hs_test_hooks']['current_screen'][1] ?? [];
	if ( true !== $rocket_excluded || in_array( [ $aioseo, 'registerColumnHooks' ], $aioseo_callbacks, true ) ) {
		fwrite( STDERR, "Optional post-list columns remain enabled\n" );
		exit( 1 );
	}

	// AIOSEO localizes one large `aioseo` object onto three deferred module apps.
	$settings = 'var aioseo = {"page":"post","screen":{"base":"post"},"currentPost":{"id":7}};';
	$reordered = 'var aioseo = {"currentPost":{"id":7},"screen":{"base":"post"},"page":"post"};';
	$handles = [ 'aioseo/post-settings', 'aioseo/link-format', 'aioseo/primary-term', 'aioseo/app' ];

	$GLOBALS['hs_test_scripts'] = new HS_Test_Scripts();
	$GLOBALS['hs_test_scripts']->data = [
		'aioseo/post-settings' => $settings,
		'aioseo/link-format'   => $reordered,
		'aioseo/primary-term'  => $settings,
		'aioseo/app'           => 'var aioseoTranslations = {"translations":{}};',
	];
	$printed = apply_test_filters( 'print_scripts_array', $handles );
	$data = $GLOBALS['hs_test_scripts']->data;
	if (
		$printed !== $handles ||
		$settings !== $data['aioseo/post-settings'] ||
		'' !== $data['aioseo/link-format'] ||
		'' !== $data['aioseo/primary-term'] ||
		'var aioseoTranslations = {"translations":{}};' !== $data['aioseo/app']
	) {
		fwrite( STDERR, "Equivalent AIOSEO data is still printed more than once\n" );
		exit( 1 );
	}

	// A differing copy changes the value the modules finally read: leave all untouched.
	$GLOBALS['hs_test_scripts']->data = [
		'aioseo/post-settings' => $settings,
		'aioseo/link-format'   => 'var aioseo = {"page":"term"};',
		'aioseo/primary-term'  => $settings,
	];
	apply_test_filters( 'print_scripts_array', array_slice( $handles, 0, 3 ) );
	if ( in_array( '', $GLOBALS['hs_test_scripts']->data, true ) ) {
		fwrite( STDERR, "Differing AIOSEO data was removed\n" );
		exit( 1 );
	}

	// Admin bar cleanup removes only the six clutter items (and descendants) and keeps everything else.
	$bar   = new WP_Admin_Bar();
	$kept  = [ 'site-name', 'td-menu1', 'customize', 'updates', 'comments', 'new-content', 'edit', 'redis-cache', 'tdc_edit', 'my-account', 'search' ];
	$clutter = [
		[ 'id' => 'manacost-cache-purge' ],
		[ 'id' => 'perfmatters' ],
		[ 'id' => 'perfmatters_script_manager', 'parent' => 'perfmatters' ],
		[ 'id' => 'perfmatters-clear-used-css', 'parent' => 'perfmatters' ],
		[ 'id' => 'our_support_item' ],
		[ 'id' => 'ai-toolbar' ],
		[ 'id' => 'ai-toolbar-settings' ],
		[ 'id' => 'ai-toolbar-processing', 'parent' => 'ai-toolbar-settings' ],
		[ 'id' => 'ai-toolbar-processing-fe', 'parent' => 'ai-toolbar-processing' ],
		[ 'id' => 'td_live_css_css_writer' ],
		[ 'id' => 'wp-rocket' ],
		[ 'id' => 'rocket-settings', 'parent' => 'wp-rocket' ],
		[ 'id' => 'purge-all', 'parent' => 'wp-rocket' ],
	];
	foreach ( $kept as $id ) {
		$bar->add_node( [ 'id' => $id, 'parent' => 'td-menu1' === $id ? 'site-name' : '' ] );
	}
	foreach ( $clutter as $item ) {
		$bar->add_node( $item );
	}
	run_test_action( 'admin_bar_menu', $bar );
	$remaining = array_keys( $bar->get_nodes() );
	if ( $remaining !== $kept ) {
		fwrite( STDERR, 'Unexpected admin_bar_menu nodes: ' . implode( ',', $remaining ) . "\n" );
		exit( 1 );
	}

	// Late additions (after admin_bar_menu) are also removed on wp_before_admin_bar_render.
	$bar->add_node( [ 'id' => 'wp-rocket' ] );
	$bar->add_node( [ 'id' => 'td_live_css_css_writer' ] );
	$GLOBALS['wp_admin_bar'] = $bar;
	run_test_action( 'wp_before_admin_bar_render' );
	$remaining = array_keys( $bar->get_nodes() );
	if ( $remaining !== $kept ) {
		fwrite( STDERR, 'Unexpected wp_before_admin_bar_render nodes: ' . implode( ',', $remaining ) . "\n" );
		exit( 1 );
	}

	echo "PASS\n";
}
