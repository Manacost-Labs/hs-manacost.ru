<?php
/**
 * Catalogue and detail views.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/../common-card-data/image.php';
require_once __DIR__ . '/../hs-soft-nav/controls.php';
require_once __DIR__ . '/sounds.php';

/** Escape each provider field when composing the page. */
final class HS_Cosmetics_Render {
	/**
	 * Compose the masthead and soft navigation region.
	 *
	 * @param array<string,mixed> $view Current state.
	 */
	public static function page( array $view ): string {
		$links = array();
		foreach ( HS_Cosmetics_Data::KINDS as $key => $name ) {
			$links[ $key ] = array( $name, '/cosmetics/' . $key . '/' );
		}
		$head    = HS_Archetypes_Render_Parts::section_head( $view['title'], 'elise', HS_Cosmetics_Seo::trail( $view ), $view['fetched'] ? 'Данные на ' . wp_date( 'd.m.Y', $view['fetched'] ) : '' );
		$current = isset( $view['detail'] ) ? 'true' : 'page';
		$html    = HS_Tool_Controls::filter( 'kind', 'Коллекция', $links, $view['kind'], $current );
		if ( ! $view['fetched'] || 503 === $view['status'] ) {
			$html .= '<p class="hsc-status" role="status">Каталог временно недоступен. <a href="' . esc_url( $view['path'] ) . '">Попробовать снова</a></p>';
		} elseif ( isset( $view['detail'] ) ) {
			$html .= self::detail( $view );
		} else {
			$html .= self::catalog( $view );
		}
		$frame = '<div class="td-main-content-wrap td-container-wrap"><div class="td-container"><div class="td-pb-row"><div class="td-pb-span12 td-main-content"><main class="hs-tools" id="hs-cosmetics">' . $html . '</main></div></div></div></div>';
		return HS_Soft_Nav::region( 'cosmetics', $head . $frame );
	}

	/**
	 * Show search controls and matching items.
	 *
	 * @param array<string,mixed> $view Filtered page.
	 */
	private static function catalog( array $view ): string {
		$kind = $view['kind'];
		$html = self::form( $view );
		if ( ! $view['items'] ) {
			return $html . '<p class="hsc-status" role="status">Ничего не найдено. Измените запрос или сбросьте фильтры.</p>';
		}
		$html .= '<p class="hsc-status" role="status">Найдено: ' . (int) $view['total'] . '</p>';
		$index = 0;
		if ( 'pets' === $kind ) {
			$families = array();
			foreach ( $view['items'] as $row ) {
				$families[ $row['pet'] ][] = $row;
			}
			foreach ( $families as $family ) {
				$html .= self::heading( $family[0]['family'] ) . self::grid( $kind, $family, $index );
			}
		} else {
			$html .= self::grid( $kind, $view['items'], $index );
		}
		if ( 'coins' === $kind ) {
			$html .= self::relations( $view['relations'] );
		}
		return $html . self::pagination( $view );
	}

	/**
	 * Windowed pagination using the shared tool navigation wrapper.
	 *
	 * @param array<string,mixed> $view Filtered page.
	 */
	private static function pagination( array $view ): string {
		$pages = (int) $view['pages'];
		$page  = (int) $view['page'];
		if ( $pages < 2 ) {
			return '';
		}
		$numbers = $pages <= 7
			? range( 1, $pages )
			: array_values( array_unique( array_merge( array( 1 ), range( max( 1, $page - 2 ), min( $pages, $page + 2 ) ), array( $pages ) ) ) );
		sort( $numbers );
		$url   = static function ( int $target ) use ( $view ): string {
			$args = $view['args'];
			if ( 1 === $target ) {
				unset( $args['page'] );
			} else {
				$args['page'] = (string) $target;
			}
			return add_query_arg( array_map( 'rawurlencode', $args ), $view['path'] );
		};
		$items = '';
		if ( $page > 1 ) {
			$items .= '<li><a href="' . esc_url( $url( $page - 1 ) ) . '" rel="prev">Назад</a></li>';
		}
		$last = 0;
		foreach ( $numbers as $number ) {
			if ( $number - $last > 1 ) {
				$items .= '<li class="hsc-ellipsis" aria-hidden="true">…</li>';
			}
			$selected = $number === $page ? ' aria-current="page"' : '';
			$items   .= '<li><a href="' . esc_url( $url( $number ) ) . '"' . $selected . '>' . $number . '</a></li>';
			$last     = $number;
		}
		if ( $page < $pages ) {
			$items .= '<li><a href="' . esc_url( $url( $page + 1 ) ) . '" rel="next">Дальше</a></li>';
		}
		return HS_Tool_Controls::nav( 'pages', 'Страница', $items );
	}

