<?php
/**
 * Small wp-admin load trims.
 *
 * @package HsManacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prime the four sync flags together before their schedulers read them at init.
 * Core also caches absent options, the usual state for enabled feeds.
 */
function hs_admin_load_trim_prime_sync_flags(): void {
	if ( is_admin() && ! wp_doing_ajax() ) {
		wp_prime_option_caches(
			array(
				'hs_arena_legendaries_disabled',
				'hs_bg_games_disabled',
				'hs_bg_timewarp_disabled',
				'hs_bg_video_disabled',
			)
		);
	}
}
add_action( 'init', 'hs_admin_load_trim_prime_sync_flags', 1 );

/**
 * Remove a registered object callback without booting the owning plugin again.
 *
 * @param string $hook_name  WordPress hook name.
 * @param string $class_name Fully qualified callback class name.
 * @param string $method     Callback method name.
 * @return void
 */
function hs_admin_load_trim_remove_object_callback( $hook_name, $class_name, $method ) {
	global $wp_filter;

	if ( empty( $wp_filter[ $hook_name ] ) || ! ( $wp_filter[ $hook_name ] instanceof WP_Hook ) ) {
		return;
	}

	foreach ( $wp_filter[ $hook_name ]->callbacks as $priority => $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$function = $callback['function'] ?? null;

			if (
				is_array( $function ) &&
				isset( $function[0], $function[1] ) &&
				is_object( $function[0] ) &&
				get_class( $function[0] ) === $class_name &&
				$method === $function[1]
			) {
				remove_action( $hook_name, $function, $priority );
			}
		}
	}
}

/**
 * Print AIOSEO's shared `aioseo` object once per script batch.
 *
 * AIOSEO localizes the same ~430 KB object onto each standalone Vue app
 * (post settings, link format, primary term). Those apps are deferred
 * modules, so they all read the last assignment; when every copy decodes to
 * the same value, the first copy alone yields the identical runtime state.
 * Differing copies are left untouched.
 *
 * @param string[] $handles Script handles about to be printed, in order.
 * @return string[]
 */
function hs_admin_load_trim_dedupe_aioseo_data( $handles ) {
	if ( ! is_admin() ) {
		return $handles;
	}

	$scripts = wp_scripts();
	$copies  = array();

	foreach ( $handles as $handle ) {
		$data = $scripts->get_data( $handle, 'data' );

		if ( is_string( $data ) && str_starts_with( $data, 'var aioseo = {' ) && str_ends_with( $data, '};' ) ) {
			$copies[ $handle ] = $data;
		}
	}

	if ( count( $copies ) < 2 ) {
		return $handles;
	}

	// AIOSEO prints byte-identical copies; decode only when they differ textually.
	if ( 1 !== count( array_unique( $copies ) ) ) {
		$first = null;
		foreach ( $copies as $data ) {
			$value = json_decode( substr( $data, strlen( 'var aioseo = ' ), -1 ), true );
			$first = $first ?? $value;
			// Loose comparison: equal key/value pairs regardless of key order.
			if ( ! is_array( $value ) || $value != $first ) { // phpcs:ignore Universal.Operators.StrictComparisons.LooseNotEqual
				return $handles;
			}
		}
	}

	foreach ( array_slice( array_keys( $copies ), 1 ) as $handle ) {
		$scripts->add_data( $handle, 'data', '' );
	}

	return $handles;
}
add_filter( 'print_scripts_array', 'hs_admin_load_trim_dedupe_aioseo_data', 99 );

/**
 * Reuse the public AIOSEO language dictionary across post-editor navigations.
 * Only the exact dictionary produced by AIOSEO's gettext helper can create a file.
 * Post settings, SEO data and every other inline assignment remain on the page.
 *
 * @param string $hook Current admin screen.
 */
