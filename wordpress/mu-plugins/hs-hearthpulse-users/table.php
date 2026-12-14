<?php
/**
 * HearthPulse users list table. Loaded only on «Пользователи → HearthPulse».
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

/**
 * One page of HearthPulse accounts with server-side search, filters, sorting, pagination and bulk access actions.
 */
final class HS_HearthPulse_Users_Table extends WP_List_Table {

	/**
	 * Filters from the URL.
	 *
	 * @var array<string, string|int>
	 */
	private array $filters;

	/**
	 * Totals for the status views.
	 *
	 * @var array<string, int>
	 */
	private array $summary;

	/**
	 * Constructor.
	 *
	 * @param array<string, string|int> $filters Normalised filters.
	 * @param array<string, int>        $summary Totals.
	 */
	public function __construct( array $filters, array $summary ) {
		parent::__construct(
			array(
				'singular' => 'hearthpulse-user',
				'plural'   => 'hearthpulse-users',
				'ajax'     => false,
				'screen'   => 'users_page_' . HS_HearthPulse_Users_Admin::PAGE,
			)
		);
		$this->filters = $filters;
		$this->summary = $summary;
	}

	/**
	 * Columns.
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'cb'           => '<input type="checkbox">',
			'name'         => 'Пользователь',
			'providers'    => 'Вход через',
			'subscription' => 'Подписка',
			'country'      => 'Страна',
			'created'      => 'Регистрация',
			'seen'         => 'Последний вход',
		);
	}

	/**
	 * Sortable columns, all in SQL.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'name'    => array( 'name', false ),
			'created' => array( 'created', true ),
			'seen'    => array( 'seen', true ),
		);
	}

	/**
	 * Bulk actions: each opens a confirmation screen (HS_HearthPulse_Users_Admin::render_confirm).
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		return HS_HearthPulse_Users_Admin::BULK;
	}

	/**
	 * Row checkbox.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_cb( $item ): string {
		$id = (string) $item['id'];
		return sprintf(
			'<input type="checkbox" name="users[]" id="hs-hp-cb-%1$s" value="%1$s"><label for="hs-hp-cb-%1$s"><span class="screen-reader-text">Выбрать %2$s</span></label>',
			esc_attr( $id ),
			esc_html( HS_HearthPulse_Users_Admin::display_name( $item ) )
		);
	}

	/** Primary column. */
	protected function get_default_primary_column_name(): string {
		return 'name';
	}

