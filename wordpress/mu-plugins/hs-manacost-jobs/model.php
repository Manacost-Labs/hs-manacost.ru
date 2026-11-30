<?php
/**
 * Vacancy data model: post type, category taxonomy, stored fields and capability.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns registration and normalization of vacancy data.
 */
final class HS_Jobs_Model {

	public const POST_TYPE = 'hs_vacancy';
	public const TAXONOMY  = 'hs_vacancy_cat';
	public const CAP       = 'manage_hs_jobs';
	public const SLUG      = 'jobs';
	public const META      = '_hs_vacancy_data';
	public const TERM_META = 'hs_vacancy_style';

	/** Bump to re-flush rewrite rules once after the permalink structure changes. */
	public const REWRITE_VERSION = '1';

	/** Text field => maximum length in characters. */
	public const TEXT_FIELDS = array(
		'summary'  => 220,
		'pay'      => 60,
		'pay_unit' => 60,
		'format'   => 60,
		'load'     => 80,
		'start'    => 80,
		'until'    => 10,
	);

	/** List field => array( maximum items, maximum characters per item ). */
	public const LIST_FIELDS = array(
		'tags'         => array( 6, 40 ),
		'tasks'        => array( 12, 300 ),
		'requirements' => array( 12, 300 ),
		'bonus'        => array( 12, 300 ),
		'offer'        => array( 12, 300 ),
	);

	public const FLAG_FIELDS = array( 'hot', 'closed' );

	/** Safelisted schema.org employment types: key => admin label. Empty means «not specified». */
	public const EMPLOYMENT = array(
		'PART_TIME'  => 'Частичная занятость',
		'FULL_TIME'  => 'Полная занятость',
		'CONTRACTOR' => 'Сдельно, по договору',
		'TEMPORARY'  => 'Разовый проект',
		'INTERN'     => 'Стажировка',
		'VOLUNTEER'  => 'Волонтёрство',
	);

	/** Newspaper view counter kept by the site's views service. */
	public const VIEWS_META = 'post_views_count';

	/** Safelisted category colors: key => hex. */
	public const COLORS = array(
		'gold'   => '#dd8500',
		'red'    => '#e0262b',
		'purple' => '#8e44ad',
		'blue'   => '#2a77bf',
		'green'  => '#1f9d55',
		'navy'   => '#0d3c5b',
	);

	/** Safelisted category icons. */
	public const ICONS = array( 'edit', 'video', 'design', 'dev', 'comm', 'star' );

