<?php
/**
 * Administrator-only IndexPilot analytics tab.
 *
 * @package HS_Manacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/analytics-csv.php';

/**
 * Private, bounded local history. No frontend or remote requests.
 *
 * @phpstan-import-type Slice from HS_IndexPilot_Analytics_CSV
 */
final class HS_IndexPilot_Analytics {
	private const OPTION = 'hs_indexpilot_analytics_v1';

	/** Render inside the IndexPilot administration page. */
	public static function render(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		/**
		 * Existing local snapshots.
		 *
		 * @var array<string,Slice> $history
		 */
		$history = get_option( self::OPTION, array() );
		$number  = 1;
		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) {
			try {
				$message = self::submit( $history, $number );
				if ( $message ) {
					echo '<div class="notice notice-success inline" role="status"><p>' . esc_html( $message ) . '</p></div>';
				}
			} catch ( InvalidArgumentException $exception ) {
				echo '<div class="notice notice-error inline" role="alert"><p>' . esc_html( $exception->getMessage() ) . '</p></div>';
			}
		}
		self::form();
		if ( ! $history ) {
			echo '<p>Здесь появятся срезы после первого импорта.</p>';
			return;
		}
		self::report( $history, $number );
		?>
		<details>
			<summary>Удаление истории</summary>
			<form method="post">
				<?php wp_nonce_field( 'ipa_delete', 'ipa_nonce_delete', false ); ?>
				<p><label><input type="checkbox" name="ipa_confirm" value="yes" required> Подтверждаю удаление всех срезов поиска и GEO без возможности восстановления из вкладки.</label></p>
				<button class="button" name="ipa_action" value="delete">Удалить всю историю</button>
			</form>
		</details>
		<?php
	}

	/**
	 * Validate the entire change before making one non-autoloaded write.
	 *
	 * @param array<string,Slice> $history Saved snapshots.
	 * @param int                 $number Page to display.
	 * @throws InvalidArgumentException Invalid submission or write failure.
	 */
	private static function submit( array &$history, int &$number ): string {
		$action = sanitize_text_field( wp_unslash( $_POST['ipa_action'] ?? '' ) );
		if ( ! current_user_can( 'manage_options' )
			|| ! in_array( $action, array( 'import', 'delete', 'page' ), true )
			|| ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST[ 'ipa_nonce_' . $action ] ?? '' ) ), 'ipa_' . $action ) ) {
			throw new InvalidArgumentException( 'Обновите страницу и повторите отправку формы.' );
		}
		if ( 'page' === $action ) {
			$number = (int) sanitize_text_field( wp_unslash( $_POST['ipa_number'] ?? '' ) );
			return '';
		}
		if ( 'delete' === $action ) {
			if ( 'yes' !== sanitize_text_field( wp_unslash( $_POST['ipa_confirm'] ?? '' ) ) ) {
				throw new InvalidArgumentException( 'История не удалена. Проверьте подтверждение.' );
			}
			return self::write( $history, null );
		}
		// Preserve CSV quoting, percent signs and whitespace until each field is validated.
		$csv = filter_var( wp_unslash( $_POST['ipa_csv'] ?? '' ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/^[^\x00-\x08\x0b\x0c\x0e-\x1f]*$/uD' ) ) );
		if ( ! is_string( $csv ) ) {
			throw new InvalidArgumentException( 'Ожидается текст CSV в UTF-8.' );
		}
		$batch = HS_IndexPilot_Analytics_CSV::parse(
			$csv,
			sanitize_text_field( wp_unslash( $_POST['ipa_source'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['ipa_date'] ?? '' ) ),
			sanitize_text_field( wp_unslash( $_POST['ipa_version'] ?? '' ) )
		);
		return self::write( $history, $batch );
	}

	/**
	 * Serialize imports and deletions. The initial display snapshot can predate another writer.
	 *
	 * @param array<string,Slice>      $history Stored slices.
	 * @param array<string,Slice>|null $batch Validated rows or null for a confirmed deletion.
	 * @throws InvalidArgumentException On contention or invalid data.
	 */
	private static function write( array &$history, ?array $batch ): string {
		global $wpdb;
		$lock = 'hs_ip_' . substr( hash( 'sha256', $wpdb->prefix . self::OPTION ), 0, 48 );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-scoped MariaDB lock, never cached.
		if ( '1' !== $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s,0)', $lock ) ) ) {
			throw new InvalidArgumentException( 'История обновляется. Повторите отправку через несколько секунд.' );
		}
		try {
			wp_cache_delete( self::OPTION, 'options' );
			wp_cache_delete( 'notoptions', 'options' );
			$history = get_option( self::OPTION, array() );
			if ( null !== $batch ) {
				return self::save( $history, $batch );
			}
			if ( ! delete_option( self::OPTION ) ) {
				throw new InvalidArgumentException( 'Не удалось удалить историю.' );
			}
			$history = array();
			return 'История удалена.';
		} finally {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Release only this connection's lease.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * Persist only actual changes.
	 *
	 * @param array<string,Slice> $history Stored slices.
	 * @param array<string,Slice> $batch New slices.
	 * @throws InvalidArgumentException Write failure.
	 */
	private static function save( array &$history, array $batch ): string {
		$next = self::merge( $history, $batch );
		if ( $next === $history ) {
			return 'Эти записи уже есть в истории.';
		}
		if ( ! update_option( self::OPTION, $next, false ) ) {
			throw new InvalidArgumentException( 'Не удалось сохранить импорт. Повторите попытку.' );
		}
		$history = $next;
		return 'Срезы сохранены: ' . count( $batch ) . '.';
	}

	/**
	 * Existing identities are corrected, never added twice.
	 *
	 * @param array<string,Slice> $history Stored slices.
	 * @param array<string,Slice> $batch New slices.
	 * @return array<string,Slice>
	 * @throws InvalidArgumentException Pilot limits.
	 */
	private static function merge( array $history, array $batch ): array {
		foreach ( $batch as $key => $slice ) {
			$slice['rows'] = array_replace( $history[ $key ]['rows'] ?? array(), $slice['rows'] );
			if ( isset( HS_IndexPilot_Analytics_CSV::GEO[ $slice['source'] ] ) && count( $slice['rows'] ) > 50 ) {
				throw new InvalidArgumentException( 'Допустимо до 50 вопросов в срезе GEO.' );
			}
			$history[ $key ] = $slice;
		}
		if ( count( $history ) > 500 || array_sum( array_map( 'count', array_column( $history, 'rows' ) ) ) > 20000 ) {
			throw new InvalidArgumentException( 'В истории помещается до 500 срезов и 20 000 записей. Сократите выборку.' );
		}
		return $history;
	}

	/** Explain the local import contract at the point of use. */
	private static function form(): void {
		?>
		<h2>Импорт аналитики</h2>
		<p>Вставьте одну выгрузку CSV в UTF-8 до 4 МиБ и 10 000 строк. Разделитель — запятая или точка с запятой. Не вставляйте персональные данные.</p>
		<details>
			<summary>Столбцы и правила измерения</summary>
			<p>Поиск — «Запрос», «Клики», «Показы». Подходит лист «Все запросы» с заголовком в первых четырёх строках. Без «Страницы» данные относятся ко всему домену.</p>
			<p>GEO — «Вопрос» (постоянный код латиницей, например choice), «Статус» (нет, ответ, упоминание или цитата), «Цитата» (URL только для цитаты), «Переходы» (целое число, без цитаты — 0).</p>
			<p>Дополнительно — «Дата» (ГГГГ-ММ-ДД), «Страна» или «Регион», «Устройство», «Страница». Используйте полные URL https://hs-manacost.ru/ без параметров и якорей.</p>
			<p>Сравнивайте одинаковые выборки и вопросы через 28 или 56 полных дней. В пределах среза повторный импорт обновляет совпавшие записи. Запросы сохраняются в виде кодов HMAC. История хранится до удаления администратором.</p>
		</details>
		<form method="post" autocomplete="off">
			<?php wp_nonce_field( 'ipa_import', 'ipa_nonce_import', false ); ?>
			<p><label for="ipa-source">Источник</label>
			<select id="ipa-source" name="ipa_source" required>
				<?php foreach ( HS_IndexPilot_Analytics_CSV::SEARCH + HS_IndexPilot_Analytics_CSV::GEO as $id => $label ) : ?>
					<option value="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select></p>
			<p><label for="ipa-date">Дата среза, если нет столбца «Дата»</label>
			<input id="ipa-date" type="date" name="ipa_date"></p>
			<p><label for="ipa-version">Версия разметки или SHA (обязательно)</label>
			<input id="ipa-version" name="ipa_version" maxlength="48" required></p>
			<p><label for="ipa-csv">Содержимое CSV с заголовком (обязательно)</label>
			<textarea class="large-text code" id="ipa-csv" name="ipa_csv" rows="5" spellcheck="false" required></textarea></p>
			<p><button class="button button-primary" name="ipa_action" value="import">Импортировать срезы</button></p>
		</form>
		<?php
	}

	/**
	 * Match only reviewed phrases against private query identifiers.
	 *
	 * @return array<string,string>
	 */
	private static function phrases(): array {
		$groups  = array_merge( HS_IndexPilot_Topics::QUERIES, array_column( HS_IndexPilot_Dictionary::rules(), 'queries' ) );
		$phrases = array();
		$salt    = wp_salt( 'auth' );
		foreach ( $groups as $group ) {
			foreach ( $group as $phrase ) {
				$id             = hash_hmac( 'sha256', mb_strtolower( $phrase, 'UTF-8' ), $salt );
				$phrases[ $id ] = $phrase;
			}
		}
		return $phrases;
	}

	/**
	 * Render bounded, independent slices without adding domain and URL totals.
	 *
	 * @param array<string,Slice> $history Stored snapshots.
	 * @param int                 $number Requested page.
	 */
	private static function report( array $history, int $number ): void {
		$phrases = self::phrases();
		uasort( $history, static fn( $a, $b ) => $b['date'] <=> $a['date'] );
		$pages  = (int) ceil( count( $history ) / 10 );
		$number = min( $pages, max( 1, $number ) );
		echo '<h2>Срезы по датам</h2><p>Доля упоминаний включает цитаты. Знаменатель — вся выборка вопросов, включая случаи без ответа.</p>';
		foreach ( array_slice( $history, ( $number - 1 ) * 10, 10 ) as $slice ) {
			$source   = $slice['source'];
			$provider = HS_IndexPilot_Analytics_CSV::SEARCH[ $source ] ?? HS_IndexPilot_Analytics_CSV::GEO[ $source ];
			echo '<h3>' . esc_html( $slice['date'] . ' · ' . $provider . ' · ' . $slice['version'] ) . '</h3>';
			echo '<p style="overflow-wrap:anywhere">' . esc_html( implode( ' · ', array( '' !== $slice['country'] ? $slice['country'] : 'Все регионы', '' !== $slice['device'] ? $slice['device'] : 'Все устройства', '' !== $slice['page'] ? $slice['page'] : 'Весь домен' ) ) ) . '</p>';
			if ( isset( HS_IndexPilot_Analytics_CSV::SEARCH[ $source ] ) ) {
				$clicks = array_sum( array_column( $slice['rows'], 'clicks' ) );
				$views  = array_sum( array_column( $slice['rows'], 'impressions' ) );
				$ctr    = $views ? number_format( 100 * $clicks / $views, 2, ',', '' ) . ' %' : '—';
				echo '<p>' . esc_html( 'Запросы: ' . count( $slice['rows'] ) . ' · Клики: ' . $clicks . ' · Показы: ' . $views . ' · CTR: ' . $ctr ) . '</p>';
				$matches = array_intersect_key( $phrases, $slice['rows'] );
				if ( $matches ) {
					echo '<details><summary>Фразы текущего словаря · клики из показов</summary><ul>';
					foreach ( $matches as $id => $phrase ) {
						$metrics = $slice['rows'][ $id ];
						if ( ! isset( $metrics['clicks'], $metrics['impressions'] ) ) {
							continue;
						}
						echo '<li>' . esc_html( $phrase . ' — ' . $metrics['clicks'] . ' из ' . $metrics['impressions'] ) . '</li>';
					}
					echo '</ul></details>';
				}
			} else {
				self::geo( $slice['rows'] );
			}
		}
		if ( $pages > 1 ) {
			echo '<form method="post"><input type="hidden" name="ipa_action" value="page">';
			wp_nonce_field( 'ipa_page', 'ipa_nonce_page', false );
			echo '<label for="ipa-number">Страница из ' . esc_html( (string) $pages ) . '</label> <input type="number" id="ipa-number" name="ipa_number" min="1" max="' . esc_attr( (string) $pages ) . '" value="' . esc_attr( (string) $number ) . '"> <button class="button">Показать</button></form>';
		}
	}

	/**
	 * Count citations and visits separately from unlinked mentions.
	 *
	 * @param array<string,array{clicks:int,impressions:int}|array{state:string,url:string,visits:int}> $rows Observations.
	 */
	private static function geo( array $rows ): void {
		$states    = array_count_values( array_column( $rows, 'state' ) );
		$citations = $states['цитата'] ?? 0;
		$mentions  = ( $states['упоминание'] ?? 0 ) + $citations;
		$share     = number_format( 100 * $mentions / count( $rows ), 2, ',', '' );
		$visits    = array_sum( array_column( $rows, 'visits' ) );
		echo '<p>' . esc_html( 'Упоминания: ' . $mentions . ' из ' . count( $rows ) . ' (' . $share . ' %) · Цитаты: ' . $citations . ' · Переходы: ' . $visits ) . '</p>';
		echo '<details><summary>Наблюдения GEO</summary><ul style="overflow-wrap:anywhere">';
		foreach ( $rows as $question => $record ) {
			echo '<li>' . esc_html( $question . ' · ' . implode( ' · ', $record ) ) . '</li>';
		}
		echo '</ul></details>';
	}
}