	/**
	 * Status views with totals.
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$current = (string) $this->filters['view'];
		$views   = array(
			''         => array( 'Все', $this->summary['total'] ),
			'paid'     => array( 'С подпиской', $this->summary['paid'] ),
			'unpaid'   => array( 'Без подписки', $this->summary['unpaid'] ),
			'admins'   => array( 'Администраторы', $this->summary['admins'] ),
			'manual'   => array( 'Доступ выдан вручную', $this->summary['manual'] ),
			'expiring' => array( 'Истекает за 7 дней', $this->summary['expiring'] ),
		);
		$links   = array();
		foreach ( $views as $view => $data ) {
			$url           = HS_HearthPulse_Users_Admin::url( '' === $view ? array() : array( 'view' => $view ) );
			$attributes    = $view === $current ? ' class="current" aria-current="page"' : '';
			$key           = '' === $view ? 'all' : $view;
			$links[ $key ] = sprintf(
				'<a href="%s"%s>%s <span class="count">(%s)</span></a>',
				esc_url( $url ),
				$attributes,
				esc_html( $data[0] ),
				esc_html( number_format_i18n( $data[1] ) )
			);
		}
		return $links;
	}

	/**
	 * Filters above the table.
	 *
	 * @param string $which top or bottom.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		echo '<div class="alignleft actions hs-hp-users-filters">';
		echo '<label class="screen-reader-text" for="hs-hp-source">Подписка</label>';
		echo '<select name="source" id="hs-hp-source"><option value="">Любая подписка</option>';
		foreach ( HS_HearthPulse_Users_Store::SOURCES as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $this->filters['source'], $value, false ), esc_html( $label ) );
		}
		echo '</select>';
		echo '<label class="screen-reader-text" for="hs-hp-provider">Способ входа</label>';
		echo '<select name="provider" id="hs-hp-provider"><option value="">Любой способ входа</option>';
		foreach ( HS_HearthPulse_Users_Store::PROVIDERS as $value => $label ) {
			printf( '<option value="%s"%s>%s</option>', esc_attr( $value ), selected( $this->filters['provider'], $value, false ), esc_html( $label ) );
		}
		echo '</select>';
		printf(
			'<label class="hs-hp-users-check"><input type="checkbox" name="newsletter" value="1"%s> Подписаны на рассылку</label>',
			checked( '1', (string) $this->filters['newsletter'], false )
		);
		submit_button( 'Фильтр', '', 'filter_action', false, array( 'id' => 'hs-hp-filter' ) );
		if ( HS_HearthPulse_Users_Admin::has_filters( $this->filters ) ) {
			echo ' <a class="button-link hs-hp-users-reset" href="' . esc_url( HS_HearthPulse_Users_Admin::url() ) . '">Сбросить</a>';
		}
		echo '</div>';
	}

	/**
	 * Load the page from the store.
	 *
	 * @param HS_HearthPulse_Users_Store $store Store.
	 */
	public function load( HS_HearthPulse_Users_Store $store ): void {
		$page                  = $store->users( $this->filters );
		$this->items           = $page['rows'];
		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'name' );
		$this->set_pagination_args(
			array(
				'total_items' => $page['total'],
				'per_page'    => HS_HearthPulse_Users_Store::PER_PAGE,
				'total_pages' => (int) ceil( $page['total'] / HS_HearthPulse_Users_Store::PER_PAGE ),
			)
		);
	}

	/** Not used: rows come from load(). */
	public function prepare_items(): void {}

	/** Empty state. */
	public function no_items(): void {
		echo HS_HearthPulse_Users_Admin::has_filters( $this->filters )
			? 'Никого не нашли. Измените запрос или сбросьте фильтры.'
			: 'В базе HearthPulse пока нет пользователей.';
	}

	/**
	 * Display name, email and flags.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_name( $item ): string {
		$notes = array();
		if ( 'admin' === $item['role'] ) {
			$notes[] = 'администратор';
		}
		if ( '' !== (string) $item['blocked_at'] ) {
			$notes[] = 'заблокирован';
		}
		$detail = HS_HearthPulse_Users_Admin::url( array( 'hp_user' => (string) $item['id'] ) );
		$html   = '<strong><a class="row-title" href="' . esc_url( $detail ) . '">' . esc_html( HS_HearthPulse_Users_Admin::display_name( $item ) ) . '</a></strong>';
		$html  .= '<span class="hs-hp-users-email">' . esc_html( (string) $item['email'] ) . '</span>';
		if ( $notes ) {
			$html .= '<span class="hs-hp-users-note">' . esc_html( implode( ', ', $notes ) ) . '</span>';
		}
		return $html;
	}

	/**
	 * Row actions of the primary column; row_actions() also adds the phone toggle.
	 *
	 * @param array<string, mixed> $item        Row.
	 * @param string               $column_name Column.
	 * @param string               $primary     Primary column.
	 */
	protected function handle_row_actions( $item, $column_name, $primary ): string {
		if ( $primary !== $column_name ) {
			return '';
		}
		$id      = (string) $item['id'];
		$manual  = (int) $item['manual'] > 0;
		$actions = array(
			'view'   => '<a href="' . esc_url( HS_HearthPulse_Users_Admin::url( array( 'hp_user' => $id ) ) ) . '">Подробнее</a>',
			'access' => '<a href="' . esc_url( HS_HearthPulse_Users_Admin::url( array( 'hp_user' => $id ) ) . '#hp-access' ) . '">' . ( $manual ? 'Продлить доступ' : 'Выдать доступ' ) . '</a>',
		);
		if ( $manual ) {
			$revoke            = array(
				'action' => 'hp-revoke',
				'users'  => array( $id ),
			);
			$actions['revoke'] = '<a href="' . esc_url( HS_HearthPulse_Users_Admin::url( $revoke ) ) . '">Отозвать<span class="screen-reader-text"> доступ, выданный вручную</span></a>';
		}
		$profile = HS_HearthPulse_Users_Admin::profile_url( $item );
		if ( '' !== $profile ) {
			$actions['profile'] = '<a href="' . esc_url( $profile ) . '" target="_blank" rel="noopener noreferrer">Профиль<span class="screen-reader-text"> на HearthPulse (откроется в новой вкладке)</span></a>';
		}
		return $this->row_actions( $actions );
	}

	/**
	 * Login providers.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_providers( $item ): string {
		$providers = array_filter( explode( ',', (string) $item['providers'] ) );
		return esc_html( $providers ? implode( ', ', array_map( array( HS_HearthPulse_Users_Admin::class, 'provider_label' ), $providers ) ) : '—' );
	}

	/**
	 * Subscription status and sources.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_subscription( $item ): string {
		return esc_html( HS_HearthPulse_Users_Admin::subscription_text( $item, (int) $item['manual'] > 0, $item['manual_until'] ) );
	}

	/**
	 * Country.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_country( $item ): string {
		return esc_html( '' !== (string) $item['country'] ? (string) $item['country'] : '—' );
	}

	/**
	 * Registration date.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_created( $item ): string {
		return esc_html( HS_HearthPulse_Users_Admin::date( $item['created_at'] ) );
	}

	/**
	 * Last session activity.
	 *
	 * @param array<string, mixed> $item Row.
	 */
	protected function column_seen( $item ): string {
		return esc_html( HS_HearthPulse_Users_Admin::date( $item['last_seen'] ) );
	}
}
