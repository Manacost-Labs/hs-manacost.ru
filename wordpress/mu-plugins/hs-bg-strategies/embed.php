<?php
/**
 * A strategy inside an article, e.g. [hs_bg_strategy id="murloc-hand" source="hs"].
 *
 * @package HSManacost
 */

namespace Manacost\BGStrategies;

defined( 'ABSPATH' ) || exit;

add_shortcode( 'hs_bg_strategy', __NAMESPACE__ . '\\embed_strategy' );
add_action( 'wp_enqueue_scripts', __NAMESPACE__ . '\\embed_styles' );

/** Load only the small article component, without the catalog or its scripts. */
function embed_styles(): void {
	if ( ! is_singular() ) {
		return;
	}
	$post = get_post();
	if ( $post instanceof \WP_Post && str_contains( $post->post_content, '[hs_bg_strategy' ) && has_shortcode( $post->post_content, 'hs_bg_strategy' ) ) {
		wp_enqueue_style( 'hs-bg-strategy-embed', plugin_dir_url( __FILE__ ) . 'embed.css', array(), (string) filemtime( __DIR__ . '/embed.css' ) );
	}
}

/**
 * Use the same editorial board and provider as the linked strategy.
 *
 * @param mixed $atts Shortcode attributes.
 */
function embed_strategy( $atts ): string {
	if ( ! is_array( $atts ) || ! is_string( $atts['id'] ?? null ) || ! preg_match( '/^[a-z0-9-]+$/D', $atts['id'] ) ) {
		return '';
	}
	$slug  = $atts['id'];
	$data  = \HS_BG_Strategies::catalog();
	$row   = $data['rows'][ $slug ] ?? null;
	$cover = $data['cards'][ $row['portrait'] ?? '' ]['art'] ?? null;
	if ( ! is_string( $cover ) || empty( $row['sources'] ) ) {
		return '';
	}
	$source = $atts['source'] ?? array_key_first( $row['sources'] );
	if ( ! in_array( $source, array( 'hs', 'fs' ), true ) ) {
		return '';
	}
	// An article can outlive a provider's listing of this strategy.
	if ( ! isset( $row['sources'][ $source ] ) ) {
		$source = array_key_first( $row['sources'] );
	}

	require_once __DIR__ . '/components.php';
	$info = $row['sources'][ $source ];
	$link = \HS_BG_Strategies::PATH . $slug . '.html' . ( 'fs' === $source ? '?source=fs' : '' );
	ob_start();
	?>
	<div class="hs-bgs-embed">
		<a href="<?php echo esc_url( $link ); ?>">
			<span class="hs-bgs-bar">
				<span class="hs-bgs-level"><?php rank_badge( $info['tier'] ); ?><?php echo esc_html( LEVELS[ $info['tier'] ] ?? '' ); ?></span>
				<span class="hs-bgs-label" aria-hidden="true">Ключевые карты</span>
				<span class="hs-bgs-label" aria-hidden="true">Когда собирать</span>
			</span>
			<span class="hs-bgs-line">
				<span class="hs-bgs-identity">
					<span class="hs-bgs-cover"><img alt="" aria-hidden="true" loading="lazy" src="<?php echo esc_url( asset( $cover ) ); ?>"></span>
					<span class="hs-bgs-intro"><small><?php echo esc_html( $row['tribe'] ); ?></small><strong><?php echo esc_html( $row['title'] ); ?></strong><em class="<?php echo esc_attr( $info['diff'] ); ?>"><i></i><?php echo esc_html( ( DIFFICULTY[ $info['diff'] ] ?? '' ) . ' сложность · ' . PROVIDERS[ $source ] ); ?></em></span>
				</span>
				<span class="hs-bgs-cards">
					<?php
					foreach ( $info['ids'] as $card_id ) {
						embed_unit( $data, $card_id );
					}
					?>
				</span>
				<span class="hs-bgs-when"><?php echo esc_html( $row['desc'] ); ?></span>
				<span class="hs-bgs-go" aria-hidden="true"><?php icon( 'forward' ); ?></span>
			</span>
		</a>
	</div>
	<?php
	return trim( (string) ob_get_clean() );
}

/**
 * Key card as drawn in the listing, without its zoom button: the whole row is one link.
 *
 * @param array<string, mixed> $data    Snapshot catalog.
 * @param string               $card_id Snapshot card id.
 */
function embed_unit( array $data, string $card_id ): void {
	$card = $data['cards'][ $card_id ] ?? null;
	if ( ! is_array( $card ) || ! is_string( $card['art'] ?? null ) ) {
		return;
	}
	?>
	<span class="hs-bgs-unit">
		<span class="hs-bgs-piece">
			<span class="hs-bgs-oval"><img alt="<?php echo esc_attr( $card['name'] ); ?>" loading="lazy" src="<?php echo esc_url( asset( $card['art'] ) ); ?>"></span><span class="hs-bgs-rim"></span>
			<?php if ( isset( $data['tiers'][ $card['tier'] ] ) ) : ?>
				<img alt="" aria-hidden="true" class="hs-bgs-tier" src="<?php echo esc_url( asset( $data['tiers'][ $card['tier'] ] ) ); ?>">
			<?php endif; ?>
			<span class="hs-bgs-stat s0" aria-hidden="true"><?php echo esc_html( $card['atk'] ); ?></span><span class="hs-bgs-stat s1" aria-hidden="true"><?php echo esc_html( $card['hp'] ); ?></span>
		</span>
	</span>
	<?php
}
