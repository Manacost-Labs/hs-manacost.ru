<?php
/**
 * Markup of the site feed page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Escaped HTML for the top block, feed rows, filters, pager and VIP box.
 */
final class HS_Site_Feed_Render {

	/** Boosty page where VIP is sold. */
	public const BOOSTY_URL = 'https://boosty.to/kolodahearthstone';

	/** Lowest Boosty level price in roubles (Любитель Арены). */
	public const VIP_PRICE_FROM = 99;

	/** Art of the former «Уникальный контент» banner. */
	public const VIP_IMAGE_ID = 316730;

	/** Genitive month names. */
	private const MONTHS = array( '', 'января', 'февраля', 'марта', 'апреля', 'мая', 'июня', 'июля', 'августа', 'сентября', 'октября', 'ноября', 'декабря' );

	/** Weekday names, Sunday first. */
	private const WEEKDAYS = array( 'воскресенье', 'понедельник', 'вторник', 'среда', 'четверг', 'пятница', 'суббота' );

	/** Inline icons. */
	private const ICONS = array(
		'lock'  => '<svg viewBox="0 0 12 12" aria-hidden="true" focusable="false"><path d="M3.5 5V3.8a2.5 2.5 0 0 1 5 0V5h.5a1 1 0 0 1 1 1v4a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1h.5zm1.2 0h2.6V3.8a1.3 1.3 0 0 0-2.6 0V5z"/></svg>',
		'eye'   => '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M8 3C4.4 3 1.7 5.3.6 8c1.1 2.7 3.8 5 7.4 5s6.3-2.3 7.4-5C14.3 5.3 11.6 3 8 3zm0 8.2A3.2 3.2 0 1 1 8 4.8a3.2 3.2 0 0 1 0 6.4zm0-5a1.8 1.8 0 1 0 0 3.6 1.8 1.8 0 0 0 0-3.6z"/></svg>',
		'clock' => '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M8 1.5a6.5 6.5 0 1 1 0 13 6.5 6.5 0 0 1 0-13zm0 1.4a5.1 5.1 0 1 0 0 10.2A5.1 5.1 0 0 0 8 2.9zm.7 1.8v3l2.3 1.4-.7 1.2-3-1.8V4.7h1.4z"/></svg>',
		'full'  => '<svg viewBox="0 0 14 14" aria-hidden="true" focusable="false"><rect x="0" y="1" width="5" height="4"/><rect x="6.5" y="1.5" width="7.5" height="1.3"/><rect x="6.5" y="3.6" width="5" height="1.1"/><rect x="0" y="8" width="5" height="4"/><rect x="6.5" y="8.5" width="7.5" height="1.3"/><rect x="6.5" y="10.6" width="5" height="1.1"/></svg>',
		'prev'  => '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M10 3.5 5.5 8l4.5 4.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
		'next'  => '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M6 3.5 10.5 8 6 12.5" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
		'down'  => '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M4 6l4 4 4-4" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>',
		'list'  => '<svg viewBox="0 0 14 14" aria-hidden="true" focusable="false"><rect x="0" y="1" width="14" height="1.6"/><rect x="0" y="4.8" width="14" height="1.6"/><rect x="0" y="8.6" width="14" height="1.6"/><rect x="0" y="12.4" width="14" height="1.6"/></svg>',
	);

