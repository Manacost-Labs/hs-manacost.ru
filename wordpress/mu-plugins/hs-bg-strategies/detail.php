<?php
/**
 * Strategy page. Boards and guide are common to both providers.
 *
 * @package HSManacost
 */

namespace Manacost\BGStrategies;

defined( 'ABSPATH' ) || exit;

/** Render a known strategy. */
function detail(): void {
	$data   = \HS_BG_Strategies::catalog();
	$rows   = $data['rows'];
	$slug   = \HS_BG_Strategies::slug();
	$row    = $rows[ $slug ];
	$root   = \HS_BG_Strategies::PATH;
	$boards = $row['boards'];
	$story  = $row['story'] ?? null;
	$steps  = array(
		'desc' => 'Когда собирать',
		'plan' => 'План на ход',
		'tech' => 'Как усилить стол',
	);
	?>
	<div id="view" data-key="<?php echo esc_attr( $slug ); ?>">
		<nav class="pageTabs" aria-label="Разделы стратегии">
			<?php switcher( $row['sources'] ); ?>
			<div class="sections">
				<a href="#overview" class="current">Столы</a>
				<a href="#cardset">Карты</a><a href="#extra" class="extraLink">Доп. карты</a><a href="#guide">Как играть</a>
				<?php if ( $story ) : ?>
					<a href="#story" class="readTab">Статья</a>
				<?php endif; ?>
			</div>
			<?php favorite( $row['title'] ); ?>
		</nav>
		<?php gallery( $boards ); ?>
		<div id="cardset">
			<?php
			foreach ( array(
				'ids'   => 'Ключевые карты',
				'extra' => 'Дополнительные карты',
			) as $kind => $heading ) :
				?>
				<section class="cardSection" id="<?php echo 'extra' === $kind ? 'extra' : 'primary'; ?>">
					<?php foreach ( $row['sources'] as $source => $info ) : ?>
						<div data-provider="<?php echo esc_attr( $source ); ?>" <?php hidden_source( $source, $row ); ?>>
							<h2><?php echo esc_html( $heading ); ?> <small><?php echo count( $info[ $kind ] ); ?></small></h2>
							<div class="cardGroup">
								<?php
								foreach ( $info[ $kind ] as $card_id ) :
									$card = $data['cards'][ $card_id ];
									?>
									<button class="cardBtn unit" data-full="<?php echo esc_url( asset( $card['full'] ) ); ?>" aria-label="<?php echo esc_attr( $card['name'] ); ?>">
										<span class="miniIcon"><span class="crop"><img loading="lazy" alt="" src="<?php echo esc_url( asset( $card['art'] ) ); ?>"></span><img class="miniTier" alt="" loading="lazy" src="<?php echo esc_url( asset( $data['tiers'][ $card['tier'] ] ) ); ?>"></span>
										<span><b><?php echo esc_html( $card['name'] ); ?></b><small><?php echo esc_html( $card['text'] ); ?></small></span>
									</button>
								<?php endforeach; ?>
							</div>
						</div>
					<?php endforeach; ?>
				</section>
			<?php endforeach; ?>
		</div>
		<section id="guide">
			<h2>Как играть</h2>
			<div class="steps">
				<?php foreach ( $steps as $key => $heading ) : ?>
					<div class="step"><span><?php echo (int) array_search( $key, array_keys( $steps ), true ) + 1; ?></span><div><h3><?php echo esc_html( $heading ); ?></h3><p><?php echo esc_html( $row[ $key ] ); ?></p></div></div>
				<?php endforeach; ?>
			</div>
			<div class="advice"><aside><b>На что обратить внимание</b><p><?php echo esc_html( $row['tip'] ); ?></p></aside></div>
			<div class="guideLinks">
				<?php foreach ( $row['sources'] as $source => $info ) : ?>
					<a class="read" data-provider="<?php echo esc_attr( $source ); ?>" <?php hidden_source( $source, $row ); ?> target="_blank" rel="noopener" href="<?php echo esc_url( $info['link'] ); ?>">Источник · <?php echo esc_html( PROVIDERS[ $source ] ); ?> <?php icon( 'out' ); ?></a>
				<?php endforeach; ?>
				<a href="/battleground/games/">Другие партии <?php icon( 'out' ); ?></a>
			</div>
		</section>
		<?php if ( $story ) : ?>
			<article class="story" id="story" aria-labelledby="storytitle">
				<img src="<?php echo esc_url( asset( $story['image'] ) ); ?>" alt="" loading="lazy">
				<div><div class="by"><?php echo esc_html( $story['by'] ); ?></div>
					<h2 id="storytitle"><?php echo esc_html( $story['title'] ); ?></h2>
					<p><?php echo esc_html( $story['summary'] ); ?></p>
					<a href="<?php echo esc_url( $story['path'] ); ?>">Читать статью <?php icon( 'out' ); ?></a>
				</div>
			</article>
		<?php endif; ?>
		<?php
		foreach ( $row['sources'] as $source => $info ) :
			$keys  = array_keys( array_merge( ...array_values( tiers( $rows, $source ) ) ) );
			$index = (int) array_search( $slug, $keys, true );
			?>
			<nav class="neighbors" aria-label="Соседние стратегии" data-provider="<?php echo esc_attr( $source ); ?>" <?php hidden_source( $source, $row ); ?>>
				<?php
				foreach ( array( -1, 1 ) as $offset ) :
					$key = $keys[ ( $index + $offset + count( $keys ) ) % count( $keys ) ];
					?>
					<a href="<?php echo esc_url( $root . $key . '.html' . ( 'fs' === $source ? '?source=fs' : '' ) ); ?>">
						<?php
						if ( -1 === $offset ) {
							icon( 'left' );
						}
						echo esc_html( $rows[ $key ]['title'] );
						if ( 1 === $offset ) {
							icon( 'next' );
						}
						?>
					</a>
				<?php endforeach; ?>
			</nav>
		<?php endforeach; ?>
	</div>
	<?php
}