function hs_admin_load_trim_editor_dictionary( $hook ): void {
	if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || ! function_exists( 'aioseo' ) ) {
		return;
	}
	$handle  = 'aioseo/js/src/vue/standalone/app/main.js';
	$scripts = wp_scripts();
	$data    = $scripts->get_data( $handle, 'data' );
	if ( ! is_string( $data ) || strlen( $data ) < 131072 || ! str_starts_with( $data, 'var aioseoTranslations = ' ) ) {
		return;
	}

	$hash      = hash( 'sha256', $data );
	$directory = WP_CONTENT_DIR . '/hs-editor-assets';
	$filename  = 'aioseo-' . $hash . '.js';
	$path      = $directory . '/' . $filename;
	if ( is_link( $directory ) || is_link( $path ) ) {
		return;
	}
	if ( ! is_file( $path ) ) {
		$helpers = aioseo()->helpers;
		if ( ! is_object( $helpers ) || ! is_callable( array( $helpers, 'getJedLocaleData' ) ) ) {
			return;
		}
		$dictionary = array( 'translations' => $helpers->getJedLocaleData( 'all-in-one-seo-pack' ) );
		$canonical  = 'var aioseoTranslations = ' . wp_json_encode( $dictionary, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';';
		if ( $canonical !== $data || ! wp_mkdir_p( $directory ) || ! wp_is_writable( $directory ) ) {
			return;
		}
		$temporary = wp_tempnam( $filename, trailingslashit( $directory ) );
		if ( ! $temporary ) {
			return;
		}
		if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		}
		$filesystem = new WP_Filesystem_Direct( null );
		// WP_Filesystem::move may fall back to a partial copy. Publish the complete local file atomically.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
		$ready = $filesystem->put_contents( $temporary, $canonical, 0644 ) && rename( $temporary, $path );
		if ( ! $ready ) {
			wp_delete_file( $temporary );
			return;
		}
	}
	$asset     = 'hs-aioseo-editor-dictionary';
	$in_footer = (bool) $scripts->get_data( $handle, 'group' );
	if ( ! wp_register_script( $asset, content_url( 'hs-editor-assets/' . $filename ), array(), substr( $hash, 0, 12 ), $in_footer ) ) {
		return;
	}
	array_unshift( $scripts->registered[ $handle ]->deps, $asset );
	$scripts->add_data( $handle, 'data', '' );
}
add_action( 'admin_enqueue_scripts', 'hs_admin_load_trim_editor_dictionary', PHP_INT_MAX );

/**
 * Reuse Wordfence's public ~325 KB translation dictionary as a browser-cached static file
 * instead of inlining it on every wp-admin HTML response.
 * Only the exact string produced by Wordfence's wfJavascriptBridge::WordfenceI18nStrings()
 * can create a file; any extra or modified inline data stays inline untouched.
 *
 * @return void
 */
