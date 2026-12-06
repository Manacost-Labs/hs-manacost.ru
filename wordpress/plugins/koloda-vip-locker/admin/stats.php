<?php
/**
 * VIP → Статистика (slug svl-stats): unlocks per code, the 30-day activity and wrong-code analysis.
 *
 * @package KolodaVipLocker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Codes per page in the codes table (each one costs a few log queries for its details). */
const SVL_STATS_CODES_PER_PAGE = 50;

/**
 * Handles the statistics forms before any output, then redirects (Post/Redirect/Get).
 * Nonce actions and field names are the ones the screen always used.
 */
function svl_stats_handle_post(): void {
	if ( ! svl_admin_is_post() ) {
		svl_stats_maybe_autoscan();
		return;
	}
	svl_admin_require_cap();

	if ( isset( $_POST['svl_rescan'] ) ) {
		check_admin_referer( 'svl_rescan_action', 'svl_rescan_nonce' );
		$map   = svl_scan_shortcode_mappings();
		$posts = 0;
		foreach ( $map as $ids ) {
			$posts += count( (array) $ids );
		}
		svl_admin_flash(
			'success',
			sprintf(
				'Привязки обновлены: %1$s %2$s в %3$s %4$s.',
				number_format_i18n( count( $map ) ),
				svl_admin_plural( count( $map ), array( 'код', 'кода', 'кодов' ) ),
				number_format_i18n( $posts ),
				svl_admin_plural( $posts, array( 'статье', 'статьях', 'статьях' ) )
			)
		);
		svl_admin_redirect( 'svl-stats' );
	}
	if ( isset( $_POST['svl_reset_fails'] ) ) {
		check_admin_referer( 'svl_reset_fails_action', 'svl_reset_fails_nonce' );
		update_option( 'svl_failed_attempts', array() );
		svl_admin_flash( 'success', 'Журнал ошибок ввода очищен.' );
		svl_admin_redirect( 'svl-stats' );
	}
	if ( isset( $_POST['svl_reset_stats'] ) ) {
		check_admin_referer( 'svl_reset_stats_action', 'svl_reset_stats_nonce' );
		update_option( 'svl_locker_stats', array() );
		update_option( 'svl_failed_attempts', array() );
		update_option( 'svl_code_posts', array() );
		svl_admin_flash( 'success', 'Статистика сброшена.' );
		svl_admin_redirect( 'svl-stats' );
	}
}

/**
 * First visit with statistics but no code → article links: scan once, as the screen always did.
 */
function svl_stats_maybe_autoscan(): void {
	if ( ! current_user_can( SVL_ADMIN_CAP ) ) {
		return;
	}
	$map   = get_option( 'svl_code_posts', array() );
	$stats = get_option( 'svl_locker_stats', array() );
	if ( ! empty( $stats ) && empty( $map ) && ! get_option( 'svl_code_posts_scanned_at' ) ) {
		svl_scan_shortcode_mappings();
		svl_admin_flash( 'info', 'Привязки кодов к статьям найдены автоматически. Если добавили новые замки, нажмите «Обновить привязки».' );
	}
}

/**
 * Why a code was wrong.
 *
 * @param string $attempted What the reader typed.
 * @param string $code      The right code.
 * @return string Reason key (see svl_stats_reason_labels()).
 */
function svl_stats_classify_fail( $attempted, $code ): string {
	$typed = mb_strtolower( $attempted );
	$right = mb_strtolower( $code );
	if ( '' === $typed ) {
		return 'r-empty';
	}
	$distance = levenshtein( $typed, $right );
	if ( 0 === $distance ) {
		return 'r-case';
	}
	if ( $distance <= 2 ) {
		return 'r-typo';
	}
	if ( mb_strlen( $typed ) < mb_strlen( $right ) * 0.5 ) {
		return 'r-short';
	}
	return 'r-other';
}

/**
 * Reason labels in display order.
 *
 * @return array<string, string>
 */
function svl_stats_reason_labels(): array {
	return array(
		'r-other' => 'Совсем другой код',
		'r-typo'  => 'Похоже на опечатку',
		'r-case'  => 'Регистр или пробелы',
		'r-short' => 'Слишком короткий ввод',
		'r-empty' => 'Пустое поле',
	);
}

/**
 * Everything the statistics screen shows, read from the stored options.
 *
 * @return array<string, mixed>
 */