	/**
	 * «Последние статьи»: two large and three medium cards.
	 *
	 * @param WP_Post[] $posts Newest posts.
	 */
	public static function latest( array $posts ): string {
		if ( ! $posts ) {
			return '';
		}
		// A live partner tile takes the place of the last medium card.
		$tile  = (string) apply_filters( 'hs_ad_slot_html', '', 'lenta_tile' );
		$posts = '' !== $tile && count( $posts ) > 2 ? array_slice( array_values( $posts ), 0, count( $posts ) - 1 ) : $posts;
		if ( class_exists( 'HS_Manacost_SEO_Feed_Sitemap' ) ) {
			HS_Manacost_SEO_Feed_Sitemap::news( $posts );
		}
		$cards = '';
		foreach ( array_values( $posts ) as $index => $post ) {
			$item   = self::item( $post );
			$big    = $index < 2;
			$cards .= '<article class="hs-sf-card' . ( $big ? ' hs-sf-card--big' : '' ) . '" data-id="' . esc_attr( (string) $item['id'] ) . '" data-ts="' . esc_attr( (string) $item['ts'] ) . '">'
				. self::thumb( $item, $big ? '(max-width: 640px) 100vw, 522px' : '(max-width: 640px) 50vw, 340px', 0 === $index )
				. '<div class="hs-sf-meta"><span class="hs-sf-when" data-day="' . esc_attr( $item['day'] ) . '">' . esc_html( $item['date'] ) . '</span>, ' . esc_html( $item['time'] ) . '</div>'
				. '<h3 class="hs-sf-card__title"><a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['title'] ) . '</a></h3></article>';
		}
		return '<section class="hs-sf-latest" aria-labelledby="hs-sf-latest-title">'
			. '<div class="hs-sf-bt"><h2 id="hs-sf-latest-title"><span>Последние статьи</span></h2></div>'
			. '<div class="hs-sf-latest__grid">' . $cards . $tile . '</div></section>';
	}

	/**
	 * Show one public release per version, newest first. Teasers stay in the regular feed.
	 *
	 * @param WP_Post[] $posts News ordered by publication date.
	 */
	public static function updates( array $posts ): string {
		$links   = array();
		$summary = '';
		foreach ( $posts as $post ) {
			if ( '' !== $post->post_password || ! preg_match( '/^Обновление (\d+\.\d+(?:\.\d+)?)(?=[:\s]|$)/iu', $post->post_title, $match )
				|| isset( $links[ $match[1] ] ) || self::is_vip( $post ) || ! has_category( 'novosti', $post ) ) {
				continue;
			}
			$url = get_permalink( $post );
			if ( ! $url ) {
				continue;
			}
			$label = 'Патч ' . $match[1];
			if ( ! $links ) {
				$summary = wp_trim_words( self::plain( self::excerpt( $post ) ), 32, '…' );
				$label   = get_the_title( $post );
			}
			$links[ $match[1] ] = '<a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
			if ( 5 === count( $links ) ) {
				break;
			}
		}

		$html = '<section class="hs-sf-patches" id="hs-patches"><h1>Новости и обновления Hearthstone</h1>';
		if ( $links ) {
			$html .= '<h2>' . array_shift( $links ) . '</h2>';
			if ( '' !== $summary ) {
				$html .= '<p>' . esc_html( $summary ) . '</p>';
			}
		}
		$links[] = '<a href="' . esc_url( home_url( '/category/novosti/' ) ) . '">Все новости и патчи</a>';
		$links[] = '<a href="' . esc_url( home_url( '/hearthstone-top-decks/' ) ) . '">Свежие колоды Hearthstone</a>';
		return $html . '<nav aria-label="Предыдущие патчи и разделы">' . implode( '', $links ) . '</nav></section>';
	}

