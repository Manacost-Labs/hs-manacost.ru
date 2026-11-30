<?php
/**
 * Integration-only MU-plugin: shows the AI buttons without a real key and blocks every outbound request.
 *
 * @package Manacost
 */

putenv( 'HS_EDITOR_AI_API_KEY=integration-dummy-key' );
add_filter(
	'pre_http_request',
	static fn() => new WP_Error( 'integration_offline', 'Outbound HTTP is disabled in the editor toolbar fixture.' ),
	1
);
