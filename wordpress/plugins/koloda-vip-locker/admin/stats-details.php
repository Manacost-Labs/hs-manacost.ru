<?php
/**
 * VIP → Статистика, secondary parts: the code details dialog, the wrong-input analysis and «Дополнительно».
 *
 * @package KolodaVipLocker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Hidden details of one code, shown in the dialog.
 *
 * @param string               $id   Template id.
 * @param string               $code Code.
 * @param array<string, mixed> $data svl_stats_data().
 */
function svl_stats_code_template( $id, $code, $data ): void {
	$attempts = isset( $data['fails_by_code'][ $code ] ) ? $data['fails_by_code'][ $code ] : array();
	usort(
		$attempts,
		static function ( $a, $b ) {
			return ( isset( $b['t'] ) ? (int) $b['t'] : 0 ) - ( isset( $a['t'] ) ? (int) $a['t'] : 0 );
		}
	);
	?>
	<template id="<?php echo esc_attr( $id ); ?>">
		<?php
		svl_admin_kpis(
			array(
				array(
					'label' => 'Открыто по коду',
					'value' => number_format_i18n( (int) $data['stats'][ $code ] ),
				),
				array(
					'label' => 'Ошибок ввода',
					'value' => number_format_i18n( count( $attempts ) ),
				),
			)
		);
		svl_stats_articles_list( svl_stats_code_articles( $data['code_posts'], $code ) );
		svl_stats_breakdown( 'Страны', function_exists( 'svl_geo_breakdown' ) ? svl_geo_breakdown( $code ) : array(), 'name' );
		svl_stats_breakdown( 'Откуда пришли', function_exists( 'svl_pro_referer_breakdown' ) ? svl_pro_referer_breakdown( $code ) : array(), 'label' );
		svl_stats_attempts_table( $attempts, $code );
		?>
	</template>
	<?php
}

/**
 * Articles of a code with status, edit and view links.
 *
 * @param array<int, array{title: string, status: string, edit: string, url: string}> $articles Articles.
 */
function svl_stats_articles_list( $articles ): void {
	echo '<h3 class="svl-subtitle">Статьи с этим кодом</h3>';
	if ( ! $articles ) {
		echo '<p class="svl-muted">Статья с этим кодом не найдена. Возможно, замок удалили или статистика старше привязок.</p>';
		return;
	}
	echo '<ul class="svl-article-list">';
	foreach ( $articles as $article ) {
		echo '<li><span class="svl-article-list__title">' . esc_html( $article['title'] ) . '</span>';
		echo '<span class="svl-muted">' . esc_html( svl_stats_status_label( $article['status'] ) ) . '</span>';
		echo '<span class="svl-article-list__links">';
		if ( '' !== $article['edit'] ) {
			echo '<a href="' . esc_url( $article['edit'] ) . '">Изменить</a>';
		}
		if ( '' !== $article['url'] ) {
			echo '<a href="' . esc_url( $article['url'] ) . '">Открыть на сайте</a>';
		}
		echo '</span></li>';
	}
	echo '</ul>';
}

/**
 * One breakdown (countries or sources) as labelled bars; nothing when there is no data.
 *
 * @param string                           $title     Heading.
 * @param array<int, array<string, mixed>> $rows      Rows with a count in «n».
 * @param string                           $label_key Key of the row label.
 */
function svl_stats_breakdown( $title, $rows, $label_key ): void {
	if ( ! $rows ) {
		return;
	}
	echo '<h3 class="svl-subtitle">' . esc_html( $title ) . '</h3>';
	svl_admin_bars(
		array_map(
			static function ( $row ) use ( $label_key ) {
				return array(
					'label' => isset( $row[ $label_key ] ) ? (string) $row[ $label_key ] : '',
					'n'     => isset( $row['n'] ) ? (int) $row['n'] : 0,
				);
			},
			$rows
		)
	);
}

/**
 * The latest wrong inputs for one code (newest first, at most 50).
 *
 * @param array<int, array<string, mixed>> $attempts Wrong inputs, newest first.
 * @param string                           $code     The right code.
 */
function svl_stats_attempts_table( $attempts, $code ): void {
	$reasons = svl_stats_reason_labels();
	echo '<h3 class="svl-subtitle">' . esc_html( count( $attempts ) > 50 ? 'Последние 50 ошибок ввода' : 'Ошибки ввода' ) . '</h3>';
	if ( ! $attempts ) {
		echo '<p class="svl-muted">С этим кодом ошибок не было.</p>';
		return;
	}
	echo '<table class="svl-table svl-table--compact"><thead><tr><th scope="col">Когда</th><th scope="col">Ввели</th><th scope="col">Причина</th></tr></thead><tbody>';
	foreach ( array_slice( $attempts, 0, 50 ) as $attempt ) {
		$typed = isset( $attempt['a'] ) ? (string) $attempt['a'] : '';
		echo '<tr><td data-colname="Когда">' . esc_html( svl_admin_date( isset( $attempt['t'] ) ? (int) $attempt['t'] : 0 ) ) . '</td>';
		echo '<td data-colname="Ввели">' . ( '' !== $typed ? '<code>' . esc_html( $typed ) . '</code>' : '<span class="svl-muted">пусто</span>' ) . '</td>';
		echo '<td data-colname="Причина">' . esc_html( $reasons[ svl_stats_classify_fail( $typed, $code ) ] ) . '</td></tr>';
	}
	echo '</tbody></table>';
}