	/** Hook registration. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_types' ) );
		add_filter( 'user_has_cap', array( self::class, 'grant_capability' ) );
	}

	/** Register the vacancy post type, its taxonomy and stored fields. */
	public static function register_types(): void {
		$caps = array_fill_keys(
			array( 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'publish_posts', 'read_private_posts', 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts', 'create_posts' ),
			self::CAP
		);
		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'               => 'Вакансии',
					'singular_name'      => 'Вакансия',
					'menu_name'          => 'Вакансии',
					'add_new'            => 'Добавить вакансию',
					'add_new_item'       => 'Новая вакансия',
					'edit_item'          => 'Редактировать вакансию',
					'new_item'           => 'Новая вакансия',
					'view_item'          => 'Открыть вакансию',
					'search_items'       => 'Искать вакансии',
					'not_found'          => 'Вакансий пока нет',
					'not_found_in_trash' => 'В корзине вакансий нет',
					'all_items'          => 'Все вакансии',
				),
				'public'              => true,
				'show_in_rest'        => false,
				'exclude_from_search' => true,
				'show_in_menu'        => true,
				'menu_position'       => 26,
				'menu_icon'           => 'dashicons-id-alt',
				'supports'            => array( 'title' ),
				'has_archive'         => false,
				'rewrite'             => array(
					'slug'       => self::SLUG,
					'with_front' => false,
				),
				'capability_type'     => array( 'hs_vacancy', 'hs_vacancies' ),
				'capabilities'        => $caps,
				'map_meta_cap'        => true,
			)
		);
		register_taxonomy(
			self::TAXONOMY,
			self::POST_TYPE,
			array(
				'labels'            => array(
					'name'          => 'Категории вакансий',
					'singular_name' => 'Категория',
					'menu_name'     => 'Категории',
					'add_new_item'  => 'Добавить категорию',
					'edit_item'     => 'Редактировать категорию',
					'not_found'     => 'Категорий пока нет',
				),
				'public'            => false,
				'show_ui'           => true,
				'show_in_rest'      => false,
				'show_admin_column' => true,
				'hierarchical'      => true,
				'rewrite'           => false,
				'query_var'         => false,
				'capabilities'      => array(
					'manage_terms' => self::CAP,
					'edit_terms'   => self::CAP,
					'delete_terms' => self::CAP,
					'assign_terms' => self::CAP,
				),
			)
		);
		register_post_meta(
			self::POST_TYPE,
			self::META,
			array(
				'type'              => 'object',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => array( self::class, 'sanitize' ),
				'auth_callback'     => array( self::class, 'can_manage' ),
			)
		);
		register_term_meta(
			self::TAXONOMY,
			self::TERM_META,
			array(
				'type'              => 'object',
				'single'            => true,
				'show_in_rest'      => false,
				'sanitize_callback' => array( self::class, 'sanitize_style' ),
				'auth_callback'     => array( self::class, 'can_manage' ),
			)
		);
	}

	/**
	 * Administrators manage vacancies; other roles need the capability granted explicitly.
	 *
	 * @param array<string, bool> $allcaps Capabilities of the user.
	 * @return array<string, bool>
	 */
	public static function grant_capability( array $allcaps ): array {
		if ( ! empty( $allcaps['manage_options'] ) ) {
			$allcaps[ self::CAP ] = true;
		}
		return $allcaps;
	}

	/**
	 * Meta auth callback: checks the user WordPress asks about.
	 *
	 * @param bool   $allowed   Default decision.
	 * @param string $meta_key  Meta key.
	 * @param int    $object_id Object ID.
	 * @param int    $user_id   User ID.
	 */
	public static function can_manage( $allowed = false, $meta_key = '', $object_id = 0, $user_id = 0 ): bool {
		unset( $allowed, $meta_key, $object_id );
		return $user_id > 0 ? user_can( (int) $user_id, self::CAP ) : current_user_can( self::CAP );
	}

	/**
	 * Normalize raw form or stored input into the canonical vacancy field set.
	 *
	 * @param mixed $input Raw input.
	 * @return array<string, mixed>
	 */
	public static function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$data  = array();
		foreach ( self::TEXT_FIELDS as $key => $max ) {
			$data[ $key ] = self::clean_text( $input[ $key ] ?? '', $max );
		}
		foreach ( self::LIST_FIELDS as $key => $limits ) {
			$data[ $key ] = self::clean_list( $input[ $key ] ?? array(), $limits[0], $limits[1], 'tags' === $key );
		}
		foreach ( self::FLAG_FIELDS as $key ) {
			$data[ $key ] = ! empty( $input[ $key ] );
		}
		$data['until']      = self::clean_date( $data['until'] );
		$employment         = $input['employment'] ?? '';
		$data['employment'] = is_string( $employment ) && isset( self::EMPLOYMENT[ $employment ] ) ? $employment : '';
		$data['examples']   = HS_Jobs_Examples::clean( $input['examples'] ?? array() );
		return $data;
	}

	/**
	 * Normalize category style input.
	 *
	 * @param mixed $input Raw input.
	 * @return array{color: string, icon: string, order: int}
	 */
	public static function sanitize_style( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$color = is_string( $input['color'] ?? null ) && isset( self::COLORS[ $input['color'] ] ) ? $input['color'] : 'navy';
		$icon  = is_string( $input['icon'] ?? null ) && in_array( $input['icon'], self::ICONS, true ) ? $input['icon'] : 'star';
		$order = is_numeric( $input['order'] ?? null ) ? max( -999, min( 999, (int) $input['order'] ) ) : 0;
		return array(
			'color' => $color,
			'icon'  => $icon,
			'order' => $order,
		);
	}

	/**
	 * Single-line text limited to a character count.
	 *
	 * @param mixed $value Raw value.
	 * @param int   $max   Maximum characters.
	 */
	private static function clean_text( $value, int $max ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		return mb_substr( sanitize_text_field( (string) $value ), 0, $max );
	}

	/**
	 * A list from an array or from text with one item per line (tags: also comma separated).
	 *
	 * @param mixed $value     Raw value.
	 * @param int   $max_items Maximum items.
	 * @param int   $max_chars Maximum characters per item.
	 * @param bool  $commas    Whether commas separate items.
	 * @return list<string>
	 */
	private static function clean_list( $value, int $max_items, int $max_chars, bool $commas ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( $commas ? '/[\r\n,]+/' : '/[\r\n]+/', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}
		$items = array();
		foreach ( $value as $item ) {
			$item = self::clean_text( $item, $max_chars );
			if ( '' !== $item ) {
				$items[] = $item;
			}
		}
		return array_slice( array_values( array_unique( $items ) ), 0, $max_items );
	}

	/**
	 * Accept only a real calendar date in Y-m-d.
	 *
	 * @param string $value Candidate date.
	 */
	private static function clean_date( string $value ): string {
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d', $value );
		return $date && $date->format( 'Y-m-d' ) === $value ? $value : '';
	}

	/**
	 * Fields with defaults applied.
	 *
	 * @param int $post_id Vacancy ID.
	 * @return array<string, mixed>
	 */
	public static function fields( int $post_id ): array {
		$data = self::sanitize( get_post_meta( $post_id, self::META, true ) );
		if ( '' === $data['format'] ) {
			$data['format'] = 'Удалённо';
		}
		if ( '' === $data['start'] ) {
			$data['start'] = 'Сразу после тестового';
		}
		return $data;
	}

	/**
	 * Whether a vacancy accepts applications on the given site-local date.
	 *
	 * @param array<string, mixed> $fields Normalized fields.
	 * @param string               $today  Site-local date in Y-m-d.
	 */
	public static function is_open( array $fields, string $today ): bool {
		if ( ! empty( $fields['closed'] ) ) {
			return false;
		}
		$until = (string) ( $fields['until'] ?? '' );
		return '' === $until || $until >= $today;
	}

	/** Site-local date in Y-m-d. */
	public static function today(): string {
		$date = wp_date( 'Y-m-d' );
		return is_string( $date ) ? $date : gmdate( 'Y-m-d' );
	}

	/**
	 * Normalized category style for a term.
	 *
	 * @param WP_Term $term Category term.
	 * @return array{slug: string, name: string, color: string, icon: string, order: int}
	 */
	public static function category( WP_Term $term ): array {
		$style = self::sanitize_style( get_term_meta( $term->term_id, self::TERM_META, true ) );
		return array(
			'slug'  => $term->slug,
			'name'  => $term->name,
			'color' => self::COLORS[ $style['color'] ],
			'icon'  => $style['icon'],
			'order' => $style['order'],
		);
	}

	/**
	 * Category used for vacancies without one.
	 *
	 * @return array{slug: string, name: string, color: string, icon: string, order: int}
	 */
	public static function fallback_category(): array {
		return array(
			'slug'  => 'other',
			'name'  => 'Другое',
			'color' => self::COLORS['navy'],
			'icon'  => 'star',
			'order' => 999,
		);
	}

	/**
	 * Public representation of one vacancy.
	 *
	 * @param WP_Post $post Vacancy post.
	 * @return array<string, mixed>
	 */
	public static function vacancy( WP_Post $post ): array {
		$fields = self::fields( $post->ID );
		$terms  = get_the_terms( $post, self::TAXONOMY );
		$term   = is_array( $terms ) && $terms ? reset( $terms ) : null;
		return array_merge(
			$fields,
			array(
				'id'       => $post->ID,
				'slug'     => $post->post_name,
				'title'    => $post->post_title,
				'url'      => (string) get_permalink( $post ),
				'status'   => $post->post_status,
				'time'     => (int) get_post_time( 'U', true, $post ),
				'open'     => self::is_open( $fields, self::today() ),
				'category' => $term instanceof WP_Term ? self::category( $term ) : self::fallback_category(),
			)
		);
	}

	/**
	 * Open vacancies visible to the current visitor, urgent first, newest next.
	 *
	 * @param bool $public_only Ignore the viewer's rights (search metadata must describe the public page).
	 * @return list<array<string, mixed>>
	 */
	public static function open_vacancies( bool $public_only = false ): array {
		$statuses = ! $public_only && current_user_can( self::CAP ) ? array( 'publish', 'private' ) : array( 'publish' );
		$query    = new WP_Query(
			array(
				'post_type'              => self::POST_TYPE,
				'post_status'            => $statuses,
				'posts_per_page'         => 100,
				'orderby'                => 'date',
				'order'                  => 'DESC',
				'has_password'           => false,
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => true,
			)
		);
		$items    = array();
		foreach ( $query->posts as $post ) {
			if ( $post instanceof WP_Post ) {
				$vacancy = self::vacancy( $post );
				if ( $vacancy['open'] ) {
					$items[] = $vacancy;
				}
			}
		}
		usort(
			$items,
			static function ( array $a, array $b ): int {
				return array( (int) $b['hot'], $b['time'] ) <=> array( (int) $a['hot'], $a['time'] );
			}
		);
		return $items;
	}

	/**
	 * Views counted by the site's views service (logged-in users and bots are not counted).
	 *
	 * @param int $post_id Post ID.
	 */
	public static function views( int $post_id ): int {
		return max( 0, (int) get_post_meta( $post_id, self::VIEWS_META, true ) );
	}

	/**
	 * Published vacancies that no longer accept applications (for sitemap exclusion).
	 *
	 * @return list<int>
	 */
	public static function closed_ids(): array {
		$ids    = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'publish',
				'posts_per_page' => 100,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			)
		);
		$today  = self::today();
		$closed = array();
		foreach ( $ids as $id ) {
			if ( ! self::is_open( self::fields( (int) $id ), $today ) ) {
				$closed[] = (int) $id;
			}
		}
		return $closed;
	}

	/**
	 * Group vacancies by category in category order.
	 *
	 * @param list<array<string, mixed>> $vacancies Vacancies.
	 * @return list<array{category: array<string, mixed>, items: list<array<string, mixed>>}>
	 */
	public static function group( array $vacancies ): array {
		$groups = array();
		foreach ( $vacancies as $vacancy ) {
			$slug = $vacancy['category']['slug'];
			if ( ! isset( $groups[ $slug ] ) ) {
				$groups[ $slug ] = array(
					'category' => $vacancy['category'],
					'items'    => array(),
				);
			}
			$groups[ $slug ]['items'][] = $vacancy;
		}
		usort(
			$groups,
			static function ( array $a, array $b ): int {
				return array( $a['category']['order'], $a['category']['name'] ) <=> array( $b['category']['order'], $b['category']['name'] );
			}
		);
		return $groups;
	}
}
