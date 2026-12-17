<?php
/**
 * Shared components for the listing and the strategy pages.
 *
 * @package HSManacost
 */

namespace Manacost\BGStrategies;

defined( 'ABSPATH' ) || exit;

const PROVIDERS  = array(
	'hs' => 'HSReplay',
	'fs' => 'Firestone',
);
const DIFFICULTY = array(
	'Easy'   => 'Низкая',
	'Medium' => 'Средняя',
	'Hard'   => 'Высокая',
);
const LEVELS     = array(
	'S' => 'Сильнейшие',
	'A' => 'Сильные',
	'B' => 'Ситуативные',
	'C' => 'Узкая специализация',
);

/**
 * Stable order for both the listing and previous/next navigation.
 *
 * @param array<string, mixed> $rows Snapshot strategies.
 * @param string               $source Provider key.
 * @return array<string, array<string, mixed>>
 */
function tiers( array $rows, string $source ): array {
	$groups = array_fill_keys( array_keys( LEVELS ), array() );
	foreach ( $rows as $slug => $entry ) {
		$tier = $entry['sources'][ $source ]['tier'] ?? '';
		if ( isset( $groups[ $tier ] ) ) {
			$groups[ $tier ][ $slug ] = $entry;
		}
	}
	return array_filter( $groups );
}

/**
 * Snapshot media on the current site.
 *
 * @param string $path Relative asset path.
 */
function asset( string $path ): string {
	if ( str_starts_with( $path, 'hs-bg-strategies/' ) ) {
		return wp_get_upload_dir()['baseurl'] . '/' . $path;
	}
	return plugin_dir_url( __FILE__ ) . $path;
}

/**
 * Icons from the supplied layout.
 *
 * @param string $key Icon name.
 */
function icon( string $key ): void {
	$paths = array(
		'down'     => 'M5 9l7 7 7-7',
		'star'     => 'M12 2.5l3 6.2 7 1-5 4.8 1.2 6.9L12 18l-6.2 3.4L7 14.5l-5-4.8 7-1z',
		'search'   => 'M20.5 20.5l-5-5M17.5 10.5a7 7 0 1 1-14 0 7 7 0 1 1 14 0',
		'filter'   => 'M3 7h3m5 0h10M3 17h10m5 0h3M11 7a2.5 2.5 0 1 1-5 0 2.5 2.5 0 0 1 5 0m7 10a2.5 2.5 0 1 1-5 0 2.5 2.5 0 1 1 5 0',
		'close'    => 'M5 5l14 14M5 19 19 5',
		'out'      => 'M5 19 19 5M6 5h13v13',
		'download' => 'M12 3v12m-5-5 5 5 5-5M4 16v4h16v-4',
		'stack'    => 'M3 5h18v5H3zM3 14h18v5H3z',
		'forward'  => 'M9 5l7 7-7 7',
		'left'     => 'M19 12H5m7-7-7 7 7 7',
		'next'     => 'M4 12h16M13 5l7 7-7 7',
	);
	?>
	<svg class="<?php echo esc_attr( $key ); ?>" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="<?php echo esc_attr( $paths[ $key ] ); ?>"/></svg>
	<?php
}

/**
 * Show the first supported source before scripts run.
 *
 * @param string               $source Provider key.
 * @param array<string, mixed> $row    Strategy.
 */
function hidden_source( string $source, array $row ): void {
	if ( array_key_first( $row['sources'] ) !== $source ) {
		echo 'hidden';
	}
}

/**
 * Data source controls.
 *
 * @param array<string, mixed> $sources Available providers.
 */