/**
 * One dialog for the details of any code (filled from the code's template).
 */
function svl_stats_dialog(): void {
	?>
	<dialog class="svl-dialog" id="svl-code-dialog" aria-labelledby="svl-code-dialog-title">
		<div class="svl-dialog__head">
			<div>
				<p class="svl-dialog__eyebrow">Код доступа</p>
				<h2 class="svl-dialog__title" id="svl-code-dialog-title"></h2>
			</div>
			<button type="button" class="svl-dialog__close" data-svl-dialog-close>
				<span class="dashicons dashicons-no-alt" aria-hidden="true"></span>
				<span class="screen-reader-text">Закрыть</span>
			</button>
		</div>
		<div class="svl-dialog__body" data-svl-dialog-body></div>
	</dialog>
	<?php
}

/**
 * Wrong-code analysis: recent counts, reasons and the most frequent wrong inputs.
 *
 * @param array<string, mixed> $data svl_stats_data().
 */
function svl_stats_fails_section( $data ): void {
	ob_start();
	?>
	<form method="post" class="svl-inline-form" data-svl-confirm="Очистить журнал ошибок ввода? Счётчики открытий останутся.">
		<?php wp_nonce_field( 'svl_reset_fails_action', 'svl_reset_fails_nonce' ); ?>
		<button type="submit" name="svl_reset_fails" value="1" class="button">Очистить журнал ошибок</button>
	</form>
	<?php
	$action  = (string) ob_get_clean();
	$hardest = '';
	$hard_n  = 0;
	foreach ( $data['fails_per_code'] as $code => $n ) {
		$hardest = (string) $code;
		$hard_n  = (int) $n;
		break;
	}
	svl_admin_section_open( 'svl-fails', 'Ошибки ввода', 'Что вводят читатели вместо правильного кода. Частая ошибка обычно значит опечатку или неясную подсказку в статье.', $action );
	svl_admin_kpis(
		array(
			array(
				'label' => 'За 24 часа',
				'value' => number_format_i18n( $data['fails_24h'] ),
			),
			array(
				'label' => 'За 7 дней',
				'value' => number_format_i18n( $data['fails_7d'] ),
			),
			array(
				'label' => 'Чаще всего ошибаются с кодом',
				'value' => '' !== $hardest ? $hardest : '—',
				'note'  => '' !== $hardest ? number_format_i18n( $hard_n ) . ' ' . svl_admin_plural( $hard_n, array( 'ошибка', 'ошибки', 'ошибок' ) ) : '',
			),
		)
	);
	$labels  = svl_stats_reason_labels();
	$reasons = array();
	foreach ( $data['reason_counts'] as $key => $n ) {
		if ( $n > 0 ) {
			$reasons[] = array(
				'label' => $labels[ $key ],
				'n'     => (int) $n,
			);
		}
	}
	usort(
		$reasons,
		static function ( $a, $b ) {
			return $b['n'] - $a['n'];
		}
	);
	?>
	<div class="svl-columns">
		<div>
			<h3 class="svl-subtitle">Причины</h3>
			<?php svl_admin_bars( $reasons ); ?>
		</div>
		<div>
			<h3 class="svl-subtitle">Что вводят чаще всего</h3>
			<table class="svl-table svl-table--compact svl-table--keep">
				<thead><tr><th scope="col">Ввели</th><th scope="col" class="is-num">Раз</th></tr></thead>
				<tbody>
					<?php foreach ( $data['typed_counts'] as $row ) : ?>
						<tr>
							<td data-colname="Ввели"><?php echo '' !== $row['label'] ? '<code>' . esc_html( mb_strimwidth( (string) $row['label'], 0, 40, '…' ) ) . '</code>' : '<span class="svl-muted">пусто</span>'; ?></td>
							<td data-colname="Раз" class="is-num"><?php echo esc_html( number_format_i18n( (int) $row['n'] ) ); ?></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
	</div>
	<?php
	svl_admin_section_close();
}

/**
 * Rare and destructive actions, collapsed.
 *
 * @param array<string, mixed> $data svl_stats_data().
 */
function svl_stats_more_section( $data ): void {
	if ( 0 === $data['opened'] && 0 === $data['failed'] && empty( $data['code_posts'] ) ) {
		return;
	}
	?>
	<details class="svl-more">
		<summary>Дополнительно</summary>
		<div class="svl-more__body">
			<h3 class="svl-subtitle">Сбросить всю статистику</h3>
			<p>Удаляет счётчики открытий, журнал ошибок и привязки кодов к статьям. Коды в статьях и ссылки доступа не меняются. Отменить нельзя.</p>
			<form method="post" data-svl-confirm="Сбросить всю статистику VIP? Счётчики, журнал ошибок и привязки будут удалены без возможности восстановления.">
				<?php wp_nonce_field( 'svl_reset_stats_action', 'svl_reset_stats_nonce' ); ?>
				<button type="submit" name="svl_reset_stats" value="1" class="button svl-button-danger">Сбросить статистику</button>
			</form>
		</div>
	</details>
	<?php
}
