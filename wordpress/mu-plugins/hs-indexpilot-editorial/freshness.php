<?php
/**
 * Patch review queue for the IndexPilot administration page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/freshness-scan.php';

/**
 * Non-autoloaded patch snapshots, with independent immutable review receipts.
 *
 * @phpstan-import-type Task from HS_IndexPilot_Freshness_Scan
 * @phpstan-type Queue array{cards:string, archetypes:string, tasks:array<int,Task>}
 */
final class HS_IndexPilot_Freshness {
	private const INDEX = 'hs_ip_freshness_patches';
	private const NONCE = 'hs_ip_freshness';

	/** Render within the existing administrator tab. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) && ! current_user_can( 'edit_others_posts' ) ) {
			echo '<p>Недостаточно прав для просмотра очереди.</p>';
			return;
		}
		$versions = get_option( self::INDEX, array() );
		$versions = is_array( $versions ) ? array_values( array_filter( $versions, 'is_string' ) ) : array();
		$batch    = 1;
		$patch    = self::request( $versions, $batch );
		$queue    = self::queue( $patch );
		echo '<h2>Проверка статей после патча</h2>';
		if ( $versions ) {
			echo '<form method="get"><input type="hidden" name="page" value="hs-indexpilot"><input type="hidden" name="tab" value="freshness">';
			echo '<label for="hs-patches">История патчей</label> <select id="hs-patches" name="patch">';
			foreach ( $versions as $version ) {
				echo '<option ' . ( $patch === $version ? 'selected' : '' ) . '>' . esc_html( $version ) . '</option>';
			}
			echo '</select> <button class="button">Открыть</button></form>';
		}
		if ( current_user_can( 'manage_options' ) ) {
			self::form( $patch, $queue );
		}
		self::listing( $patch, $queue['tasks'], $batch );
	}

	/**
	 * Read a single patch without loading other archives.
	 *
	 * @param string $patch Version number.
	 * @return Queue
	 */
	private static function queue( string $patch ): array {
		$empty = array(
			'cards'      => '',
			'archetypes' => '',
			'tasks'      => array(),
		);
		$saved = '' === $patch ? $empty : get_option( 'hs_ip_freshness_' . $patch, $empty );
		if ( ! is_array( $saved ) || ! is_string( $saved['cards'] ?? null ) || ! is_string( $saved['archetypes'] ?? null ) || ! is_array( $saved['tasks'] ?? null ) ) {
			return $empty;
		}
		$tasks = array();
		foreach ( $saved['tasks'] as $id => $row ) {
			if ( is_int( $id ) && is_array( $row ) && is_string( $row['title'] ?? null ) && is_array( $row['reasons'] ?? null ) ) {
				$tasks[ $id ] = array(
					'title'   => $row['title'],
					'reasons' => array_values( array_filter( $row['reasons'], 'is_string' ) ),
					'views'   => is_int( $row['views'] ?? null ) ? $row['views'] : null,
				);
			}
		}
		return array(
			'cards'      => $saved['cards'],
			'archetypes' => $saved['archetypes'],
			'tasks'      => $tasks,
		);
	}

	/**
	 * Handle read-only navigation and authorize form submissions.
	 *
	 * @param string[] $versions Patch index.
	 * @param int      $batch Current page.
	 */
	private static function request( array &$versions, int &$batch ): string {
		$selected = isset( $_GET['patch'] ) && is_string( $_GET['patch'] ) ? sanitize_text_field( wp_unslash( $_GET['patch'] ) ) : '';
		$patch    = in_array( $selected, $versions, true ) ? $selected : ( $versions[0] ?? '' );
		$batch    = isset( $_GET['batch'] ) ? absint( $_GET['batch'] ) : 1;
		if ( ! isset( $_POST['hs_fresh_action'] ) ) {
			return $patch;
		}
		$nonce = isset( $_POST['hs_fresh_nonce'] ) && is_string( $_POST['hs_fresh_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['hs_fresh_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) ) {
			echo '<p role="alert">Обновите страницу и повторите действие.</p>';
			return $patch;
		}
		$fields = array();
		foreach ( array( 'hs_fresh_action', 'patch', 'cards', 'archetypes', 'article', 'comment' ) as $key ) {
			$fields[ $key ] = isset( $_POST[ $key ] ) && is_string( $_POST[ $key ] ) ? sanitize_textarea_field( wp_unslash( $_POST[ $key ] ) ) : '';
		}
		return self::submit( $fields, $versions, $patch );
	}

