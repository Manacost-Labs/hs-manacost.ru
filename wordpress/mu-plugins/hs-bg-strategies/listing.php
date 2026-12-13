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
				foreach ( tiers( $rows, $source ) as $tier => $group ) {
					tier_group( $group, $source, $tier );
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
		<div class="below"><button id="about">Откуда данные <?php icon( 'info' ); ?></button><a href="/category/polya-srazhenij/gajdy-po-strategijam-polej-srazhenij/">Гайды по стратегиям <?php icon( 'out' ); ?></a></div>
	</div>
	<?php patch_leaders(); ?>
	<section id="build-guide" aria-labelledby="build-guide-title">
		<h2 id="build-guide-title">Как выбрать сборку в Hearthstone Battlegrounds</h2>
		<p>Начните с карты, которую уже нашли в таверне. Введите её название в поиск над тир-листом и сравните варианты. Если для сильнейшей сборки не хватает сразу нескольких карт, посмотрите, какой стол можно усилить уже в этом ходу.</p>
		<h3>Когда менять стратегию</h3>
		<p>Для <a href="/battleground/strategies/murloc-hand.html">АПМ Мурлоков</a> важна скорость розыгрыша карт. Когда Горлок-садовница даёт заклинания, покупайте дешёвых существ по три, а в руке оставьте крупную цель для усилений. Если времени на покупки мало, проверьте, собрана ли у вас пара <a href="/battleground/strategies/murloc-spells.html">Трескунчика и Кровожабра</a>.</p>
		<p>У зверей выбор зависит от того, что срабатывает первым. Для <a href="/battleground/strategies/beast-goldrinn.html">зверей с Голдринном</a> нужен его предсмертный хрип до массовых призывов. Если вы уже усилили заклинания таверны, попробуйте <a href="/battleground/strategies/beast-blessing.html">благословения Голдринна</a> и дайте Огромному лютому волку атаковать.</p>
		<h3>Как читать тир-лист и статистику</h3>
		<p>В HSReplay сравните ключевые карты и условия перехода. В Firestone выберите период и рейтинг игроков. Чем ниже среднее место, тем лучше результат. Сравнивайте сборки за один период и смотрите на число партий. Фильтры меняют статистику, а тир остаётся общим.</p>
		<p>Перед партией посмотрите <a href="/battleground/heroes/">тир-лист героев</a>, а после игры сравните расстановку с <a href="/battleground/games/">финальными столами игроков</a>.</p>
	</section>
	<dialog id="method" aria-labelledby="method-title">
		<button aria-label="Закрыть"><?php icon( 'close' ); ?></button>
		<h2 id="method-title">Источники данных</h2>
		<p>Статистика обновляется автоматически. Дата в шапке относится к выбранному источнику и периоду. Каждый источник оценивает силу и сложность сборок по своей шкале.</p>
		<p><a href="https://hsreplay.net/battlegrounds/comps/">HSReplay ↗</a> даёт тиры и ключевые карты. Дополнительные карты для этих сборок подобраны отдельно.</p>
		<p><a href="https://www.firestoneapp.com/battlegrounds/comps">Firestone ↗</a> даёт составы и тиры. Фильтры периода и рейтинга меняют среднее место и число партий, сохраняя исходные тиры.</p>
		<p>На страницах стратегий собраны примеры из <a href="/battleground/games/">партий Manacost</a> и Firestone. Варианты столов общие для двух источников.</p>
	</dialog>
	<?php
}

/** Show comparable samples in the initial HTML, independent of the interactive filters. */
function patch_leaders(): void {
	$data    = \HS_BG_Strategies::catalog();
	$samples = array();
	foreach ( $data['rows'] as $slug => $row ) {
		if ( isset( $row['sources']['fs']['stats']['patch'][100] ) ) {
			$samples[ $slug ] = $row['sources']['fs']['stats']['patch'][100];
		}
	}
	uasort( $samples, static fn( $a, $b ) => $a[0] <=> $b[0] );
	$date = isset( $data['dates']['patch'] ) ? wp_date( 'd.m.Y', $data['dates']['patch'] ) : '13.12.2026';
	?>
	<section id="patch-leaders" aria-labelledby="patch-leaders-title">
		<h2 id="patch-leaders-title">Лучшие сборки по среднему месту</h2>
		<p>Firestone · <?php echo esc_html( false !== $date ? $date : 'дата неизвестна' ); ?> · за патч · одиночный режим · все рейтинги</p>
		<ol>
			<?php foreach ( array_slice( $samples, 0, 3, true ) as $slug => list( $place, $games ) ) : ?>
				<li>
					<a href="<?php echo esc_url( \HS_BG_Strategies::PATH . $slug . '.html' ); ?>"><?php echo esc_html( $data['rows'][ $slug ]['title'] ); ?></a>
					<span>Среднее место <b><?php echo esc_html( number_format( $place, 2, ',', '' ) ); ?></b> · партий <?php echo esc_html( number_format( $games, 0, ',', "\u{00a0}" ) ); ?></span>
				</li>
			<?php endforeach; ?>
		</ol>
		<p>Чем ближе среднее место к первому, тем выше сборка в этой тройке. При небольшом числе партий результат сильнее зависит от отдельных игр.</p>
	</section>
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
					<button data-option="tier-<?php echo esc_attr( $tier ); ?>" title="<?php echo esc_attr( $name ); ?>" aria-pressed="<?php echo 'all' === $tier ? 'true' : 'false'; ?>">
						<b><?php echo 'all' === $tier ? 'Все' : esc_html( $tier ); ?></b><small></small>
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
