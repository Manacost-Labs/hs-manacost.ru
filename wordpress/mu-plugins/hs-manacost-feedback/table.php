<?php
/**
 * Feedback list table. Loaded only on the «Обратная связь» screen.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Status views, search, kind filter, bulk status changes and deletion.
 */
final class HS_Feedback_Table extends WP_List_Table {

	/** Constructor. */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'message',
				'plural'   => 'messages',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'cb'      => '<input type="checkbox">',
			'message' => 'Сообщение',
			'files'   => 'Файлы',
			'contact' => 'Telegram',
			'status'  => 'Статус',
			'created' => 'Получено',
		);
	}

	/**
	 * Sortable columns.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return array( 'created' => array( 'created', true ) );
	}

	/** Current status filter. */
	private function status(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
		$status = isset( $_GET['status'] ) ? sanitize_key( wp_unslash( $_GET['status'] ) ) : '';
		return isset( HS_Feedback::STATUSES[ $status ] ) ? $status : '';
	}

	/** Current kind filter. */
	private function kind(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
		$kind = isset( $_GET['kind'] ) ? sanitize_key( wp_unslash( $_GET['kind'] ) ) : '';
		return isset( HS_Feedback::KINDS[ $kind ] ) ? $kind : '';
	}

	/** Load the page of rows. */
	public function prepare_items(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- list filters.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$order  = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc';
		// phpcs:enable
		$per_page              = 20;
		$result                = HS_Feedback::query(
			array(
				'status'   => $this->status(),
				'kind'     => $this->kind(),
				'search'   => $search,
				'order'    => $order,
				'per_page' => $per_page,
				'page'     => $this->get_pagenum(),
			)
		);
		$this->items           = $result['items'];
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'message' );
		$this->set_pagination_args(
			array(
				'total_items' => $result['total'],
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Status tabs with counts. «Все» hides spam.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$counts  = HS_Feedback::status_counts();
		$current = $this->status();
		$views   = array( 'all' => $this->view_link( '', 'Все', array_sum( $counts ) - $counts['spam'], '' === $current ) );
		foreach ( HS_Feedback::STATUSES as $key => $label ) {
			if ( $counts[ $key ] > 0 || $current === $key || 'new' === $key ) {
				$views[ $key ] = $this->view_link( $key, $label, $counts[ $key ], $current === $key );
			}
		}
		return $views;
	}

	/**
	 * One status tab; keeps the kind filter.
	 *
	 * @param string $status  Status key or empty.
	 * @param string $label   Label.
	 * @param int    $count   Rows.
	 * @param bool   $current Whether selected.
	 */
	private function view_link( string $status, string $label, int $count, bool $current ): string {
		$url = HS_Feedback_Admin::url(
			array_filter(
				array(
					'status' => $status,
					'kind'   => $this->kind(),
				)
			)
		);
		return '<a href="' . esc_url( $url ) . '"' . ( $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . ' <span class="count">(' . number_format_i18n( $count ) . ')</span></a>';
	}

	/**
	 * Bulk actions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		$actions = array();
		foreach ( HS_Feedback::STATUSES as $key => $label ) {
			$actions[ 'status_' . $key ] = 'Статус: ' . $label;
		}
		$actions['delete'] = 'Удалить';
		return $actions;
	}

	/**
	 * Kind filter above the table.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		$status = $this->status();
		echo '<div class="alignleft actions">';
		if ( '' !== $status ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $status ) . '">';
		}
		echo '<label class="screen-reader-text" for="hs-fb-kind-filter">Тип</label><select name="kind" id="hs-fb-kind-filter"><option value="">Ошибки и идеи</option>';
		foreach ( HS_Feedback::KINDS as $key => $label ) {
			echo '<option value="' . esc_attr( $key ) . '"' . selected( $this->kind(), $key, false ) . '>' . esc_html( 'bug' === $key ? 'Только ошибки' : 'Только идеи' ) . '</option>';
		}
		echo '</select>';
		submit_button( 'Показать', '', 'filter_action', false );
		echo '</div>';
	}

	/** Empty state. */
	public function no_items(): void {
		echo '' !== $this->status() || '' !== $this->kind() ? 'Под этот фильтр сообщений нет.' : 'Сообщений пока нет. Они появятся здесь, когда читатели отправят форму на странице «Обратная связь».';
	}

	/**
	 * Checkbox column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_cb( $item ): string {
		return '<input type="checkbox" name="ids[]" value="' . esc_attr( (string) $item['id'] ) . '" aria-label="' . esc_attr( 'Выбрать: ' . $item['title'] ) . '">';
	}

	/**
	 * Kind, title, beginning of the text and row actions.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_message( $item ): string {
		$url   = HS_Feedback_Admin::url( array( 'message' => (int) $item['id'] ) );
		$kind  = (string) $item['kind'];
		$body  = (string) $item['body'];
		$html  = '<span class="hs-fb-kind is-' . esc_attr( $kind ) . '">' . esc_html( HS_Feedback::KINDS[ $kind ] ?? $kind ) . '</span> <strong><a class="row-title" href="' . esc_url( $url ) . '">' . esc_html( (string) $item['title'] ) . '</a></strong>';
		$html .= '<p class="hs-fb-excerpt">' . esc_html( mb_strlen( $body ) > 160 ? mb_substr( $body, 0, 160 ) . '…' : $body ) . '</p>';
		if ( '' !== (string) $item['note'] ) {
			$note  = (string) $item['note'];
			$html .= '<p class="hs-fb-note"><span class="dashicons dashicons-edit" aria-hidden="true"></span> ' . esc_html( mb_strlen( $note ) > 100 ? mb_substr( $note, 0, 100 ) . '…' : $note ) . '</p>';
		}
		return $html . $this->row_actions( array( 'open' => '<a href="' . esc_url( $url ) . '">Открыть</a>' ) );
	}

	/**
	 * Number of attachments.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_files( $item ): string {
		$count = count( HS_Feedback::files_of( $item ) );
		return $count > 0 ? '<span class="dashicons dashicons-paperclip" aria-hidden="true"></span> ' . esc_html( (string) $count ) : '—';
	}

	/**
	 * Telegram link.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_contact( $item ): string {
		$tg = (string) $item['telegram'];
		return '' !== $tg ? '<a href="' . esc_url( 'https://t.me/' . $tg ) . '" target="_blank" rel="noopener noreferrer">@' . esc_html( $tg ) . '</a>' : '—';
	}

	/**
	 * Status badge.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_status( $item ): string {
		$status = (string) $item['status'];
		return '<span class="hs-fb-state is-' . esc_attr( $status ) . '">' . esc_html( HS_Feedback::STATUSES[ $status ] ?? $status ) . '</span>';
	}

	/**
	 * Received date.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_created( $item ): string {
		return esc_html( HS_Feedback_Admin::date( (string) $item['created_at'] ) );
	}
}
