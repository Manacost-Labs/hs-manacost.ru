<?php
/**
 * [su_posts_grid] — responsive grid or list of posts.
 *
 * Not part of Shortcodes Ultimate 7.9.3, Extra 1.8.2 or Skins 1.6.1 (it exists only in SU Pro).
 * Own implementation of the attributes documented at https://getshortcodes.com/docs/posts-grid/
 * with the same markup class names (sue-posts-grid-*).
 *
 * Security: only published posts of public post types are queried; password-protected posts show no excerpt.
 * AJAX pagination accepts only attribute sets signed by the server (no nonce, so cached pages keep working).
 */

defined( 'ABSPATH' ) || exit;

add_action( 'init', 'mcs_posts_grid_register', 35 );
add_action( 'init', 'mcs_posts_grid_register_assets' );
add_action( 'wp_ajax_mcs_posts_grid', 'mcs_posts_grid_ajax' );
add_action( 'wp_ajax_nopriv_mcs_posts_grid', 'mcs_posts_grid_ajax' );

function mcs_posts_grid_register_assets() {
	$base = plugin_dir_path( __FILE__ );
	wp_register_style( 'mcs-posts-grid', plugins_url( 'posts-grid.css', __FILE__ ), array(), filemtime( $base . 'posts-grid.css' ) );
	wp_register_script( 'mcs-posts-grid', plugins_url( 'posts-grid.js', __FILE__ ), array(), filemtime( $base . 'posts-grid.js' ), true );
}

function mcs_posts_grid_yes_no( $default, $name, $desc = '' ) {
	return array( 'type' => 'bool', 'default' => $default, 'name' => $name, 'desc' => $desc );
}

function mcs_posts_grid_slider( $default, $min, $max, $name, $desc = '' ) {
	return array( 'type' => 'slider', 'min' => $min, 'max' => $max, 'step' => 1, 'default' => $default, 'name' => $name, 'desc' => $desc );
}

/**
 * Generator field for "taxonomy": the SU 7.5.3 taxonomy list has no "any" option, which is the default here.
 */
function mcs_posts_grid_taxonomy_field( $id, $field ) {
	$field['values'] = array( 'any' => 'any' );
	foreach ( get_taxonomies( array( 'public' => true ), 'objects' ) as $taxonomy ) {
		$field['values'][ $taxonomy->name ] = $taxonomy->label;
	}
	return Su_Generator_Views::select( $id, $field );
}

