<?php
/**
 * Reader asset registry and surface-specific enqueue helpers.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Describe every first-party Reader asset in one place.
 *
 * @return array{styles:array<string,array{handle:string,file:string,dependencies:string[]}>,scripts:array<string,array{handle:string,file:string,dependencies:string[]}>}
 */
function hs_manacost_reader_asset_manifest(): array {
	static $assets = array(
		'styles'  => array(
			'ui'        => array(
				'handle'       => 'hs-manacost-reader-ui',
				'file'         => 'ui.css',
				'dependencies' => array(),
			),
			'email'     => array(
				'handle'       => 'hs-manacost-reader-email',
				'file'         => 'reader-email.css',
				'dependencies' => array(),
			),
			'reader'    => array(
				'handle'       => 'hs-manacost-reader',
				'file'         => 'reader.css',
				'dependencies' => array( 'hs-manacost-reader-profile' ),
			),
			'comments'  => array(
				'handle'       => 'hs-manacost-reader-comments',
				'file'         => 'comments.css',
				'dependencies' => array( 'hs-manacost-reader-ui' ),
			),
			'reactions' => array(
				'handle'       => 'hs-manacost-reader-reactions',
				'file'         => 'reactions.css',
				'dependencies' => array( 'hs-manacost-reader-comments' ),
			),
			'profile'   => array(
				'handle'       => 'hs-manacost-reader-profile',
				'file'         => 'profile.css',
				'dependencies' => array( 'hs-manacost-reader-ui' ),
			),
			'favorite'  => array(
				'handle'       => 'hs-manacost-reader-favorite',
				'file'         => 'article-favorite.css',
				'dependencies' => array( 'hs-manacost-reader-ui' ),
			),
		),
		'scripts' => array(
			'bootstrap'      => array(
				'handle'       => 'hs-manacost-reader-bootstrap',
				'file'         => 'bootstrap.js',
				'dependencies' => array(),
			),
			'header-session' => array(
				'handle'       => 'hs-manacost-reader-header-session',
				'file'         => 'header-session.js',
				'dependencies' => array(),
			),
			'profile-look'   => array(
				'handle'       => 'hs-manacost-reader-profile-look',
				'file'         => 'profile-look.js',
				'dependencies' => array(),
			),
			'profile-editor' => array(
				'handle'       => 'hs-manacost-reader-profile-editor',
				'file'         => 'profile-editor.js',
				'dependencies' => array( 'hs-manacost-reader-profile-look', 'hs-manacost-reader-profile-picker', 'hs-manacost-reader-image-fit' ),
			),
			'image-fit'      => array(
				'handle'       => 'hs-manacost-reader-image-fit',
				'file'         => 'image-fit.js',
				'dependencies' => array(),
			),
			'profile-picker' => array(
				'handle'       => 'hs-manacost-reader-profile-picker',
				'file'         => 'profile-picker.js',
				'dependencies' => array( 'hs-manacost-reader-profile-look' ),
			),
			'email'          => array(
				'handle'       => 'hs-manacost-reader-email',
				'file'         => 'reader-email.js',
				'dependencies' => array(),
			),
			'reader'         => array(
				'handle'       => 'hs-manacost-reader',
				'file'         => 'reader.js',
				'dependencies' => array( 'hs-manacost-reader-profile-editor', 'hs-manacost-reader-bootstrap', 'hs-manacost-reader-email' ),
			),
			'favorite'       => array(
				'handle'       => 'hs-manacost-reader-favorite',
				'file'         => 'article-favorite.js',
				'dependencies' => array( 'hs-manacost-reader-bootstrap' ),
			),
			'community'      => array(
				'handle'       => 'hs-manacost-reader-community-ui',
				'file'         => 'community-ui.js',
				'dependencies' => array( 'hs-manacost-reader-reactions' ),
			),
			'reactions'      => array(
				'handle'       => 'hs-manacost-reader-reactions',
				'file'         => 'reactions.js',
				'dependencies' => array( 'hs-manacost-reader-bootstrap' ),
			),
			'comments'       => array(
				'handle'       => 'hs-manacost-reader-comments',
				'file'         => 'comments.js',
				'dependencies' => array( 'hs-manacost-reader-community-ui', 'hs-manacost-reader-bootstrap', 'hs-manacost-reader-image-fit' ),
			),
			'public-profile' => array(
				'handle'       => 'hs-manacost-reader-public-profile',
				'file'         => 'public-profile.js',
				'dependencies' => array( 'hs-manacost-reader-profile-look' ),
			),
		),
	);
	return $assets;
}