	/**
	 * Feed column: heading, filters, rows by day, load-more link and pager.
	 *
	 * @param array{tip: string, klass: string, rubrika: string, page: int}  $request Parsed request.
	 * @param array{posts: WP_Post[], pages: int}                            $feed Query result.
	 * @param string[]                                                       $classes Class keys with guides.
	 * @param string                                                         $base Page URL.
	 * @param array<string, array{name: string, parent: string, count: int}> $rubrics Categories for the «Все рубрики» list.
	 */
	public static function feed( array $request, array $feed, array $classes, string $base, array $rubrics = array() ): string {
		$html  = '<div class="hs-sf-bt hs-sf-bt--feed"><h2><span>Лента сайта</span></h2>'
			. '<div class="hs-sf-bt__tools">' . self::rubrics( $request, $rubrics, $base )
			. '<div class="hs-sf-views" data-feed-views hidden>'
			. '<button type="button" data-view="full" aria-pressed="true" title="С описанием" aria-label="С описанием">' . self::ICONS['full'] . '</button>'
			. '<button type="button" data-view="compact" aria-pressed="false" title="Компактно" aria-label="Компактно">' . self::ICONS['list'] . '</button></div></div></div>';
		$html .= self::filters( $request, $base );
		// Only this part changes when a tab, crest or page is chosen; the heading and tabs stay.
		$list = 'gaidy' === $request['tip'] ? self::classes( $request, $classes, $base ) : '';
		if ( 1 === $request['page'] && '' === $request['tip'] && '' === $request['rubrika'] ) {
			if ( class_exists( 'HS_Manacost_SEO_Feed_Sitemap' ) ) {
				HS_Manacost_SEO_Feed_Sitemap::news( $feed['posts'] );
			}
		}
		$list .= '<div class="hs-sf-rows" data-feed-rows>' . self::rows( $feed['posts'] ) . '</div>';
		if ( ! $feed['posts'] ) {
			$list .= '<p class="hs-sf-empty">Здесь пока нет материалов.</p>';
		}
		$list .= self::pager( $request, $feed['pages'], $base );
		return '<div class="hs-sf-feed" data-feed-main>' . $html . '<div class="hs-sf-list" data-feed-list>' . $list . '</div></div>';
	}

	/**
	 * Feed rows grouped under day headings.
	 *
	 * @param WP_Post[] $posts Posts of one page.
	 */
	public static function rows( array $posts ): string {
		$html  = '';
		$day   = '';
		$shown = 0;
		foreach ( $posts as $post ) {
			$item = self::item( $post );
			if ( $item['day'] !== $day ) {
				$day   = $item['day'];
				$html .= '<h2 class="hs-sf-day" data-day="' . esc_attr( $day ) . '"><b class="hs-sf-when" data-day="' . esc_attr( $day ) . '">' . esc_html( $item['date'] ) . '</b> <span>' . esc_html( $item['weekday'] ) . '</span></h2>';
			}
			$html .= self::row( $item );
			if ( 3 === ++$shown ) {
				$html .= (string) apply_filters( 'hs_ad_slot_html', '', 'lenta_row' );
			}
		}
		return $html;
	}

	/**
	 * Sidebar VIP box: art, what is inside, the newest VIP titles and the Boosty button.
	 *
	 * @param WP_Post[] $posts Newest VIP posts.
	 */
	public static function vip( array $posts ): string {
		$image = function_exists( 'wp_get_attachment_image_url' ) ? wp_get_attachment_image_url( self::VIP_IMAGE_ID, 'large' ) : false;
		$art   = is_string( $image ) && '' !== $image ? '<img src="' . esc_url( $image ) . '" alt="" loading="lazy" decoding="async">' : '';
		$list  = '';
		foreach ( $posts as $post ) {
			$item  = self::item( $post );
			$list .= '<li><a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['title'] ) . '</a><small>' . esc_html( $item['label'] . ' · ' . $item['date'] ) . '</small></li>';
		}
		return '<section class="hs-sf-vip" aria-label="VIP-раздел">'
			. '<a class="hs-sf-vip__art" href="' . esc_url( self::BOOSTY_URL ) . '" target="_blank" rel="noopener">' . $art
			. '<b>Уникальный контент</b><span>Мета-отчёты, большие гайды по колодам и статистика hearthpulse.net</span></a>'
			. '<div class="hs-sf-vip__in">' . ( $list ? '<ul>' . $list . '</ul>' : '' )
			. '<a class="hs-sf-vip__cta" href="' . esc_url( self::BOOSTY_URL ) . '" target="_blank" rel="noopener">Подписаться — от ' . esc_html( (string) self::VIP_PRICE_FROM ) . ' ₽ в месяц</a>'
			. '<p class="hs-sf-vip__note">через Boosty</p></div></section>';
	}

