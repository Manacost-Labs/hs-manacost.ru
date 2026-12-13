<?php
/**
 * One provider and tier. Search also covers the supplementary cards.
 *
 * @package HSManacost
 */

namespace Manacost\BGStrategies;

defined( 'ABSPATH' ) || exit;

/**
 * Render one populated tier.
 *
 * @param array<string, mixed> $group Strategies.
 * @param string               $source Provider key.
 * @param string               $tier Tier key.
 */
function tier_group( array $group, string $source, string $tier ): void {
	$data = \HS_BG_Strategies::catalog();
	$root = \HS_BG_Strategies::PATH;
	$name = LEVELS[ $tier ];
	$fire = 'fs' === $source;
	?>
	<section class="tierGroup" data-provider="<?php echo esc_attr( $source ); ?>" data-rank="<?php echo esc_attr( $tier ); ?>" <?php echo $fire ? 'hidden' : ''; ?>>
		<div class="gradeBar">
			<h2><?php rank_badge( $tier ); ?><?php echo esc_html( $name ); ?></h2><span>Ключевые карты</span>
			<?php if ( $fire ) : ?>
				<span class="metrics"><span>Ср. место</span><span>Партий</span></span>
			<?php else : ?>
				<span>Когда собирать</span>
			<?php endif; ?>
		</div>
		<?php
		foreach ( $group as $key => $entry ) :
			$info       = $entry['sources'][ $source ];
			$card_names = array_map( static fn( $card_id ) => $data['cards'][ $card_id ]['name'], array_merge( $info['ids'], $info['extra'] ) );
			?>
			<article class="item" data-key="<?php echo esc_attr( $key ); ?>" data-type="<?php echo esc_attr( $entry['game'] ); ?>" data-diff="<?php echo esc_attr( $info['diff'] ); ?>" data-search="<?php echo esc_attr( implode( '|', array_merge( array( $entry['title'], $entry['alias'], $entry['tribe'] ), $card_names ) ) ); ?>">
				<div class="line">
					<a class="intro" href="<?php echo esc_url( $root . $key . '.html' . ( $fire ? '?source=fs' : '' ) ); ?>">
						<span class="cover"><img alt="" loading="lazy" src="<?php echo esc_url( asset( $data['cards'][ $entry['portrait'] ]['art'] ) ); ?>"></span>
						<span><small><?php echo esc_html( $entry['tribe'] ); ?></small><b><?php echo esc_html( $entry['title'] ); ?></b><em class="<?php echo esc_attr( $info['diff'] ); ?>"><i></i><?php echo esc_html( DIFFICULTY[ $info['diff'] ] ); ?> сложность</em></span>
					</a>
					<div class="cards">
						<?php
						foreach ( $info['ids'] as $card_id ) {
							unit( $card_id );
						}
						?>
					</div>
					<?php if ( $fire ) : ?>
						<div class="metrics when" data-stats="<?php echo esc_attr( (string) wp_json_encode( $info['stats'] ) ); ?>"><strong><small>Ср. место </small><span></span></strong><span><small>Партий </small><span></span></span></div>
					<?php else : ?>
						<div class="when"><?php echo esc_html( $entry['desc'] ); ?></div>
					<?php endif; ?>
					<div class="actions"><?php favorite( $entry['title'] ); ?><span class="go"><?php icon( 'forward' ); ?></span></div>
				</div>
			</article>
		<?php endforeach; ?>
	</section>
	<?php
}
