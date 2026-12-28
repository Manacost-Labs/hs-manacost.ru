<?php
/**
 * Asset policy for full-width tools without article widgets.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Opt in only on pages that render no downloads, polls or sidebar. */
final class HS_Full_Width_Assets {

	/** Leave handles registered so a dependency can still pull them in. */
	public static function dequeue_unused(): void {
		foreach ( array( 'dlm-frontend', 'khs-poll-style', 'manacost-smart-sidebar', 'hs-sidebar' ) as $style ) {
			wp_dequeue_style( $style );
		}
		foreach ( array( 'dlm-xhr', 'khs-poll-script', 'manacost-smart-sidebar', 'tdSmartSidebar' ) as $script ) {
			wp_dequeue_script( $script );
		}
	}
}
