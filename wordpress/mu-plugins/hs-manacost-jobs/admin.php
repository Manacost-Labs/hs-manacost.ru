<?php
/**
 * Vacancy editing screens in wp-admin.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Metabox, category style fields and list columns.
 */
final class HS_Jobs_Admin {

	private const NONCE      = 'hs_jobs_save';
	private const TERM_NONCE = 'hs_jobs_term';
	private const FIELD      = 'hs_vacancy';

	/** Russian labels for the color safelist. */
	private const COLOR_LABELS = array(
		'gold'   => 'Золотой',
		'red'    => 'Красный',
		'purple' => 'Фиолетовый',
		'blue'   => 'Синий',
		'green'  => 'Зелёный',
		'navy'   => 'Тёмно-синий',
	);

	/** Russian labels for the icon safelist. */
	private const ICON_LABELS = array(
		'edit'   => 'Перо — тексты',
		'video'  => 'Видео',
		'design' => 'Палитра — дизайн',
		'dev'    => 'Код — разработка',
		'comm'   => 'Чат — сообщество',
		'star'   => 'Звезда — другое',
	);

	/** Hook registration. */
	public static function register(): void {
		$type = HS_Jobs_Model::POST_TYPE;
		$tax  = HS_Jobs_Model::TAXONOMY;
		add_action( 'admin_init', array( self::class, 'refresh_rewrites' ) );
		add_action( 'add_meta_boxes_' . $type, array( self::class, 'add_box' ) );
		add_action( 'save_post_' . $type, array( self::class, 'save' ), 10, 2 );
		add_filter( 'manage_' . $type . '_posts_columns', array( self::class, 'columns' ) );
		add_action( 'manage_' . $type . '_posts_custom_column', array( self::class, 'column' ), 10, 2 );
		add_action( $tax . '_add_form_fields', array( self::class, 'term_add_fields' ) );
		add_action( $tax . '_edit_form_fields', array( self::class, 'term_edit_fields' ) );
		add_action( 'created_' . $tax, array( self::class, 'save_term' ) );
		add_action( 'edited_' . $tax, array( self::class, 'save_term' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_filter( 'enter_title_here', array( self::class, 'title_placeholder' ), 10, 2 );
	}

	/** Flush rewrite rules once per permalink structure version, never on public requests. */
	public static function refresh_rewrites(): void {
		if ( get_option( 'hs_jobs_rewrite_version' ) === HS_Jobs_Model::REWRITE_VERSION || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		flush_rewrite_rules( false );
		update_option( 'hs_jobs_rewrite_version', HS_Jobs_Model::REWRITE_VERSION, false );
	}

	/** Styles only on vacancy screens. */
	public static function assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || ( HS_Jobs_Model::POST_TYPE !== $screen->post_type && ! str_ends_with( $screen->id, '_page_' . HS_Jobs_Applications_Admin::PAGE ) ) ) {
			return;
		}
		wp_enqueue_style( 'hs-manacost-jobs-admin', plugin_dir_url( __FILE__ ) . 'admin.css', array(), HS_Jobs_Render::VERSION );
	}

	/**
	 * Title placeholder.
	 *
	 * @param string  $text Default placeholder.
	 * @param WP_Post $post Post being edited.
	 */
	public static function title_placeholder( string $text, WP_Post $post ): string {
		return HS_Jobs_Model::POST_TYPE === $post->post_type ? 'Название вакансии, например «Автор гайдов по Полям сражений»' : $text;
	}

	/** Register the fields box. */
	public static function add_box(): void {
		add_meta_box( 'hs-vacancy-fields', 'Описание вакансии', array( self::class, 'box' ), HS_Jobs_Model::POST_TYPE, 'normal', 'high' );
	}

	/**
	 * Render the fields box.
	 *
	 * @param WP_Post $post Vacancy.
	 */
	public static function box( WP_Post $post ): void {
		$data = HS_Jobs_Model::sanitize( get_post_meta( $post->ID, HS_Jobs_Model::META, true ) );
		wp_nonce_field( self::NONCE, '_hs_jobs_nonce' );
		echo '<div class="hs-jobs-box">';
		self::section( 'Карточка в списке' );
		self::text( 'summary', 'Короткое описание', $data, 'Одна фраза под названием, до 220 символов.' );
		self::text( 'tags', 'Теги', array( 'tags' => implode( ', ', $data['tags'] ) ), 'Через запятую, до 6 штук: «Удалённо, Частичная занятость, Сдельно».' );
		self::flag( 'hot', 'Срочно', 'Показывать метку «Срочно» и поднимать вакансию выше остальных.', $data );
		self::section( 'Условия' );
		echo '<div class="hs-jobs-grid">';
		self::text( 'pay', 'Оплата', $data, 'Например «от 1 500 ₽». Пусто — покажем «Обсуждается».' );
		self::text( 'pay_unit', 'За что', $data, 'Например «за статью», «в месяц».' );
		self::text( 'format', 'Формат', $data, 'По умолчанию «Удалённо».' );
		self::text( 'load', 'Нагрузка', $data, 'Например «1–2 статьи в неделю».' );
		self::text( 'start', 'Старт', $data, 'По умолчанию «Сразу после тестового».' );
		self::employment( $data );
		echo '</div>';
		self::section( 'Описание', 'Каждый пункт с новой строки. Пустые разделы на странице не показываются.' );
		self::lines( 'tasks', 'Чем предстоит заниматься', $data );
		self::lines( 'requirements', 'Что мы ждём', $data );
		self::lines( 'bonus', 'Будет плюсом', $data );
		self::lines( 'offer', 'Что мы предлагаем', $data );
		self::examples( $data );
		self::section( 'Приём откликов' );
		self::date( $data );
		self::flag( 'closed', 'Набор закрыт', 'Вакансия пропадёт из списка, её страница покажет «Набор закрыт» и не будет индексироваться.', $data );
		echo '</div>';
	}

	/**
	 * Section heading.
	 *
	 * @param string $title Heading.
	 * @param string $help  Optional help text.
	 */
	private static function section( string $title, string $help = '' ): void {
		echo '<h3 class="hs-jobs-section">' . esc_html( $title ) . '</h3>';
		if ( '' !== $help ) {
			echo '<p class="description">' . esc_html( $help ) . '</p>';
		}
	}

	/**
	 * Single-line text input.
	 *
	 * @param string               $key   Field key.
	 * @param string               $label Label.
	 * @param array<string, mixed> $data  Values.
	 * @param string               $help  Help text.
	 */
	private static function text( string $key, string $label, array $data, string $help ): void {
		$id  = 'hs-vacancy-' . $key;
		$max = HS_Jobs_Model::TEXT_FIELDS[ $key ] ?? 300;
		printf(
			'<p class="hs-jobs-field"><label for="%1$s">%2$s</label><input type="text" class="widefat" id="%1$s" name="%3$s[%4$s]" value="%5$s" maxlength="%6$d" aria-describedby="%1$s-help"><span class="description" id="%1$s-help">%7$s</span></p>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( self::FIELD ),
			esc_attr( $key ),
			esc_attr( (string) ( $data[ $key ] ?? '' ) ),
			(int) $max,
			esc_html( $help )
		);
	}

	/**
	 * Textarea with one list item per line.
	 *
	 * @param string               $key   Field key.
	 * @param string               $label Label.
	 * @param array<string, mixed> $data  Values.
	 */
	private static function lines( string $key, string $label, array $data ): void {
		$id = 'hs-vacancy-' . $key;
		printf(
			'<p class="hs-jobs-field"><label for="%1$s">%2$s</label><textarea class="widefat" rows="4" id="%1$s" name="%3$s[%4$s]">%5$s</textarea></p>',
			esc_attr( $id ),
			esc_html( $label ),
			esc_attr( self::FIELD ),
			esc_attr( $key ),
			esc_textarea( implode( "\n", (array) $data[ $key ] ) )
		);
	}

	/**
	 * Example articles: links to site posts, one per line.
	 *
	 * @param array<string, mixed> $data Values.
	 */
	private static function examples( array $data ): void {
		printf(
			'<p class="hs-jobs-field"><label for="hs-vacancy-examples">Примеры статей</label><textarea class="widefat" rows="4" id="hs-vacancy-examples" name="%1$s[examples]" aria-describedby="hs-vacancy-examples-help">%2$s</textarea><span class="description" id="hs-vacancy-examples-help">%3$s</span></p>',
			esc_attr( self::FIELD ),
			esc_textarea( HS_Jobs_Examples::as_text( (array) $data['examples'] ) ),
			esc_html( 'Ссылки на статьи hs-manacost.ru или kolodahearthstone.com, каждая с новой строки, до ' . HS_Jobs_Examples::MAX . '. Название и обложку статьи с kolodahearthstone.com подтянем при сохранении. Другие сайты и неопубликованные статьи на странице не покажутся.' )
		);
	}

	/**
	 * Checkbox.
	 *
	 * @param string               $key   Field key.
	 * @param string               $label Label.
	 * @param string               $help  Help text.
	 * @param array<string, mixed> $data  Values.
	 */
	private static function flag( string $key, string $label, string $help, array $data ): void {
		printf(
			'<p class="hs-jobs-field is-flag"><label><input type="checkbox" name="%1$s[%2$s]" value="1"%3$s> %4$s</label><span class="description">%5$s</span></p>',
			esc_attr( self::FIELD ),
			esc_attr( $key ),
			checked( ! empty( $data[ $key ] ), true, false ),
			esc_html( $label ),
			esc_html( $help )
		);
	}

	/**
	 * Employment type for search engines (Google Jobs).
	 *
	 * @param array<string, mixed> $data Values.
	 */
	private static function employment( array $data ): void {
		$options = '<option value="">Не указана</option>';
		foreach ( HS_Jobs_Model::EMPLOYMENT as $key => $label ) {
			$options .= '<option value="' . esc_attr( $key ) . '"' . selected( $data['employment'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		printf(
			'<p class="hs-jobs-field"><label for="hs-vacancy-employment">Занятость</label><select id="hs-vacancy-employment" name="%1$s[employment]" aria-describedby="hs-vacancy-employment-help">%2$s</select><span class="description" id="hs-vacancy-employment-help">Для поиска вакансий в Google. На странице не показывается.</span></p>',
			esc_attr( self::FIELD ),
			$options // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		);
	}

	/**
	 * Closing date input.
	 *
	 * @param array<string, mixed> $data Values.
	 */
	private static function date( array $data ): void {
		printf(
			'<p class="hs-jobs-field"><label for="hs-vacancy-until">Принимать отклики до</label><input type="date" id="hs-vacancy-until" name="%1$s[until]" value="%2$s" aria-describedby="hs-vacancy-until-help"><span class="description" id="hs-vacancy-until-help">Включительно. Пусто — без срока.</span></p>',
			esc_attr( self::FIELD ),
			esc_attr( (string) $data['until'] )
		);
	}

	/**
	 * Save the fields box.
	 *
	 * @param int     $post_id Vacancy ID.
	 * @param WP_Post $post    Vacancy.
	 */
	public static function save( int $post_id, WP_Post $post ): void {
		if ( wp_is_post_autosave( $post_id ) || wp_is_post_revision( $post_id ) || HS_Jobs_Model::POST_TYPE !== $post->post_type ) {
			return;
		}
		$nonce = isset( $_POST['_hs_jobs_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_hs_jobs_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		$raw = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized field by field in HS_Jobs_Model::sanitize().
		update_post_meta( $post_id, HS_Jobs_Model::META, wp_slash( HS_Jobs_Model::sanitize( $raw ) ) );
	}

	/**
	 * List table columns.
	 *
	 * @param array<string, string> $columns Columns.
	 * @return array<string, string>
	 */
	public static function columns( array $columns ): array {
		$date = $columns['date'] ?? null;
		unset( $columns['date'] );
		$columns['hs_pay']    = 'Оплата';
		$columns['hs_status'] = 'Приём откликов';
		$columns['hs_views']  = 'Просмотры';
		$columns['hs_apps']   = 'Отклики';
		if ( null !== $date ) {
			$columns['date'] = $date;
		}
		return $columns;
	}

	/**
	 * List table cell.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Vacancy ID.
	 */
	public static function column( string $column, int $post_id ): void {
		if ( 'hs_views' === $column ) {
			echo esc_html( number_format_i18n( HS_Jobs_Model::views( $post_id ) ) );
			return;
		}
		if ( 'hs_apps' === $column ) {
			$counts = HS_Jobs_Applications::vacancy_counts()[ $post_id ] ?? array(
				'total' => 0,
				'new'   => 0,
			);
			if ( 0 === $counts['total'] ) {
				echo '<span aria-hidden="true">—</span><span class="screen-reader-text">Нет откликов</span>';
				return;
			}
			echo '<a href="' . esc_url( HS_Jobs_Applications_Admin::url( array( 'vacancy' => $post_id ) ) ) . '">' . esc_html( number_format_i18n( $counts['total'] ) ) . '</a>';
			if ( $counts['new'] > 0 ) {
				echo ' <span class="hs-jobs-state is-new">+' . esc_html( number_format_i18n( $counts['new'] ) . ' ' . HS_Jobs_List::plural( $counts['new'], 'новый', 'новых', 'новых' ) ) . '</span>';
			}
			return;
		}
		$data = HS_Jobs_Model::fields( $post_id );
		if ( 'hs_pay' === $column ) {
			echo esc_html( '' !== $data['pay'] ? trim( $data['pay'] . ' ' . $data['pay_unit'] ) : 'Обсуждается' );
			return;
		}
		if ( 'hs_status' !== $column ) {
			return;
		}
		$open  = HS_Jobs_Model::is_open( $data, HS_Jobs_Model::today() );
		$label = $open ? 'Открыта' : 'Закрыта';
		if ( $open && '' !== $data['until'] ) {
			$until  = DateTimeImmutable::createFromFormat( '!Y-m-d', $data['until'], wp_timezone() );
			$label .= $until ? ' до ' . wp_date( 'j F Y', $until->getTimestamp() ) : '';
		}
		echo '<span class="hs-jobs-state ' . ( $open ? 'is-open' : 'is-closed' ) . '">' . esc_html( $label ) . '</span>';
		if ( $data['hot'] && $open ) {
			echo ' <span class="hs-jobs-state is-hot">Срочно</span>';
		}
	}

	/** Style fields on the «add category» form. */
	public static function term_add_fields(): void {
		wp_nonce_field( self::TERM_NONCE, '_hs_jobs_term_nonce' );
		$style = HS_Jobs_Model::sanitize_style( array() );
		echo '<div class="form-field">' . self::color_select( $style['color'] ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in builder.
		echo '<div class="form-field">' . self::icon_select( $style['icon'] ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in builder.
		echo '<div class="form-field">' . self::order_input( 0 ) . '</div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in builder.
	}

	/**
	 * Style fields on the «edit category» form.
	 *
	 * @param WP_Term $term Category.
	 */
	public static function term_edit_fields( WP_Term $term ): void {
		$style = HS_Jobs_Model::sanitize_style( get_term_meta( $term->term_id, HS_Jobs_Model::TERM_META, true ) );
		wp_nonce_field( self::TERM_NONCE, '_hs_jobs_term_nonce' );
		foreach ( array( self::color_select( $style['color'] ), self::icon_select( $style['icon'] ), self::order_input( $style['order'] ) ) as $field ) {
			echo '<tr class="form-field"><td colspan="2">' . $field . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped in builder.
		}
	}

	/**
	 * Color select markup.
	 *
	 * @param string $current Selected key.
	 */
	private static function color_select( string $current ): string {
		$options = '';
		foreach ( self::COLOR_LABELS as $key => $label ) {
			$options .= '<option value="' . esc_attr( $key ) . '"' . selected( $current, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return '<label for="hs-vacancy-color">Цвет</label><select id="hs-vacancy-color" name="hs_vacancy_style[color]">' . $options . '</select><p class="description">Цвет полосы, иконки и заголовка категории на странице вакансий.</p>';
	}

	/**
	 * Icon select markup.
	 *
	 * @param string $current Selected key.
	 */
	private static function icon_select( string $current ): string {
		$options = '';
		foreach ( self::ICON_LABELS as $key => $label ) {
			$options .= '<option value="' . esc_attr( $key ) . '"' . selected( $current, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		return '<label for="hs-vacancy-icon">Иконка</label><select id="hs-vacancy-icon" name="hs_vacancy_style[icon]">' . $options . '</select>';
	}

	/**
	 * Order input markup.
	 *
	 * @param int $order Current order.
	 */
	private static function order_input( int $order ): string {
		return '<label for="hs-vacancy-order">Порядок</label><input type="number" id="hs-vacancy-order" name="hs_vacancy_style[order]" value="' . esc_attr( (string) $order ) . '" min="-999" max="999" step="1"><p class="description">Категории с меньшим числом показываются выше.</p>';
	}

	/**
	 * Save category style.
	 *
	 * @param int $term_id Category ID.
	 */
	public static function save_term( int $term_id ): void {
		$nonce = isset( $_POST['_hs_jobs_term_nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['_hs_jobs_term_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::TERM_NONCE ) || ! current_user_can( HS_Jobs_Model::CAP ) ) {
			return;
		}
		$raw = isset( $_POST['hs_vacancy_style'] ) && is_array( $_POST['hs_vacancy_style'] ) ? wp_unslash( $_POST['hs_vacancy_style'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- safelisted in HS_Jobs_Model::sanitize_style().
		update_term_meta( $term_id, HS_Jobs_Model::TERM_META, wp_slash( HS_Jobs_Model::sanitize_style( $raw ) ) );
	}
}
