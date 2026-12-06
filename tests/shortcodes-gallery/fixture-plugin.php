<?php
/**
 * Plugin Name: Shortcode gallery integration fixture
 * Description: The disposable stack has no core translations; production runs in Russian, and the
 * plugin ships its own ru_RU translations of the [su_*] names, so the locale is set here.
 *
 * @package Manacost
 */

add_filter(
	'locale',
	static function (): string {
		return 'ru_RU';
	}
);
