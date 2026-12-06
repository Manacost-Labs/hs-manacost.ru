<?php
/**
 * Plugin Name: Shortcode gallery integration fixture
 * Description: The disposable stack has no core translations; production runs in Russian, and the
 * plugin ships its own ru_RU translations of the [su_*] names, so the locale is set here. It also
 * registers a shortcode nobody has reviewed, and reports every database write a preview request
 * makes, so the suite can prove previews only read.
 *
 * @package Manacost
 */

add_filter(
	'locale',
	static function (): string {
		return 'ru_RU';
	}
);

// Running this shortcode leaves a trace the suite looks for after every preview has rendered.
add_shortcode(
	'mcs_unreviewed_probe',
	static function (): string {
		update_option( 'mcs_unreviewed_probe_ran', time(), false );
		return 'mcs-unreviewed-probe-output';
	}
);

// Inside a preview request every write statement on any table is reported to the server log
// (the container's stderr), transients aside: they are caches. One «seen» line per preview proves
// the channel works, so an empty write list cannot come from a broken log.
if ( isset( $_GET['mcs_sc_preview'] ) && ! is_admin() ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Test fixture; only detects the route.
	$mcs_preview_tag = sanitize_key( wp_unslash( $_GET['mcs_sc_preview'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	add_filter(
		'query',
		static function ( string $query ) use ( $mcs_preview_tag ): string {
			if ( 1 === preg_match( '/^\s*(?:INSERT|UPDATE|DELETE|REPLACE|CREATE|ALTER|DROP|TRUNCATE)\b/i', $query )
				&& 1 !== preg_match( '/_(?:site_)?transient_/', $query ) ) {
				error_log( 'MCS-PREVIEW-WRITE ' . $mcs_preview_tag . ' ' . substr( preg_replace( '/\s+/', ' ', $query ), 0, 300 ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Test report.
			}
			return $query;
		}
	);
	add_action(
		'shutdown',
		static function () use ( $mcs_preview_tag ): void {
			error_log( 'MCS-PREVIEW-SEEN ' . $mcs_preview_tag ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Test report.
		},
		PHP_INT_MAX
	);
}