function hs_admin_load_trim_wordfence_dictionary(): void {
	if ( ! is_admin() || ! class_exists( 'wfJavascriptBridge' ) || ! is_callable( array( 'wfJavascriptBridge', 'WordfenceI18nStrings' ) ) ) {
		return;
	}

	$handle  = 'wfi18njs';
	$scripts = wp_scripts();
	if ( empty( $scripts->registered[ $handle ] ) ) {
		return;
	}

	$data = $scripts->get_data( $handle, 'data' );
	if ( ! is_string( $data ) || strlen( $data ) < 65536 || ! str_starts_with( $data, 'var WordfenceI18nStrings = ' ) || ! str_ends_with( $data, ';' ) ) {
		return;
	}

	$hash      = hash( 'sha256', $data );
	$directory = WP_CONTENT_DIR . '/hs-editor-assets';
	$filename  = 'wfi18n-' . $hash . '.js';
	$path      = $directory . '/' . $filename;
	if ( is_link( $directory ) || is_link( $path ) ) {
		return;
	}

	if ( ! is_file( $path ) ) {
		$strings = call_user_func( array( 'wfJavascriptBridge', 'WordfenceI18nStrings' ) );
		if ( ! is_array( $strings ) ) {
			return;
		}
		// Match WP_Scripts::localize() without instantiating WP_Scripts (which fires wp_default_scripts globally).
		$normalized = array();
		foreach ( $strings as $key => $value ) {
			$normalized[ $key ] = is_scalar( $value )
				? html_entity_decode( (string) $value, ENT_QUOTES, 'UTF-8' )
				: $value;
		}
		$canonical = 'var WordfenceI18nStrings = ' . wp_json_encode( $normalized, JSON_HEX_TAG | JSON_UNESCAPED_SLASHES ) . ';';
		if ( $canonical !== $data || ! wp_mkdir_p( $directory ) || ! wp_is_writable( $directory ) ) {
			return;
		}
		$temporary = wp_tempnam( $filename, trailingslashit( $directory ) );
		if ( ! $temporary ) {
			return;
		}
		if ( ! class_exists( 'WP_Filesystem_Direct' ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		}
		$filesystem = new WP_Filesystem_Direct( null );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Publish complete immutable dictionary atomically.
		$ready = $filesystem->put_contents( $temporary, $canonical, 0644 ) && rename( $temporary, $path );
		if ( ! $ready ) {
			wp_delete_file( $temporary );
			return;
		}
	}

	$asset     = 'hs-wordfence-i18n-dictionary';
	$in_footer = (bool) $scripts->get_data( $handle, 'group' );
	if ( ! wp_register_script( $asset, content_url( 'hs-editor-assets/' . $filename ), array(), substr( $hash, 0, 12 ), $in_footer ) ) {
		return;
	}
	array_unshift( $scripts->registered[ $handle ]->deps, $asset );
	$scripts->add_data( $handle, 'data', '' );
}
add_action( 'admin_enqueue_scripts', 'hs_admin_load_trim_wordfence_dictionary', PHP_INT_MAX );

/**
 * Prevent synchronous wordpress.org update HTTP checks from stalling everyday editorial screens.
 * Update screens (update-core.php, plugins.php, themes.php, update.php), Dashboard (index.php)
 * and WP-Cron continue running all update checks normally.
 *
 * @return void
 */
function hs_admin_load_trim_skip_editorial_update_checks(): void {
	global $pagenow;

	if ( wp_doing_ajax() || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}

	$editorial_screens = array(
		'edit.php',
		'post.php',
		'post-new.php',
		'edit-tags.php',
		'term.php',
		'upload.php',
		'edit-comments.php',
		'users.php',
	);

	if ( ! is_string( $pagenow ) || ! in_array( $pagenow, $editorial_screens, true ) ) {
		return;
	}

	remove_action( 'admin_init', '_maybe_update_core' );
	remove_action( 'admin_init', '_maybe_update_plugins' );
	remove_action( 'admin_init', '_maybe_update_themes' );
}
add_action( 'admin_init', 'hs_admin_load_trim_skip_editorial_update_checks', 0 );


add_filter(
	'heartbeat_settings',
	static function ( $settings ) {
		if ( is_admin() ) {
			$settings['interval'] = max( (int) ( $settings['interval'] ?? 15 ), 60 );
		}

		return $settings;
	}
);

foreach (
	array(
		'aioseo_show_seo_setup',
		'aioseo_show_seo_checklist',
		'aioseo_show_seo_overview',
		'aioseo_show_seo_news',
	) as $aioseo_dashboard_filter
) {
	add_filter( $aioseo_dashboard_filter, '__return_false', 99 );
}

// The per-row Rocket Insights column performs two database lookups for every post.
add_filter( 'rocket_insights_excluded_post_type', '__return_true', 99 );

// AIOSEO has no public switch for its post-list column; keep its editor features intact.
add_action(
	'current_screen',
	static function () {
		hs_admin_load_trim_remove_object_callback(
			'current_screen',
			'AIOSEO\\Plugin\\Common\\Standalone\\DetailsColumn',
			'registerColumnHooks'
		);
	},
	0
);

add_action(
	'wp_dashboard_setup',
	static function () {
		foreach (
			array(
				'dashboard_primary',
				'dashboard_quick_press',
				'wordfence_activity_report_widget',
				'aioseo-seo-setup',
				'aioseo-seo-checklist',
				'aioseo-overview',
				'aioseo-rss-feed',
			) as $widget_id
		) {
			foreach ( array( 'normal', 'side', 'advanced', 'column3', 'column4' ) as $context ) {
				remove_meta_box( $widget_id, 'dashboard', $context );
			}
		}
	},
	99
);

add_filter(
	'rocket_metabox_options_post_types',
	static function () {
		return array();
	},
	99
);

add_action(
	'add_meta_boxes',
	static function () {
		hs_admin_load_trim_remove_object_callback(
			'add_meta_boxes',
			'AIOSEO\\Plugin\\Common\\Admin\\WritingAssistant',
			'addMetabox'
		);
	},
	0
);

add_action(
	'add_meta_boxes',
	static function () {
		$post_types = get_post_types( array( 'public' => true ), 'names' );

		unset( $post_types['attachment'] );

		foreach ( $post_types as $post_type ) {
			remove_meta_box( 'rocket_post_exclude', $post_type, 'side' );
			remove_meta_box( 'aioseo-writing-assistant-metabox', $post_type, 'normal' );
		}
	},
	99
);

add_action(
	'admin_head',
	static function () {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || ! in_array( $screen->base, array( 'dashboard', 'edit', 'post' ), true ) ) {
			return;
		}
		?>
		<style>
			.aioseo-notice:not(.notice-error):not(.notice-warning),
			.aioseo-admin-notice:not(.notice-error):not(.notice-warning),
			.aioseo-app-notice:not(.notice-error):not(.notice-warning),
			.wpr-notice:not(.notice-error):not(.notice-warning),
			.wp-rocket-notice:not(.notice-error):not(.notice-warning) {
				display: none !important;
			}
		</style>
		<?php
	}
);

