<?php
/**
 * Gallery of every shortcode on the site. Rendered by Shortcodes_Ultimate_Admin_Gallery.
 *
 * @package Manacost_Shortcodes
 *
 * @var array{entries:list<array<string,mixed>>,groups:array<string,array{title:string,desc:string}>,nonce:string,settings_url:string} $data
 */

defined( 'ABSPATH' ) || exit;

$mcs_entries  = $data['entries'];
$mcs_groups   = $data['groups'];
$mcs_by_group = array();
foreach ( $mcs_entries as $mcs_entry ) {
	$mcs_by_group[ $mcs_entry['group'] ][] = $mcs_entry;
}
$mcs_total        = count( $mcs_entries );
$mcs_active_total = count( array_filter( $mcs_entries, static fn( array $entry ): bool => empty( $entry['deprecated'] ) ) );
$mcs_live         = count( array_filter( $mcs_entries, static fn( array $entry ): bool => MCS_Gallery_Catalog::MODE_LIVE === $entry['mode'] ) );
$mcs_plural       = static function ( int $number, string $one, string $few, string $many ): string {
	$tens = $number % 100;
	$ones = $number % 10;
	if ( $tens > 10 && $tens < 20 ) {
		return $many;
	}
	return 1 === $ones ? $one : ( $ones >= 2 && $ones <= 4 ? $few : $many );
};
$mcs_visible      = 4;
?>
<div class="wrap mcs-gallery" id="mcs-gallery">
	<h1>Шорткоды сайта</h1>
	<p class="mcs-gallery__lead">
		<?php
		printf(
			'На сайте работает %1$s %2$s. Для %3$s показан живой предпросмотр с настоящими стилями и скриптами сайта: спойлеры раскрываются, вкладки переключаются, анимация играет. Остальные описаны без запуска — у каждого указана причина.',
			esc_html( number_format_i18n( $mcs_total ) ),
			esc_html( $mcs_plural( $mcs_total, 'шорткод', 'шорткода', 'шорткодов' ) ),
			esc_html( number_format_i18n( $mcs_live ) )
		);
		?>
	</p>
	<p class="mcs-gallery__lead">
		Чтобы вставить шорткод в статью, скопируйте пример или нажмите «Вставить шорткод» над редактором.
		<?php if ( '' !== $data['settings_url'] ) : ?>
			Настройки плагина — <a href="<?php echo esc_url( $data['settings_url'] ); ?>">Шорткоды → Настройки</a>.
		<?php endif; ?>
	</p>

	<form class="mcs-toolbar" id="mcs-toolbar" role="search" aria-label="Поиск шорткодов">
		<div class="mcs-toolbar__field mcs-toolbar__field--search">
			<label for="mcs-search">Поиск</label>
			<input type="search" id="mcs-search" name="s" autocomplete="off" placeholder="Название, тег или описание" aria-describedby="mcs-count">
		</div>
		<div class="mcs-toolbar__field">
			<label for="mcs-group">Группа</label>
			<select id="mcs-group" name="group">
				<option value="">Все группы (<?php echo esc_html( number_format_i18n( $mcs_total ) ); ?>)</option>
				<?php foreach ( $mcs_groups as $mcs_key => $mcs_group ) : ?>
					<?php if ( ! empty( $mcs_by_group[ $mcs_key ] ) ) : ?>
						<option value="<?php echo esc_attr( $mcs_key ); ?>"><?php echo esc_html( $mcs_group['title'] . ' (' . number_format_i18n( count( $mcs_by_group[ $mcs_key ] ) ) . ')' ); ?></option>
					<?php endif; ?>
				<?php endforeach; ?>
			</select>
		</div>
		<div class="mcs-toolbar__field">
			<label for="mcs-show">Показать</label>
			<select id="mcs-show" name="show">
				<option value="">Актуальные шорткоды</option>
				<option value="live">С предпросмотром</option>
				<option value="animated">С анимацией</option>
				<option value="static">Без предпросмотра</option>
				<option value="deprecated">Устаревшие</option>
				<option value="all">Все, включая устаревшие</option>
			</select>
		</div>
		<button type="button" class="button" id="mcs-reset">Сбросить</button>
		<p class="mcs-toolbar__count" id="mcs-count" aria-live="polite"><?php echo esc_html( sprintf( 'Показано: %1$s из %1$s', number_format_i18n( $mcs_active_total ) ) ); ?></p>
	</form>

	<p class="mcs-gallery__empty" id="mcs-empty" hidden>Ничего не найдено. Измените запрос или нажмите «Сбросить».</p>
	<p class="screen-reader-text" id="mcs-status" aria-live="polite"></p>

	<?php foreach ( $mcs_groups as $mcs_key => $mcs_group ) : ?>
		<?php
		if ( empty( $mcs_by_group[ $mcs_key ] ) ) {
			continue;
		}
		$mcs_count = count( $mcs_by_group[ $mcs_key ] );
		?>
		<section class="mcs-group" id="mcs-group-<?php echo esc_attr( $mcs_key ); ?>" data-group="<?php echo esc_attr( $mcs_key ); ?>" aria-labelledby="mcs-group-<?php echo esc_attr( $mcs_key ); ?>-title">
			<header class="mcs-group__head">
				<h2 class="mcs-group__title" id="mcs-group-<?php echo esc_attr( $mcs_key ); ?>-title">
					<?php echo esc_html( $mcs_group['title'] ); ?>
					<span class="mcs-group__count"><?php echo esc_html( number_format_i18n( $mcs_count ) . ' ' . $mcs_plural( $mcs_count, 'шорткод', 'шорткода', 'шорткодов' ) ); ?></span>
				</h2>
				<?php if ( '' !== $mcs_group['desc'] ) : ?>
					<p class="mcs-group__desc"><?php echo esc_html( $mcs_group['desc'] ); ?></p>
				<?php endif; ?>
			</header>

			<?php foreach ( $mcs_by_group[ $mcs_key ] as $mcs_index => $mcs_entry ) : ?>
				<?php
				$mcs_id      = 'mcs-sc-' . sanitize_html_class( $mcs_key . '-' . $mcs_index );
				$mcs_tag     = '[' . $mcs_entry['tag'] . ']';
				$mcs_title   = '' !== $mcs_entry['name'] ? $mcs_entry['name'] : $mcs_tag;
				$mcs_is_live = MCS_Gallery_Catalog::MODE_LIVE === $mcs_entry['mode'];
				$mcs_search  = mb_strtolower( implode( ' ', array( $mcs_entry['tag'], $mcs_entry['name'], $mcs_entry['desc'], $mcs_entry['source'], $mcs_entry['kind'] ) ) );
				$mcs_meta    = array_filter( array( $mcs_entry['source'], $mcs_entry['kind'], $mcs_entry['animated'] ? 'анимация' : '', $mcs_entry['deprecated'] ? 'устаревший' : '' ) );
				$mcs_atts    = $mcs_entry['atts'];
				?>
				<article class="mcs-card<?php echo $mcs_is_live ? '' : ' is-static'; ?>" id="<?php echo esc_attr( $mcs_id ); ?>"
					data-tag="<?php echo esc_attr( $mcs_entry['tag'] ); ?>"
					data-mode="<?php echo esc_attr( $mcs_entry['mode'] ); ?>"
					data-animated="<?php echo $mcs_entry['animated'] ? '1' : '0'; ?>"
					data-deprecated="<?php echo $mcs_entry['deprecated'] ? '1' : '0'; ?>"
					data-search="<?php echo esc_attr( $mcs_search ); ?>"
					aria-labelledby="<?php echo esc_attr( $mcs_id ); ?>-title"<?php echo $mcs_entry['deprecated'] ? ' hidden' : ''; ?>>
					<div class="mcs-card__info">
						<h3 class="mcs-card__title" id="<?php echo esc_attr( $mcs_id ); ?>-title"><?php echo esc_html( $mcs_title ); ?></h3>
						<p class="mcs-card__meta">
							<?php if ( $mcs_title !== $mcs_tag ) : ?>
								<code><?php echo esc_html( $mcs_tag ); ?></code>
							<?php endif; ?>
							<?php echo esc_html( implode( ' · ', $mcs_meta ) ); ?>
						</p>
						<p class="mcs-card__desc"><?php echo esc_html( $mcs_entry['desc'] ); ?></p>

						<?php if ( $mcs_atts ) : ?>
							<dl class="mcs-card__atts">
								<?php foreach ( array_slice( $mcs_atts, 0, $mcs_visible ) as $mcs_att ) : ?>
									<dt><code><?php echo esc_html( $mcs_att['name'] ); ?></code></dt>
									<dd><?php echo esc_html( $mcs_att['desc'] ); ?><?php echo '' !== $mcs_att['default'] ? '<span class="mcs-card__default"> — по умолчанию ' . esc_html( $mcs_att['default'] ) . '</span>' : ''; ?></dd>
								<?php endforeach; ?>
							</dl>
							<?php if ( count( $mcs_atts ) > $mcs_visible ) : ?>
								<details class="mcs-card__more">
									<?php $mcs_more = count( $mcs_atts ) - $mcs_visible; ?>
									<summary><?php echo esc_html( sprintf( 'Ещё %s %s', number_format_i18n( $mcs_more ), $mcs_plural( $mcs_more, 'атрибут', 'атрибута', 'атрибутов' ) ) ); ?></summary>
									<dl class="mcs-card__atts">
										<?php foreach ( array_slice( $mcs_atts, $mcs_visible ) as $mcs_att ) : ?>
											<dt><code><?php echo esc_html( $mcs_att['name'] ); ?></code></dt>
											<dd><?php echo esc_html( $mcs_att['desc'] ); ?><?php echo '' !== $mcs_att['default'] ? '<span class="mcs-card__default"> — по умолчанию ' . esc_html( $mcs_att['default'] ) . '</span>' : ''; ?></dd>
										<?php endforeach; ?>
									</dl>
								</details>
							<?php endif; ?>
						<?php endif; ?>

						<div class="mcs-card__example">
							<div class="mcs-card__example-head">
								<span class="mcs-card__example-label" id="<?php echo esc_attr( $mcs_id ); ?>-example-label">
									Пример<?php echo $mcs_entry['real'] ? '<span class="mcs-card__example-source"> из опубликованной статьи</span>' : ''; ?>
								</span>
								<button type="button" class="mcs-copy" data-copy="<?php echo esc_attr( $mcs_id ); ?>-code" aria-describedby="<?php echo esc_attr( $mcs_id ); ?>-title">Копировать</button>
							</div>
							<pre class="mcs-card__code" id="<?php echo esc_attr( $mcs_id ); ?>-code" tabindex="0" aria-labelledby="<?php echo esc_attr( $mcs_id ); ?>-example-label"><code><?php echo esc_html( $mcs_entry['example'] ); ?></code></pre>
						</div>
						<?php if ( '' !== $mcs_entry['note'] ) : ?>
							<p class="mcs-card__note"><?php echo esc_html( $mcs_entry['note'] ); ?></p>
						<?php endif; ?>
					</div>

					<div class="mcs-card__preview">
						<div class="mcs-card__preview-bar">
							<span class="mcs-card__preview-title"><?php echo $mcs_is_live ? 'Предпросмотр' : 'Без предпросмотра'; ?></span>
							<?php if ( $mcs_is_live ) : ?>
								<span class="mcs-card__preview-actions">
									<button type="button" class="button button-small mcs-replay" hidden>Повторить анимацию</button>
									<a class="mcs-card__open" href="<?php echo esc_url( MCS_Gallery_Preview::url( $mcs_entry['tag'], $data['nonce'] ) ); ?>" target="_blank" rel="noopener">Открыть отдельно<span class="screen-reader-text"> (в новой вкладке)</span></a>
								</span>
							<?php endif; ?>
						</div>
						<?php if ( $mcs_is_live ) : ?>
							<div class="mcs-frame" data-state="idle" data-src="<?php echo esc_url( MCS_Gallery_Preview::url( $mcs_entry['tag'], $data['nonce'] ) ); ?>">
								<p class="mcs-frame__status">Предпросмотр загрузится, когда карточка появится на экране.</p>
							</div>
						<?php else : ?>
							<p class="mcs-card__reason"><?php echo esc_html( $mcs_entry['reason'] ); ?></p>
						<?php endif; ?>
					</div>
				</article>
			<?php endforeach; ?>
		</section>
	<?php endforeach; ?>
</div>
