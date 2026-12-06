<?php
/**
 * Admin view renderer for «Пользователи → Статистика».
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Prints the KPI cards, per-author activity table and published articles list.
 *
 * @phpstan-type EditorStatsRow array{
 *     user_id: int,
 *     display_name: string,
 *     user_login: string,
 *     role_label: string,
 *     active_days: int,
 *     total_seconds: int,
 *     avg_per_active_day: int,
 *     avg_per_calendar_day: int,
 *     today_seconds: int,
 *     last_ping_ts: int,
 *     daily_breakdown: array<string, int>,
 *     published_count: int
 * }
 * @phpstan-type EditorArticlesResult array{
 *     posts: list<array{
 *         id: int,
 *         title: string,
 *         date: string,
 *         author_id: int,
 *         author_name: string,
 *         permalink: string,
 *         edit_link: string,
 *         word_count: int
 *     }>,
 *     total: int,
 *     max_pages: int
 * }
 */
final class HS_Editor_Activity_Stats_View {

	/**
	 * Period labels in Russian.
	 *
	 * @var array<int, string>
	 */
	private const PERIOD_LABELS = array(
		1  => 'Сегодня',
		7  => '7 дней',
		30 => '30 дней',
		90 => '90 дней',
	);

	/**
	 * Renders the statistics page markup.
	 *
	 * @param array<string, mixed> $ctx Render context.
	 * @phpstan-param array{
	 *     can_list_all: bool,
	 *     days: int,
	 *     selected_id: int,
	 *     paged: int,
	 *     users: list<WP_User>,
	 *     rows: list<EditorStatsRow>,
	 *     kpis: array{active_authors: int, total_seconds: int, avg_per_active_day: int, published_count: int},
	 *     articles: EditorArticlesResult,
	 *     form_action: string
	 * } $ctx
	 */
	public static function render( array $ctx ): void {
		$days         = $ctx['days'];
		$selected_id  = $ctx['selected_id'];
		$can_list_all = $ctx['can_list_all'];
		?>
		<div class="wrap hs-editor-stats">
			<div class="hs-editor-stats__header">
				<div>
					<h1>Статистика работы и публикаций</h1>
					<p class="hs-editor-stats__lead">Реальное активное время в админ-панели WordPress и список опубликованных статей за выбранный период.</p>
				</div>
			</div>

			<?php self::render_filters( $ctx['form_action'], $days, $selected_id, $can_list_all, $ctx['users'] ); ?>
			<?php self::render_kpis( $ctx['kpis'], $can_list_all, $selected_id ); ?>
			<?php self::render_users_table( $ctx['rows'], $days, $selected_id, $can_list_all ); ?>
			<?php self::render_articles_section( $ctx['articles'], $days, $selected_id, $ctx['paged'], $can_list_all ); ?>

			<aside class="hs-editor-stats__footnote" aria-label="Как считается активное время">
				<strong>Как считается активное время:</strong>
				таймер идёт только в админ-панели WordPress, когда вкладка открыта и находится в фокусе, а пользователь совершает реальные действия (ввод текста, клики, прокрутка, работа в редакторе TinyMCE). После 60 секунд бездействия или при переключении вкладки счётчик сразу ставится на паузу. Несколько открытых вкладок не суммируются — на сервере действует дедупликация по реальному времени и суточный лимит 16 часов.
			</aside>
		</div>
		<?php
	}

