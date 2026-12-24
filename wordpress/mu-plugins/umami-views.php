<?php
/**
 * Plugin Name: Manacost Umami Views
 * Description: Collects pageviews on hs-manacost.ru through the first-party Umami proxy.
 *
 * @package Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Load the production website's pageview tracker, without session recording.
 */
function manacost_render_umami_tracker(): void {
	if ( is_admin() || 'production' !== wp_get_environment_type() || 'hs-manacost.ru' !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
		return;
	}

	// All attributes are constants. Keep optimizers from replaying or delaying the tracker.
	// phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedScript -- Umami reads these attributes from document.currentScript.
	echo '<script defer data-no-optimize="1" src="https://hs-manacost.ru/mcv/script.js" data-website-id="abffad81-3558-4aa0-b264-3e605c7c1465" data-domains="hs-manacost.ru" data-auto-track="false" data-exclude-search="true" data-exclude-hash="true"></script>' . "\n";
	?>
	<script id="manacost-umami-pageview" data-no-optimize="1">
	document.addEventListener('DOMContentLoaded', function () {
		function manacostUmamiPageview() { window.umami?.track(); }
		if (document.prerendering) {
			document.addEventListener('prerenderingchange', manacostUmamiPageview, { once: true });
		} else {
			manacostUmamiPageview();
		}
	}, { once: true });
	// A page opened in place is a view too; the tracker itself keeps the address of the document.
	document.addEventListener('hs:pageview', function (event) {
		var url = new URL(event.detail.url), referrer = new URL(event.detail.referrer);
		window.umami?.track(function (view) {
			return Object.assign({}, view, { url: url.origin + url.pathname, referrer: referrer.pathname });
		});
	});
	</script>
	<?php
}

add_action( 'wp_head', 'manacost_render_umami_tracker', 21 );

/**
 * Keep the first pageview independent of user interaction or JS rewriting.
 *
 * @param string[] $excluded Existing optimizer exclusions.
 * @return string[]
 */
function manacost_exclude_umami_tracker( array $excluded ): array {
	$excluded[] = '/mcv/script';
	$excluded[] = 'manacost-umami-pageview';
	return $excluded;
}

/**
 * Inline-only rules match script content and must not contain URL slashes.
 *
 * @param string[] $excluded Existing inline exclusions.
 * @return string[]
 */
function manacost_exclude_umami_inline( array $excluded ): array {
	$excluded[] = 'manacostUmamiPageview';
	return $excluded;
}

add_filter( 'rocket_defer_inline_exclusions', 'manacost_exclude_umami_inline' );
add_filter( 'rocket_excluded_inline_js_content', 'manacost_exclude_umami_inline' );

foreach ( array(
	'rocket_delay_js_exclusions',
	'rocket_exclude_js',
	'rocket_exclude_defer_js',
	'perfmatters_delay_js_exclusions',
	'perfmatters_defer_js_exclusions',
	'perfmatters_minify_js_exclusions',
) as $manacost_umami_hook ) {
	add_filter( $manacost_umami_hook, 'manacost_exclude_umami_tracker' );
}
