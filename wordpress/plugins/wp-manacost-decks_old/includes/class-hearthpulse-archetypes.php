<?php
/**
 * Compatibility for requests still using the previous plugin bootstrap.
 *
 * @package Unified_HS_Plugins
 */

defined( 'ABSPATH' ) || exit;

/** Keep while a serving or rollback revision requires this file. */
class Unified_HS_Hearthpulse_Archetypes {
	public const UPDATED_ACTION = 'unified_hs_hearthpulse_archetypes_updated';

	public static function init() {
		// Do not schedule the retired remote sync, even from a cached bootstrap.
	}
}
