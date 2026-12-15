<?php
/**
 * Reviewed IndexPilot taxonomy dictionary.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Replace a complete dictionary after review. Keep one previous snapshot.
 *
 * @phpstan-type Row array{categories:list<int>,tags:list<int>,topic:string,hub:string,queries:list<string>,questions:list<string>,intent:string,synonyms:list<string>,format:string,priority?:int}
 * @phpstan-type Snapshot array{version:int,owner:int,date:string,rows:array<string,Row>}
 */
final class HS_IndexPilot_Dictionary {
	private const MAX_BYTES = 524288;

	private const LABELS = array(
		'categories' => 'ID рубрик',
		'tags'       => 'ID меток',
		'topic'      => 'Тема',
		'hub'        => 'Раздел',
		'queries'    => 'Запросы',
		'questions'  => 'Вопросы',
		'intent'     => 'Намерение',
		'synonyms'   => 'Синонимы',
		'format'     => 'Формат',
		'priority'   => 'Приоритет',
	);
	private const OPTION = 'hs_indexpilot_dictionary';
	private const FLAGS  = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

	/**
	 * Resolver input excludes private review metadata.
	 *
	 * @return list<array<string,mixed>>
	 */
	public static function rules(): array {
		$rules = array();
		foreach ( self::snapshot()['rows'] as $row ) {
			unset( $row['format'] );
			$rules[] = $row;
		}
		return $rules;
	}

	/**
	 * Read a bounded snapshot without querying taxonomies on public requests.
	 *
	 * @param string $slot Snapshot to load.
	 * @return Snapshot
	 */
	private static function snapshot( string $slot = 'current' ): array {
		$state = get_option( self::OPTION, array() );
		$item  = is_array( $state ) ? $state[ $slot ] ?? null : null;
		$empty = array(
			'version' => 0,
			'owner'   => 0,
			'date'    => '',
			'rows'    => array(),
		);
		if ( ! is_array( $item ) || ! is_int( $item['version'] ?? null ) || ! is_int( $item['owner'] ?? null ) || ! is_string( $item['date'] ?? null ) || ! is_string( $item['json'] ?? null ) ) {
			return $empty;
		}
		// Topic and hub can be requested separately. Reuse only identical stored JSON.
		static $last_json = null;
		static $rows      = array();
		if ( $last_json !== $item['json'] ) {
			try {
				$rows = self::parse( $item['json'], false );
			} catch ( InvalidArgumentException ) {
				return $empty;
			}
			$last_json = $item['json'];
		}
		return array(
			'version' => $item['version'],
			'owner'   => $item['owner'],
			'date'    => $item['date'],
			'rows'    => $rows,
		);
	}

	/**
	 * Validate plain text without silently changing editorial meaning.
	 *
	 * @param mixed  $value Imported value.
	 * @param string $field Field label.
	 * @throws InvalidArgumentException При ошибке проверки или записи.
	 */
	private static function phrase( mixed $value, string $field ): string {
		if ( ! is_string( $value ) || '' === trim( $value ) || strlen( $value ) > 512 || sanitize_text_field( $value ) !== $value || preg_match( '/[\x00-\x1f<>]/', $value ) ) {
			throw new InvalidArgumentException( 'Проверьте текст поля ' . esc_html( $field ) );
		}
		return $value;
	}

	/**
	 * Validate and deduplicate phrases, retaining editorial order.
	 *
	 * @param mixed  $values Imported list.
	 * @param string $field  Field label.
	 * @return list<string>
	 * @throws InvalidArgumentException При ошибке проверки или записи.
	 */
	private static function phrases( mixed $values, string $field ): array {
		if ( ! is_array( $values ) || count( $values ) > 30 ) {
			throw new InvalidArgumentException( 'Нужен список до 30 строк в поле ' . esc_html( $field ) );
		}
		$result = array();
		foreach ( $values as $value ) {
			$result[] = self::phrase( $value, $field );
		}
		return array_values( array_unique( $result ) );
	}

