<?php
/**
 * Admin submenu screen «Медиафайлы → Избранное».
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the shared «Избранное» media page under upload.php.
 */
final class HS_Media_Favorites_Page {

	/** Screen hook suffix returned by add_media_page(). */
	public const SCREEN_HOOK = 'media_page_' . HS_Media_Favorites::PAGE_SLUG;

	/** Items rendered per page. */
	public const PER_PAGE = 24;

	/**
	 * Allowed MIME filter values.
	 *
	 * @var list<string>
	 */
	public const MIME_FILTERS = array( 'all', 'image', 'other' );

	/**
	 * MIME type prefixes matched by the «Другие» filter.
	 *
	 * @var list<string>
	 */
	public const OTHER_MIME_TYPES = array( 'application', 'audio', 'video', 'text', 'font', 'model' );

	/**
	 * Normalize a MIME filter query value.
	 *
	 * @param string $mime Raw MIME filter value.
	 * @return string
	 */
	public static function normalize_mime( string $mime ): string {
		$mime = sanitize_key( $mime );
		return in_array( $mime, self::MIME_FILTERS, true ) ? $mime : 'all';
	}

	/**
	 * Build bounded WP_Query arguments for favourite attachments.
	 *
	 * @param string $search Search query (title or filename).
	 * @param string $mime   MIME filter: all, image, other.
	 * @param int    $paged  1-based page number.
	 * @return array<string, mixed>
	 */
	public static function query_args( string $search, string $mime, int $paged ): array {
		$mime = self::normalize_mime( $mime );
		$args = array(
			'post_type'              => 'attachment',
			'post_status'            => 'inherit',
			'posts_per_page'         => self::PER_PAGE,
			'paged'                  => max( 1, $paged ),
			'orderby'                => 'date',
			'order'                  => 'DESC',
			'update_post_term_cache' => false,
			'meta_query'             => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- Indexed meta_key lookup, paginated attachments page.
				array(
					'key'     => HS_Media_Favorites::META_KEY,
					'compare' => 'EXISTS',
				),
			),
		);

		if ( '' !== $search ) {
			$args['s'] = $search;
		}
		if ( 'image' === $mime ) {
			$args['post_mime_type'] = 'image';
		} elseif ( 'other' === $mime ) {
			$args['post_mime_type'] = self::OTHER_MIME_TYPES;
		}