function svl_stats_data(): array {
	$stats = get_option( 'svl_locker_stats', array() );
	$stats = is_array( $stats ) ? array_map( 'intval', $stats ) : array();
	arsort( $stats );
	$code_posts = get_option( 'svl_code_posts', array() );
	$code_posts = is_array( $code_posts ) ? $code_posts : array();
	$fails      = get_option( 'svl_failed_attempts', array() );
	$fails      = is_array( $fails ) ? array_values( array_filter( $fails, 'is_array' ) ) : array();

	$now            = time();
	$fails_by_code  = array();
	$reason_counts  = array_fill_keys( array_keys( svl_stats_reason_labels() ), 0 );
	$typed_counts   = array();
	$fails_per_code = array();
	$fails_24h      = 0;
	$fails_7d       = 0;
	foreach ( $fails as $fail ) {
		$code      = isset( $fail['c'] ) ? (string) $fail['c'] : '';
		$typed     = isset( $fail['a'] ) ? (string) $fail['a'] : '';
		$timestamp = isset( $fail['t'] ) ? (int) $fail['t'] : 0;
		if ( $timestamp >= $now - DAY_IN_SECONDS ) {
			++$fails_24h;
		}
		if ( $timestamp >= $now - 7 * DAY_IN_SECONDS ) {
			++$fails_7d;
		}
		++$reason_counts[ svl_stats_classify_fail( $typed, $code ) ];
		$key = mb_strtolower( $typed );
		if ( ! isset( $typed_counts[ $key ] ) ) {
			$typed_counts[ $key ] = array(
				'label' => $typed,
				'n'     => 0,
			);
		}
		++$typed_counts[ $key ]['n'];
		if ( '' !== $code ) {
			$fails_by_code[ $code ][] = $fail;
			$fails_per_code[ $code ]  = ( isset( $fails_per_code[ $code ] ) ? $fails_per_code[ $code ] : 0 ) + 1;
		}
	}
	uasort(
		$typed_counts,
		static function ( $a, $b ) {
			return $b['n'] - $a['n'];
		}
	);
	arsort( $fails_per_code );

	$opened = array_sum( $stats );
	$failed = count( $fails );
	return array(
		'stats'          => $stats,
		'code_posts'     => $code_posts,
		'fails_by_code'  => $fails_by_code,
		'fails_per_code' => $fails_per_code,
		'reason_counts'  => $reason_counts,
		'typed_counts'   => array_slice( $typed_counts, 0, 10 ),
		'opened'         => $opened,
		'failed'         => $failed,
		'fails_24h'      => $fails_24h,
		'fails_7d'       => $fails_7d,
		'success_rate'   => ( $opened + $failed ) > 0 ? $opened * 100 / ( $opened + $failed ) : 0.0,
		'scanned_at'     => (int) get_option( 'svl_code_posts_scanned_at', 0 ),
	);
}

/**
 * Articles of one code: title, status, edit and view links.
 *
 * @param array<int|string, mixed> $code_posts Option svl_code_posts.
 * @param string                   $code       Code.
 * @return array<int, array{title: string, status: string, edit: string, url: string}>
 */
function svl_stats_code_articles( $code_posts, $code ): array {
	$ids = isset( $code_posts[ $code ] ) && is_array( $code_posts[ $code ] ) ? array_map( 'intval', $code_posts[ $code ] ) : array();
	$out = array();
	foreach ( $ids as $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			continue;
		}
		$title = get_the_title( $post );
		$out[] = array(
			'title'  => '' !== $title ? $title : '#' . $post_id,
			'status' => $post->post_status,
			'edit'   => (string) get_edit_post_link( $post_id, '' ),
			'url'    => (string) get_permalink( $post ),
		);
	}
	return $out;
}

/**
 * Post status in plain Russian.
 *
 * @param string $status Post status.
 */
function svl_stats_status_label( $status ): string {
	$labels = array(
		'publish' => 'опубликована',
		'draft'   => 'черновик',
		'future'  => 'запланирована',
		'pending' => 'на проверке',
		'private' => 'личная',
	);
	return isset( $labels[ $status ] ) ? $labels[ $status ] : $status;
}

/**
 * The statistics screen.
 */