	/**
	 * Use the shared section style.
	 *
	 * @param string $title Heading.
	 */
	private static function heading( string $title ): string {
		return '<h2 class="hs-article-component hs-v-section">' . esc_html( $title ) . '</h2>';
	}

	/**
	 * Link each item to its permanent URL.
	 *
	 * @param string                 $kind  Collection.
	 * @param array<array-key,mixed> $items Visible rows.
	 * @param int                    $index Running image counter for loading priority.
	 */
	private static function grid( string $kind, array $items, int &$index = 0 ): string {
		if ( 'pets' === $kind ) {
			usort( $items, static fn( $a, $b ) => $a['level'] <=> $b['level'] );
		}
		$html = '<div class="hsc-grid">';
		foreach ( $items as $item ) {
			$video = $item['animated'] ? ' data-hsc-video="' . esc_url( $item['animated'] ) . '"' : '';
			$html .= '<a class="hsc-card" href="' . esc_url( '/cosmetics/' . $kind . '/' . $item['id'] . '/' ) . '"' . $video . '>'
				. '<span class="hsc-art">' . self::picture( $item['image'], $item['name'], $index++ ) . '</span>'
				. '<strong class="hsc-title">' . esc_html( $item['name'] ) . '</strong>';
			$class = $item['class'];
			if ( isset( HS_Card_Taxonomy::CLASSES[ $class ] ) ) {
				$rarity    = HS_Cosmetics_Data::RARITIES[ $item['rarity'] ] ?? '';
				$class_ru  = HS_Card_Taxonomy::CLASSES[ $class ][1];
				$label     = '' !== $rarity ? $rarity : $class_ru;
				$crest_alt = '' !== $rarity ? $class_ru : '';
				$html     .= '<span class="hsc-meta"><img class="hsc-crest" src="' . esc_url( HS_Archetypes_Render_Parts::crest_url( $class ) ) . '" width="22" height="22" alt="' . esc_attr( $crest_alt ) . '" loading="lazy" decoding="async"><span>' . esc_html( $label ) . '</span></span>';
			}
			$html .= '</a>';
		}
		return $html . '</div>';
	}

	/**
	 * Reserve space for art and prioritize leading above-the-fold images.
	 *
	 * @param string $url   Safe image.
	 * @param string $name  Image name.
	 * @param int    $index Loading order.
	 */
	private static function picture( string $url, string $name, int $index ): string {
		if ( ! $url ) {
			return '';
		}
		$loading  = $index < 4 ? ' loading="eager" data-no-lazy="1"' : ' loading="lazy"';
		$priority = 0 === $index ? ' fetchpriority="high"' : '';
		return '<img class="hsc-image" width="320" height="420" referrerpolicy="no-referrer" decoding="async" src="' . esc_url( $url ) . '" alt="' . esc_attr( $name ) . '"' . $loading . $priority . HS_Card_Image::attributes( '' ) . '>';
	}

	/**
	 * Show the selected item and available media.
	 *
	 * @param array<string,mixed> $view Detail page.
	 */
	private static function detail( array $view ): string {
		$row    = $view['item'];
		$record = $view['detail'];
		$image  = self::picture( $row['image'], $row['name'], 0 );
		$html   = '<div class="hsc-profile"><div class="hsc-profile__media">' . self::zoom( $row['image'], $image ) . '</div><dl>';
		$html  .= self::facts( $row, $record );
		$html  .= '</dl></div>';
		if ( $row['animated'] ) {
			$html .= self::heading( 'Анимация' ) . '<video controls muted loop playsinline preload="none" width="320" height="420" poster="' . esc_url( $row['image'] ) . '" src="' . esc_url( $row['animated'] ) . '"></video>';
		}
		$html .= self::gallery( $record );
		if ( $view['items'] ) {
			$index = 4;
			$html .= self::heading( 'Другие расцветки' ) . self::grid( 'pets', $view['items'], $index );
		}
		return $html . HS_Cosmetics_Sounds::render( (array) ( $record['sounds'] ?? array() ) ) . self::relations( $view['relations'] );
	}

