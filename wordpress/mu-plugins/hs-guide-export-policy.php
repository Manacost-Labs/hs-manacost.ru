<?php
/**
 * Plugin Name: HS Guide Export Policy
 * Description: Disables article PDF and TXT exports without changing article content.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Keeps the retired guide-export surface disabled at every public entry point. */
final class HS_Guide_Export_Policy {
	private const PDF_QUERY_VAR = 'manacost_guide_pdf';
	private const TXT_QUERY_VAR = 'manacost_guide_txt';

	/** Intercept historical links before WordPress handles canonical redirects. */
	public static function boot(): void {
		add_action( 'template_redirect', array( __CLASS__, 'block_legacy_requests' ), -1 );
	}

	/** Returns a terminal response instead of an article download for historical URLs. */
	public static function block_legacy_requests(): void {
		if ( ! is_singular( 'post' ) || ! self::has_export_request() ) {
			return;
		}

		status_header( 410 );
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow', true );
		wp_die(
			esc_html__( 'Скачивание статей отключено.', 'manacost' ),
			esc_html__( 'Загрузка недоступна', 'manacost' ),
			array( 'response' => 410 )
		);
	}

	/** Checks only the two historical export query variables. */
	private static function has_export_request(): bool {
		foreach ( array( self::PDF_QUERY_VAR, self::TXT_QUERY_VAR ) as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- A read-only legacy URL is being recognized before returning a terminal response.
			if ( isset( $_GET[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Both scalar and array query shapes must be blocked to prevent legacy handler bypass.
				$value = wp_unslash( $_GET[ $key ] );
				if ( is_array( $value ) ) {
					if ( ! empty( $value ) ) {
						return true;
					}
				} elseif ( is_scalar( $value ) && '' !== (string) $value ) {
					return true;
				}
			}
		}

		return false;
	}
}

HS_Guide_Export_Policy::boot();