/**
 * Top-level admin bar nodes trimmed on both frontend and wp-admin.
 *
 * Exact node IDs verified from plugin/theme registrations:
 * - manacost-cache-purge: Manacost Cache (mu-plugins/manacost-cache-purge.php)
 * - perfmatters: Perfmatters (plugins/perfmatters/inc/classes/Config.php)
 * - our_support_item: Theme support (plugins/td-composer/legacy/common/common.php)
 * - ai-toolbar, ai-toolbar-settings: Ad Inserter (plugins/ad-inserter/ad-inserter.php)
 * - td_live_css_css_writer: Live CSS (plugins/td-composer/css-live/css-live.php)
 * - wp-rocket: WP Rocket (plugins/wp-rocket/inc/common/admin-bar.php)
 *
 * @return list<string>
 */
function hs_admin_load_trim_hidden_admin_bar_nodes(): array {
	return array(
		'manacost-cache-purge',
		'perfmatters',
		'our_support_item',
		'ai-toolbar',
		'ai-toolbar-settings',
		'td_live_css_css_writer',
		'wp-rocket',
	);
}

/**
 * Determine whether an admin bar node belongs to one of the trimmed root nodes.
 *
 * @param string                $node_id Node ID to inspect.
 * @param array<string, object> $nodes   All registered admin bar nodes.
 * @param array<string, bool>   $targets Map of trimmed root node IDs.
 * @return bool
 */
function hs_admin_load_trim_is_trimmed_admin_bar_node( string $node_id, array $nodes, array $targets ): bool {
	$current = $node_id;
	$visited = array();

	while ( '' !== $current && ! isset( $visited[ $current ] ) ) {
		if ( isset( $targets[ $current ] ) ) {
			return true;
		}
		$visited[ $current ] = true;
		$node                = $nodes[ $current ] ?? null;
		$parent              = ( is_object( $node ) && isset( $node->parent ) && is_string( $node->parent ) ) ? $node->parent : '';
		$current             = $parent;
	}

	return false;
}

/**
 * Remove the six clutter items (and their submenus) from the top admin bar.
 *
 * Underlying plugin settings screens, capabilities and features stay intact.
 *
 * @param mixed $wp_admin_bar WordPress admin bar instance.
 * @return void
 */
function hs_admin_load_trim_clean_admin_bar( $wp_admin_bar ): void {
	if ( ! $wp_admin_bar instanceof WP_Admin_Bar ) {
		return;
	}

	$hidden  = hs_admin_load_trim_hidden_admin_bar_nodes();
	$targets = array_fill_keys( $hidden, true );
	$nodes   = $wp_admin_bar->get_nodes();

	if ( is_array( $nodes ) ) {
		foreach ( array_keys( $nodes ) as $node_id ) {
			$node_key = (string) $node_id;
			if ( hs_admin_load_trim_is_trimmed_admin_bar_node( $node_key, $nodes, $targets ) ) {
				$wp_admin_bar->remove_node( $node_key );
			}
		}
	}

	foreach ( $hidden as $node_id ) {
		$wp_admin_bar->remove_node( $node_id );
	}
}

add_action( 'admin_bar_menu', 'hs_admin_load_trim_clean_admin_bar', PHP_INT_MAX );

add_action(
	'wp_before_admin_bar_render',
	static function (): void {
		global $wp_admin_bar;
		hs_admin_load_trim_clean_admin_bar( $wp_admin_bar );
	},
	PHP_INT_MAX
);
