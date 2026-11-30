<?php
/**
 * Applications list table. Loaded only on the «Отклики» screen.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * Status views, search, vacancy filter, bulk status changes and deletion.
 */
final class HS_Jobs_Applications_Table extends WP_List_Table {

	/** Constructor. */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'application',
				'plural'   => 'applications',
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
			'cb'        => '<input type="checkbox">',
			'applicant' => 'Кандидат',
			'contacts'  => 'Контакты',
			'vacancy'   => 'Вакансия',
			'status'    => 'Статус',
			'created'   => 'Получен',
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
		return isset( HS_Jobs_Applications::STATUSES[ $status ] ) ? $status : '';
	}

	/** Current vacancy filter: null — all, 0 — free applications. */
	private function vacancy(): ?int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- list filter.
		$value = isset( $_GET['vacancy'] ) ? sanitize_text_field( wp_unslash( $_GET['vacancy'] ) ) : '';
		return '' === $value ? null : absint( $value );
	}

	/** Load the page of rows. */
	public function prepare_items(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- list filters.
		$search = isset( $_GET['s'] ) ? sanitize_text_field( wp_unslash( $_GET['s'] ) ) : '';
		$order  = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc';
		// phpcs:enable
		$per_page              = 20;
		$result                = HS_Jobs_Applications::query(
			array(
				'status'   => $this->status(),
				'vacancy'  => $this->vacancy(),
				'search'   => $search,
				'order'    => $order,
				'per_page' => $per_page,
				'page'     => $this->get_pagenum(),
			)
		);
		$this->items           = $result['items'];
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'applicant' );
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
		$counts  = HS_Jobs_Applications::status_counts();
		$current = $this->status();
		$all     = array_sum( $counts ) - $counts['spam'];
		$views   = array( 'all' => $this->view_link( '', 'Все', $all, '' === $current ) );
		foreach ( HS_Jobs_Applications::STATUSES as $key => $label ) {
			if ( $counts[ $key ] > 0 || $current === $key || 'new' === $key ) {
				$views[ $key ] = $this->view_link( $key, $label, $counts[ $key ], $current === $key );
			}
		}
		return $views;
	}

	/**
	 * One status tab.
	 *
	 * @param string $status  Status key or empty.
	 * @param string $label   Label.
	 * @param int    $count   Rows.
	 * @param bool   $current Whether selected.
	 */
	private function view_link( string $status, string $label, int $count, bool $current ): string {
		$url = HS_Jobs_Applications_Admin::url( '' !== $status ? array( 'status' => $status ) : array() );
		return '<a href="' . esc_url( $url ) . '"' . ( $current ? ' class="current" aria-current="page"' : '' ) . '>' . esc_html( $label ) . ' <span class="count">(' . number_format_i18n( $count ) . ')</span></a>';
	}

	/**
	 * Bulk actions.
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		$actions = array();
		foreach ( HS_Jobs_Applications::STATUSES as $key => $label ) {
			$actions[ 'status_' . $key ] = 'Статус: ' . $label;
		}
		$actions['delete'] = 'Удалить';
		return $actions;
	}

	/**
	 * Vacancy filter above the table.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		$current   = $this->vacancy();
		$vacancies = get_posts(
			array(
				'post_type'      => HS_Jobs_Model::POST_TYPE,
				'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				'posts_per_page' => 200, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- admin-only filter list of a few dozen vacancies.
				'orderby'        => 'title',
				'order'          => 'ASC',
				'no_found_rows'  => true,
			)
		);
		$status    = $this->status();
		echo '<div class="alignleft actions">';
		if ( '' !== $status ) {
			echo '<input type="hidden" name="status" value="' . esc_attr( $status ) . '">';
		}
		echo '<label class="screen-reader-text" for="hs-jobs-vacancy-filter">Вакансия</label><select name="vacancy" id="hs-jobs-vacancy-filter">';
		echo '<option value="">Все вакансии</option><option value="0"' . selected( 0, $current, false ) . '>Свободные отклики</option>';
		foreach ( $vacancies as $post ) {
			echo '<option value="' . esc_attr( (string) $post->ID ) . '"' . selected( $post->ID, $current, false ) . '>' . esc_html( $post->post_title ) . '</option>';
		}
		echo '</select>';
		submit_button( 'Показать', '', 'filter_action', false );
		echo '</div>';
	}

	/** Empty state. */
	public function no_items(): void {
		echo '' !== $this->status() || null !== $this->vacancy() ? 'Под этот фильтр откликов нет.' : 'Откликов пока нет. Они появятся здесь, как только кандидаты отправят форму на странице вакансии.';
	}

	/**
	 * Checkbox column.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_cb( $item ): string {
		return '<input type="checkbox" name="ids[]" value="' . esc_attr( (string) $item['id'] ) . '" aria-label="' . esc_attr( 'Выбрать отклик ' . $item['name'] ) . '">';
	}

	/**
	 * Name, beginning of «О себе» and row actions.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_applicant( $item ): string {
		$url   = HS_Jobs_Applications_Admin::url( array( 'application' => (int) $item['id'] ) );
		$about = (string) $item['about'];
		$html  = '<strong><a class="row-title" href="' . esc_url( $url ) . '">' . esc_html( (string) $item['name'] ) . '</a></strong>';
		if ( '' !== $about ) {
			$html .= '<p class="hs-jobs-about">' . esc_html( mb_strlen( $about ) > 140 ? mb_substr( $about, 0, 140 ) . '…' : $about ) . '</p>';
		}
		if ( '' !== (string) $item['note'] ) {
			$html .= '<p class="hs-jobs-note"><span class="dashicons dashicons-edit" aria-hidden="true"></span> ' . esc_html( mb_strlen( (string) $item['note'] ) > 100 ? mb_substr( (string) $item['note'], 0, 100 ) . '…' : (string) $item['note'] ) . '</p>';
		}
		return $html . $this->row_actions( array( 'open' => '<a href="' . esc_url( $url ) . '">Открыть</a>' ) );
	}

	/**
	 * Telegram, e-mail and portfolio links.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_contacts( $item ): string {
		$links = array( '<a href="' . esc_url( 'https://t.me/' . $item['telegram'] ) . '" target="_blank" rel="noopener noreferrer">@' . esc_html( (string) $item['telegram'] ) . '</a>' );
		if ( '' !== $item['email'] ) {
			$links[] = '<a href="' . esc_url( 'mailto:' . $item['email'] ) . '">' . esc_html( (string) $item['email'] ) . '</a>';
		}
		if ( '' !== $item['portfolio'] ) {
			$host    = (string) wp_parse_url( (string) $item['portfolio'], PHP_URL_HOST );
			$links[] = '<a href="' . esc_url( (string) $item['portfolio'] ) . '" target="_blank" rel="noopener noreferrer nofollow">' . esc_html( '' !== $host ? $host : 'Работы' ) . '</a>';
		}
		return implode( '<br>', $links );
	}

	/**
	 * Vacancy with a link to filter by it.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_vacancy( $item ): string {
		$id    = (int) $item['vacancy_id'];
		$title = '' !== $item['vacancy_title'] ? (string) $item['vacancy_title'] : 'Свободный отклик';
		return '<a href="' . esc_url( HS_Jobs_Applications_Admin::url( array( 'vacancy' => $id ) ) ) . '">' . esc_html( $title ) . '</a>';
	}

	/**
	 * Status badge.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_status( $item ): string {
		$status = (string) $item['status'];
		return '<span class="hs-jobs-state is-' . esc_attr( $status ) . '">' . esc_html( HS_Jobs_Applications::STATUSES[ $status ] ?? $status ) . '</span>';
	}

	/**
	 * Received date.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_created( $item ): string {
		return esc_html( HS_Jobs_Applications_Admin::date( (string) $item['created_at'] ) );
	}
}