function mcs_posts_grid_register() {
	su_add_shortcode(
		array(
			'id'       => 'posts_grid',
			'callback' => 'mcs_shortcode_posts_grid',
			'name'     => 'Сетка записей',
			'type'     => 'single',
			'group'    => 'other extra',
			'desc'     => 'Записи сайта в адаптивной сетке или списке',
			'atts'     => array(
				'post_type'                => array( 'type' => 'post_type', 'multiple' => true, 'values' => array(), 'default' => 'post', 'name' => 'Тип записей', 'desc' => '' ),
				'taxonomy'                 => array( 'type' => 'mcs_taxonomy_any', 'callback' => 'mcs_posts_grid_taxonomy_field', 'values' => array(), 'default' => 'any', 'name' => 'Таксономия', 'desc' => '«any» — без фильтра по таксономии.' ),
				'terms'                    => array( 'type' => 'term', 'multiple' => true, 'values' => array(), 'default' => '', 'name' => 'Термины', 'desc' => 'ID или ярлыки через запятую.' ),
				'operator'                 => array( 'type' => 'select', 'values' => array( 'IN' => 'IN', 'NOT IN' => 'NOT IN', 'AND' => 'AND' ), 'default' => 'IN', 'name' => 'Условие для терминов', 'desc' => '' ),
				'include'                  => array( 'default' => '', 'name' => 'Только записи (ID)', 'desc' => 'Через запятую.' ),
				'exclude'                  => array( 'default' => '', 'name' => 'Исключить записи (ID)', 'desc' => 'Через запятую.' ),
				'author'                   => array( 'default' => '', 'name' => 'Авторы (ID)', 'desc' => 'Через запятую.' ),
				'keyword'                  => array( 'default' => '', 'name' => 'Поиск по слову', 'desc' => '' ),
				'posts_per_page'           => mcs_posts_grid_slider( 6, -1, 10000, 'Записей на странице', '-1 — все записи.' ),
				'paged'                    => mcs_posts_grid_slider( 1, 1, 10000, 'Начальная страница' ),
				'orderby'                  => array(
					'type'    => 'select',
					'values'  => array_combine(
						array( 'none', 'id', 'author', 'title', 'name', 'date', 'modified', 'parent', 'rand', 'comment_count', 'menu_order', 'meta_value', 'meta_value_num', 'post__in' ),
						array( 'none', 'id', 'author', 'title', 'name', 'date', 'modified', 'parent', 'rand', 'comment_count', 'menu_order', 'meta_value', 'meta_value_num', 'post__in' )
					),
					'default' => 'date',
					'name'    => 'Сортировка',
					'desc'    => '',
				),
				'order'                    => array( 'type' => 'select', 'values' => array( 'DESC' => 'По убыванию', 'ASC' => 'По возрастанию' ), 'default' => 'DESC', 'name' => 'Порядок', 'desc' => '' ),
				'ignore_sticky'            => mcs_posts_grid_yes_no( 'yes', 'Не поднимать прилепленные записи' ),
				'layout'                   => array( 'type' => 'select', 'values' => array( 'grid' => 'Сетка', 'list' => 'Список' ), 'default' => 'grid', 'name' => 'Вид', 'desc' => '' ),
				'grid_columns'             => mcs_posts_grid_slider( 3, 1, 12, 'Колонок на компьютере' ),
				'grid_tablet_columns'      => mcs_posts_grid_slider( 2, 1, 12, 'Колонок на планшете' ),
				'grid_mobile_columns'      => mcs_posts_grid_slider( 1, 1, 12, 'Колонок на телефоне' ),
				'list_thumbnail_max_width' => mcs_posts_grid_slider( 300, 20, 1200, 'Ширина картинки в списке', 'В пикселях.' ),
				'horizontal_gap'           => mcs_posts_grid_slider( 24, 0, 200, 'Горизонтальный отступ', 'В пикселях.' ),
				'vertical_gap'             => mcs_posts_grid_slider( 24, 0, 200, 'Вертикальный отступ', 'В пикселях.' ),
				'skin'                     => array( 'type' => 'select', 'values' => array( 'default' => 'По умолчанию' ), 'default' => 'default', 'name' => 'Скин', 'desc' => '' ),
				'accent_color'             => array( 'type' => 'color', 'values' => array(), 'default' => '#0088ff', 'name' => 'Акцентный цвет', 'desc' => 'Ссылки заголовков и пагинация.' ),
				'show_image'               => mcs_posts_grid_yes_no( 'yes', 'Картинка записи' ),
				'image_size'               => array( 'default' => 'medium_large', 'name' => 'Размер картинки', 'desc' => 'full или зарегистрированный размер.' ),
				'image_ratio'              => array( 'default' => '16:9', 'name' => 'Пропорции картинки', 'desc' => '21:9, 16:9, 16:10, 5:4, 4:3, 3:2, 2:1, 1:1, 1:2, 2:3, 3:4, 4:5, 10:16, 9:16, 9:21 или число.' ),
				'image_border_radius'      => mcs_posts_grid_slider( 5, 0, 200, 'Скругление картинки', 'В пикселях.' ),
				'show_title'               => mcs_posts_grid_yes_no( 'yes', 'Заголовок' ),
				'title_tag'                => array( 'type' => 'select', 'values' => array( 'h2' => 'h2', 'h3' => 'h3', 'h4' => 'h4', 'h5' => 'h5', 'h6' => 'h6' ), 'default' => 'h3', 'name' => 'Тег заголовка', 'desc' => '' ),
				'title_text_size'          => mcs_posts_grid_slider( 0, 0, 120, 'Размер заголовка', '0 — по умолчанию.' ),
				'show_meta'                => mcs_posts_grid_yes_no( 'yes', 'Метаданные' ),
				'meta_fields'              => array( 'default' => 'date, category', 'name' => 'Поля метаданных', 'desc' => 'date, category, author, comments, modified — через запятую, в нужном порядке.' ),
				'show_excerpt'             => mcs_posts_grid_yes_no( 'yes', 'Отрывок' ),
				'excerpt_length'           => mcs_posts_grid_slider( 18, 0, 500, 'Длина отрывка', 'В словах.' ),
				'show_read_more'           => mcs_posts_grid_yes_no( 'no', 'Ссылка «Читать далее»' ),
				'read_more_text'           => array( 'default' => 'Read more...', 'name' => 'Текст ссылки', 'desc' => '' ),
				'pagination'               => array(
					'type'    => 'select',
					'values'  => array(
						'none'                  => 'Без пагинации',
						'ajax-numbers'          => 'AJAX: номера страниц',
						'ajax-prev-next'        => 'AJAX: назад/далее',
						'deep-links-numbers'    => 'Ссылки: номера страниц',
						'deep-links-prev-next'  => 'Ссылки: назад/далее',
					),
					'default' => 'ajax-numbers',
					'name'    => 'Пагинация',
					'desc'    => '',
				),
				'open_links_in_new_tab'    => mcs_posts_grid_yes_no( 'no', 'Открывать в новой вкладке' ),
				'empty_text'               => array( 'default' => 'No posts', 'name' => 'Текст, если записей нет', 'desc' => '' ),
				'class'                    => array( 'type' => 'extra_css_class', 'default' => '', 'name' => __( 'Extra CSS class', 'shortcodes-ultimate' ), 'desc' => __( 'Additional CSS class name(s) separated by space(s)', 'shortcodes-ultimate' ) ),
			),
		)
	);
}

