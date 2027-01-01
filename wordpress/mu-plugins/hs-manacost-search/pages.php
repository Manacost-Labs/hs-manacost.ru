<?php
/**
 * Search results, public author archives and reading suggestions for missing pages.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Present WordPress results in the site's section layout without replacing the main query. */
final class HS_Search_Pages extends HS_Archetypes_Render_Parts {

	/**
	 * Title, context and live counts for the selected page.
	 *
	 * @param WP_Query     $query  Main query.
	 * @param WP_User|null $author Public archive owner.
	 */
	public static function heading( WP_Query $query, ?WP_User $author ): string {
		if ( is_404() ) {
			$title = 'Страница не найдена';
			$crumb = 'Ошибка 404';
			$art   = 'not-found';
			$desc  = 'Проверьте адрес страницы.';
		} elseif ( $author ) {
			$title = $author->display_name;
			$crumb = 'Автор';
			$art   = 'author';
			$posts = (int) count_user_posts( $author->ID, 'post', true );
			$count = (int) get_comments(
				array(
					'user_id' => $author->ID,
					'status'  => 'approve',
					'count'   => true,
				)
			);
			$desc  = self::number( $posts ) . ' ' . self::plural( $posts, 'статья', 'статьи', 'статей' )
				. ' · ' . self::number( $count ) . ' ' . self::plural( $count, 'комментарий', 'комментария', 'комментариев' );
		} else {
			$title = 'Поиск по сайту';
			$crumb = 'Поиск';
			$art   = 'search';
			$count = (int) $query->found_posts;
			$desc  = $count ? self::number( $count ) . ' ' . self::plural( $count, 'результат', 'результата', 'результатов' )
				: 'Ничего не найдено. Попробуйте другой запрос.';
		}
		$trail = array( array( 'Главная', home_url( '/' ) ), array( $crumb, '' ) );
		return self::masthead( $title, $trail, HS_Category_Archive::art( $art, self::category_base() ), '', $desc, array() );
	}

	/**
	 * Retain the public links that Newspaper lists on the author's page.
	 *
	 * @param WP_User $author Archive owner.
	 * @return array<string,string> Links by label.
	 */
	public static function author_links( WP_User $author ): array {
		$links = $author->user_url ? array( $author->user_url => $author->user_url ) : array();
		$icons = apply_filters( 'hs_author_social_networks', array() );
		foreach ( $icons as $key => $name ) {
			$url = trim( get_the_author_meta( $key, $author->ID ) );
			if ( '' !== $url ) {
				$links[ $name ] = 'mail-1' === $key && is_email( $url ) ? 'mailto:' . $url : $url;
			}
		}
		return $links;
	}

	/** Six recent public posts, leaving WordPress' 404 status and main query untouched. */
	public static function recent(): WP_Query {
		return new WP_Query(
			array(
				'post_type'           => 'post',
				'post_status'         => 'publish',
				'has_password'        => false,
				'posts_per_page'      => 6,
				'ignore_sticky_posts' => true,
				'no_found_rows'       => true,
			)
		);
	}

	/**
	 * Use the main query's order. A search fallback can also return password-protected posts or pages.
	 *
	 * @param WP_Query $query Selected list.
	 */
	public static function rows( WP_Query $query ): string {
		update_post_thumbnail_cache( $query );
		$now  = time();
		$html = '';
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$time  = (int) get_post_time( 'U', true, $post );
			$row   = array(
				'url'     => (string) get_permalink( $post ),
				'title'   => html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' ),
				'time'    => $time,
				'views'   => 0, // These lists show dates without a view counter.
				'vip'     => has_category( HS_Category_Archive_Data::VIP_SLUG, $post ),
				'new'     => $time > 0 && $now - $time < HS_Category_Archive_Data::NEW_SECONDS,
				'image'   => HS_Category_Archive_Data::image( $post ),
				'excerpt' => '' === $post->post_password && 'post' === $post->post_type ? HS_Category_Archive_Data::excerpt( $post ) : '',
				'rubrics' => array(),
			);
			$html .= HS_Category_Archive_View::row( $row, $now );
		}
		return $html;
	}

	/**
	 * WordPress post markup plus the section's responsive media, decorative links and inline icons.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function allowed_html(): array {
		$tags                  = wp_kses_allowed_html( 'post' );
		$tags['a']['tabindex'] = true;
		$tags['img']          += array_fill_keys( array( 'sizes', 'srcset', 'decoding', 'fetchpriority', 'loading' ), true );
		$tags['svg']           = array(
			'viewbox'     => true,
			'aria-hidden' => true,
		);
		$tags['path']          = array( 'd' => true );
		return $tags;
	}

	/**
	 * Let WordPress keep the search query and use the site's pagination labels.
	 *
	 * @param WP_Query $query Main query.
	 */
	public static function pagination( WP_Query $query ): string {
		$current = max( 1, (int) get_query_var( 'paged' ) );
		$total   = (int) $query->max_num_pages;
		if ( $total < 2 ) {
			return '';
		}
		$links = paginate_links(
			array(
				'current'   => $current,
				'total'     => $total,
				'mid_size'  => 1,
				'prev_text' => 'Назад',
				'next_text' => 'Далее',
			)
		);
		return '<nav class="hs-cat-pages" aria-label="Страницы">' . $links
			. '<span class="hs-cat-pages__of">Страница ' . $current . ' из ' . $total . '</span></nav>';
	}
}