		return $args;
	}

	/**
	 * Build the URL for this screen with optional filter parameters.
	 *
	 * @param array<string, string|int> $params Extra query arguments.
	 * @return string
	 */
	public static function page_url( array $params = array() ): string {
		$base = array( 'page' => HS_Media_Favorites::PAGE_SLUG );
		return add_query_arg( array_merge( $base, $params ), admin_url( 'upload.php' ) );
	}

	/**
	 * Render the «Медиафайлы → Избранное» admin page.
	 *
	 * @return void
	 */
	public static function render(): void {
		if ( ! current_user_can( 'upload_files' ) ) {
			wp_die( esc_html__( 'Недостаточно прав для работы с медиатекой.', 'manacost' ), 403 );
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only filter and pagination on a capability-checked admin screen.
		$search = isset( $_GET['s'] ) && is_scalar( $_GET['s'] )
			? sanitize_text_field( wp_unslash( (string) $_GET['s'] ) )
			: '';
		$mime   = isset( $_GET['mime'] ) && is_scalar( $_GET['mime'] )
			? self::normalize_mime( sanitize_key( wp_unslash( (string) $_GET['mime'] ) ) )
			: 'all';
		$paged  = isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$query    = new WP_Query( self::query_args( $search, $mime, $paged ) );
		$posts    = array_values( array_filter( $query->posts, static fn( $item ) => $item instanceof WP_Post ) );
		$filtered = '' !== $search || 'all' !== $mime;

		echo '<div class="wrap hs-media-fav-page">';
		echo '<h1 class="wp-heading-inline">' . esc_html__( 'Избранные медиафайлы', 'manacost' ) . '</h1>';
		echo ' <a href="' . esc_url( admin_url( 'upload.php' ) ) . '" class="page-title-action">' . esc_html__( 'Библиотека', 'manacost' ) . '</a>';
		echo '<hr class="wp-header-end">';
		echo '<div class="hs-media-fav-page__notice notice inline" role="status" aria-live="polite" hidden></div>';

		self::render_toolbar( $search, $mime, (int) $query->found_posts, $filtered );

		if ( empty( $posts ) ) {
			self::render_empty( $filtered );
		} else {
			echo '<ul class="hs-media-fav-page__grid" data-hs-fav-grid>';
			foreach ( $posts as $attachment ) {
				self::render_card( $attachment );
			}
			echo '</ul>';
			self::render_empty( $filtered, true );
			self::render_pagination( $paged, (int) $query->max_num_pages, $search, $mime );
		}

		echo '</div>';
	}

	/**
	 * Render filter tabs, search form and total count.
	 *
	 * @param string $search   Active search term.
	 * @param string $mime     Active MIME filter.
	 * @param int    $total    Total matching attachments.
	 * @param bool   $filtered Whether a search or MIME filter is active.
	 * @return void
	 */
	private static function render_toolbar( string $search, string $mime, int $total, bool $filtered ): void {
		$tabs = array(
			'all'   => __( 'Все', 'manacost' ),
			'image' => __( 'Изображения', 'manacost' ),
			'other' => __( 'Другие файлы', 'manacost' ),
		);

		echo '<div class="hs-media-fav-page__bar">';
		echo '<ul class="subsubsub hs-media-fav-page__tabs" aria-label="' . esc_attr__( 'Фильтр по типу файлов', 'manacost' ) . '">';
		$index = 0;
		$count = count( $tabs );
		foreach ( $tabs as $key => $label ) {
			++$index;
			$params = array();
			if ( 'all' !== $key ) {
				$params['mime'] = $key;
			}
			if ( '' !== $search ) {
				$params['s'] = $search;
			}
			$current = $key === $mime;
			echo '<li><a href="' . esc_url( self::page_url( $params ) ) . '"'
				. ( $current ? ' class="current" aria-current="page"' : '' )
				. '>' . esc_html( $label ) . '</a>'
				. ( $index < $count ? ' | ' : '' )
				. '</li>';
		}
		echo '</ul>';

		echo '<form method="get" action="' . esc_url( admin_url( 'upload.php' ) ) . '" class="hs-media-fav-page__search" role="search">';
		echo '<input type="hidden" name="page" value="' . esc_attr( HS_Media_Favorites::PAGE_SLUG ) . '">';
		if ( 'all' !== $mime ) {
			echo '<input type="hidden" name="mime" value="' . esc_attr( $mime ) . '">';
		}
		echo '<label class="screen-reader-text" for="hs-media-fav-search">' . esc_html__( 'Поиск по названию или имени файла', 'manacost' ) . '</label>';
		echo '<input type="search" id="hs-media-fav-search" name="s" value="' . esc_attr( $search ) . '" placeholder="' . esc_attr__( 'Поиск по названию или файлу…', 'manacost' ) . '">';
		echo '<button type="submit" class="button">' . esc_html__( 'Найти', 'manacost' ) . '</button>';
		if ( $filtered ) {
			echo '<a class="button-link hs-media-fav-page__reset" href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Сбросить', 'manacost' ) . '</a>';
		}
		echo '</form>';
		echo '</div>';

		echo '<p class="hs-media-fav-page__summary" data-hs-fav-summary data-count="' . esc_attr( (string) $total ) . '">'
			. esc_html( sprintf( /* translators: %d: number of favourite media files. */ __( 'В избранном: %d', 'manacost' ), $total ) )
			. '</p>';
	}

	/**
	 * Render one favourite attachment card.
	 *
	 * @param WP_Post $attachment Attachment post.
	 * @return void
	 */
	private static function render_card( WP_Post $attachment ): void {
		$id       = $attachment->ID;
		$url      = (string) wp_get_attachment_url( $id );
		$file     = (string) get_attached_file( $id );
		$filename = '' !== $file ? wp_basename( $file ) : ( '' !== $url ? wp_basename( $url ) : (string) $id );
		$title    = trim( (string) get_the_title( $id ) );
		if ( '' === $title ) {
			$title = $filename;
		}
		$meta       = wp_get_attachment_metadata( $id );
		$dimensions = ( is_array( $meta ) && ! empty( $meta['width'] ) && ! empty( $meta['height'] ) )
			? sprintf( '%d × %d', (int) $meta['width'], (int) $meta['height'] )
			: '';
		$date       = (string) get_the_date( '', $attachment );
		$edit_url   = current_user_can( 'edit_post', $id ) ? (string) get_edit_post_link( $id, 'raw' ) : '';
		$is_image   = wp_attachment_is_image( $id );

		echo '<li class="hs-media-fav-card" data-id="' . esc_attr( (string) $id ) . '">';
		echo '<div class="hs-media-fav-card__thumb' . ( $is_image ? '' : ' is-icon' ) . '">';
		if ( $is_image ) {
			echo wp_get_attachment_image(
				$id,
				'medium',
				false,
				array(
					'loading'  => 'lazy',
					'decoding' => 'async',
					'alt'      => $title,
				)
			);
		} else {
			echo wp_get_attachment_image(
				$id,
				'thumbnail',
				true,
				array(
					'loading'  => 'lazy',
					'decoding' => 'async',
					'class'    => 'hs-media-fav-card__icon',
					'alt'      => '',
				)
			);
		}
		echo '</div>';

		echo '<div class="hs-media-fav-card__body">';
		echo '<h2 class="hs-media-fav-card__title">' . esc_html( $title ) . '</h2>';
		echo '<code class="hs-media-fav-card__filename">' . esc_html( $filename ) . '</code>';
		echo '<p class="hs-media-fav-card__meta">';
		if ( '' !== $dimensions ) {
			echo '<span>' . esc_html( $dimensions ) . '</span>';
			if ( '' !== $date ) {
				echo ' <span aria-hidden="true">·</span> ';
			}
		}
		if ( '' !== $date ) {
			echo '<span>' . esc_html( $date ) . '</span>';
		}
		echo '</p>';
		echo '</div>';

		echo '<div class="hs-media-fav-card__actions">';
		if ( '' !== $url ) {
			echo '<button type="button" class="button hs-media-fav-card__copy" data-hs-fav-copy data-url="' . esc_url( $url ) . '">'
				. esc_html__( 'Скопировать URL', 'manacost' )
				. '</button>';
		}
		if ( '' !== $edit_url ) {
			echo '<a class="button" href="' . esc_url( $edit_url ) . '">' . esc_html__( 'Открыть', 'manacost' ) . '</a>';
		} elseif ( '' !== $url ) {
			echo '<a class="button" href="' . esc_url( $url ) . '" target="_blank" rel="noopener noreferrer">' . esc_html__( 'Файл', 'manacost' ) . '</a>';
		}
		echo '<button type="button" class="button hs-media-fav-card__remove" data-hs-fav-remove data-id="' . esc_attr( (string) $id ) . '" aria-label="' . esc_attr( sprintf( /* translators: %s: media file title. */ __( 'Убрать «%s» из избранного', 'manacost' ), $title ) ) . '">'
			. esc_html__( 'Убрать из избранного', 'manacost' )
			. '</button>';
		echo '</div>';
		echo '</li>';
	}

	/**
	 * Render empty state (also pre-rendered hidden when the last card is removed via AJAX).
	 *
	 * @param bool $filtered Whether a search or MIME filter is active.
	 * @param bool $hidden   Whether to hide initially.
	 * @return void
	 */
	private static function render_empty( bool $filtered, bool $hidden = false ): void {
		$title = $filtered
			? __( 'По заданным фильтрам избранных файлов не найдено.', 'manacost' )
			: __( 'В избранном пока нет файлов.', 'manacost' );
		$hint  = $filtered
			? __( 'Попробуйте изменить запрос или сбросить фильтр.', 'manacost' )
			: __( 'Отметьте звёздочкой нужные файлы в библиотеке медиафайлов — они появятся здесь для всей редакции.', 'manacost' );

		echo '<div class="hs-media-fav-page__empty" data-hs-fav-empty' . ( $hidden ? ' hidden' : '' ) . '>';
		echo '<p class="hs-media-fav-page__empty-title">' . esc_html( $title ) . '</p>';
		echo '<p class="hs-media-fav-page__empty-hint">' . esc_html( $hint ) . '</p>';
		echo '<p>';
		if ( $filtered ) {
			echo '<a class="button" href="' . esc_url( self::page_url() ) . '">' . esc_html__( 'Сбросить фильтр', 'manacost' ) . '</a> ';
		}
		echo '<a class="button button-primary" href="' . esc_url( admin_url( 'upload.php' ) ) . '">' . esc_html__( 'Перейти в библиотеку', 'manacost' ) . '</a>';
		echo '</p>';
		echo '</div>';
	}

	/**
	 * Render accessible pagination preserving active filters.
	 *
	 * @param int    $paged       Current page number.
	 * @param int    $total_pages Total pages.
	 * @param string $search      Active search term.
	 * @param string $mime        Active MIME filter.
	 * @return void
	 */
	private static function render_pagination( int $paged, int $total_pages, string $search, string $mime ): void {
		if ( $total_pages < 2 ) {
			return;
		}
		$add_args = array( 'page' => HS_Media_Favorites::PAGE_SLUG );
		if ( '' !== $search ) {
			$add_args['s'] = $search;
		}
		if ( 'all' !== $mime ) {
			$add_args['mime'] = $mime;
		}
		$links = (string) paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%', admin_url( 'upload.php' ) ),
				'format'    => '',
				'current'   => $paged,
				'total'     => $total_pages,
				'add_args'  => $add_args,
				'prev_text' => '&larr; ' . __( 'Назад', 'manacost' ),
				'next_text' => __( 'Вперёд', 'manacost' ) . ' &rarr;',
				'type'      => 'list',
			)
		);
		if ( '' === $links ) {
			return;
		}
		echo '<nav class="hs-media-fav-page__pagination" aria-label="' . esc_attr__( 'Страницы избранных медиафайлов', 'manacost' ) . '">';
		echo wp_kses_post( $links );
		echo '</nav>';
	}
}