/* ---------- helpers ---------- */

function mcs_pg_int( $value, $min, $max, $fallback ) {
	if ( ! is_numeric( $value ) ) {
		return $fallback;
	}
	$value = (int) $value;
	return ( $value < $min || $value > $max ) ? $fallback : $value;
}

function mcs_pg_ids( $value ) {
	return array_values( array_filter( array_map( 'absint', preg_split( '/[\s,]+/', (string) $value ) ) ) );
}

function mcs_pg_list( $value ) {
	return array_values( array_filter( array_map( 'trim', explode( ',', (string) $value ) ), 'strlen' ) );
}

function mcs_pg_color( $value, $fallback ) {
	$value = trim( (string) $value );
	return preg_match( '/^(#[0-9a-f]{3,8}|(?:rgb|hsl)a?\([0-9.,%\s\/-]+\)|[a-z]{3,20})$/i', $value ) ? $value : $fallback;
}

function mcs_pg_ratio( $value ) {
	$value = trim( (string) $value );
	if ( preg_match( '/^(\d+(?:\.\d+)?)\s*[:\/]\s*(\d+(?:\.\d+)?)$/', $value, $m ) && (float) $m[2] > 0 ) {
		return $m[1] . ' / ' . $m[2];
	}
	if ( is_numeric( $value ) && (float) $value > 0 ) {
		return (string) (float) $value;
	}
	return '16 / 9';
}

/** Attributes that may travel to the AJAX handler (exactly what the author wrote, nothing else). */
function mcs_pg_public_atts( $raw ) {
	$defaults = su_get_shortcode_defaults( 'posts_grid' );
	$out      = array();
	foreach ( (array) $raw as $key => $value ) {
		if ( is_string( $key ) && array_key_exists( $key, $defaults ) && 'paged' !== $key ) {
			$out[ $key ] = (string) $value;
		}
	}
	ksort( $out );
	return $out;
}

function mcs_pg_sign( array $public ) {
	return wp_hash( 'mcs_posts_grid|' . wp_json_encode( $public ) );
}