	/**
	 * Feed URL with filter, class and page arguments (defaults are left out).
	 *
	 * @param string                                                        $base Page URL.
	 * @param array{tip: string, klass: string, rubrika: string, page: int} $request Parsed request.
	 * @param int                                                           $page Page number.
	 */
	public static function url( string $base, array $request, int $page ): string {
		$args = array_filter(
			array(
				'tip'     => $request['tip'],
				'klass'   => 'gaidy' === $request['tip'] ? $request['klass'] : '',
				'rubrika' => $request['rubrika'],
				'str'     => $page > 1 ? (string) $page : '',
			),
			static fn( string $value ): bool => '' !== $value
		);
		return $args ? $base . ( str_contains( $base, '?' ) ? '&' : '?' ) . http_build_query( $args, '', '&' ) : $base;
	}

	/**
	 * Filter tabs.
	 *
	 * @param array{tip: string, klass: string, rubrika: string, page: int} $request Parsed request.
	 * @param string                                                        $base Page URL.
	 */
	private static function filters( array $request, string $base ): string {
		$tabs = array( '' => 'Все' ) + HS_Site_Feed_Model::FILTERS;
		$html = '';
		foreach ( $tabs as $tip => $label ) {
			$current = $tip === $request['tip'] && '' === $request['rubrika'];
			$url     = self::url(
				$base,
				array(
					'tip'     => (string) $tip,
					'klass'   => '',
					'rubrika' => '',
					'page'    => 1,
				),
				1
			);
			$html   .= '<a data-feed-nav href="' . esc_url( $url ) . '"' . ( '' === $tip ? '' : ' rel="nofollow"' ) . ( $current ? ' aria-current="page"' : '' ) . '>'
				. ( 'vip' === $tip ? self::ICONS['lock'] : '' ) . esc_html( $label ) . '</a>';
		}
		return '<nav class="hs-sf-filters" data-feed-tabs aria-label="Разделы ленты">' . $html . '</nav>';
	}

	/**
	 * «Все рубрики» dropdown: every non-empty category, children under their parent.
	 *
	 * @param array{tip: string, klass: string, rubrika: string, page: int}  $request Parsed request.
	 * @param array<string, array{name: string, parent: string, count: int}> $rubrics Categories by slug, sorted by name.
	 * @param string                                                         $base Page URL.
	 */
	public static function rubrics( array $request, array $rubrics, string $base ): string {
		if ( ! $rubrics ) {
			return '';
		}
		$children = array();
		foreach ( $rubrics as $slug => $rubric ) {
			$parent                = isset( $rubrics[ $rubric['parent'] ] ) ? $rubric['parent'] : '';
			$children[ $parent ][] = (string) $slug;
		}
		$selected = $rubrics[ $request['rubrika'] ]['name'] ?? '';
		$all      = '<a class="hs-sf-cats__all" data-feed-nav href="' . esc_url( $base ) . '">Все рубрики</a>';
		return '<details class="hs-sf-cats" data-feed-picker>'
			. '<summary' . ( '' === $selected ? '' : ' class="hs-sf-cats__on"' ) . '><span>' . esc_html( '' === $selected ? 'Все рубрики' : $selected ) . '</span>' . self::ICONS['down'] . '</summary>'
			. '<div class="hs-sf-cats__panel">' . $all . self::rubric_list( $children, '', $rubrics, $request['rubrika'], $base ) . '</div></details>';
	}

	/**
	 * One level of the category list.
	 *
	 * @param array<string, string[]>                                        $children Child slugs by parent slug.
	 * @param string                                                         $parent_slug Parent slug, '' for the top level.
	 * @param array<string, array{name: string, parent: string, count: int}> $rubrics Categories by slug.
	 * @param string                                                         $current Selected slug.
	 * @param string                                                         $base Page URL.
	 */
	private static function rubric_list( array $children, string $parent_slug, array $rubrics, string $current, string $base ): string {
		$html = '';
		foreach ( $children[ $parent_slug ] ?? array() as $slug ) {
			$url   = self::url(
				$base,
				array(
					'tip'     => '',
					'klass'   => '',
					'rubrika' => $slug,
					'page'    => 1,
				),
				1
			);
			$html .= '<li><a data-feed-nav rel="nofollow" href="' . esc_url( $url ) . '"' . ( $slug === $current ? ' aria-current="page"' : '' ) . '>'
				. esc_html( $rubrics[ $slug ]['name'] ) . ( $rubrics[ $slug ]['count'] > 0 ? ' <small>' . esc_html( number_format( $rubrics[ $slug ]['count'], 0, ',', ' ' ) ) . '</small>' : '' ) . '</a>'
				. self::rubric_list( $children, $slug, $rubrics, $current, $base ) . '</li>';
		}
		return '' === $html ? '' : '<ul' . ( '' === $parent_slug ? ' class="hs-sf-cats__list"' : '' ) . '>' . $html . '</ul>';
	}

