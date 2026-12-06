<?php
/**
 * The part of IndexPilot's API the tag robots rule reads: layered settings through the plugin instance.
 * Values come from $GLOBALS so a test can close tags or paged archives.
 */

namespace IndexPilot;

final class FakeSettings {
	public function taxonomy( string $taxonomy ): array { return 'post_tag' === $taxonomy ? array( 'noindex' => $GLOBALS['ip_tag_noindex'] ?? false ) : array(); }
	public function general( string $key ) { return 'index_paged_archives' === $key ? ( $GLOBALS['ip_index_paged'] ?? true ) : null; }
}

final class Plugin {
	public static function instance(): self { return new self(); }
	public function settings(): FakeSettings { return new FakeSettings(); }
}