/* ---------- query ---------- */

function mcs_pg_query_args( array $atts, $paged ) {
	$public_types = get_post_types( array( 'public' => true ) );
	unset( $public_types['attachment'] );
	$types = array_values( array_intersect( mcs_pg_list( $atts['post_type'] ), $public_types ) );
	if ( ! $types ) {
		$types = array( 'post' );
	}

	$orderby = in_array( $atts['orderby'], array( 'none', 'id', 'author', 'title', 'name', 'date', 'modified', 'parent', 'rand', 'comment_count', 'menu_order', 'meta_value', 'meta_value_num', 'post__in' ), true ) ? $atts['orderby'] : 'date';
	$args    = array(
		'post_type'           => $types,
		'post_status'         => 'publish',
		'has_password'        => null,
		'posts_per_page'      => mcs_pg_int( $atts['posts_per_page'], -1, 10000, 6 ),
		'paged'               => $paged,
		'orderby'             => 'id' === $orderby ? 'ID' : $orderby,
		'order'               => 'ASC' === strtoupper( $atts['order'] ) ? 'ASC' : 'DESC',
		'ignore_sticky_posts' => 'no' !== $atts['ignore_sticky'],
		'no_found_rows'       => 'none' === $atts['pagination'],
	);
	if ( $ids = mcs_pg_ids( $atts['include'] ) ) {
		$args['post__in'] = $ids;
	}
	if ( $ids = mcs_pg_ids( $atts['exclude'] ) ) {
		$args['post__not_in'] = $ids;
	}
	if ( $ids = mcs_pg_ids( $atts['author'] ) ) {
		$args['author__in'] = $ids;
	}
	if ( '' !== trim( $atts['keyword'] ) ) {
		$args['s'] = sanitize_text_field( $atts['keyword'] );
	}
	$taxonomy = sanitize_key( $atts['taxonomy'] );
	$terms    = mcs_pg_list( $atts['terms'] );
	if ( $taxonomy && 'any' !== $taxonomy && taxonomy_exists( $taxonomy ) && $terms ) {
		$numeric             = count( array_filter( $terms, 'is_numeric' ) ) === count( $terms );
		$operator            = in_array( $atts['operator'], array( 'IN', 'NOT IN', 'AND' ), true ) ? $atts['operator'] : 'IN';
		$args['tax_query'][] = array(
			'taxonomy' => $taxonomy,
			'field'    => $numeric ? 'term_id' : 'slug',
			'terms'    => $numeric ? array_map( 'absint', $terms ) : array_map( 'sanitize_title', $terms ),
			'operator' => $operator,
		);
	}
	return $args;
}

/* ---------- rendering ---------- */

function mcs_pg_meta( $post, array $fields ) {
	$items = array();
	foreach ( $fields as $field ) {
		switch ( $field ) {
			case 'date':
				$items[] = '<span class="sue-posts-grid-meta-date"><time datetime="' . esc_attr( get_the_date( 'c', $post ) ) . '">' . esc_html( get_the_date( '', $post ) ) . '</time></span>';
				break;
			case 'modified':
				$items[] = '<span class="sue-posts-grid-meta-modified"><time datetime="' . esc_attr( get_the_modified_date( 'c', $post ) ) . '">' . esc_html( get_the_modified_date( '', $post ) ) . '</time></span>';
				break;
			case 'category':
				$names = wp_list_pluck( (array) get_the_category( $post->ID ), 'name' );
				if ( $names ) {
					$items[] = '<span class="sue-posts-grid-meta-category">' . esc_html( implode( ', ', $names ) ) . '</span>';
				}
				break;
			case 'author':
				$items[] = '<span class="sue-posts-grid-meta-author">' . esc_html( get_the_author_meta( 'display_name', $post->post_author ) ) . '</span>';
				break;
			case 'comments':
				$count   = (int) get_comments_number( $post );
				$items[] = '<span class="sue-posts-grid-meta-comments">' . esc_html( sprintf( _n( '%s comment', '%s comments', $count ), number_format_i18n( $count ) ) ) . '</span>';
				break;
		}
	}
	return $items ? '<div class="sue-posts-grid-meta">' . implode( '', $items ) . '</div>' : '';
}