	/**
	 * IDs must belong to the selected taxonomy. Exclude the service tag.
	 *
	 * @param mixed  $values   Imported IDs.
	 * @param string $taxonomy WordPress taxonomy.
	 * @param bool   $verify   Check current terms during preview and commit.
	 * @return list<int>
	 * @throws InvalidArgumentException При ошибке проверки или записи.
	 */
	private static function ids( mixed $values, string $taxonomy, bool $verify ): array {
		if ( ! is_array( $values ) || count( $values ) > 10 ) {
			throw new InvalidArgumentException( 'Укажите список до 10 ID для ' . esc_html( $taxonomy ) );
		}
		$ids = array();
		foreach ( $values as $id ) {
			if ( ! is_int( $id ) || $id < 1 ) {
				throw new InvalidArgumentException( 'ID должен быть положительным целым числом.' );
			}
			if ( $verify ) {
				$term = get_term( $id, $taxonomy );
				if ( ! $term instanceof WP_Term || ( 'post_tag' === $taxonomy && 'home' === $term->slug ) ) {
					throw new InvalidArgumentException( 'Недоступный термин ' . esc_html( $taxonomy . ' #' . $id ) );
				}
			}
			$ids[ $id ] = $id;
		}
		sort( $ids, SORT_NUMERIC );
		return $ids;
	}

	/**
	 * Treat a missing priority as zero, but reject explicit nulls and numeric strings.
	 *
	 * @param stdClass $item JSON object.
	 * @throws InvalidArgumentException Invalid priority.
	 */
	private static function priority( stdClass $item ): int {
		$priority = property_exists( $item, 'priority' ) ? $item->priority : 0;
		if ( ! is_int( $priority ) || $priority < 0 || $priority > 10000 ) {
			throw new InvalidArgumentException( 'Приоритет должен быть целым числом от 0 до 10000.' );
		}
		return $priority;
	}

	/**
	 * Validate one exact schema.
	 *
	 * @param mixed $item   JSON object.
	 * @param bool  $verify Check term existence.
	 * @return Row
	 * @throws InvalidArgumentException При ошибке проверки или записи.
	 */
	private static function row( mixed $item, bool $verify ): array {
		if ( ! $item instanceof stdClass || array_diff_key( (array) $item, self::LABELS ) ) {
			throw new InvalidArgumentException( 'Используйте только поля из примера.' );
		}
		$categories = self::ids( $item->categories ?? null, 'category', $verify );
		$tags       = self::ids( $item->tags ?? null, 'post_tag', $verify );
		if ( ! $categories && ! $tags ) {
			throw new InvalidArgumentException( 'Укажите хотя бы одну рубрику или метку.' );
		}
		$hub = self::phrase( $item->hub ?? null, 'hub' );
		if ( ! preg_match( '~^/(?:[\p{L}\p{N}_-]+/)*[\p{L}\p{N}_-]+/?$~uD', $hub ) ) {
			throw new InvalidArgumentException( 'Укажите локальный путь к разделу, например /hearthstone-top-decks/.' );
		}
		$row      = array(
			'categories' => $categories,
			'tags'       => $tags,
			'topic'      => self::phrase( $item->topic ?? null, 'topic' ),
			'hub'        => $hub,
			'queries'    => self::phrases( $item->queries ?? null, 'queries' ),
			'questions'  => self::phrases( $item->questions ?? null, 'questions' ),
			'intent'     => self::phrase( $item->intent ?? null, 'intent' ),
			'synonyms'   => self::phrases( $item->synonyms ?? null, 'synonyms' ),
			'format'     => self::phrase( $item->format ?? null, 'format' ),
		);
		$priority = self::priority( $item );
		if ( $priority ) {
			$row['priority'] = $priority;
		}
		return $row;
	}

	/**
	 * Stable identity by taxonomy sets, independent of JSON order.
	 *
	 * @param string $json   Full replacement.
	 * @param bool   $verify Check term existence.
	 * @return array<string,Row>
	 * @throws InvalidArgumentException При ошибке проверки или записи.
	 */
	private static function parse( string $json, bool $verify ): array {
		$items = strlen( $json ) <= self::MAX_BYTES ? json_decode( $json, false, 6 ) : null;
		if ( ! is_array( $items ) || count( $items ) > 256 ) {
			throw new InvalidArgumentException( 'Нужен массив JSON до 256 правил и 512 КиБ.' );
		}
		$rows = array();
		foreach ( $items as $index => $item ) {
			try {
				$row = self::row( $item, $verify );
			} catch ( InvalidArgumentException $error ) {
				throw new InvalidArgumentException( 'Правило ' . esc_html( ( $index + 1 ) . '. ' . $error->getMessage() ) );
			}
			$key = implode( ',', $row['categories'] ) . ':' . implode( ',', $row['tags'] );
			if ( isset( $rows[ $key ] ) ) {
				throw new InvalidArgumentException( 'Повтор сочетания рубрик и меток ' . esc_html( $key ) );
			}
			$rows[ $key ] = $row;
		}
		ksort( $rows );
		return $rows;
	}

