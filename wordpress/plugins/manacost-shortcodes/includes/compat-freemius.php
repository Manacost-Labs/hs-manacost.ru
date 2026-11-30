<?php
/**
 * Freemius SDK is removed. The forked code still asks su_fs() whether premium code may run
 * (to hide Pro placeholders and upsell notices); all Pro features are bundled here, so the answer is yes.
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'su_fs' ) ) {

	final class MCS_Freemius_Stub {
		public function can_use_premium_code() {
			return true;
		}

		public function is_registered() {
			return false;
		}

		public function is_tracking_allowed() {
			return false;
		}

		public function is_not_paying() {
			return false;
		}

		public function __call( $name, $arguments ) {
			return false;
		}
	}

	function su_fs() {
		static $instance = null;
		if ( null === $instance ) {
			$instance = new MCS_Freemius_Stub();
		}
		return $instance;
	}
}
