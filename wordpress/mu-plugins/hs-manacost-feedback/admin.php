<?php
/**
 * «Обратная связь» in wp-admin: list, message card with attachments, status workflow, notes and the e-mail alert.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens. Every action checks the capability and a nonce.
 */
final class HS_Feedback_Admin {

	public const PAGE = HS_Feedback::ADMIN_PAGE;

	/**
	 * New messages, counted once per request for the menu counter.
	 *
	 * @var int
	 */
	private static int $new = 0;

	/** Hook registration. */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_post_hs_feedback_save', array( self::class, 'save_message' ) );
		add_action( 'admin_post_hs_feedback_delete', array( self::class, 'delete_message' ) );
		add_action( 'admin_post_hs_feedback_notify', array( self::class, 'save_notify' ) );
		add_action( 'admin_post_hs_feedback_file', array( self::class, 'file' ) );
	}

	/**
	 * Admin URL of the feedback screen.
	 *
	 * @param array<string, int|string> $args Query arguments.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg( array_merge( array( 'page' => self::PAGE ), $args ), admin_url( 'admin.php' ) );
	}

	/** Top-level menu with a counter of new messages. */
	public static function menu(): void {
		if ( ! current_user_can( HS_Feedback::CAP ) ) {
			return;
		}
		self::$new = HS_Feedback::status_counts()['new'];
		$bubble    = self::$new > 0 ? ' <span class="awaiting-mod count-' . self::$new . '"><span class="pending-count">' . number_format_i18n( self::$new ) . '</span></span>' : '';
		$hook      = (string) add_menu_page( 'Обратная связь', 'Обратная связь' . $bubble, HS_Feedback::CAP, self::PAGE, array( self::class, 'render' ), 'dashicons-feedback', 26 );
		add_action( 'load-' . $hook, array( self::class, 'load' ) );
	}

	/** Before output: styles, bulk actions and marking an opened new message as read. */
	public static function load(): void {
		if ( ! current_user_can( HS_Feedback::CAP ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		HS_Feedback::install();
		wp_enqueue_style( 'hs-manacost-feedback-admin', plugin_dir_url( __FILE__ ) . 'admin.css', array(), HS_Feedback_Render::VERSION );
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only routing; writes below verify nonces.
		$id = isset( $_GET['message'] ) ? absint( $_GET['message'] ) : 0;
		if ( $id > 0 ) {
			$row = HS_Feedback::get( $id );
			if ( $row && 'new' === $row['status'] ) {
				HS_Feedback::update( array( $id ), array( 'status' => 'seen' ) );
			}
			return;
		}
		// The filter and search buttons submit the same form: like core, they never run a bulk action.
		if ( ! empty( $_REQUEST['filter_action'] ) || ( isset( $_REQUEST['s'] ) && empty( $_REQUEST['ids'] ) ) ) {
			return;
		}
		$action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';
		if ( '' === $action || '-1' === $action ) {
			$action = isset( $_REQUEST['action2'] ) ? sanitize_key( wp_unslash( $_REQUEST['action2'] ) ) : '';
		}
		// phpcs:enable
		if ( '' === $action || '-1' === $action ) {
			return;
		}
		check_admin_referer( 'bulk-messages' );
		$ids = isset( $_REQUEST['ids'] ) && is_array( $_REQUEST['ids'] ) ? array_map( 'absint', wp_unslash( $_REQUEST['ids'] ) ) : array();
		if ( 'delete' === $action ) {
			$done = HS_Feedback::delete( $ids );
		} elseif ( str_starts_with( $action, 'status_' ) ) {
			$done = HS_Feedback::update( $ids, array( 'status' => substr( $action, 7 ) ) );
		} else {
			return;
		}
		$back = remove_query_arg( array( 'action', 'action2', 'ids', '_wpnonce', '_wp_http_referer', 'done', 'deleted' ), wp_get_referer() ? wp_get_referer() : self::url() );
		wp_safe_redirect( add_query_arg( 'delete' === $action ? 'deleted' : 'done', $done, $back ) );
		exit;
	}

	/** Screen output. */
	public static function render(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- display-only parameters.
		$id = isset( $_GET['message'] ) ? absint( $_GET['message'] ) : 0;
		echo '<div class="wrap hs-feedback-admin">';
		if ( $id > 0 ) {
			self::card( $id );
			echo '</div>';
			return;
		}
		echo '<h1 class="wp-heading-inline">Обратная связь</h1>';
		$page = self::public_url();
		if ( '' !== $page ) {
			echo ' <a href="' . esc_url( $page ) . '" class="page-title-action" target="_blank" rel="noopener">Открыть форму</a>';
		}
		echo '<hr class="wp-header-end">';
		foreach ( array(
			'done'    => 'Обновлено сообщений: %d.',
			'deleted' => 'Удалено сообщений: %d.',
		) as $key => $text ) {
			if ( isset( $_GET[ $key ] ) ) {
				echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( sprintf( $text, absint( $_GET[ $key ] ) ) ) . '</p></div>';
			}
		}
		if ( isset( $_GET['notify'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Настройки уведомлений сохранены.</p></div>';
		}
		// phpcs:enable
		if ( '' === HS_Feedback_Files::dir() ) {
			echo '<div class="notice notice-error"><p>Хранилище файлов не настроено: каталог для вложений оказался внутри сайта. Сообщения принимаются, файлы — нет.</p></div>';
		}
		require_once __DIR__ . '/table.php';
		$table = new HS_Feedback_Table();
		$table->prepare_items();
		echo '<form method="get"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		$table->views();
		$table->search_box( 'Найти', 'hs-feedback-search' );
		$table->display();
		echo '</form>';
		self::settings();
		echo '</div>';
	}

	/** Public URL of the page with the form, if one is published. */
	private static function public_url(): string {
		$page = get_page_by_path( 'feedback' );
		return $page instanceof WP_Post && 'publish' === $page->post_status ? (string) get_permalink( $page ) : '';
	}

	/**
	 * Admin URL that streams one attachment.
	 *
	 * @param int                  $id       Message ID.
	 * @param array<string, mixed> $file     Stored file record.
	 * @param bool                 $download Force a download.
	 */
	public static function file_url( int $id, array $file, bool $download = false ): string {
		$hex = substr( (string) ( $file['key'] ?? '' ), -32 );
		return wp_nonce_url(
			add_query_arg(
				array_filter(
					array(
						'action'   => 'hs_feedback_file',
						'id'       => $id,
						'file'     => $hex,
						'download' => $download ? 1 : 0,
					)
				),
				admin_url( 'admin-post.php' )
			),
			'hs_feedback_file_' . $id
		);
	}

	/**
	 * Message card: text, context, attachments, status and note.
	 *
	 * @param int $id Message ID.
	 */
	private static function card( int $id ): void {
		$row = HS_Feedback::get( $id );
		echo '<p><a href="' . esc_url( self::url() ) . '">← Все сообщения</a></p>';
		if ( ! $row ) {
			echo '<h1>Сообщение не найдено</h1><p>Возможно, его уже удалили.</p>';
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Сообщение сохранено.</p></div>';
		}
		$kind   = (string) $row['kind'];
		$status = (string) $row['status'];
		echo '<h1><span class="hs-fb-kind is-' . esc_attr( $kind ) . '">' . esc_html( HS_Feedback::KINDS[ $kind ] ?? $kind ) . '</span> ' . esc_html( (string) $row['title'] ) . ' <span class="hs-fb-state is-' . esc_attr( $status ) . '">' . esc_html( HS_Feedback::STATUSES[ $status ] ?? $status ) . '</span></h1>';
		echo '<p class="hs-fb-meta">' . esc_html( self::date( (string) $row['created_at'] ) ) . '</p>';
		echo '<div class="hs-fb-card"><div class="hs-fb-main"><div class="hs-fb-text">' . nl2br( esc_html( (string) $row['body'] ) ) . '</div><table class="widefat striped"><tbody>';
		if ( '' !== $row['page_url'] ) {
			self::line( 'Страница', '<a href="' . esc_url( (string) $row['page_url'] ) . '" target="_blank" rel="noopener noreferrer nofollow">' . esc_html( (string) $row['page_url'] ) . '</a>' );
		}
		self::line( 'Telegram', '' !== $row['telegram'] ? '<a href="' . esc_url( 'https://t.me/' . $row['telegram'] ) . '" target="_blank" rel="noopener noreferrer">@' . esc_html( (string) $row['telegram'] ) . '</a>' : '<span class="description">Не указан</span>' );
		if ( '' !== $row['client'] ) {
			self::line( 'Браузер', '<code>' . esc_html( (string) $row['client'] ) . '</code>' );
		}
		self::line( 'Согласие', esc_html( 'Дано при отправке, ' . self::date( (string) $row['created_at'] ) ) );
		echo '</tbody></table>';
		self::attachments( $id, HS_Feedback::files_of( $row ) );
		echo '<p class="description">Файлы удалятся автоматически через ' . esc_html( (string) HS_Feedback_Files::RETENTION_DAYS ) . ' дней, сообщение — через ' . esc_html( (string) HS_Feedback::RETENTION_DAYS ) . ', спам — через ' . esc_html( (string) HS_Feedback::SPAM_DAYS ) . '.</p></div>';

		echo '<div class="hs-fb-side"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="postbox"><div class="inside">';
		wp_nonce_field( 'hs_feedback_save_' . $id );
		echo '<input type="hidden" name="action" value="hs_feedback_save"><input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '">';
		echo '<p><label for="hs-fb-status"><strong>Статус</strong></label><br><select id="hs-fb-status" name="status">';
		foreach ( HS_Feedback::STATUSES as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $status, $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p><p><label for="hs-fb-note"><strong>Заметка команды</strong></label><textarea id="hs-fb-note" name="note" rows="6" class="widefat" maxlength="2000" placeholder="Видна только в админке: ссылка на задачу, кто взял, что ответили">' . esc_textarea( (string) $row['note'] ) . '</textarea></p>';
		submit_button( 'Сохранить', 'primary', 'submit', false );
		echo '</div></form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hs-fb-delete" onsubmit="return confirm(\'Удалить сообщение и его файлы без возможности восстановления?\');">';
		wp_nonce_field( 'hs_feedback_delete_' . $id );
		echo '<input type="hidden" name="action" value="hs_feedback_delete"><input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '">';
		echo '<button type="submit" class="button-link button-link-delete">Удалить сообщение</button></form></div></div>';
	}

	/**
	 * Attachment gallery: images and videos inline, text as a download.
	 *
	 * @param int                        $id    Message ID.
	 * @param list<array<string, mixed>> $files Stored file records.
	 */
	private static function attachments( int $id, array $files ): void {
		if ( ! $files ) {
			return;
		}
		echo '<h2>Вложения</h2><ul class="hs-fb-files">';
		foreach ( $files as $file ) {
			$name = (string) ( $file['name'] ?? 'file' );
			$meta = size_format( (int) ( $file['size'] ?? 0 ) ) . ( ! empty( $file['w'] ) ? ' · ' . (int) $file['w'] . '×' . (int) $file['h'] : '' );
			echo '<li>';
			if ( ! empty( $file['expired'] ) ) {
				echo '<span class="hs-fb-gone">Файл удалён по сроку хранения</span>';
			} elseif ( 'image' === ( $file['kind'] ?? '' ) ) {
				echo '<a href="' . esc_url( self::file_url( $id, $file ) ) . '" target="_blank" rel="noopener"><img src="' . esc_url( self::file_url( $id, $file ) ) . '" alt="' . esc_attr( $name ) . '" loading="lazy"></a>';
			} elseif ( 'video' === ( $file['kind'] ?? '' ) ) {
				echo '<video controls preload="metadata" src="' . esc_url( self::file_url( $id, $file ) ) . '"></video>';
			}
			echo '<span class="hs-fb-file-t"><b>' . esc_html( $name ) . '</b> <span class="description">' . esc_html( $meta ) . '</span>';
			if ( empty( $file['expired'] ) ) {
				echo ' <a href="' . esc_url( self::file_url( $id, $file, true ) ) . '">Скачать</a>';
			}
			echo '</span></li>';
		}
		echo '</ul>';
	}

	/**
	 * One row of the card table.
	 *
	 * @param string $label Label.
	 * @param string $html  Escaped value markup.
	 */
	private static function line( string $label, string $html ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . $html . '</td></tr>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- callers escape $html.
	}

	/**
	 * Site-local date of a GMT timestamp.
	 *
	 * @param string $gmt MySQL GMT datetime.
	 */
	public static function date( string $gmt ): string {
		$time = strtotime( $gmt . ' UTC' );
		return $time ? (string) wp_date( 'j F Y, H:i', $time ) : '';
	}

	/** E-mail alert setting under the list. */
	private static function settings(): void {
		$email = (string) get_option( HS_Feedback::NOTIFY_OPTION, '' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hs-fb-notify">';
		wp_nonce_field( 'hs_feedback_notify' );
		echo '<input type="hidden" name="action" value="hs_feedback_notify"><h2>Уведомления</h2>';
		echo '<p><label for="hs-fb-notify-email">Сообщать о новых обращениях на e-mail</label><br><input type="email" id="hs-fb-notify-email" name="email" class="regular-text" value="' . esc_attr( $email ) . '" placeholder="Пусто — не присылать" aria-describedby="hs-fb-notify-help"></p>';
		echo '<p class="description" id="hs-fb-notify-help">В письме только тип обращения и ссылка в админку. Текст, файлы и Telegram в почту не уходят.</p>';
		submit_button( 'Сохранить уведомления', 'secondary', 'submit', false );
		echo '</form>';
	}

	/** Stream an attachment to an admin. */
	public static function file(): void {
		$id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0;
		check_admin_referer( 'hs_feedback_file_' . $id );
		if ( ! current_user_can( HS_Feedback::CAP ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		$hex = isset( $_GET['file'] ) ? sanitize_key( wp_unslash( $_GET['file'] ) ) : '';
		$row = HS_Feedback::get( $id );
		foreach ( $row ? HS_Feedback::files_of( $row ) : array() as $file ) {
			if ( 32 === strlen( $hex ) && substr( (string) ( $file['key'] ?? '' ), -32 ) === $hex && empty( $file['expired'] ) ) {
				HS_Feedback_Delivery::send( $file, ! empty( $_GET['download'] ) );
			}
		}
		wp_die( 'Файл не найден: возможно, срок его хранения истёк.', 404 );
	}

	/** Save status and note from the card. */
	public static function save_message(): void {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'hs_feedback_save_' . $id );
		if ( ! current_user_can( HS_Feedback::CAP ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		HS_Feedback::update(
			array( $id ),
			array(
				'status' => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '',
				'note'   => isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '',
			)
		);
		wp_safe_redirect(
			self::url(
				array(
					'message' => $id,
					'saved'   => 1,
				)
			)
		);
		exit;
	}

	/** Delete from the card. */
	public static function delete_message(): void {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'hs_feedback_delete_' . $id );
		if ( ! current_user_can( HS_Feedback::CAP ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		wp_safe_redirect( self::url( array( 'deleted' => HS_Feedback::delete( array( $id ) ) ) ) );
		exit;
	}

	/** Save the alert address. */
	public static function save_notify(): void {
		check_admin_referer( 'hs_feedback_notify' );
		if ( ! current_user_can( HS_Feedback::CAP ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		update_option( HS_Feedback::NOTIFY_OPTION, is_email( $email ) ? $email : '', false );
		wp_safe_redirect( self::url( array( 'notify' => 1 ) ) );
		exit;
	}
}