/**
 * Give each first-party Reader asset a stable URL until its own content changes.
 *
 * @param string $asset Trusted Reader asset basename.
 * @return string Short content version, or a safe fallback for a missing asset.
 */
function hs_manacost_reader_asset_version( string $asset ): string {
	static $versions = array();
	if ( isset( $versions[ $asset ] ) ) {
		return $versions[ $asset ];
	}
	if ( 1 !== preg_match( '/\A[a-z0-9-]+\.(?:css|js|webp)\z/', $asset ) ) {
		return 'missing';
	}
	$hash               = hash_file( 'sha256', __DIR__ . '/' . $asset );
	$versions[ $asset ] = is_string( $hash ) ? substr( $hash, 0, 12 ) : 'missing';
	return $versions[ $asset ];
}

/**
 * Return the cache-versioned neutral Reader avatar for profiles without a photo.
 *
 * @return string Same-origin public asset URL.
 */
function hs_manacost_reader_default_avatar_url(): string {
	return '/wp-content/mu-plugins/hs-manacost-reader/default-avatar.webp?ver=' . rawurlencode( hs_manacost_reader_asset_version( 'default-avatar.webp' ) );
}

/**
 * Enqueue one registered Reader stylesheet.
 *
 * @param string $name Logical style name from the manifest.
 */
function hs_manacost_reader_enqueue_style( string $name ): void {
	$asset = hs_manacost_reader_asset_manifest()['styles'][ $name ] ?? null;
	if ( ! is_array( $asset ) ) {
		return;
	}
	wp_enqueue_style(
		$asset['handle'],
		content_url( 'mu-plugins/hs-manacost-reader/' . $asset['file'] ),
		$asset['dependencies'],
		hs_manacost_reader_asset_version( $asset['file'] )
	);
}

/**
 * Enqueue one registered Reader script without blocking parsing.
 *
 * @param string $name Logical script name from the manifest.
 */
function hs_manacost_reader_enqueue_script( string $name ): void {
	$asset = hs_manacost_reader_asset_manifest()['scripts'][ $name ] ?? null;
	if ( ! is_array( $asset ) ) {
		return;
	}

	/*
	 * wp_enqueue_script() only receives a source URL for the requested handle.
	 * Register each first-party dependency itself before its consumer: otherwise
	 * WordPress drops the consumer when it cannot resolve that dependency.
	 */
	foreach ( $asset['dependencies'] as $dependency_handle ) {
		foreach ( hs_manacost_reader_asset_manifest()['scripts'] as $dependency_name => $dependency ) {
			if ( $dependency_handle === $dependency['handle'] ) {
				hs_manacost_reader_enqueue_script( $dependency_name );
				break;
			}
		}
	}
	wp_enqueue_script(
		$asset['handle'],
		content_url( 'mu-plugins/hs-manacost-reader/' . $asset['file'] ),
		$asset['dependencies'],
		hs_manacost_reader_asset_version( $asset['file'] ),
		array(
			'strategy'  => 'defer',
			'in_footer' => true,
		)
	);
}

/** Load the zero-runtime Tailwind refinement after every active Reader surface. */
function hs_manacost_reader_tailwind_assets(): void {
	$dependencies = array_values(
		array_filter(
			array( 'hs-manacost-reader', 'hs-manacost-reader-comments', 'hs-manacost-reader-profile', 'hs-manacost-reader-favorite' ),
			static fn( string $handle ): bool => wp_style_is( $handle, 'enqueued' )
		)
	);
	if ( array() === $dependencies ) {
		return;
	}
	wp_enqueue_style(
		'hs-manacost-reader-tailwind',
		content_url( 'mu-plugins/hs-manacost-reader/tailwind.css' ),
		$dependencies,
		hs_manacost_reader_asset_version( 'tailwind.css' )
	);
}