	/**
	 * Delegate image viewing to the shared lightbox.
	 *
	 * @param string $url   Media URL.
	 * @param string $image Escaped thumbnail.
	 */
	private static function zoom( string $url, string $image ): string {
		if ( ! $url ) {
			return '';
		}
		if ( str_starts_with( $url, 'https://api.kolodahearthstone.com/' ) ) {
			return '<span class="hsc-zoom" data-hs-lightbox>' . $image . '</span>';
		}
		return '<a class="hsc-zoom" data-hs-lightbox href="' . esc_url( $url ) . '">' . $image . '</a>';
	}

	/**
	 * Normalize media URLs so wiki thumbnails deduplicate against full images.
	 *
	 * @param string $url Media URL.
	 */
	private static function media_key( string $url ): string {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );
		if ( preg_match( '#/images/thumb/([^/]+)/[^/]+$#', $path, $match ) ) {
			return 'wiki:' . strtolower( rawurldecode( $match[1] ) );
		}
		if ( preg_match( '#/images/([^/]+)$#', $path, $match ) ) {
			return 'wiki:' . strtolower( rawurldecode( $match[1] ) );
		}
		return strtolower( $url );
	}

	/**
	 * Localize standard English gallery captions.
	 *
	 * @param string $caption Raw caption.
	 */
	private static function gallery_caption( string $caption ): string {
		if ( '' === $caption ) {
			return 'Иллюстрация';
		}
		if ( 1 === preg_match( '/,?\s*full\s+art$/i', $caption ) ) {
			return 'Полная иллюстрация';
		}
		if ( 1 === preg_match( '/\blogo\b/i', $caption ) ) {
			return 'Логотип';
		}
		return $caption;
	}

	/**
	 * Deduplicate full art and extra images.
	 *
	 * @param array<string,mixed> $record Detail media.
	 */
	private static function gallery( array $record ): string {
		$images = array();
		$seen   = array();
		$add    = static function ( string $url, string $caption ) use ( &$images, &$seen ): void {
			if ( '' === $url ) {
				return;
			}
			$key = self::media_key( $url );
			if ( isset( $seen[ $key ] ) ) {
				return;
			}
			$seen[ $key ]   = true;
			$images[ $url ] = $caption;
		};
		foreach ( array(
			'full_art'              => 'Полная иллюстрация',
			'crop'                  => 'Иллюстрация',
			'golden'                => 'Золотая версия',
			'wiki'                  => 'Карта',
			'end_screen_background' => 'Экран конца матча',
		) as $key => $label ) {
			$add( HS_Cosmetics_Data::media( $record['images'][ $key ] ?? null ), $label );
		}
		foreach ( (array) ( $record['gallery'] ?? array() ) as $entry ) {
			$add(
				HS_Cosmetics_Data::media( $entry['file_url'] ?? null ),
				self::gallery_caption( HS_Cosmetics_Data::text( $entry['caption'] ?? '' ) )
			);
		}
		if ( ! $images ) {
			return '';
		}
		$html = self::heading( 'Галерея' ) . '<div class="hsc-grid hscl-gallery">';
		foreach ( $images as $url => $caption ) {
			$inner = '<span class="hsc-art">' . self::picture( $url, $caption, 4 ) . '</span><span class="hsc-caption">' . esc_html( $caption ) . '</span>';
			$html .= self::zoom( $url, $inner );
		}
		return $html . '</div>';
	}

	/**
	 * Show related cards with Russian previews.
	 *
	 * @param array<string,mixed> $relations Cards interacting with coins.
	 */
	private static function relations( array $relations ): string {
		$html = '';
		foreach ( array(
			'generated_by_cards' => 'Карты, которые дают монетку',
			'related_cards'      => 'Карты, связанные с монеткой',
		) as $key => $title ) {
			if ( empty( $relations[ $key ] ) ) {
				continue;
			}
			$html .= '<details class="hsc-relations"><summary>' . esc_html( $title ) . '</summary><div class="hsc-grid">';
			foreach ( (array) $relations[ $key ] as $card ) {
				$id = HS_Cosmetics_Data::text( $card['card_id'] ?? '' );
				if ( ! preg_match( '/^[A-Za-z0-9_-]+$/D', $id ) ) {
					continue;
				}
				$name  = HS_Cosmetics_Data::text( $card['name_ru'] ?? $card['name_en'] ?? $id );
				$url   = 'https://art.hearthstonejson.com/v1/render/latest/ruRU/512x/' . $id . '.png';
				$html .= '<a class="hsc-card hs-card-tooltip" data-image="' . esc_url( $url ) . '" data-hs-lightbox href="' . esc_url( $url ) . '"><span class="hsc-art">' . self::picture( $url, $name, 4 ) . '</span><strong class="hsc-title">' . esc_html( $name ) . '</strong></a>';
			}
			$html .= '</div></details>';
		}
		return $html;
	}

	/**
	 * Search and collection-specific filters.
	 *
	 * @param array<string,mixed> $view Catalogue.
	 */
	private static function form( array $view ): string {
		$args        = $view['args'];
		$kind        = $view['kind'];
		$has_filters = '' !== ( $args['q'] ?? '' ) || '' !== ( $args['class'] ?? '' ) || '' !== ( $args['rarity'] ?? '' ) || '' !== ( $args['category'] ?? '' );
		$form_class  = 'heroes' === $kind ? 'hsc-filters hsc-filters--heroes' : 'hsc-filters';
		$html        = '<form class="' . $form_class . '" method="get" action="' . esc_url( $view['path'] ) . '">' . HS_Card_Library_Render::search_field( $args['q'] ?? '', 'Название или ID' );
		if ( 'heroes' === $kind ) {
			$classes = array();
			foreach ( HS_Card_Taxonomy::CLASSES as $slug => $class ) {
				if ( 'neutral' !== $slug ) {
					$classes[ $slug ] = $class[1];
				}
			}
			$html .= HS_Card_Library_Render::select( 'class', 'Класс', array( '' => 'Все классы' ) + $classes, $args['class'] ?? '' );
			$html .= HS_Card_Library_Render::select( 'rarity', 'Редкость', array( '' => 'Любая' ) + HS_Cosmetics_Data::RARITIES, $args['rarity'] ?? '' );
			$html .= HS_Card_Library_Render::select( 'category', 'Получение', array( '' => 'Любой способ' ) + HS_Cosmetics_Data::CATEGORIES, $args['category'] ?? '' );
		}
		$html .= '<div class="hsc-actions"><button type="submit">Найти</button>';
		if ( $has_filters ) {
			$html .= '<a class="hsc-reset" data-hs-soft href="' . esc_url( $view['path'] ) . '">Сбросить</a>';
		}
		return $html . '</div></form>';
	}

	/**
	 * Format ISO dates for Russian readers.
	 *
	 * @param string $value Date string.
	 */
	private static function format_date( string $value ): string {
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $match ) ) {
			return $match[3] . '.' . $match[2] . '.' . $match[1];
		}
		return $value;
	}

	/**
	 * Render only known facts.
	 *
	 * @param array<string,mixed> $row    Summary.
	 * @param array<string,mixed> $record Detail.
	 */
	private static function facts( array $row, array $record ): string {
		$html      = '';
		$effect_ru = HS_Cosmetics_Data::text( $record['text']['ru'] ?? '' );
		$facts     = array(
			'Название на английском' => $row['en'] && $row['name'] !== $row['en'] ? $row['en'] : '',
			'Класс'                  => HS_Card_Taxonomy::CLASSES[ $row['class'] ][1] ?? '',
			'Редкость'               => HS_Cosmetics_Data::RARITIES[ $row['rarity'] ] ?? '',
			'Получение'              => implode( ', ', array_intersect_key( HS_Cosmetics_Data::CATEGORIES, array_flip( $row['categories'] ) ) ),
			'Персонаж'               => $record['character'] ?? $row['family'],
			'Уровень'                => $row['level'] ? $row['level'] : '',
			'Здоровье'               => $record['health'] ?? '',
			'Художник'               => $record['artist'] ?? '',
			'Озвучка'                => $record['actor'] ?? '',
			'Дата выхода'            => self::format_date( (string) $row['date'] ),
			'Эффект'                 => $effect_ru,
			'Текст на английском'    => '' === $effect_ru ? ( $record['text']['en'] ?? '' ) : '',
			'Описание'               => $record['flavor'] ?? '',
			'ID'                     => $row['id'],
		);
		foreach ( $facts as $label => $value ) {
			$text = HS_Cosmetics_Data::text( $value );
			if ( '' !== $text ) {
				$html .= '<dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( $text ) . '</dd>';
			}
		}
		return $html;
	}
}
