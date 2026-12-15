<?php
/**
 * Listing with both providers rendered from the same immutable snapshot.
 *
 * @package HSManacost
 */

namespace Manacost\BGStrategies;

defined( 'ABSPATH' ) || exit;

/** Render listing controls and populated tiers. */
function listing(): void {
	$rows = \HS_BG_Strategies::catalog()['rows'];
	$root = \HS_BG_Strategies::PATH;
	?>
	<div id="browse">
		<?php controls( $rows ); ?>
		<div id="chips"></div>
		<div role="status" class="screen-reader-text" data-count></div>
		<div id="list">
			<?php
			foreach ( PROVIDERS as $source => $provider ) {
				$offset = 0;
				foreach ( tiers( $rows, $source ) as $tier => $group ) {
					tier_group( $group, $source, $tier, $offset );
					$offset += count( $group );
				}
			}
			?>
		</div>
		<div class="empty" hidden><span>Стратегии не найдены</span><button data-option="reset">Сбросить фильтры</button></div>
		<noscript><h2>Ещё в Firestone</h2><ul>
			<?php foreach ( $rows as $key => $entry ) : ?>
				<?php if ( ! isset( $entry['sources']['hs'] ) ) : ?>
					<li><a href="<?php echo esc_url( $root . $key . '.html' ); ?>"><?php echo esc_html( $entry['title'] ); ?></a></li>
				<?php endif; ?>
			<?php endforeach; ?>
		</ul></noscript>
		<div class="below"><a href="/category/polya-srazhenij/gajdy-po-strategijam-polej-srazhenij/">Гайды по стратегиям <?php icon( 'out' ); ?></a></div>
	</div>
	<?php
}

/**
 * Listing filters and search.
 *
 * @param array<string, mixed> $rows Strategies.
 */
function controls( array $rows ): void {
	$tribes = array();
	foreach ( $rows as $entry ) {
		$tribes[ $entry['game'] ] ??= $entry;
	}
	uasort( $tribes, static fn( $a, $b ) => strcmp( $a['tribe'], $b['tribe'] ) );
	$filters = array(
		'diff'   => array( 'Сложность', DIFFICULTY ),
		'period' => array(
			'Период',
			array(
				'patch' => 'Патч',
				3       => '3 дня',
				7       => '7 дней',
			),
		),
		'mmr'    => array(
			'Рейтинг игроков',
			array(
				100 => 'Все',
				50  => 'Топ 50%',
				25  => 'Топ 25%',
				10  => 'Топ 10%',
				1   => 'Топ 1%',
			),
		),
	);
	?>
		<div class="topline">
			<?php switcher( PROVIDERS ); ?>
			<div aria-label="Тир стратегии" id="tiers" role="group">
				<?php foreach ( array( 'all' => 'Все тиры' ) + LEVELS as $tier => $name ) : ?>
					<button data-option="tier-<?php echo esc_attr( $tier ); ?>" title="<?php echo esc_attr( 'all' === $tier ? $name : $tier . ' — ' . $name ); ?>" aria-pressed="<?php echo 'all' === $tier ? 'true' : 'false'; ?>">
						<?php if ( 'all' === $tier ) : ?>
							<b>Все</b>
						<?php else : ?>
							<?php rank_badge( $tier ); ?>
						<?php endif; ?>
						<small></small>
					</button>
				<?php endforeach; ?>
			</div>
			<div class="controls">
				<label class="find"><span data-ic="search"><?php icon( 'search' ); ?></span><input aria-label="Поиск по названию стратегии или карты" id="query" placeholder="Карта или стратегия" type="search" autocomplete="off"></label>
				<button aria-controls="types" aria-expanded="false" id="tribeBtn">Типы <span data-ic="down"><?php icon( 'down' ); ?></span></button>
				<button aria-controls="options" aria-expanded="false" id="more"><?php icon( 'filter' ); ?>Фильтры</button>
				<button aria-label="Только избранные" aria-pressed="false" id="stars" title="Только избранные"><?php icon( 'star' ); ?></button>
				<div hidden id="types">
					<?php foreach ( $tribes as $game => $entry ) : ?>
						<button aria-pressed="false" data-option="type-<?php echo esc_attr( $game ); ?>"><span class="crop"><img alt="" loading="lazy" src="<?php echo esc_url( asset( $entry['cover'] ) ); ?>"></span><span><?php echo esc_html( $entry['tribe'] ); ?></span></button>
					<?php endforeach; ?>
					<div class="foot"><button data-option="types-clear">Все типы</button><button data-done>Готово</button></div>
				</div>
				<div hidden id="options">
					<?php foreach ( $filters as $key => list( $legend, $options ) ) : ?>
						<fieldset <?php echo 'diff' === $key ? '' : 'data-provider="fs" hidden'; ?>>
							<legend><?php echo esc_html( $legend ); ?></legend><div>
							<?php foreach ( $options as $value => $label ) : ?>
								<button data-option="<?php echo esc_attr( $key . '-' . $value ); ?>" aria-pressed="false"><?php echo esc_html( $label ); ?></button>
							<?php endforeach; ?>
							</div>
						</fieldset>
					<?php endforeach; ?>
					<div class="foot"><button data-option="clear-filters">Сбросить</button><button data-done>Готово</button></div>
				</div>
			</div>
		</div>
	<?php
}