function svl_stats_page_html(): void {
	svl_admin_require_cap();
	$data  = svl_stats_data();
	$codes = array_map( 'strval', array_keys( $data['stats'] ) );
	$total = count( $codes );
	$pages = max( 1, (int) ceil( $total / SVL_STATS_CODES_PER_PAGE ) );
	$paged = min( svl_admin_paged(), $pages );
	$shown = array_slice( $codes, ( $paged - 1 ) * SVL_STATS_CODES_PER_PAGE, SVL_STATS_CODES_PER_PAGE );

	$ids = array();
	foreach ( $shown as $code ) {
		if ( isset( $data['code_posts'][ $code ] ) && is_array( $data['code_posts'][ $code ] ) ) {
			$ids = array_merge( $ids, array_map( 'intval', $data['code_posts'][ $code ] ) );
		}
	}
	if ( $ids ) {
		_prime_post_caches( array_unique( $ids ), false, false );
	}

	svl_admin_open( 'svl-stats' );
	svl_admin_kpis(
		array(
			array(
				'label' => 'Открыто по коду',
				'value' => number_format_i18n( $data['opened'] ),
				'note'  => 'за всё время',
			),
			array(
				'label' => 'Ошибок ввода',
				'value' => number_format_i18n( $data['failed'] ),
				'note'  => 'в журнале (до 1 000 последних)',
			),
			array(
				'label' => 'Успешных попыток',
				'value' => number_format_i18n( $data['success_rate'], 1 ) . ' %',
				'note'  => 'открытия среди всех вводов',
			),
			array(
				'label' => 'Кодов вводили',
				'value' => number_format_i18n( $total ),
				'note'  => 'в статьях найдено: ' . number_format_i18n( count( $data['code_posts'] ) ),
			),
		)
	);

	if ( function_exists( 'svl_pro_timeseries' ) ) {
		svl_admin_section_open( 'svl-activity', 'Активность за 30 дней', 'Открытия по коду и ошибки ввода по дням.' );
		svl_stats_chart( svl_pro_timeseries( 30 ) );
		svl_admin_section_close();
	}

	svl_stats_codes_section( $data, $shown, $paged, $pages, $total );

	if ( $data['failed'] > 0 ) {
		svl_stats_fails_section( $data );
	}

	svl_stats_more_section( $data );
	svl_stats_dialog();
	svl_admin_close();
}

/**
 * 30-day activity: stacked day columns (decorative) plus the same numbers as a table.
 *
 * @param array<string, array{s: int, f: int}> $series Day (Y-m-d) => unlocks and fails.
 */
function svl_stats_chart( $series ): void {
	$max    = 0;
	$opened = 0;
	$failed = 0;
	foreach ( $series as $day ) {
		$max     = max( $max, (int) $day['s'] + (int) $day['f'] );
		$opened += (int) $day['s'];
		$failed += (int) $day['f'];
	}
	if ( 0 === $max ) {
		echo '<p class="svl-empty">За последние 30 дней открытий и ошибок не было.</p>';
		return;
	}
	$days  = array_keys( $series );
	$label = static function ( $day ) {
		$parts = explode( '-', (string) $day );
		return count( $parts ) === 3 ? $parts[2] . '.' . $parts[1] : (string) $day;
	};
	?>
	<p class="svl-legend">
		<span class="svl-legend__item is-ok">Открытия: <strong><?php echo esc_html( number_format_i18n( $opened ) ); ?></strong></span>
		<span class="svl-legend__item is-fail">Ошибки: <strong><?php echo esc_html( number_format_i18n( $failed ) ); ?></strong></span>
		<span class="svl-legend__note">Больше всего за день: <?php echo esc_html( number_format_i18n( $max ) ); ?></span>
	</p>
	<div class="svl-chart" aria-hidden="true">
		<div class="svl-chart__plot">
			<?php foreach ( $series as $day => $row ) : ?>
				<?php
				$ok   = (int) round( (int) $row['s'] * 100 / $max );
				$fail = (int) round( (int) $row['f'] * 100 / $max );
				?>
				<div class="svl-chart__day" title="<?php echo esc_attr( $label( $day ) . ': открытий ' . (int) $row['s'] . ', ошибок ' . (int) $row['f'] ); ?>">
					<?php if ( $ok > 0 ) : ?>
						<span class="svl-chart__bar is-ok" style="height:<?php echo esc_attr( (string) max( 2, $ok ) ); ?>%"></span>
					<?php endif; ?>
					<?php if ( $fail > 0 ) : ?>
						<span class="svl-chart__bar is-fail" style="height:<?php echo esc_attr( (string) max( 2, $fail ) ); ?>%"></span>
					<?php endif; ?>
				</div>
			<?php endforeach; ?>
		</div>
		<div class="svl-chart__axis">
			<span><?php echo esc_html( $label( reset( $days ) ) ); ?></span>
			<span><?php echo esc_html( $label( $days[ (int) floor( count( $days ) / 2 ) ] ) ); ?></span>
			<span><?php echo esc_html( $label( end( $days ) ) ); ?></span>
		</div>
	</div>
	<details class="svl-details">
		<summary>Таблица по дням</summary>
		<table class="svl-table svl-table--compact svl-table--keep">
			<thead><tr><th scope="col">День</th><th scope="col" class="is-num">Открытий</th><th scope="col" class="is-num">Ошибок</th></tr></thead>
			<tbody>
				<?php foreach ( array_reverse( $series, true ) as $day => $row ) : ?>
					<?php
					if ( 0 === (int) $row['s'] + (int) $row['f'] ) {
						continue;
					}
					?>
					<tr>
						<td data-colname="День"><?php echo esc_html( $label( $day ) ); ?></td>
						<td data-colname="Открытий" class="is-num"><?php echo esc_html( number_format_i18n( (int) $row['s'] ) ); ?></td>
						<td data-colname="Ошибок" class="is-num"><?php echo esc_html( number_format_i18n( (int) $row['f'] ) ); ?></td>
					</tr>
				<?php endforeach; ?>
			</tbody>
		</table>
	</details>
	<?php
}