	/**
	 * Class crest row under «Гайды».
	 *
	 * @param array{tip: string, klass: string, rubrika: string, page: int} $request Parsed request.
	 * @param string[]                                                      $classes Class keys with guides.
	 * @param string                                                        $base Page URL.
	 */
	private static function classes( array $request, array $classes, string $base ): string {
		$html = '';
		foreach ( HS_Site_Feed_Model::CLASSES as $key => $class ) {
			if ( ! in_array( $key, $classes, true ) ) {
				continue;
			}
			$current = $key === $request['klass'];
			$url     = self::url(
				$base,
				array(
					'tip'     => 'gaidy',
					'klass'   => $current ? '' : $key,
					'rubrika' => '',
					'page'    => 1,
				),
				1
			);
			$html   .= '<a data-feed-nav rel="nofollow" href="' . esc_url( $url ) . '" title="' . esc_attr( $class[1] ) . '" aria-label="' . esc_attr( $class[1] ) . '"' . ( $current ? ' aria-current="true"' : '' ) . '><i class="hs-sf-crest hs-sf-crest--' . esc_attr( $key ) . '"></i></a>';
		}
		return '<nav class="hs-sf-classes" aria-label="Гайды по классам"><span>Класс:</span>' . $html . '</nav>';
	}

	/**
	 * Numbered pager: first pages, the current neighbourhood and the last page.
	 *
	 * @param array{tip: string, klass: string, rubrika: string, page: int} $request Parsed request.
	 * @param int                                                           $pages Page count.
	 * @param string                                                        $base Page URL.
	 */
	private static function pager( array $request, int $pages, string $base ): string {
		if ( $pages < 2 ) {
			return '';
		}
		$html = '';
		$prev = 0;
		foreach ( HS_Site_Feed_Model::pager_numbers( $request['page'], $pages ) as $number ) {
			if ( $prev && $number > $prev + 1 ) {
				$html .= '<span class="hs-sf-pager__gap" aria-hidden="true">…</span>';
			}
			$html .= $number === $request['page']
				? '<span class="hs-sf-pager__current" aria-current="page">' . esc_html( (string) $number ) . '</span>'
				: '<a data-feed-nav href="' . esc_url( self::url( $base, $request, $number ) ) . '" aria-label="' . esc_attr( 'Страница ' . $number ) . '">' . esc_html( (string) $number ) . '</a>';
			$prev  = $number;
		}
		$back = $request['page'] > 1
			? '<a class="hs-sf-pager__arrow" data-feed-nav rel="prev" href="' . esc_url( self::url( $base, $request, $request['page'] - 1 ) ) . '" aria-label="Предыдущая страница">' . self::ICONS['prev'] . '</a>'
			: '<span class="hs-sf-pager__arrow" aria-hidden="true">' . self::ICONS['prev'] . '</span>';
		$next = $request['page'] < $pages
			? '<a class="hs-sf-pager__arrow" data-feed-nav rel="next" href="' . esc_url( self::url( $base, $request, $request['page'] + 1 ) ) . '" aria-label="Следующая страница">' . self::ICONS['next'] . '</a>'
			: '<span class="hs-sf-pager__arrow" aria-hidden="true">' . self::ICONS['next'] . '</span>';
		return '<nav class="hs-sf-pager" aria-label="Страницы ленты">' . $back . $html . $next . '</nav>';
	}