	/**
	 * Process only explicitly requested operations, without redirecting.
	 *
	 * @param array<string,string> $fields Submitted data.
	 * @param string[]             $versions Patch index.
	 * @param string               $previous Previous patch.
	 */
	private static function submit( array $fields, array &$versions, string $previous ): string {
		$patch = $fields['patch'];
		if ( ! preg_match( '/^\d{1,5}(?:\.\d{1,5}){1,3}$/D', $patch ) ) {
			echo '<p role="alert">Введите номер патча, например 37.0.2.</p>';
			return $previous;
		}
		if ( 'scan' === $fields['hs_fresh_action'] && current_user_can( 'manage_options' ) ) {
			self::scan( $patch, $fields['cards'], $fields['archetypes'], $versions );
		} elseif ( 'close' === $fields['hs_fresh_action'] && ctype_digit( $fields['article'] ) ) {
			self::complete( $patch, (int) $fields['article'], $fields['comment'] );
		}
		return $patch;
	}

	/**
	 * Refresh matches without dropping earlier assignments or their reviews.
	 *
	 * @param string   $patch Patch number.
	 * @param string   $cards Card list.
	 * @param string   $archetypes Archetype list.
	 * @param string[] $versions Patch index.
	 */
	private static function scan( string $patch, string $cards, string $archetypes, array &$versions ): void {
		$ids   = HS_IndexPilot_Freshness_Scan::lines( $cards );
		$names = HS_IndexPilot_Freshness_Scan::lines( $archetypes );
		$terms = array_merge( $ids, $names );
		if ( strlen( $cards . $archetypes ) > 15000 || ! $terms || count( $terms ) > 30 || max( array_map( 'mb_strlen', $terms ) ) > 120 ) {
			echo '<p role="alert">Укажите от 1 до 30 карт или архетипов, до 120 символов в строке.</p>';
			return;
		}
		$before     = self::queue( $patch );
		$tasks      = HS_IndexPilot_Freshness_Scan::run( $ids, $names ) + $before['tasks'];
		$cards      = implode( "\n", $ids );
		$archetypes = implode( "\n", $names );
		$after      = compact( 'cards', 'archetypes', 'tasks' );
		if ( $before !== $after && ! update_option( 'hs_ip_freshness_' . $patch, $after, false ) ) {
			echo '<p role="alert">Не удалось сохранить очередь. Повторите проверку.</p>';
			return;
		}
		if ( ! in_array( $patch, $versions, true ) ) {
			array_unshift( $versions, $patch );
			if ( ! update_option( self::INDEX, $versions, false ) ) {
				echo '<p role="alert">Очередь сохранена. Повторите проверку для обновления истории патчей.</p>';
				return;
			}
		}
		echo '<p role="status">Проверка завершена. Статьи не изменены.</p>';
	}

	/**
	 * One receipt for each patch and publication. Scans never overwrite it.
	 *
	 * @param string $patch Patch number.
	 * @param int    $id Article ID.
	 * @param string $comment Review result.
	 */
	private static function complete( string $patch, int $id, string $comment ): void {
		$task = self::queue( $patch )['tasks'][ $id ] ?? null;
		if ( ! $task || ! current_user_can( 'edit_post', $id ) || '' === $comment || mb_strlen( $comment ) > 500 ) {
			echo '<p role="alert">Выберите задачу и напишите итог проверки до 500 символов.</p>';
			return;
		}
		$receipt = array(
			'comment' => $comment,
			'user'    => get_current_user_id(),
			'time'    => time(),
			'task'    => $task,
		);
		if ( add_option( "hs_ip_review_{$patch}_{$id}", $receipt, '', false ) ) {
			echo '<p role="status">Задача закрыта и перенесена в архив.</p>';
		} else {
			echo '<p role="alert">Задача уже закрыта или запись не удалась. Сверьте архив.</p>';
		}
	}