/**
 * Codes table with articles, counts and the details dialog for each code.
 *
 * @param array<string, mixed> $data  svl_stats_data().
 * @param array<int, string>   $shown Codes on this page.
 * @param int                  $paged Current page.
 * @param int                  $pages Number of pages.
 * @param int                  $total Number of codes.
 */
function svl_stats_codes_section( $data, $shown, $paged, $pages, $total ): void {
	ob_start();
	?>
	<form method="post" class="svl-inline-form">
		<?php wp_nonce_field( 'svl_rescan_action', 'svl_rescan_nonce' ); ?>
		<button type="submit" name="svl_rescan" value="1" class="button svl-button-primary">Обновить привязки к статьям</button>
	</form>
	<?php
	$action = (string) ob_get_clean();
	svl_admin_section_open( 'svl-codes', 'Коды доступа', 'Самые используемые коды сверху. Нажмите на код, чтобы увидеть статьи, страны, источники и ошибки.', $action );

	if ( 0 === $total ) {
		?>
		<div class="svl-empty">
			<p><strong>Код ещё никто не вводил.</strong></p>
			<p>Закройте часть статьи кнопкой «VIP» в редакторе — здесь появится статистика по каждому коду.</p>
		</div>
		<?php
		svl_admin_section_close();
		return;
	}
	?>
	<table class="svl-table">
		<thead>
			<tr>
				<th scope="col">Код</th>
				<th scope="col">Статьи</th>
				<th scope="col" class="is-num">Открытий</th>
				<th scope="col" class="is-num">Ошибок</th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( $shown as $index => $code ) : ?>
				<?php
				$articles = svl_stats_code_articles( $data['code_posts'], $code );
				$fails    = isset( $data['fails_per_code'][ $code ] ) ? (int) $data['fails_per_code'][ $code ] : 0;
				$template = 'svl-code-' . $index;
				?>
				<tr>
					<td data-colname="Код" class="is-primary">
						<button type="button" class="svl-code-button" data-svl-dialog="<?php echo esc_attr( $template ); ?>" data-svl-title="<?php echo esc_attr( $code ); ?>" aria-haspopup="dialog">
							<code><?php echo esc_html( $code ); ?></code><span class="svl-code-button__more">подробнее</span>
						</button>
					</td>
					<td data-colname="Статьи">
						<?php if ( $articles ) : ?>
							<ul class="svl-plain-list">
								<?php foreach ( array_slice( $articles, 0, 3 ) as $article ) : ?>
									<li><a href="<?php echo esc_url( '' !== $article['edit'] ? $article['edit'] : $article['url'] ); ?>"><?php echo esc_html( $article['title'] ); ?></a></li>
								<?php endforeach; ?>
								<?php if ( count( $articles ) > 3 ) : ?>
									<li class="svl-muted">и ещё <?php echo esc_html( number_format_i18n( count( $articles ) - 3 ) ); ?></li>
								<?php endif; ?>
							</ul>
						<?php else : ?>
							<span class="svl-muted">Статья не найдена — обновите привязки</span>
						<?php endif; ?>
					</td>
					<td data-colname="Открытий" class="is-num"><?php echo esc_html( number_format_i18n( (int) $data['stats'][ $code ] ) ); ?></td>
					<td data-colname="Ошибок" class="is-num"><?php echo $fails > 0 ? esc_html( number_format_i18n( $fails ) ) : '<span class="svl-muted">—</span>'; ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
	<?php
	svl_admin_pagination( $paged, $pages, $total, array( 'код', 'кода', 'кодов' ) );
	echo '<p class="description">';
	echo $data['scanned_at'] > 0
		? esc_html( 'Привязки к статьям обновлены ' . human_time_diff( $data['scanned_at'] ) . ' назад. Новые статьи добавляются сами, когда их открывают читатели.' )
		: esc_html( 'Новые статьи добавляются сами, когда их открывают читатели. Кнопка «Обновить привязки» проверяет все статьи сразу.' );
	echo '</p>';

	foreach ( $shown as $index => $code ) {
		svl_stats_code_template( 'svl-code-' . $index, $code, $data );
	}
	svl_admin_section_close();
}
