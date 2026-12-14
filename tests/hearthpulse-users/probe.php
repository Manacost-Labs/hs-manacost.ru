<?php
/**
 * Integration-only probe (copied into the disposable stack, never deployed): the screen reads the
 * fixture database written by tests/hearthpulse-users/fixture-db.php. The local environment accepts the filter;
 * staging and production ignore or never receive it.
 *
 * @package HSManacost
 */

add_filter(
	'hs_hearthpulse_users_db_path',
	static fn(): string => ABSPATH . '.integration/hearthpulse-users.sqlite'
);
