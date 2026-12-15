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
 * @param int                  $offset Number of builds in preceding tiers.
 */
function tier_group( array $group, string $source, string $tier, int $offset ): void {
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
			$url        = $root . $key . '.html' . ( $fire ? '?source=fs' : '' );
			$info       = $entry['sources'][ $source ];
			$card_names = array_map( static fn( $card_id ) => $data['cards'][ $card_id ]['name'], array_merge( $info['ids'], $info['extra'] ) );
			?>
			<article class="item" data-key="<?php echo esc_attr( $key ); ?>" data-type="<?php echo esc_attr( $entry['game'] ); ?>" data-diff="<?php echo esc_attr( $info['diff'] ); ?>" data-search="<?php echo esc_attr( implode( '|', array_merge( array( $entry['title'], $entry['alias'], $entry['tribe'] ), $card_names ) ) ); ?>">
				<div class="line">
					<div class="identity">
						<?php portrait( $entry ); ?>
						<a class="intro" href="<?php echo esc_url( $url ); ?>">
							<span><small><?php echo esc_html( $entry['tribe'] ); ?></small><b><?php echo esc_html( $entry['title'] ); ?></b><em class="<?php echo esc_attr( $info['diff'] ); ?>"><i></i><?php echo esc_html( DIFFICULTY[ $info['diff'] ] ); ?> сложность</em></span>
						</a>
					</div>
					<div class="cards">
						<?php
						foreach ( $info['ids'] as $card_id ) {
							unit( $card_id );
						}
						?>
					</div>
					<?php if ( $fire ) : ?>
						<div class="metrics when" data-stats="<?php echo esc_attr( (string) wp_json_encode( $info['stats'] ?? array() ) ); ?>"><strong><small>Ср. место </small><span></span></strong><span><small>Партий </small><span></span></span></div>
					<?php else : ?>
						<div class="when"><?php echo esc_html( $entry['desc'] ); ?></div>
					<?php endif; ?>
					<div class="actions"><?php favorite( $entry['title'] ); ?><span class="go"><?php icon( 'forward' ); ?></span></div>
				</div>
				<?php if ( $offset < 3 ) : ?>
					<div class="build-notes">
						<span><strong>Топ-3 тир-листа</strong> · Ключевые карты — <?php echo esc_html( implode( ', ', array_slice( $card_names, 0, count( $info['ids'] ) ) ) ); ?></span>
						<?php if ( ! empty( $entry['boards'] ) ) : ?>
							<a href="<?php echo esc_url( $url . '#overview' ); ?>" aria-label="<?php echo esc_attr( 'Примеры столов — ' . $entry['title'] ); ?>">Примеры столов</a>
						<?php endif; ?>
					</div>
				<?php endif; ?>
			</article>
			<?php ++$offset; ?>
		<?php endforeach; ?>
	</section>
	<?php
}