	/**
	 * Validate import terms against this site using the same schema as the admin form.
	 *
	 * @param string $json Complete dictionary.
	 * @throws InvalidArgumentException Invalid rule or unavailable term.
	 */
	public static function validated_json( string $json ): string {
		return self::encode( self::parse( $json, true ) );
	}

	/** Check both taxonomy capability mappings, including custom mappings. */
	private static function allowed(): bool {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		foreach ( array( 'category', 'post_tag' ) as $name ) {
			$taxonomy = get_taxonomy( $name );
			if ( ! $taxonomy || ! current_user_can( $taxonomy->cap->manage_terms ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Bind the confirmation to the exact candidate and base version.
	 *
	 * @param string $action Form action.
	 * @param int    $version Current version.
	 * @param string $json Canonical candidate.
	 * @throws InvalidArgumentException При ошибке проверки или записи.
	 */
	private static function purpose( string $action, int $version, string $json ): string {
		return match ( $action ) {
			'preview' => 'hs_dict_preview',
			'undo'    => 'hs_dict_undo_' . $version,
			'apply'   => 'hs_dict_apply_' . $version . '_' . hash( 'sha256', $json ),
			default   => throw new InvalidArgumentException( 'Неизвестное действие.' ),
		};
	}

	/**
	 * Only confirmation writes, using one non-autoloaded option.
	 *
	 * @phpstan-param Snapshot $current
	 * @param array  $current Active snapshot.
	 * @param string $input   Submitted JSON for redisplay.
	 * @throws InvalidArgumentException При ошибке проверки или записи.
	 */
	private static function submit( array $current, string &$input ): void {
		$action  = isset( $_POST['hs_dict_action'] ) && is_string( $_POST['hs_dict_action'] ) ? sanitize_text_field( wp_unslash( $_POST['hs_dict_action'] ) ) : '';
		$nonce   = isset( $_POST['hs_dict_nonce'] ) && is_string( $_POST['hs_dict_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['hs_dict_nonce'] ) ) : '';
		$version = $current['version'];
		// JSON is validated field by field by parse(). Sanitizing the whole document would silently change it.
		$raw = isset( $_POST['hs_dict_json'] ) && is_string( $_POST['hs_dict_json'] ) ? wp_unslash( $_POST['hs_dict_json'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		if ( ! self::allowed() || ! wp_verify_nonce( $nonce, self::purpose( $action, $version, $raw ) ) ) {
			throw new InvalidArgumentException( 'Подтверждение устарело. Сверьте текущий словарь и повторите просмотр.' );
		}
		if ( strlen( $raw ) > self::MAX_BYTES ) {
			throw new InvalidArgumentException( 'Уменьшите файл до 512 КиБ.' );
		}
		$input = 'undo' === $action ? self::encode( self::snapshot( 'previous' )['rows'] ) : $raw;
		$rows  = self::parse( $input, true );
		if ( $rows === $current['rows'] ) {
			echo '<p role="status">Изменений нет.</p>';
			return;
		}
		$json = self::encode( $rows );
		if ( 'apply' !== $action ) {
			self::diff( $current['rows'], $rows );
			self::form( 'apply', $version, $json, 'Подтвердить замену словаря' );
			return;
		}
		$next            = array(
			'version' => $version + 1,
			'owner'   => get_current_user_id(),
			'date'    => current_time( 'mysql' ),
			'json'    => $json,
		);
		$current['json'] = self::encode( $current['rows'] );
		unset( $current['rows'] );
		if ( ! update_option(
			self::OPTION,
			array(
				'current'  => $next,
				'previous' => $current,
			),
			false
		) ) {
			throw new InvalidArgumentException( 'Не удалось сохранить словарь. Повторите просмотр.' );
		}
		echo '<p role="status">Словарь сохранён.</p>';
		$input = '';
	}

	/**
	 * Encode canonical rows for round trips.
	 *
	 * @param array<string,Row> $rows Rules.
	 */
	private static function encode( array $rows ): string {
		return (string) wp_json_encode( array_values( $rows ), self::FLAGS );
	}

	/**
	 * Show only changed fields. The heading identifies category IDs and tag IDs.
	 *
	 * @param array<string,Row> $before Active rows.
	 * @param array<string,Row> $after  Candidate rows.
	 */
	private static function diff( array $before, array $after ): void {
		echo '<h3>Изменения после замены словаря</h3><p>В скобках указаны ID рубрик и меток через двоеточие.</p>';
		foreach ( $before + $after as $key => $row ) {
			if ( isset( $after[ $key ], $before[ $key ] ) && $row === $after[ $key ] ) {
				continue;
			}
			$label = match ( true ) {
				! isset( $before[ $key ] ) => 'Добавлено',
				! isset( $after[ $key ] ) => 'Удалено',
				default => 'Изменено',
			};
			echo '<h4>' . esc_html( $label . ' — ' . $row['topic'] . ' (' . $key . ')' ) . '</h4>';
			foreach ( self::LABELS as $field => $title ) {
				$old = $before[ $key ][ $field ] ?? null;
				$new = $after[ $key ][ $field ] ?? null;
				if ( $old !== $new ) {
					echo '<p><strong>' . esc_html( $title ) . '</strong> ';
					if ( null !== $old ) {
						echo 'Было <del>' . esc_html( (string) wp_json_encode( $old, self::FLAGS ) ) . '</del> ';
					}
					if ( null !== $new ) {
						echo 'Станет <ins>' . esc_html( (string) wp_json_encode( $new, self::FLAGS ) ) . '</ins>';
					}
					echo '</p>';
				}
			}
		}
	}

	/**
	 * Keep confirmation separate from the editable preview form.
	 *
	 * @param string $action  Form action.
	 * @param int    $version Current version.
	 * @param string $json    Candidate.
	 * @param string $label   Button text.
	 */
	private static function form( string $action, int $version, string $json, string $label ): void {
		echo '<form method="post">';
		echo '<input type="hidden" name="hs_dict_nonce" value="' . esc_attr( wp_create_nonce( self::purpose( $action, $version, $json ) ) ) . '">';
		echo '<input type="hidden" name="hs_dict_action" value="' . esc_attr( $action ) . '">';
		if ( 'preview' === $action ) {
			echo '<p><label for="hs-dict">Полный словарь в формате JSON</label></p>';
			echo '<textarea class="large-text code" id="hs-dict" name="hs_dict_json" rows="16" required aria-describedby="hs-dict-help">' . esc_textarea( $json ) . '</textarea>';
			echo '<p id="hs-dict-help">До 256 правил и 512 КиБ. Укажите числовые ID рубрик и меток. Необязательный приоритет от 0 до 10000 учитывается при равном числе ID. Проверьте формат игры, намерение, запросы, вопросы, синонимы и путь. Пропущенные правила будут удалены. Для очистки укажите [].</p>';
		} elseif ( 'apply' === $action ) {
			echo '<textarea hidden name="hs_dict_json">' . esc_textarea( $json ) . '</textarea>';
		}
		$class = 'undo' === $action ? 'button' : 'button button-primary';
		echo '<p><button class="' . esc_attr( $class ) . '" type="submit">' . esc_html( $label ) . '</button></p></form>';
	}

	/** Render inside the IndexPilot admin tab, including POST responses. */
	public static function render(): void {
		if ( ! self::allowed() ) {
			echo '<p role="alert">Недостаточно прав для управления словарём.</p>';
			return;
		}
		echo '<section style="overflow-wrap:anywhere"><h2>Словарь рубрик и меток</h2>';
		$current = self::snapshot();
		$input   = '';
		if ( 'POST' === sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ?? '' ) ) ) {
			try {
				self::submit( $current, $input );
				$current = self::snapshot();
			} catch ( InvalidArgumentException $error ) {
				echo '<p role="alert">' . esc_html( $error->getMessage() ) . '</p>';
			}
		}
		$version = $current['version'];
		if ( $version ) {
			echo '<p>' . esc_html( 'Версия ' . $version . ' · Проверил пользователь #' . $current['owner'] . ' · ' . $current['date'] ) . '</p>';
			self::form( 'undo', $version, '', 'Проверить отмену версии ' . $version );
		} else {
			echo '<p>Словарь пуст. Замените ID в примере на действующие ID сайта.</p>';
		}
		echo '<details><summary>Пример правила</summary><p><code>[{"categories":[11],"tags":[21],"topic":"Колоды Жреца","hub":"/hearthstone-top-decks/zhrec/","queries":["колода жреца"],"questions":["Как выбрать колоду?"],"intent":"Выбор колоды","synonyms":["Прист"],"format":"Стандарт","priority":0}]</code></p></details>';
		$json = (string) wp_json_encode( array_values( $current['rows'] ), self::FLAGS | JSON_PRETTY_PRINT );
		if ( strlen( $json ) > self::MAX_BYTES ) {
			$json = self::encode( $current['rows'] );
		}
		self::form( 'preview', $version, '' === $input ? $json : $input, 'Посмотреть изменения' );
		echo '</section>';
	}
}