function switcher( array $sources ): void {
	$logos = \HS_BG_Strategies::catalog()['logos'];
	?>
	<div role="group" aria-label="Источник данных" class="switch">
		<?php foreach ( array_keys( $sources ) as $source ) : ?>
			<button data-src="<?php echo esc_attr( $source ); ?>" aria-pressed="<?php echo array_key_first( $sources ) === $source ? 'true' : 'false'; ?>" <?php disabled( count( $sources ), 1 ); ?>>
				<img alt="" width="20" height="20" src="<?php echo esc_url( asset( $logos[ $source ] ) ); ?>"><?php echo esc_html( PROVIDERS[ $source ] ); ?>
			</button>
		<?php endforeach; ?>
	</div>
	<?php
}

/**
 * Tier marker.
 *
 * @param string $tier Source tier.
 */
function rank_badge( string $tier ): void {
	?>
	<img class="rank" width="40" height="40" src="<?php echo esc_url( \HS_BG_Timewarp_Page::asset( 'tier-' . strtolower( $tier ) . '.webp' ) ); ?>" alt="<?php echo esc_attr( $tier ); ?>" decoding="async" data-no-lazy="1">
	<?php
}

/**
 * Keep the editor action outside the stretched strategy link.
 *
 * @param array<string, mixed> $row Strategy.
 */
function portrait( array $row ): void {
	$card = \HS_BG_Strategies::catalog()['cards'][ $row['portrait'] ];
	?>
	<span class="portrait">
		<span class="cover"><img alt="" loading="lazy" src="<?php echo esc_url( asset( $card['art'] ) ); ?>"></span>
		<button class="copyCode" type="button" title="Скопировать шорткод" aria-label="Скопировать шорткод — <?php echo esc_attr( $row['title'] ); ?>" hidden>
			<?php // Google Material Icons, content_copy, Apache 2.0. See ../hs-manacost-site-header/icons-LICENSE.txt. ?>
			<svg viewBox="0 0 24 24" aria-hidden="true" fill="currentColor"><path d="M16 1H4c-1.1 0-2 .9-2 2v14h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"/></svg>
		</button>
	</span>
	<?php
}

/**
 * Favorite control.
 *
 * @param string $title Strategy name.
 */
function favorite( string $title ): void {
	?>
	<button class="save" aria-pressed="false" aria-label="В избранное — <?php echo esc_attr( $title ); ?>"><?php icon( 'star' ); ?><span>В избранное</span></button>
	<?php
}

/**
 * Minion on a board or in the listing.
 *
 * @param string               $key    Snapshot card id.
 * @param array<string, mixed> $member Final board overrides.
 */
function unit( string $key, array $member = array() ): void {
	$data  = \HS_BG_Strategies::catalog();
	$card  = $data['cards'][ $key ];
	$stats = $member['stats'] ?? array( $card['atk'], $card['hp'] );
	$label = $member['desc'] ?? $card['name'] . ', уровень ' . $card['tier'];
	?>
	<button class="unit <?php echo esc_attr( $member['cls'] ?? '' ); ?>" aria-label="<?php echo esc_attr( $label ); ?>" data-text="<?php echo esc_attr( $card['text'] ); ?>" data-hq="<?php echo esc_url( class_exists( 'HS_Card_Renders' ) ? \HS_Card_Renders::url( $key ) : '' ); ?>" data-full="<?php echo $member ? '' : esc_url( asset( $card['full'] ) ); ?>">
		<span class="piece">
			<span class="oval"><img loading="lazy" class="face" alt="" src="<?php echo esc_url( asset( $card['art'] ) ); ?>"></span><span class="rim"></span>
			<?php if ( ! $member ) : ?>
				<img alt="" class="tier" src="<?php echo esc_url( asset( $data['tiers'][ $card['tier'] ] ) ); ?>">
			<?php endif; ?>
			<?php foreach ( $stats as $i => $value ) : ?>
				<span class="stat s<?php echo (int) $i; ?><?php echo strlen( (string) $value ) > 3 ? ' long' : ''; ?>"><?php echo esc_html( $value ); ?></span>
			<?php endforeach; ?>
		</span>
	</button>
	<?php
}