/**
 * Show the signed-in reader on the «Кабинет» menu entry of every public page.
 *
 * The script is static and cache-safe; guests without the hint cookie make no
 * Reader request. It must not wait for the optimizers' first-interaction delay.
 */
function hs_manacost_reader_header_session_assets(): void {
	if ( is_admin() || is_feed() || ! hs_manacost_reader_page() ) {
		return;
	}
	hs_manacost_reader_enqueue_script( 'header-session' );
	foreach ( array( 'rocket_delay_js_exclusions', 'perfmatters_delay_js_exclusions' ) as $hook ) {
		add_filter( $hook, 'hs_manacost_reader_header_session_exclusions' );
	}
}

/**
 * Keep the header indicator out of "delay until interaction" optimizers.
 *
 * @param string[] $exclusions Existing optimizer exclusions.
 * @return string[]
 */
function hs_manacost_reader_header_session_exclusions( array $exclusions ): array {
	return array_values( array_unique( array_merge( $exclusions, array( 'hs-manacost-reader/header-session.js' ) ) ) );
}

/** Whether this page carries the reader's own account: /account/ itself or a profile page. */
function hs_manacost_reader_account_surface(): bool {
	if ( hs_reader_user_route_number() > 0 ) {
		return true;
	}
	$page = hs_manacost_reader_page();
	return $page && is_page( $page->ID ) && ! hs_reader_public_profile_request();
}

/** Load the account bundle only where the account can open. */
function hs_manacost_reader_assets(): void {
	if ( ! hs_manacost_reader_account_surface() ) {
		return;
	}
	hs_manacost_reader_enqueue_style( 'ui' );
	hs_manacost_reader_enqueue_style( 'profile' );
	hs_manacost_reader_enqueue_style( 'reader' );
	hs_manacost_reader_enqueue_style( 'email' );
	hs_manacost_reader_enqueue_script( 'profile-editor' );
	hs_manacost_reader_enqueue_script( 'reader' );
	// Account rendering must not wait for unrelated deferred theme/footer scripts.
	foreach ( array( 'hs-manacost-reader-bootstrap', 'hs-manacost-reader-profile-look', 'hs-manacost-reader-profile-picker', 'hs-manacost-reader-image-fit', 'hs-manacost-reader-profile-editor', 'hs-manacost-reader-email', 'hs-manacost-reader' ) as $handle ) {
		wp_script_add_data( $handle, 'group', 0 );
	}
	foreach ( array( 'rocket_delay_js_exclusions', 'rocket_exclude_defer_js', 'rocket_excluded_inline_js_content', 'perfmatters_delay_js_exclusions', 'perfmatters_defer_js_exclusions', 'perfmatters_minify_js_exclusions' ) as $hook ) {
		add_filter( $hook, 'hs_manacost_reader_early_exclusions' );
	}
}

/**
 * Keep only the early identity starter synchronous; other assets stay optimized.
 *
 * @param string[] $exclusions Existing optimizer exclusions.
 * @return string[]
 */
function hs_manacost_reader_early_exclusions( array $exclusions ): array {
	return array_values( array_unique( array_merge( $exclusions, array( 'hs-manacost-reader-early-bootstrap' ) ) ) );
}

/** Start the shared private request before styles, parser-blocking JS or body HTML. */
function hs_manacost_reader_early_bootstrap(): void {
	if ( ! hs_manacost_reader_account_surface() ) {
		return;
	}
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Immutable local plugin asset; an HTTP request or WP_Filesystem bootstrap would delay the critical starter.
	$script = file_get_contents( __DIR__ . '/bootstrap.js' );
	if ( false === $script ) {
		return;
	}
	// Static first-party code only: never embed session, profile or CSRF data in HTML.
	wp_print_inline_script_tag(
		"/* hs-manacost-reader-early-bootstrap */\n" . $script . "\nvoid window.hsManacostReaderBootstrap().catch(() => {});",
		array( 'id' => 'hs-manacost-reader-early-bootstrap' )
	);
}