function mcs_pg_render_items( WP_Query $query, array $atts ) {
	$target   = 'yes' === $atts['open_links_in_new_tab'] ? ' target="_blank" rel="noopener"' : '';
	$tag      = in_array( $atts['title_tag'], array( 'h2', 'h3', 'h4', 'h5', 'h6' ), true ) ? $atts['title_tag'] : 'h3';
	$fields   = array_intersect( array_map( 'strtolower', mcs_pg_list( $atts['meta_fields'] ) ), array( 'date', 'category', 'author', 'comments', 'modified' ) );
	$size     = sanitize_key( $atts['image_size'] ) ? $atts['image_size'] : 'medium_large';
	$out      = '';
	foreach ( $query->posts as $post ) {
		$link      = get_permalink( $post );
		$has_image = 'yes' === $atts['show_image'] && has_post_thumbnail( $post );
		$out      .= '<article id="sue-posts-grid-post-' . (int) $post->ID . '" class="sue-posts-grid-post' . ( $has_image ? ' sue-posts-grid-post-has-media' : '' ) . '">';
		if ( $has_image ) {
			$out .= '<div class="sue-posts-grid-media"><a class="sue-posts-grid-image-link" href="' . esc_url( $link ) . '"' . $target . ' tabindex="-1" aria-hidden="true">'
				. get_the_post_thumbnail( $post, $size, array( 'class' => 'sue-posts-grid-image', 'alt' => '' ) ) . '</a></div>';
		}
		$out .= '<div class="sue-posts-grid-content">';
		if ( 'yes' === $atts['show_title'] ) {
			$out .= '<' . $tag . ' class="sue-posts-grid-title"><a href="' . esc_url( $link ) . '"' . $target . '>' . esc_html( get_the_title( $post ) ) . '</a></' . $tag . '>';
		}
		if ( 'yes' === $atts['show_meta'] ) {
			$out .= mcs_pg_meta( $post, $fields );
		}
		if ( 'yes' === $atts['show_excerpt'] && ! post_password_required( $post ) ) {
			$length  = mcs_pg_int( $atts['excerpt_length'], 0, 10000, 18 );
			$source  = has_excerpt( $post ) ? $post->post_excerpt : strip_shortcodes( $post->post_content );
			$excerpt = wp_trim_words( wp_strip_all_tags( $source ), $length, '&hellip;' );
			if ( '' !== $excerpt ) {
				$out .= '<div class="sue-posts-grid-excerpt">' . $excerpt . '</div>';
			}
		}
		if ( 'yes' === $atts['show_read_more'] ) {
			$out .= '<a class="sue-posts-grid-read-more" href="' . esc_url( $link ) . '"' . $target . '>' . esc_html( $atts['read_more_text'] ) . '</a>';
		}
		$out .= '</div></article>';
	}
	return $out;
}

function mcs_pg_page_url( $key, $page ) {
	global $mcs_pg_base_url; // Set by the AJAX handler: links must point to the page, not to admin-ajax.php.
	$base = $mcs_pg_base_url ? $mcs_pg_base_url : false;
	return esc_url( add_query_arg( $key, $page > 1 ? $page : false, $base ) );
}

