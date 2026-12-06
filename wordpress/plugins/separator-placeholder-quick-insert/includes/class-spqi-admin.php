<?php
/**
 * Tools → Разделители и заглушки: sections and their images.
 *
 * @package SPQI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Settings screen. Every change is a nonce-protected POST to admin-post.php
 * followed by a redirect back with a short notice code.
 */
class SPQI_Admin {

	const PAGE_SLUG = 'spqi';

	/** Section operations accepted by the spqi_section handler. */
	const SECTION_OPS = array( 'create', 'rename', 'move-up', 'move-down', 'delete' );

	/** Hook the screen, its handlers and assets. */
	public function register() {
		add_action( 'admin_menu', array( $this, 'add_menu' ) );
		add_action( 'admin_post_spqi_save', array( $this, 'handle_save' ) );
		add_action( 'admin_post_spqi_section', array( $this, 'handle_section' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/** Tools → Разделители и заглушки. */
	public function add_menu() {
		add_management_page(
			__( 'Разделители и заглушки', 'spqi' ),
			__( 'Разделители и заглушки', 'spqi' ),
			SPQI_Store::CAPABILITY,
			self::PAGE_SLUG,
			array( $this, 'render_page' )
		);
	}

	/**
	 * Russian plural for "N изображений".
	 *
	 * @param int $n Count.
	 * @return string
	 */
	public static function images_label( $n ) {
		$n    = (int) $n;
		$mod  = $n % 10;
		$mod2 = $n % 100;
		if ( 1 === $mod && 11 !== $mod2 ) {
			/* translators: %d: number of images, singular (1, 21, 31…). */
			return sprintf( __( '%d изображение', 'spqi' ), $n );
		}
		if ( $mod >= 2 && $mod <= 4 && ( $mod2 < 12 || $mod2 > 14 ) ) {
			/* translators: %d: number of images, paucal (2–4, 22–24…). */
			return sprintf( __( '%d изображения', 'spqi' ), $n );
		}
		/* translators: %d: number of images, plural (0, 5–20, 25…). */
		return sprintf( __( '%d изображений', 'spqi' ), $n );
	}

	/**
	 * Assets for the settings screen only.
	 *
	 * @param string $hook Admin page hook suffix.
	 * @return void
	 */
	public function enqueue( $hook ) {
		if ( 'tools_page_' . self::PAGE_SLUG !== $hook ) {
			return;
		}
		wp_enqueue_media();
		wp_enqueue_script(
			'spqi-admin',
			SPQI_URL . 'assets/admin.js',
			array( 'jquery', 'jquery-ui-sortable' ),
			SPQI_VERSION,
			true
		);
		wp_enqueue_style(
			'spqi-admin',
			SPQI_URL . 'assets/admin.css',
			array(),
			SPQI_VERSION
		);
		wp_localize_script(
			'spqi-admin',
			'SPQI_ADMIN',
			array(
				'pickTitle'  => __( 'Добавить изображения в секцию', 'spqi' ),
				'pickButton' => __( 'Добавить выбранные', 'spqi' ),
				/* translators: %s: image title. */
				'removeAria' => __( 'Убрать «%s» из секции', 'spqi' ),
				/* translators: %s: image title. */
				'backAria'   => __( 'Сдвинуть «%s» назад', 'spqi' ),
				/* translators: %s: image title. */
				'fwdAria'    => __( 'Сдвинуть «%s» вперёд', 'spqi' ),
				/* translators: %s: image title. */
				'viewAria'   => __( 'Открыть «%s» крупно', 'spqi' ),
				'untitled'   => __( 'изображение', 'spqi' ),
				/* translators: 1: position, 2: total. */
				'moved'      => __( 'Изображение теперь на месте %1$d из %2$d.', 'spqi' ),
				'removed'    => __( 'Изображение убрано из секции. Сохраните изменения.', 'spqi' ),
				/* translators: %d: number of added images. */
				'added'      => __( 'Добавлено: %d. Сохраните изменения.', 'spqi' ),
				'dirty'      => __( 'Есть несохранённые изменения', 'spqi' ),
				'empty'      => __( 'В секции пока нет изображений. Нажмите «Добавить изображения» и выберите их в медиатеке.', 'spqi' ),
				'closeAria'  => __( 'Закрыть', 'spqi' ),
				'prevAria'   => __( 'Предыдущее', 'spqi' ),
				'nextAria'   => __( 'Следующее', 'spqi' ),
				'leave'      => __( 'Изменения в секции не сохранены.', 'spqi' ),
			)
		);
	}

	/**
	 * Section shown on the page; unknown keys fall back to the first built-in section.
	 *
	 * @return string
	 */
	private function current_tab() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation.
		$tab = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'separators';
		return SPQI_Store::is_section( $tab ) ? $tab : 'separators';
	}

	/**
	 * Notice for the code passed back after a POST.
	 *
	 * @return array{0: string, 1: string}|null Type and message.
	 */
	private function notice() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display-only code from our own redirect.
		$code = isset( $_GET['spqi_notice'] ) ? sanitize_key( wp_unslash( $_GET['spqi_notice'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Legacy success flag.
		if ( '' === $code && isset( $_GET['updated'] ) ) {
			$code = 'saved';
		}
		$messages = array(
			'saved'       => array( 'success', __( 'Изменения сохранены.', 'spqi' ) ),
			'merged'      => array( 'warning', __( 'Изменения сохранены. Пока страница была открыта, в секцию добавили изображения (например, из статьи) — они сохранены в конце списка.', 'spqi' ) ),
			'created'     => array( 'success', __( 'Секция добавлена. Теперь добавьте в неё изображения.', 'spqi' ) ),
			'renamed'     => array( 'success', __( 'Секция переименована.', 'spqi' ) ),
			'moved'       => array( 'success', __( 'Порядок секций изменён.', 'spqi' ) ),
			'deleted'     => array( 'success', __( 'Секция удалена. Изображения остались в медиатеке.', 'spqi' ) ),
			'empty-label' => array( 'error', __( 'Введите название секции.', 'spqi' ) ),
			'too-many'    => array( 'error', __( 'Достигнут предел числа секций.', 'spqi' ) ),
			'unknown'     => array( 'error', __( 'Секция не найдена — возможно, её уже удалили.', 'spqi' ) ),
		);
		return isset( $messages[ $code ] ) ? $messages[ $code ] : null;
	}

	/**
	 * Hidden fields of a section operation form.
	 *
	 * @param string $op  Operation.
	 * @param string $key Section key ('' for create).
	 * @return void
	 */
	private function section_fields( $op, $key ) {
		wp_nonce_field( 'create' === $op ? 'spqi_section_create' : 'spqi_section_' . $key );
		?>
		<input type="hidden" name="action" value="spqi_section">
		<input type="hidden" name="op" value="<?php echo esc_attr( $op ); ?>">
		<?php if ( '' !== $key ) : ?>
			<input type="hidden" name="key" value="<?php echo esc_attr( $key ); ?>">
		<?php endif; ?>
		<?php
	}

	/** Render the settings screen. */
	public function render_page() {
		if ( ! current_user_can( SPQI_Store::CAPABILITY ) ) {
			return;
		}
		$tab      = $this->current_tab();
		$sections = SPQI_Store::sections();
		$current  = SPQI_Store::section( $tab );
		$items    = SPQI_Store::get_items( $tab );
		$base     = admin_url( 'tools.php?page=' . self::PAGE_SLUG );
		$notice   = $this->notice();
		$customs  = array_values(
			array_filter(
				$sections,
				static function ( $section ) {
					return ! $section['builtin'];
				}
			)
		);
		$position = array_search( $tab, array_column( $customs, 'key' ), true );
		$action   = admin_url( 'admin-post.php' );
		?>
		<div class="wrap spqi-wrap">
			<h1 class="spqi-title"><?php esc_html_e( 'Разделители и заглушки', 'spqi' ); ?></h1>
			<p class="spqi-lead">
				<?php esc_html_e( 'Изображения для кнопки «Разделители и заглушки» в редакторе статей. Каждая секция — отдельная вкладка в окне вставки. Убрать изображение или удалить секцию можно без риска: файлы остаются в медиатеке и в статьях.', 'spqi' ); ?>
			</p>

			<?php if ( $notice ) : ?>
				<div class="notice notice-<?php echo esc_attr( $notice[0] ); ?> is-dismissible"><p><?php echo esc_html( $notice[1] ); ?></p></div>
			<?php endif; ?>

			<div class="spqi-layout">
				<nav class="spqi-nav" aria-labelledby="spqi-nav-title">
					<h2 class="spqi-nav__title" id="spqi-nav-title"><?php esc_html_e( 'Секции', 'spqi' ); ?></h2>
					<ul class="spqi-nav__list">
						<?php foreach ( $sections as $index => $section ) : ?>
							<?php if ( ! $section['builtin'] && ( 0 === $index || $sections[ $index - 1 ]['builtin'] ) ) : ?>
								<li class="spqi-nav__group" aria-hidden="true"><?php esc_html_e( 'Свои секции', 'spqi' ); ?></li>
							<?php endif; ?>
							<li>
								<a class="spqi-nav__link<?php echo $section['key'] === $tab ? ' is-current' : ''; ?>"
									href="<?php echo esc_url( add_query_arg( 'tab', $section['key'], $base ) ); ?>"
									<?php echo $section['key'] === $tab ? 'aria-current="page"' : ''; ?>>
									<span class="spqi-nav__label"><?php echo esc_html( $section['label'] ); ?></span>
									<span class="spqi-nav__count" aria-label="<?php echo esc_attr( self::images_label( $section['count'] ) ); ?>"><?php echo esc_html( (string) $section['count'] ); ?></span>
								</a>
							</li>
						<?php endforeach; ?>
					</ul>
					<form class="spqi-nav__add" method="post" action="<?php echo esc_url( $action ); ?>">
						<?php $this->section_fields( 'create', '' ); ?>
						<label class="spqi-nav__add-label" for="spqi-new-section"><?php esc_html_e( 'Новая секция', 'spqi' ); ?></label>
						<div class="spqi-nav__add-row">
							<input type="text" id="spqi-new-section" name="label" required
								maxlength="<?php echo esc_attr( (string) SPQI_Store::MAX_LABEL_LENGTH ); ?>"
								placeholder="<?php esc_attr_e( 'Например, Баннеры', 'spqi' ); ?>" autocomplete="off">
							<button type="submit" class="button spqi-button"><?php esc_html_e( 'Добавить', 'spqi' ); ?></button>
						</div>
					</form>
				</nav>

				<section class="spqi-panel" aria-labelledby="spqi-panel-title">
					<header class="spqi-panel__head">
						<div class="spqi-panel__heading">
							<h2 class="spqi-panel__title" id="spqi-panel-title"><?php echo esc_html( $current['label'] ); ?></h2>
							<p class="spqi-panel__meta">
								<?php echo esc_html( $current['builtin'] ? __( 'Встроенная секция', 'spqi' ) : __( 'Своя секция', 'spqi' ) ); ?>
								<span aria-hidden="true">·</span>
								<span id="spqi-count"><?php echo esc_html( self::images_label( count( $items ) ) ); ?></span>
							</p>
						</div>
						<?php if ( ! $current['builtin'] ) : ?>
							<div class="spqi-panel__actions">
								<button type="button" class="button" data-spqi-dialog="spqi-rename-dialog"><?php esc_html_e( 'Переименовать', 'spqi' ); ?></button>
								<button type="submit" class="button" form="spqi-move-up" <?php disabled( 0 === $position ); ?>><?php esc_html_e( 'Выше', 'spqi' ); ?></button>
								<button type="submit" class="button" form="spqi-move-down" <?php disabled( count( $customs ) - 1 === $position ); ?>><?php esc_html_e( 'Ниже', 'spqi' ); ?></button>
								<button type="button" class="button spqi-button-danger" data-spqi-dialog="spqi-delete-dialog"><?php esc_html_e( 'Удалить секцию', 'spqi' ); ?></button>
							</div>
						<?php endif; ?>
					</header>

					<form id="spqi-set-form" class="spqi-panel__body" method="post" action="<?php echo esc_url( $action ); ?>">
						<?php wp_nonce_field( 'spqi_save_' . $tab ); ?>
						<input type="hidden" name="action" value="spqi_save">
						<input type="hidden" name="tab" value="<?php echo esc_attr( $tab ); ?>">
						<input type="hidden" name="base_ids" value="<?php echo esc_attr( implode( ',', SPQI_Store::get_ids( $tab ) ) ); ?>">

						<div class="spqi-field">
							<label class="spqi-field__label" for="spqi-description"><?php esc_html_e( 'Подсказка для редактора', 'spqi' ); ?></label>
							<textarea id="spqi-description" name="description" rows="2" class="large-text" aria-describedby="spqi-description-help"
								placeholder="<?php esc_attr_e( 'Например: ставьте разделитель между крупными разделами гайда.', 'spqi' ); ?>"><?php echo esc_textarea( (string) $current['description'] ); ?></textarea>
							<p class="description" id="spqi-description-help"><?php esc_html_e( 'Показывается над изображениями этой вкладки в окне вставки.', 'spqi' ); ?></p>
						</div>

						<div class="spqi-toolbar">
							<button type="button" class="button spqi-button" id="spqi-add"><?php esc_html_e( 'Добавить изображения', 'spqi' ); ?></button>
							<p class="spqi-toolbar__hint"><?php esc_html_e( 'Порядок здесь — порядок во вкладке редактора. Перетащите изображение или сдвиньте его кнопками под ним.', 'spqi' ); ?></p>
						</div>

						<ul id="spqi-list" class="spqi-grid" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: section name. */ __( 'Изображения секции «%s»', 'spqi' ), $current['label'] ) ); ?>">
							<?php if ( empty( $items ) ) : ?>
								<li class="spqi-empty-state"><?php esc_html_e( 'В секции пока нет изображений. Нажмите «Добавить изображения» и выберите их в медиатеке.', 'spqi' ); ?></li>
							<?php endif; ?>
							<?php foreach ( $items as $item ) : ?>
								<?php $title = '' !== $item['title'] ? $item['title'] : __( 'изображение', 'spqi' ); ?>
								<li class="spqi-tile" data-id="<?php echo esc_attr( (string) $item['id'] ); ?>"
									data-full="<?php echo esc_url( $item['url'] ); ?>"
									data-title="<?php echo esc_attr( $title ); ?>">
									<button type="button" class="spqi-tile__view" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: image title. */ __( 'Открыть «%s» крупно', 'spqi' ), $title ) ); ?>">
										<img src="<?php echo esc_url( $item['thumb'] ); ?>" alt="" loading="lazy" decoding="async">
									</button>
									<span class="spqi-tile__tools">
										<button type="button" class="spqi-tile__tool" data-spqi-move="-1" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: image title. */ __( 'Сдвинуть «%s» назад', 'spqi' ), $title ) ); ?>"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M15 18l-6-6 6-6"/></svg></button>
										<button type="button" class="spqi-tile__tool" data-spqi-move="1" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: image title. */ __( 'Сдвинуть «%s» вперёд', 'spqi' ), $title ) ); ?>"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M9 6l6 6-6 6"/></svg></button>
										<button type="button" class="spqi-tile__tool spqi-tile__remove" aria-label="<?php echo esc_attr( sprintf( /* translators: %s: image title. */ __( 'Убрать «%s» из секции', 'spqi' ), $title ) ); ?>"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg></button>
									</span>
									<input type="hidden" name="ids[]" value="<?php echo esc_attr( (string) $item['id'] ); ?>">
								</li>
							<?php endforeach; ?>
						</ul>

						<div class="spqi-savebar">
							<button type="submit" class="button spqi-button"><?php esc_html_e( 'Сохранить изменения', 'spqi' ); ?></button>
							<span class="spqi-savebar__status" id="spqi-status" role="status" aria-live="polite"></span>
						</div>
					</form>

					<?php if ( ! $current['builtin'] ) : ?>
						<form id="spqi-move-up" method="post" action="<?php echo esc_url( $action ); ?>" hidden><?php $this->section_fields( 'move-up', $tab ); ?></form>
						<form id="spqi-move-down" method="post" action="<?php echo esc_url( $action ); ?>" hidden><?php $this->section_fields( 'move-down', $tab ); ?></form>

						<dialog class="spqi-dialog" id="spqi-rename-dialog" aria-labelledby="spqi-rename-title">
							<form method="post" action="<?php echo esc_url( $action ); ?>">
								<?php $this->section_fields( 'rename', $tab ); ?>
								<h2 class="spqi-dialog__title" id="spqi-rename-title"><?php esc_html_e( 'Переименовать секцию', 'spqi' ); ?></h2>
								<label class="spqi-field__label" for="spqi-rename-label"><?php esc_html_e( 'Название', 'spqi' ); ?></label>
								<input type="text" id="spqi-rename-label" name="label" class="widefat" required
									maxlength="<?php echo esc_attr( (string) SPQI_Store::MAX_LABEL_LENGTH ); ?>"
									value="<?php echo esc_attr( $current['label'] ); ?>" autocomplete="off">
								<div class="spqi-dialog__actions">
									<button type="submit" class="button spqi-button"><?php esc_html_e( 'Сохранить', 'spqi' ); ?></button>
									<button type="button" class="button" data-spqi-close><?php esc_html_e( 'Отмена', 'spqi' ); ?></button>
								</div>
							</form>
						</dialog>

						<dialog class="spqi-dialog" id="spqi-delete-dialog" aria-labelledby="spqi-delete-title" aria-describedby="spqi-delete-text">
							<form method="post" action="<?php echo esc_url( $action ); ?>">
								<?php $this->section_fields( 'delete', $tab ); ?>
								<h2 class="spqi-dialog__title" id="spqi-delete-title">
									<?php echo esc_html( sprintf( /* translators: %s: section name. */ __( 'Удалить секцию «%s»?', 'spqi' ), $current['label'] ) ); ?>
								</h2>
								<p id="spqi-delete-text">
									<?php
									if ( empty( $items ) ) {
										esc_html_e( 'Вкладка исчезнет из окна вставки. В секции нет изображений.', 'spqi' );
									} else {
										echo esc_html(
											sprintf(
												/* translators: %s: "N изображений". */
												__( 'Вкладка исчезнет из окна вставки. %s из этой секции останутся в медиатеке и в статьях — удаляется только сам список.', 'spqi' ),
												self::images_label( count( $items ) )
											)
										);
									}
									?>
								</p>
								<div class="spqi-dialog__actions">
									<button type="submit" class="button spqi-button-danger"><?php esc_html_e( 'Удалить секцию', 'spqi' ); ?></button>
									<button type="button" class="button" data-spqi-close autofocus><?php esc_html_e( 'Отмена', 'spqi' ); ?></button>
								</div>
							</form>
						</dialog>
					<?php endif; ?>
				</section>
			</div>
		</div>
		<?php
	}

	/**
	 * Redirect back to the page with a notice code.
	 *
	 * @param string $tab  Section to show.
	 * @param string $code Notice code.
	 * @return void
	 */
	private function back( $tab, $code ) {
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'        => self::PAGE_SLUG,
					'tab'         => $tab,
					'spqi_notice' => $code,
				),
				admin_url( 'tools.php' )
			)
		);
		exit;
	}

	/** Save the image list and hint of one section. */
	public function handle_save() {
		if ( ! current_user_can( SPQI_Store::CAPABILITY ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 'spqi' ), '', array( 'response' => 403 ) );
		}
		$tab = isset( $_POST['tab'] ) ? sanitize_key( wp_unslash( $_POST['tab'] ) ) : 'separators';
		check_admin_referer( 'spqi_save_' . $tab );
		if ( ! SPQI_Store::is_section( $tab ) ) {
			$this->back( 'separators', 'unknown' );
		}

		$ids = array();
		if ( isset( $_POST['ids'] ) && is_array( $_POST['ids'] ) ) {
			$ids = array_map( 'absint', wp_unslash( $_POST['ids'] ) );
		}
		// The list this page started from. Images added meanwhile elsewhere (the article lightbox, another
		// tab) are not in this form: keep them at the end instead of silently dropping them.
		$base = array();
		if ( isset( $_POST['base_ids'] ) && is_string( $_POST['base_ids'] ) ) {
			$base = array_filter( array_map( 'absint', explode( ',', sanitize_text_field( wp_unslash( $_POST['base_ids'] ) ) ) ) );
		}
		$added = isset( $_POST['base_ids'] ) ? array_values( array_diff( SPQI_Store::get_ids( $tab ), $base, $ids ) ) : array();
		SPQI_Store::set_ids( $tab, array_merge( $ids, $added ) );

		$desc = isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( $_POST['description'] ) ) : '';
		SPQI_Store::set_description( $tab, $desc );

		$this->back( $tab, array() === $added ? 'saved' : 'merged' );
	}

	/** Create, rename, move or delete a custom section. */
	public function handle_section() {
		if ( ! current_user_can( SPQI_Store::CAPABILITY ) ) {
			wp_die( esc_html__( 'Недостаточно прав.', 'spqi' ), '', array( 'response' => 403 ) );
		}
		$op  = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$key = isset( $_POST['key'] ) ? sanitize_key( wp_unslash( $_POST['key'] ) ) : '';
		if ( ! in_array( $op, self::SECTION_OPS, true ) ) {
			wp_die( esc_html__( 'Неизвестное действие.', 'spqi' ), '', array( 'response' => 400 ) );
		}
		check_admin_referer( 'create' === $op ? 'spqi_section_create' : 'spqi_section_' . $key );

		$label = isset( $_POST['label'] ) ? sanitize_text_field( wp_unslash( $_POST['label'] ) ) : '';
		if ( 'create' === $op ) {
			$result = SPQI_Store::create_section( $label );
			if ( is_wp_error( $result ) ) {
				$this->back( 'separators', 'spqi_too_many_sections' === $result->get_error_code() ? 'too-many' : 'empty-label' );
			}
			$this->back( (string) $result, 'created' );
		}

		if ( SPQI_Store::is_builtin( $key ) || ! SPQI_Store::is_section( $key ) ) {
			$this->back( 'separators', 'unknown' );
		}

		switch ( $op ) {
			case 'rename':
				$result = SPQI_Store::rename_section( $key, $label );
				$this->back( $key, is_wp_error( $result ) ? 'empty-label' : 'renamed' );
				break;
			case 'move-up':
			case 'move-down':
				SPQI_Store::move_section( $key, 'move-up' === $op ? -1 : 1 );
				$this->back( $key, 'moved' );
				break;
			default:
				SPQI_Store::delete_section( $key );
				$this->back( 'separators', 'deleted' );
		}
	}
}