	/**
	 * Patch input.
	 *
	 * @param string $patch Patch number.
	 * @phpstan-param Queue $queue
	 * @param array  $queue Saved data.
	 */
	private static function form( string $patch, array $queue ): void {
		?>
		<form method="post">
			<input type="hidden" name="hs_fresh_nonce" value="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>">
			<p><label for="hs-version">Номер патча, например 37.0.2</label><br>
			<input id="hs-version" name="patch" required maxlength="23" value="<?php echo esc_attr( $patch ); ?>"></p>
			<p id="hs-changes">По одному значению в строке, всего до 30. Для нового патча замените номер и списки изменений.</p>
			<p><label for="hs-cards">Карты (ID или название)</label>
			<textarea class="large-text" id="hs-cards" name="cards" rows="3" aria-describedby="hs-changes"><?php echo esc_textarea( $queue['cards'] ); ?></textarea></p>
			<p><label for="hs-archetypes">Архетипы (название или адресный идентификатор)</label>
			<textarea class="large-text" id="hs-archetypes" name="archetypes" rows="3" aria-describedby="hs-changes"><?php echo esc_textarea( $queue['archetypes'] ); ?></textarea></p>
			<p>Поиск в заголовках и тексте 100 последних открытых статей. Повторная проверка обновляет совпадения и сохраняет прежние задачи. Текст статей не меняется.</p>
			<button class="button button-primary" name="hs_fresh_action" value="scan">Проверить статьи</button>
		</form>
		<?php
	}

	/**
	 * Show one page of assignments and their review status.
	 *
	 * @param string          $patch Patch number.
	 * @param array<int,Task> $tasks Assignments.
	 * @param int             $batch Current page.
	 */
	private static function listing( string $patch, array $tasks, int $batch ): void {
		echo '<h2>Задачи и архив (' . esc_html( (string) count( $tasks ) ) . ')</h2>';
		if ( ! $tasks ) {
			echo '<p>Задач нет. Проверьте номер патча и список изменений.</p>';
			return;
		}
		$pages = (int) ceil( count( $tasks ) / 10 );
		$page  = min( $pages, max( 1, $batch ) );
		$rows  = array_slice( $tasks, ( $page - 1 ) * 10, 10, true );
		wp_prime_option_caches( array_map( static fn( int $id ): string => "hs_ip_review_{$patch}_{$id}", array_keys( $rows ) ) );
		foreach ( $rows as $id => $task ) {
			self::row( $patch, $id, $task );
		}
		for ( $i = 1; $i <= $pages; ++$i ) {
			$url = '?page=hs-indexpilot&tab=freshness&patch=' . $patch . '&batch=' . $i;
			echo '<a class="button" href="' . esc_url( $url ) . '">' . esc_html( 'Страница ' . $i ) . '</a> ';
		}
	}

	/**
	 * Render an assignment or its frozen review snapshot.
	 *
	 * @param string $patch Patch number.
	 * @param int    $id Article ID.
	 * @phpstan-param Task $task
	 * @param array  $task Assignment.
	 */
	private static function row( string $patch, int $id, array $task ): void {
		if ( ! current_user_can( 'edit_post', $id ) ) {
			return;
		}
		$review = get_option( "hs_ip_review_{$patch}_{$id}" );
		$task   = $review['task'] ?? $task;
		$link   = get_edit_post_link( $id, 'raw' );
		echo '<hr><h3>' . esc_html( $task['title'] ) . '</h3>';
		if ( $link ) {
			echo '<a href="' . esc_url( $link ) . '">Открыть статью в редакторе</a>';
		}
		echo '<p>' . esc_html( implode( ', ', $task['reasons'] ) ) . '</p>';
		echo '<p>Просмотры на момент проверки — ' . esc_html( (string) ( $task['views'] ?? 'нет данных' ) ) . '</p>';
		if ( $review ) {
			echo '<p><strong>Архив</strong> · ' . esc_html( $review['comment'] ) . '</p>';
			return;
		}
		?>
		<form method="post">
			<input type="hidden" name="hs_fresh_nonce" value="<?php echo esc_attr( wp_create_nonce( self::NONCE ) ); ?>">
			<input type="hidden" name="patch" value="<?php echo esc_attr( $patch ); ?>">
			<input type="hidden" name="article" value="<?php echo esc_attr( (string) $id ); ?>">
			<label for="hs-result-<?php echo esc_attr( (string) $id ); ?>">Итог проверки (обязательно)</label>
			<textarea class="large-text" rows="2" name="comment" id="hs-result-<?php echo esc_attr( (string) $id ); ?>" required maxlength="500"></textarea>
			<button class="button" name="hs_fresh_action" value="close">Закрыть задачу</button>
		</form>
		<?php
	}
}