function mcs_pg_pagination( WP_Query $query, array $atts, $paged, $key ) {
	$mode  = $atts['pagination'];
	$total = (int) $query->max_num_pages;
	if ( 'none' === $mode || $total < 2 ) {
		return '';
	}
	$numbers = in_array( $mode, array( 'ajax-numbers', 'deep-links-numbers' ), true );
	$link    = function ( $page, $label, $class ) use ( $key ) {
		return '<a class="' . esc_attr( $class ) . '" href="' . mcs_pg_page_url( $key, $page ) . '" data-page="' . (int) $page . '">' . esc_html( $label ) . '</a>';
	};
	$html = '';
	if ( $numbers ) {
		if ( $paged > 1 ) {
			$html .= $link( $paged - 1, 'Назад', 'sue-posts-grid-page-prev sue-posts-grid-page' );
		}
		$shown = array_unique( array_filter( array( 1, $paged - 2, $paged - 1, $paged, $paged + 1, $paged + 2, $total ), function ( $p ) use ( $total ) {
			return $p >= 1 && $p <= $total;
		} ) );
		sort( $shown );
		$prev = 0;
		foreach ( $shown as $page ) {
			if ( $prev && $page - $prev > 1 ) {
				$html .= '<span class="sue-posts-grid-page sue-posts-grid-page-dots">&hellip;</span>';
			}
			$html .= $page === $paged
				? '<span aria-current="page" class="sue-posts-grid-page sue-posts-grid-page-current">' . (int) $page . '</span>'
				: $link( $page, (string) $page, 'sue-posts-grid-page' );
			$prev  = $page;
		}
		if ( $paged < $total ) {
			$html .= $link( $paged + 1, 'Далее', 'sue-posts-grid-page-next sue-posts-grid-page' );
		}
		return '<nav class="sue-posts-grid-pagination sue-posts-grid-pagination-numbers" aria-label="Страницы записей">' . $html . '</nav>';
	}
	$html .= $paged > 1 ? $link( $paged - 1, 'Назад', 'sue-posts-grid-pagination-prev' ) : '<span class="sue-posts-grid-pagination-prev sue-posts-grid-pagination-disabled" aria-disabled="true">Назад</span>';
	$html .= $paged < $total ? $link( $paged + 1, 'Далее', 'sue-posts-grid-pagination-next' ) : '<span class="sue-posts-grid-pagination-next sue-posts-grid-pagination-disabled" aria-disabled="true">Далее</span>';
	return '<nav class="sue-posts-grid-pagination sue-posts-grid-pagination-prev-next" aria-label="Страницы записей">' . $html . '</nav>';
}

/** Items + pagination for one page. Used by the shortcode and by AJAX. */
function mcs_pg_render_page( array $atts, $paged, $key ) {
	$query = new WP_Query( mcs_pg_query_args( $atts, $paged ) );
	if ( ! $query->have_posts() ) {
		return '<div class="sue-posts-grid-empty">' . esc_html( $atts['empty_text'] ) . '</div>';
	}
	$html = '<div class="sue-posts-grid-items">' . mcs_pg_render_items( $query, $atts ) . '</div>' . mcs_pg_pagination( $query, $atts, $paged, $key );
	wp_reset_postdata();
	return $html;
}