	/**
	 * Renders period pills and optional author selector.
	 *
	 * @param string              $form_action  Base admin URL (`users.php` or `profile.php`).
	 * @param int                 $days         Active period in days.
	 * @param int                 $selected_id  Selected user ID.
	 * @param bool                $can_list_all Whether viewer can filter across all authors.
	 * @param array<int, WP_User> $users        Selectable editorial users.
	 */
	private static function render_filters( string $form_action, int $days, int $selected_id, bool $can_list_all, array $users ): void {
		?>
		<div class="hs-editor-stats__toolbar">
			<nav class="hs-editor-stats__periods" aria-label="Выбор периода">
				<?php foreach ( self::PERIOD_LABELS as $period => $label ) : ?>
					<?php $is_current = $period === $days; ?>
					<a class="hs-editor-stats__period<?php echo $is_current ? ' is-active' : ''; ?>"
						href="<?php echo esc_url( HS_Editor_Activity_Stats_Admin::page_url( $period, $can_list_all ? $selected_id : 0 ) ); ?>"
						<?php echo $is_current ? 'aria-current="page"' : ''; ?>>
						<?php echo esc_html( $label ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<?php if ( $can_list_all ) : ?>
				<form method="get" action="<?php echo esc_url( $form_action ); ?>" class="hs-editor-stats__author-filter">
					<input type="hidden" name="page" value="<?php echo esc_attr( HS_Editor_Activity_Stats_Admin::PAGE_SLUG ); ?>" />
					<input type="hidden" name="days" value="<?php echo esc_attr( (string) $days ); ?>" />
					<label for="hs-stats-user-select">Автор:</label>
					<select id="hs-stats-user-select" name="user_id">
						<option value="0" <?php selected( $selected_id, 0 ); ?>>Все авторы</option>
						<?php foreach ( $users as $user ) : ?>
							<option value="<?php echo esc_attr( (string) $user->ID ); ?>" <?php selected( $selected_id, (int) $user->ID ); ?>>
								<?php echo esc_html( $user->display_name . ' (' . $user->user_login . ')' ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<button type="submit" class="button">Показать</button>
					<?php if ( $selected_id > 0 ) : ?>
						<a class="button-link" href="<?php echo esc_url( HS_Editor_Activity_Stats_Admin::page_url( $days, 0 ) ); ?>">Сбросить</a>
					<?php endif; ?>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	/**
	 * Renders the four summary KPI cards.
	 *
	 * @param array{active_authors: int, total_seconds: int, avg_per_active_day: int, published_count: int} $kpis         KPI values.
	 * @param bool                                                                                          $can_list_all Admin view flag.
	 * @param int                                                                                           $selected_id  Selected author ID.
	 */
	private static function render_kpis( array $kpis, bool $can_list_all, int $selected_id ): void {
		$first_label = ( $can_list_all && 0 === $selected_id ) ? 'Активных авторов' : 'Отслеживаемых авторов';
		?>
		<section class="hs-editor-stats__kpis" aria-label="Сводка за период">
			<div class="hs-editor-stats__kpi">
				<span class="hs-editor-stats__kpi-label"><?php echo esc_html( $first_label ); ?></span>
				<strong class="hs-editor-stats__kpi-value"><?php echo esc_html( (string) $kpis['active_authors'] ); ?></strong>
			</div>
			<div class="hs-editor-stats__kpi">
				<span class="hs-editor-stats__kpi-label">Всего активной работы</span>
				<strong class="hs-editor-stats__kpi-value"><?php echo esc_html( HS_Editor_Activity_Store::format_duration( $kpis['total_seconds'] ) ); ?></strong>
			</div>
			<div class="hs-editor-stats__kpi">
				<span class="hs-editor-stats__kpi-label">В среднем за активный день</span>
				<strong class="hs-editor-stats__kpi-value"><?php echo esc_html( HS_Editor_Activity_Store::format_duration( $kpis['avg_per_active_day'] ) ); ?></strong>
			</div>
			<div class="hs-editor-stats__kpi">
				<span class="hs-editor-stats__kpi-label">Опубликовано статей</span>
				<strong class="hs-editor-stats__kpi-value"><?php echo esc_html( (string) $kpis['published_count'] ); ?></strong>
			</div>
		</section>
		<?php
	}

	/**
	 * Renders the per-author work-time and published count table.
	 *
	 * @param array<int, array<string, mixed>> $rows         User rows.
	 * @param int                              $days         Period in days.
	 * @param int                              $selected_id  Selected user ID.
	 * @param bool                             $can_list_all Admin view flag.
	 * @phpstan-param list<EditorStatsRow> $rows
	 */
	private static function render_users_table( array $rows, int $days, int $selected_id, bool $can_list_all ): void {
		?>
		<section class="hs-editor-stats__section" aria-labelledby="hs-stats-users-heading">
			<h2 id="hs-stats-users-heading">Активность по авторам</h2>
			<?php if ( empty( $rows ) ) : ?>
				<p class="hs-editor-stats__empty">Нет данных по авторам за выбранный период.</p>
			<?php else : ?>
				<table class="widefat striped hs-editor-stats__table">
					<thead>
						<tr>
							<th scope="col">Автор</th>
							<th scope="col">Активных дней</th>
							<th scope="col">Всего в WP</th>
							<th scope="col">В среднем / активный день</th>
							<th scope="col">В среднем / календарный день</th>
							<th scope="col">Статей</th>
							<?php if ( $can_list_all ) : ?>
								<th scope="col">Статьи</th>
							<?php endif; ?>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $rows as $row ) : ?>
							<tr>
								<td data-label="Автор">
									<strong><?php echo esc_html( $row['display_name'] ); ?></strong>
									<span class="hs-editor-stats__meta"><?php echo esc_html( $row['role_label'] . ' · ' . $row['user_login'] ); ?></span>
									<?php if ( $row['last_ping_ts'] > 0 ) : ?>
										<span class="hs-editor-stats__meta">посл. активность: <?php echo esc_html( (string) wp_date( 'd.m.Y H:i', $row['last_ping_ts'] ) ); ?></span>
									<?php endif; ?>
								</td>
								<td data-label="Активных дней"><?php echo esc_html( (string) $row['active_days'] ); ?></td>
								<td data-label="Всего в WP">
									<strong><?php echo esc_html( HS_Editor_Activity_Store::format_duration( $row['total_seconds'] ) ); ?></strong>
									<?php if ( $row['today_seconds'] > 0 ) : ?>
										<span class="hs-editor-stats__meta">сегодня: <?php echo esc_html( HS_Editor_Activity_Store::format_duration( $row['today_seconds'] ) ); ?></span>
									<?php endif; ?>
									<?php if ( ! empty( $row['daily_breakdown'] ) ) : ?>
										<?php self::render_daily_breakdown( $row['daily_breakdown'] ); ?>
									<?php endif; ?>
								</td>
								<td data-label="В среднем / активный день"><?php echo esc_html( HS_Editor_Activity_Store::format_duration( $row['avg_per_active_day'] ) ); ?></td>
								<td data-label="В среднем / календарный день"><?php echo esc_html( HS_Editor_Activity_Store::format_duration( $row['avg_per_calendar_day'] ) ); ?></td>
								<td data-label="Статей"><strong><?php echo esc_html( (string) $row['published_count'] ); ?></strong></td>
								<?php if ( $can_list_all ) : ?>
									<td data-label="Статьи">
										<?php if ( $selected_id === $row['user_id'] ) : ?>
											<a class="button button-small" href="<?php echo esc_url( HS_Editor_Activity_Stats_Admin::page_url( $days, 0 ) ); ?>">Все авторы</a>
										<?php else : ?>
											<a class="button button-small" href="<?php echo esc_url( HS_Editor_Activity_Stats_Admin::page_url( $days, $row['user_id'] ) ); ?>">Статьи автора</a>
										<?php endif; ?>
									</td>
								<?php endif; ?>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Renders the paginated list of published articles for the selected filter.
	 *
	 * @param array<string, mixed> $articles     Published articles dataset.
	 * @param int                  $days         Period in days.
	 * @param int                  $selected_id  Selected author ID.
	 * @param int                  $paged        Current page number.
	 * @param bool                 $can_list_all Admin view flag.
	 * @phpstan-param EditorArticlesResult $articles
	 */
	private static function render_articles_section( array $articles, int $days, int $selected_id, int $paged, bool $can_list_all ): void {
		$period_text = self::PERIOD_LABELS[ $days ] ?? ( $days . ' дн.' );
		?>
		<section class="hs-editor-stats__section" aria-labelledby="hs-stats-articles-heading">
			<div class="hs-editor-stats__section-head">
				<h2 id="hs-stats-articles-heading">Выпущенные статьи (<?php echo esc_html( (string) $articles['total'] ); ?>)</h2>
				<span class="hs-editor-stats__meta">Период: <?php echo esc_html( $period_text ); ?></span>
			</div>

			<?php if ( empty( $articles['posts'] ) ) : ?>
				<p class="hs-editor-stats__empty">
					За выбранный период опубликованных статей нет.
					<?php if ( $days < 90 ) : ?>
						<a href="<?php echo esc_url( HS_Editor_Activity_Stats_Admin::page_url( 90, $can_list_all ? $selected_id : 0 ) ); ?>">Показать за 90 дней</a>
					<?php endif; ?>
				</p>
			<?php else : ?>
				<table class="widefat striped hs-editor-stats__table">
					<thead>
						<tr>
							<th scope="col">Дата публикации</th>
							<th scope="col">Статья</th>
							<?php if ( $can_list_all && 0 === $selected_id ) : ?>
								<th scope="col">Автор</th>
							<?php endif; ?>
							<th scope="col">Объём</th>
							<th scope="col">Действия</th>
						</tr>
					</thead>
					<tbody>
						<?php foreach ( $articles['posts'] as $post ) : ?>
							<tr>
								<td data-label="Дата публикации"><?php echo esc_html( (string) mysql2date( 'd.m.Y H:i', $post['date'] ) ); ?></td>
								<td data-label="Статья">
									<?php if ( '' !== $post['permalink'] ) : ?>
										<a href="<?php echo esc_url( $post['permalink'] ); ?>" target="_blank" rel="noopener noreferrer">
											<strong><?php echo esc_html( $post['title'] ); ?></strong>
										</a>
									<?php else : ?>
										<strong><?php echo esc_html( $post['title'] ); ?></strong>
									<?php endif; ?>
								</td>
								<?php if ( $can_list_all && 0 === $selected_id ) : ?>
									<td data-label="Автор">
										<a href="<?php echo esc_url( HS_Editor_Activity_Stats_Admin::page_url( $days, $post['author_id'] ) ); ?>">
											<?php echo esc_html( $post['author_name'] ); ?>
										</a>
									</td>
								<?php endif; ?>
								<td data-label="Объём"><?php echo esc_html( self::format_words_ru( $post['word_count'] ) ); ?></td>
								<td data-label="Действия">
									<?php if ( '' !== $post['edit_link'] ) : ?>
										<a class="button button-small" href="<?php echo esc_url( $post['edit_link'] ); ?>">Редактировать</a>
									<?php elseif ( '' !== $post['permalink'] ) : ?>
										<a class="button button-small" href="<?php echo esc_url( $post['permalink'] ); ?>" target="_blank" rel="noopener noreferrer">Открыть</a>
									<?php else : ?>
										<span class="hs-editor-col-empty">—</span>
									<?php endif; ?>
								</td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>

				<?php if ( $articles['max_pages'] > 1 ) : ?>
					<?php self::render_pagination( $days, $can_list_all ? $selected_id : 0, $paged, $articles['max_pages'] ); ?>
				<?php endif; ?>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Renders server-side pagination links for the published articles table.
	 *
	 * @param int $days        Period in days.
	 * @param int $selected_id Author filter ID.
	 * @param int $paged       Current page.
	 * @param int $max_pages   Total pages.
	 */
	private static function render_pagination( int $days, int $selected_id, int $paged, int $max_pages ): void {
		?>
		<nav class="hs-editor-stats__pagination" aria-label="Навигация по страницам статей">
			<?php if ( $paged > 1 ) : ?>
				<a class="button" href="<?php echo esc_url( HS_Editor_Activity_Stats_Admin::page_url( $days, $selected_id, $paged - 1 ) ); ?>">Назад</a>
			<?php endif; ?>
			<span class="hs-editor-stats__page-info">Страница <?php echo esc_html( (string) $paged ); ?> из <?php echo esc_html( (string) $max_pages ); ?></span>
			<?php if ( $paged < $max_pages ) : ?>
				<a class="button" href="<?php echo esc_url( HS_Editor_Activity_Stats_Admin::page_url( $days, $selected_id, $paged + 1 ) ); ?>">Вперёд</a>
			<?php endif; ?>
		</nav>
		<?php
	}

	/**
	 * Renders a compact expandable list of recent active days for one author.
	 *
	 * @param array<string, int> $daily_breakdown Active days sorted newest-first.
	 */
	private static function render_daily_breakdown( array $daily_breakdown ): void {
		$total_days = count( $daily_breakdown );
		$recent     = array_slice( $daily_breakdown, 0, 14, true );
		?>
		<details class="hs-editor-stats__days">
			<summary class="hs-editor-stats__days-toggle">По дням (<?php echo esc_html( (string) $total_days ); ?>)</summary>
			<ul class="hs-editor-stats__days-list">
				<?php foreach ( $recent as $ymd => $seconds ) : ?>
					<?php
					$parts = explode( '-', $ymd );
					$label = 3 === count( $parts ) ? ( $parts[2] . '.' . $parts[1] ) : $ymd;
					?>
					<li class="hs-editor-stats__days-item">
						<span><?php echo esc_html( $label ); ?></span>
						<strong><?php echo esc_html( HS_Editor_Activity_Store::format_duration( $seconds ) ); ?></strong>
					</li>
				<?php endforeach; ?>
				<?php if ( $total_days > 14 ) : ?>
					<li class="hs-editor-stats__days-more">Показаны последние 14 из <?php echo esc_html( (string) $total_days ); ?> дн.</li>
				<?php endif; ?>
			</ul>
		</details>
		<?php
	}

	/**
	 * Formats a word count with proper Russian pluralization.
	 *
	 * @param int $count Word count.
	 */
	public static function format_words_ru( int $count ): string {
		$n      = abs( $count );
		$mod10  = $n % 10;
		$mod100 = $n % 100;
		if ( 1 === $mod10 && 11 !== $mod100 ) {
			$unit = 'слово';
		} elseif ( $mod10 >= 2 && $mod10 <= 4 && ( $mod100 < 12 || $mod100 > 14 ) ) {
			$unit = 'слова';
		} else {
			$unit = 'слов';
		}
		return number_format( $count, 0, ',', "\xC2\xA0" ) . ' ' . $unit;
	}
}