	/**
	 * One feed row.
	 *
	 * @param array<string, mixed> $item Prepared post data.
	 */
	private static function row( array $item ): string {
		$meta = '<span class="hs-sf-time">' . esc_html( $item['time'] ) . '</span>';
		if ( $item['vip'] ) {
			$meta .= '<span class="hs-sf-lock">Для подписчиков VIP</span>';
		} elseif ( 'Подборка колод' !== $item['label'] ) {
			$meta .= '<span class="hs-sf-ic">' . self::ICONS['clock'] . esc_html( $item['minutes'] . ' мин' ) . '</span>';
		}
		if ( $item['views'] > 0 ) {
			$meta .= '<span class="hs-sf-ic" title="Просмотры">' . self::ICONS['eye'] . esc_html( HS_Site_Feed_Model::views_label( $item['views'] ) ) . '</span>';
		}
		if ( '' !== $item['class'] ) {
			$meta .= '<span class="hs-sf-mode"><i class="hs-sf-crest hs-sf-crest--' . esc_attr( $item['class'] ) . '"></i>' . esc_html( HS_Site_Feed_Model::CLASSES[ $item['class'] ][1] ) . '</span>';
		}
		if ( '' !== $item['mode'] ) {
			$meta .= '<span class="hs-sf-mode">' . esc_html( $item['mode'] ) . '</span>';
		}
		return '<article class="hs-sf-row" data-id="' . esc_attr( (string) $item['id'] ) . '" data-ts="' . esc_attr( (string) $item['ts'] ) . '">'
			. self::thumb( $item, '(max-width: 640px) 112px, 218px', false )
			. '<div class="hs-sf-row__body"><div class="hs-sf-labels hs-sf-labels--inline">' . self::labels( $item ) . '</div>'
			. '<h3 class="hs-sf-row__title"><a href="' . esc_url( $item['url'] ) . '">' . esc_html( $item['title'] ) . '</a></h3>'
			. ( '' !== $item['excerpt'] ? '<p class="hs-sf-row__excerpt">' . esc_html( $item['excerpt'] ) . '</p>' : '' )
			. '<div class="hs-sf-meta">' . $meta . '</div></div></article>';
	}

	/**
	 * Linked thumbnail with labels; the title link next to it names the article.
	 *
	 * @param array<string, mixed> $item Prepared post data.
	 * @param string               $sizes Sizes attribute.
	 * @param bool                 $eager Load immediately (first visible image).
	 */
	private static function thumb( array $item, string $sizes, bool $eager ): string {
		$image = '';
		if ( $item['image'] > 0 ) {
			$image = (string) wp_get_attachment_image(
				$item['image'],
				'medium_large',
				false,
				array(
					'alt'           => '',
					'sizes'         => $sizes,
					'loading'       => $eager ? 'eager' : 'lazy',
					'decoding'      => 'async',
					'fetchpriority' => $eager ? 'high' : 'auto',
					'data-cover-id' => (string) $item['image'],
				)
			);
		}
		return '<a class="hs-sf-thumb" href="' . esc_url( $item['url'] ) . '" tabindex="-1" aria-hidden="true">' . $image
			. '<span class="hs-sf-labels">' . self::labels( $item ) . '</span></a>';
	}

	/**
	 * Type and VIP labels.
	 *
	 * @param array<string, mixed> $item Prepared post data.
	 */
	private static function labels( array $item ): string {
		return ( $item['vip'] ? '<span class="hs-sf-lb hs-sf-lb--vip">' . self::ICONS['lock'] . 'VIP</span>' : '' )
			. '<span class="hs-sf-lb">' . esc_html( $item['label'] ) . '</span>';
	}

