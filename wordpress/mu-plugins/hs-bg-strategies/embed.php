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
	$slug = $atts['id'];
	$data = \HS_BG_Strategies::catalog();
	$row  = $data['rows'][ $slug ] ?? null;
	if ( empty( $row['boards'][0]['members'] ) || empty( $row['sources'] ) ) {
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
			<span class="hs-bgs-heading">
				<?php rank_badge( $info['tier'] ); ?>
				<span><strong><?php echo esc_html( $row['title'] ); ?></strong><small><?php echo esc_html( PROVIDERS[ $source ] . ' · ' . DIFFICULTY[ $info['diff'] ] . ' сложность' ); ?></small></span>
			</span>
			<span class="hs-bgs-board">
				<?php foreach ( $row['boards'][0]['members'] as $member ) : ?>
					<?php $card = $data['cards'][ $member['k'] ]; ?>
					<span class="<?php echo str_contains( $member['cls'] ?? '', 'is-g' ) ? 'is-gold' : ''; ?>"><img alt="<?php echo esc_attr( $card['name'] ); ?>" title="<?php echo esc_attr( $member['desc'] ?? $card['name'] ); ?>" src="<?php echo esc_url( asset( $card['art'] ) ); ?>" loading="lazy"></span>
				<?php endforeach; ?>
			</span>
			<span class="hs-bgs-hint"><?php echo esc_html( $row['desc'] ); ?></span>
			<span class="hs-bgs-more">Как играть <?php icon( 'forward' ); ?></span>
		</a>
	</div>
	<?php
	return trim( (string) ob_get_clean() );
}
