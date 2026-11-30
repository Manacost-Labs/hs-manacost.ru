<?php
/**
 * «Вакансии → Отклики»: list, application card, status workflow, notes and e-mail alert settings.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin screens for applications. Every action checks the capability and a nonce.
 */
final class HS_Jobs_Applications_Admin {

	public const PAGE = 'hs-jobs-applications';

	/**
	 * Admin page hook suffix.
	 *
	 * @var string
	 */
	private static string $hook = '';

	/**
	 * New applications, counted once per request for both menu counters.
	 *
	 * @var int
	 */
	private static int $new = 0;

	/** Hook registration. */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'menu' ) );
		add_action( 'admin_menu', array( self::class, 'menu_badge' ), 99 );
		add_action( 'admin_post_hs_jobs_application', array( self::class, 'save_application' ) );
		add_action( 'admin_post_hs_jobs_application_delete', array( self::class, 'delete_application' ) );
		add_action( 'admin_post_hs_jobs_notify', array( self::class, 'save_notify' ) );
	}

	/**
	 * Admin URL of the applications screen.
	 *
	 * @param array<string, int|string> $args Query arguments.
	 */
	public static function url( array $args = array() ): string {
		return add_query_arg(
			array_merge(
				array(
					'post_type' => HS_Jobs_Model::POST_TYPE,
					'page'      => self::PAGE,
				),
				$args
			),
			admin_url( 'edit.php' )
		);
	}

	/** Submenu with a counter of new applications. */
	public static function menu(): void {
		self::$new  = HS_Jobs_Applications::status_counts()['new'];
		self::$hook = (string) add_submenu_page(
			'edit.php?post_type=' . HS_Jobs_Model::POST_TYPE,
			'Отклики',
			'Отклики' . self::bubble( self::$new ),
			HS_Jobs_Model::CAP,
			self::PAGE,
			array( self::class, 'render' ),
			1
		);
		add_action( 'load-' . self::$hook, array( self::class, 'load' ) );
	}

	/** Show the counter on the top-level «Вакансии» item too, so new applications are visible from any screen. */
	public static function menu_badge(): void {
		global $menu;
		$new = self::$new;
		if ( $new < 1 || ! is_array( $menu ) ) {
			return;
		}
		foreach ( $menu as $index => $item ) {
			if ( isset( $item[2] ) && 'edit.php?post_type=' . HS_Jobs_Model::POST_TYPE === $item[2] ) {
				$menu[ $index ][0] .= self::bubble( $new ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- the documented way to add a menu counter.
			}
		}
	}

	/**
	 * Core-styled counter bubble.
	 *
	 * @param int $count Number.
	 */
	private static function bubble( int $count ): string {
		return $count > 0 ? ' <span class="awaiting-mod count-' . $count . '"><span class="pending-count">' . number_format_i18n( $count ) . '</span></span>' : '';
	}

	/** Before output: bulk actions, row deletes and marking an opened application as seen. */
	public static function load(): void {
		if ( ! current_user_can( HS_Jobs_Model::CAP ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		HS_Jobs_Applications::install();
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only routing; writes below verify nonces.
		$id = isset( $_GET['application'] ) ? absint( $_GET['application'] ) : 0;
		if ( $id > 0 ) {
			$row = HS_Jobs_Applications::get( $id );
			if ( $row && 'new' === $row['status'] ) {
				HS_Jobs_Applications::update( array( $id ), array( 'status' => 'review' ) );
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
		check_admin_referer( 'bulk-applications' );
		$ids = isset( $_REQUEST['ids'] ) && is_array( $_REQUEST['ids'] ) ? array_map( 'absint', wp_unslash( $_REQUEST['ids'] ) ) : array();
		if ( 'delete' === $action ) {
			$done = HS_Jobs_Applications::delete( $ids );
		} elseif ( str_starts_with( $action, 'status_' ) ) {
			$done = HS_Jobs_Applications::update( $ids, array( 'status' => substr( $action, 7 ) ) );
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
		$id = isset( $_GET['application'] ) ? absint( $_GET['application'] ) : 0;
		echo '<div class="wrap hs-jobs-apps">';
		if ( $id > 0 ) {
			self::card( $id );
			echo '</div>';
			return;
		}
		echo '<h1 class="wp-heading-inline">Отклики</h1><hr class="wp-header-end">';
		if ( isset( $_GET['done'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Обновлено откликов: ' . esc_html( (string) absint( $_GET['done'] ) ) . '.</p></div>';
		}
		if ( isset( $_GET['deleted'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Удалено откликов: ' . esc_html( (string) absint( $_GET['deleted'] ) ) . '.</p></div>';
		}
		if ( isset( $_GET['notify'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Настройки уведомлений сохранены.</p></div>';
		}
		// phpcs:enable
		require_once __DIR__ . '/applications-table.php';
		$table = new HS_Jobs_Applications_Table();
		$table->prepare_items();
		echo '<form method="get">';
		echo '<input type="hidden" name="post_type" value="' . esc_attr( HS_Jobs_Model::POST_TYPE ) . '"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '">';
		$table->views();
		$table->search_box( 'Найти отклик', 'hs-jobs-search' );
		$table->display();
		echo '</form>';
		self::settings();
		echo '</div>';
	}

	/**
	 * Application card with status, note and contacts.
	 *
	 * @param int $id Application ID.
	 */
	private static function card( int $id ): void {
		$row = HS_Jobs_Applications::get( $id );
		echo '<p><a href="' . esc_url( self::url() ) . '">← Все отклики</a></p>';
		if ( ! $row ) {
			echo '<h1>Отклик не найден</h1><p>Возможно, его уже удалили.</p>';
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flag.
		if ( isset( $_GET['saved'] ) ) {
			echo '<div class="notice notice-success is-dismissible"><p>Отклик сохранён.</p></div>';
		}
		$vacancy = (int) $row['vacancy_id'];
		$title   = '' !== $row['vacancy_title'] ? (string) $row['vacancy_title'] : 'Свободный отклик';
		echo '<h1>' . esc_html( (string) $row['name'] ) . ' <span class="hs-jobs-state is-' . esc_attr( (string) $row['status'] ) . '">' . esc_html( HS_Jobs_Applications::STATUSES[ $row['status'] ] ?? (string) $row['status'] ) . '</span></h1>';
		echo '<p class="hs-jobs-app-meta">' . esc_html( self::date( (string) $row['created_at'] ) ) . ' · ';
		if ( $vacancy > 0 && get_post( $vacancy ) ) {
			echo '<a href="' . esc_url( (string) get_edit_post_link( $vacancy ) ) . '">' . esc_html( $title ) . '</a>';
		} else {
			echo esc_html( $title );
		}
		echo '</p><div class="hs-jobs-app"><div class="hs-jobs-app-main"><table class="widefat striped"><tbody>';
		self::line( 'Telegram', '<a href="' . esc_url( 'https://t.me/' . $row['telegram'] ) . '" target="_blank" rel="noopener noreferrer">@' . esc_html( (string) $row['telegram'] ) . '</a>' );
		if ( '' !== $row['email'] ) {
			self::line( 'E-mail', '<a href="' . esc_url( 'mailto:' . $row['email'] ) . '">' . esc_html( (string) $row['email'] ) . '</a>' );
		}
		if ( '' !== $row['portfolio'] ) {
			self::line( 'Работы', '<a href="' . esc_url( (string) $row['portfolio'] ) . '" target="_blank" rel="noopener noreferrer nofollow">' . esc_html( (string) $row['portfolio'] ) . '</a>' );
		}
		self::line( 'О себе', '' !== $row['about'] ? nl2br( esc_html( (string) $row['about'] ) ) : '<span class="description">Не заполнено</span>' );
		self::line( 'Согласие', esc_html( 'Дано при отправке, ' . self::date( (string) $row['created_at'] ) ) );
		echo '</tbody></table>';
		echo '<p class="description">Отклик удалится автоматически через ' . esc_html( (string) HS_Jobs_Applications::RETENTION_DAYS ) . ' дней после получения, отмеченный как спам — через ' . esc_html( (string) HS_Jobs_Applications::SPAM_DAYS ) . '.</p></div>';

		echo '<div class="hs-jobs-app-side"><form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="postbox"><div class="inside">';
		wp_nonce_field( 'hs_jobs_application_' . $id );
		echo '<input type="hidden" name="action" value="hs_jobs_application"><input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '">';
		echo '<p><label for="hs-jobs-status"><strong>Статус</strong></label><br><select id="hs-jobs-status" name="status">';
		foreach ( HS_Jobs_Applications::STATUSES as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $row['status'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select></p><p><label for="hs-jobs-note"><strong>Заметка команды</strong></label><textarea id="hs-jobs-note" name="note" rows="6" class="widefat" maxlength="2000" placeholder="Видна только в админке: итоги созвона, тестовое, договорённости">' . esc_textarea( (string) $row['note'] ) . '</textarea></p>';
		submit_button( 'Сохранить', 'primary', 'submit', false );
		echo '</div></form>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hs-jobs-app-delete" onsubmit="return confirm(\'Удалить отклик без возможности восстановления?\');">';
		wp_nonce_field( 'hs_jobs_application_delete_' . $id );
		echo '<input type="hidden" name="action" value="hs_jobs_application_delete"><input type="hidden" name="id" value="' . esc_attr( (string) $id ) . '">';
		echo '<button type="submit" class="button-link button-link-delete">Удалить отклик</button></form></div></div>';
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
		$email = (string) get_option( HS_Jobs_Applications::NOTIFY_OPTION, '' );
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="hs-jobs-notify">';
		wp_nonce_field( 'hs_jobs_notify' );
		echo '<input type="hidden" name="action" value="hs_jobs_notify"><h2>Уведомления</h2>';
		echo '<p><label for="hs-jobs-notify-email">Сообщать о новых откликах на e-mail</label><br><input type="email" id="hs-jobs-notify-email" name="email" class="regular-text" value="' . esc_attr( $email ) . '" placeholder="Пусто — не присылать" aria-describedby="hs-jobs-notify-help"></p>';
		echo '<p class="description" id="hs-jobs-notify-help">В письме только название вакансии и ссылка на отклик в админке. Имя, контакты и текст кандидата в почту не уходят.</p>';
		submit_button( 'Сохранить уведомления', 'secondary', 'submit', false );
		echo '</form>';
	}

	/** Save status and note from the card. */
	public static function save_application(): void {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'hs_jobs_application_' . $id );
		if ( ! current_user_can( HS_Jobs_Model::CAP ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		HS_Jobs_Applications::update(
			array( $id ),
			array(
				'status' => isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '',
				'note'   => isset( $_POST['note'] ) ? sanitize_textarea_field( wp_unslash( $_POST['note'] ) ) : '',
			)
		);
		wp_safe_redirect(
			self::url(
				array(
					'application' => $id,
					'saved'       => 1,
				)
			)
		);
		exit;
	}

	/** Delete from the card. */
	public static function delete_application(): void {
		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		check_admin_referer( 'hs_jobs_application_delete_' . $id );
		if ( ! current_user_can( HS_Jobs_Model::CAP ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		wp_safe_redirect( self::url( array( 'deleted' => HS_Jobs_Applications::delete( array( $id ) ) ) ) );
		exit;
	}

	/** Save the alert address. */
	public static function save_notify(): void {
		check_admin_referer( 'hs_jobs_notify' );
		if ( ! current_user_can( HS_Jobs_Model::CAP ) ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
		$email = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		update_option( HS_Jobs_Applications::NOTIFY_OPTION, is_email( $email ) ? $email : '', false );
		wp_safe_redirect( self::url( array( 'notify' => 1 ) ) );
		exit;
	}
}