	/**
	 * Everything the templates need from a post.
	 *
	 * @param WP_Post $post Post.
	 * @return array{id: int, url: string, title: string, ts: int, day: string, date: string, weekday: string, time: string, label: string, mode: string, class: string, vip: bool, minutes: int, views: int, excerpt: string, image: int}
	 */
	private static function item( WP_Post $post ): array {
		$terms = get_the_terms( $post, 'category' );
		$slugs = is_array( $terms ) ? array_values( array_map( static fn( WP_Term $term ): string => $term->slug, $terms ) ) : array();
		$title = html_entity_decode( get_the_title( $post ), ENT_QUOTES, 'UTF-8' );
		$ts    = (int) get_post_time( 'U', true, $post );
		return array(
			'id'      => $post->ID,
			'url'     => (string) get_permalink( $post ),
			'title'   => $title,
			'ts'      => $ts,
			'day'     => self::local( 'Y-m-d', $ts ),
			'date'    => self::local( 'j', $ts ) . ' ' . ( self::MONTHS[ (int) self::local( 'n', $ts ) ] ?? '' ),
			'weekday' => self::WEEKDAYS[ (int) self::local( 'w', $ts ) ] ?? '',
			'time'    => self::local( 'H:i', $ts ),
			'label'   => HS_Site_Feed_Model::type_label( $slugs, $title ),
			'mode'    => HS_Site_Feed_Model::mode_label( $slugs, $title ),
			'class'   => HS_Site_Feed_Model::class_key( $slugs ),
			'vip'     => HS_Site_Feed_Model::in_group( $slugs, 'vip' ),
			'minutes' => HS_Site_Feed_Model::read_minutes( self::words( $post ) ),
			'views'   => (int) get_post_meta( $post->ID, 'post_views_count', true ),
			'excerpt' => self::excerpt( $post ),
			'image'   => (int) get_post_thumbnail_id( $post ),
		);
	}

	/**
	 * Date part in the site time zone; an unusable timestamp gives an empty string.
	 *
	 * @param string $format Date format.
	 * @param int    $ts Unix timestamp.
	 */
	private static function local( string $format, int $ts ): string {
		$value = wp_date( $format, $ts );
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Short description: the SEO description first, then the excerpt or the article start.
	 *
	 * @param WP_Post $post Post.
	 */
	private static function excerpt( WP_Post $post ): string {
		foreach ( array( '_indexpilot_description', '_aioseo_description' ) as $key ) {
			$value = trim( (string) get_post_meta( $post->ID, $key, true ) );
			if ( '' !== $value && ! str_contains( $value, '#' ) ) {
				return html_entity_decode( wp_strip_all_tags( $value ), ENT_QUOTES, 'UTF-8' );
			}
		}
		if ( '' !== trim( $post->post_excerpt ) ) {
			$text = $post->post_excerpt;
		} elseif ( self::is_vip( $post ) ) {
			return '';
		} else {
			// Locked text stays out of the feed even outside the VIP category.
			$text = self::plain(
				(string) preg_replace(
					array(
						'/\[vip_locker\b.*?\[\/vip_locker\]/isu',
						'/\[vip_locker\b.*$/isu',
						'/\[panelVIP\b.*?\[\/panelVIP\]/isu',
						'/\[panelVIP\b.*$/isu',
					),
					' ',
					$post->post_content
				)
			);
		}
		return html_entity_decode( wp_trim_words( $text, 28, '…' ), ENT_QUOTES, 'UTF-8' );
	}

	/**
	 * Whether a post is in the VIP category.
	 *
	 * @param WP_Post $post Post.
	 */
	private static function is_vip( WP_Post $post ): bool {
		$terms = get_the_terms( $post, 'category' );
		return is_array( $terms ) && HS_Site_Feed_Model::in_group( array_map( static fn( WP_Term $term ): string => $term->slug, $terms ), 'vip' );
	}

	/**
	 * Word count of the article body, cached per revision.
	 *
	 * @param WP_Post $post Post.
	 */
	private static function words( WP_Post $post ): int {
		$key   = 'words-' . $post->ID . '-' . md5( $post->post_modified_gmt );
		$words = wp_cache_get( $key, 'hs_site_feed' );
		if ( ! is_int( $words ) ) {
			$words = (int) preg_match_all( '/[\p{L}\p{N}]+/u', self::plain( $post->post_content ) );
			wp_cache_set( $key, $words, 'hs_site_feed', DAY_IN_SECONDS );
		}
		return $words;
	}

	/**
	 * Visible text of post content: tags and shortcode brackets removed, inner text kept.
	 *
	 * @param string $content Post content.
	 */
	private static function plain( string $content ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) preg_replace( '/\[\/?[a-z][a-z0-9_-]*[^\]]*\]/i', ' ', $content ) ) ) );
	}
}