/**
 * Shared board carousel.
 *
 * @param list<array<string, mixed>> $boards Sample boards.
 */
function gallery( array $boards ): void {
	?>
		<section id="overview">
			<div class="boardTitle">
				<h2>Примеры столов <small><?php echo count( $boards ); ?></small></h2>
				<?php if ( count( $boards ) > 1 ) : ?>
					<div class="pager">
						<button id="showall" aria-pressed="false"><?php icon( 'stack' ); ?><span>Все столы</span></button>
						<button id="prior" aria-label="Предыдущий стол"><?php icon( 'left' ); ?></button>
						<span id="pos" aria-live="polite"></span>
						<button id="after" aria-label="Следующий стол"><?php icon( 'next' ); ?></button>
					</div>
				<?php endif; ?>
			</div>
			<?php if ( count( $boards ) > 1 ) : ?>
				<div class="boardChoices">
					<?php foreach ( $boards as $index => $board ) : ?>
						<button aria-pressed="<?php echo 0 === $index ? 'true' : 'false'; ?>" data-pick="<?php echo (int) $index; ?>">
							<span class="crop"><img alt="" src="<?php echo esc_url( asset( $board['pic'] ) ); ?>"></span><span><?php echo esc_html( $board['hero'] ); ?></span>
						</button>
					<?php endforeach; ?>
				</div>
			<?php endif; ?>
			<div id="gallery">
				<?php foreach ( $boards as $board ) : ?>
					<div class="board" data-code="<?php echo esc_attr( $board['code'] ); ?>">
						<div class="boardrow">
							<?php
							foreach ( $board['members'] as $member ) {
								unit( $member['k'], $member );
							}
							?>
						</div>
						<div class="boardFoot">
							<div class="who"><strong><?php echo esc_html( $board['hero'] ); ?></strong><span>Рейтинг <?php echo esc_html( $board['rating'] . ' · ' . $board['label'] ); ?></span></div>
							<div class="bActions">
								<button class="download" aria-label="Скачать стол в PNG с прозрачным фоном"><?php icon( 'download' ); ?>PNG</button>
								<?php if ( $board['url'] ) : ?>
									<a class="match" href="<?php echo esc_url( $board['url'] ); ?>" target="_blank" rel="noopener"><?php echo isset( $board['origin'] ) ? 'Firestone' : 'Ход партии'; ?> <?php icon( 'out' ); ?></a>
								<?php endif; ?>
							</div>
						</div>
					</div>
				<?php endforeach; ?>
			</div>
		</section>
	<?php
}