function mcs_shortcode_posts_grid( $atts = null, $content = null ) {
	static $instance = 0;
	$instance++;

	$public = mcs_pg_public_atts( $atts );
	$atts   = su_parse_shortcode_atts( 'posts_grid', $atts );
	$id     = 'sue-posts-grid-' . substr( md5( wp_json_encode( $public ) . '|' . get_the_ID() . '|' . $instance ), 0, 12 );
	$key    = $id . '-page';
	$paged  = mcs_pg_int( $atts['paged'], 1, 10000, 1 );
	$mode   = in_array( $atts['pagination'], array( 'none', 'ajax-numbers', 'ajax-prev-next', 'deep-links-numbers', 'deep-links-prev-next' ), true ) ? $atts['pagination'] : 'ajax-numbers';
	$atts['pagination'] = $mode;
	if ( isset( $_GET[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- public, read-only pagination
		$paged = mcs_pg_int( wp_unslash( $_GET[ $key ] ), 1, 10000, $paged );
	}
	$layout = 'list' === $atts['layout'] ? 'list' : 'grid';
	$skin   = sanitize_html_class( $atts['skin'] ) ? sanitize_html_class( $atts['skin'] ) : 'default';
	$ajax   = 0 === strpos( $mode, 'ajax-' );

	$vars = array(
		'columns'                  => mcs_pg_int( $atts['grid_columns'], 1, 12, 3 ),
		'columns-tablet'           => mcs_pg_int( $atts['grid_tablet_columns'], 1, 12, 2 ),
		'columns-mobile'           => mcs_pg_int( $atts['grid_mobile_columns'], 1, 12, 1 ),
		'horizontal-gap'           => max( 0, (int) $atts['horizontal_gap'] ) . 'px',
		'vertical-gap'             => max( 0, (int) $atts['vertical_gap'] ) . 'px',
		'list-thumbnail-max-width' => mcs_pg_int( $atts['list_thumbnail_max_width'], 20, 1200, 300 ) . 'px',
		'image-ratio'              => mcs_pg_ratio( $atts['image_ratio'] ),
		'image-border-radius'      => max( 0, (int) $atts['image_border_radius'] ) . 'px',
		'accent-color'             => mcs_pg_color( $atts['accent_color'], '#0088ff' ),
	);
	$title_size = mcs_pg_int( $atts['title_text_size'], 0, 120, 0 );
	if ( $title_size ) {
		$vars['title-text-size'] = $title_size . 'px';
	}
	$style = '';
	foreach ( $vars as $name => $value ) {
		$style .= '--sue-posts-grid-' . $name . ':' . $value . ';';
	}
	$classes = 'sue-posts-grid sue-posts-grid-layout-' . $layout . ' sue-posts-grid-skin-' . $skin . ( $ajax ? ' sue-posts-grid-ajax' : '' ) . ' sue-posts-grid-has-accent-color' . su_get_css_class( $atts );

	$data = '';
	if ( $ajax ) {
		$data = ' data-ajax-url="' . esc_url( admin_url( 'admin-ajax.php' ) ) . '" data-atts="' . esc_attr( wp_json_encode( $public ) ) . '" data-sig="' . esc_attr( mcs_pg_sign( $public ) ) . '" data-page-key="' . esc_attr( $key ) . '"';
	}

	wp_enqueue_style( 'mcs-posts-grid' );
	if ( $ajax ) {
		wp_enqueue_script( 'mcs-posts-grid' );
	}

	return '<div id="' . esc_attr( $id ) . '" class="' . esc_attr( $classes ) . '" style="' . esc_attr( $style ) . '"' . $data . '>' . mcs_pg_render_page( $atts, $paged, $key ) . '</div>';
}

function mcs_posts_grid_ajax() {
	$public = json_decode( wp_unslash( $_POST['atts'] ?? '' ), true ); // phpcs:ignore WordPress.Security.NonceVerification -- signed attributes instead of a nonce
	$sig    = sanitize_text_field( wp_unslash( $_POST['sig'] ?? '' ) );   // phpcs:ignore WordPress.Security.NonceVerification
	$key    = sanitize_key( wp_unslash( $_POST['key'] ?? '' ) );          // phpcs:ignore WordPress.Security.NonceVerification
	$page   = mcs_pg_int( wp_unslash( $_POST['page'] ?? 1 ), 1, 10000, 1 ); // phpcs:ignore WordPress.Security.NonceVerification
	if ( ! is_array( $public ) || ! hash_equals( mcs_pg_sign( mcs_pg_public_atts( $public ) ), $sig ) ) {
		wp_send_json_error( null, 403 );
	}
	global $mcs_pg_base_url;
	$mcs_pg_base_url    = wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['base'] ?? '' ) ), home_url( '/' ) ); // phpcs:ignore WordPress.Security.NonceVerification
	$atts               = su_parse_shortcode_atts( 'posts_grid', mcs_pg_public_atts( $public ) );
	$atts['pagination'] = in_array( $atts['pagination'], array( 'ajax-numbers', 'ajax-prev-next' ), true ) ? $atts['pagination'] : 'ajax-numbers';
	wp_send_json_success( array( 'html' => mcs_pg_render_page( $atts, $page, $key ) ) );
}
