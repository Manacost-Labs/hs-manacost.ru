<?php
/**
 * Integration only: the trailer's checks outlive its last day on the site.
 *
 * @package HSManacost
 */

add_filter(
	'hs_site_trailer_ends',
	static function (): int {
		return time() + DAY_IN_SECONDS;
	}
);
