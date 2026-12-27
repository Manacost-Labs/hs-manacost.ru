<?php
/**
 * Compatibility for template_redirect callbacks loaded before the SEO handoff.
 *
 * @package IndexPilot
 */

declare( strict_types=1 );

namespace IndexPilot\Compat;

/** Keep while a serving or rollback revision still creates this adapter. */
final class DeckArchetypes {
	public function register(): void {
		// The decks plugin already supplies its own metadata.
	}
}
