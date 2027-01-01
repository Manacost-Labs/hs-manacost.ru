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
	private const MONTHS = array( 'Январь', 'Февраль', 'Март', 'Апрель', 'Май', 'Июнь', 'Июль', 'Август', 'Сентябрь', 'Октябрь', 'Ноябрь', 'Декабрь' );
	private const RARE   = array( 'mythic', 'diamond', 'legendary' );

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
		$head    = HS_Archetypes_Render_Parts::section_head( $view['title'], 'cosmetics', HS_Cosmetics_Seo::trail( $view ), $view['fetched'] ? 'Данные на ' . wp_date( 'd.m.Y', $view['fetched'] ) : '' );
		$current = isset( $view['detail'] ) ? 'true' : 'page';
		$kinds   = HS_Tool_Controls::filter( 'kind', 'Коллекция', $links, $view['kind'], $current );
		$catalog = $view['fetched'] && 503 !== $view['status'] && ! isset( $view['detail'] );
		$html    = HS_Tool_Controls::bar( $kinds, $view['path'], $catalog ? self::fields( $view ) : '', $catalog ? self::classes( $view ) : '' );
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
	 * Show matching items, skins by the month they came out and pets by family.
	 *
	 * @param array<string,mixed> $view Filtered page.
	 */
	private static function catalog( array $view ): string {
		$kind  = $view['kind'];
		$reset = array_diff_key( $view['args'], array( 'page' => true ) )
			? ' <a data-hs-soft href="' . esc_url( $view['path'] ) . '">Сбросить</a>' : '';
		if ( ! $view['items'] ) {
			return '<p class="hsc-status" role="status">Ничего не найдено. Измените запрос или сбросьте фильтры.' . $reset . '</p>';
		}
		$html   = $reset ? '<p class="hsc-status" role="status">Найдено: ' . (int) $view['total'] . $reset . '</p>' : '';
		$index  = 0;
		$groups = array();
		foreach ( $view['items'] as $row ) {
			$groups[ 'pets' === $kind ? $row['pet'] : ( 'heroes' === $kind ? substr( $row['date'], 0, 7 ) : '' ) ][] = $row;
		}
		foreach ( $groups as $key => $rows ) {
			if ( 'pets' === $kind ) {
				$html .= HS_Tool_Controls::section( $rows[0]['family'] );
			} elseif ( 'heroes' === $kind ) {
				$count = (int) ( $view['months'][ $key ] ?? count( $rows ) );
				$html .= HS_Tool_Controls::section( self::month( (string) $key ), $count . ' ' . HS_Archetypes_Render_Parts::plural( $count, 'облик', 'облика', 'обликов' ) );
			}
			$html .= self::grid( $kind, $rows, $index );
		}
		return $html . ( 'coins' === $kind ? self::relations( $view['relations'] ) : '' ) . self::pagination( $view );
	}

	/**
	 * Russian month title of a YYYY-MM key.
	 *
	 * @param string $key Release month.
	 */
	private static function month( string $key ): string {
		return preg_match( '/^(\d{4})-(0[1-9]|1[0-2])$/D', $key, $match ) ? self::MONTHS[ (int) $match[2] - 1 ] . ' ' . $match[1] : 'Дата выхода неизвестна';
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
		$html = '<div class="hsc-skins hsc-skins--' . esc_attr( $kind ) . '">';
		foreach ( $items as $item ) {
			$video  = $item['animated'] ? ' data-hsc-video="' . esc_url( $item['animated'] ) . '"' : '';
			$html  .= '<a class="hsc-skin hs-cover" href="' . esc_url( '/cosmetics/' . $kind . '/' . $item['id'] . '/' ) . '"' . $video . '>'
				. self::art( $kind, $item, $index++ ) . '<span class="hs-cover__text"><strong>' . esc_html( $item['name'] ) . '</strong>';
			$class  = HS_Card_Taxonomy::CLASSES[ $item['class'] ][1] ?? '';
			$rarity = HS_Cosmetics_Data::RARITIES[ $item['rarity'] ] ?? '';
			if ( '' !== $class ) {
				$html .= '<small' . ( in_array( $item['rarity'], self::RARE, true ) ? ' class="is-rare"' : '' ) . '><img src="' . esc_url( HS_Archetypes_Render_Parts::crest_url( $item['class'] ) )
					. '" width="22" height="22" alt="' . esc_attr( $rarity ? $class : '' ) . '" loading="lazy" decoding="async"><span>' . esc_html( $rarity ? $rarity : $class ) . '</span></small>';
			}
			$html .= '</span></a>';
		}
		return $html . '</div>';
	}

	/**
	 * Clean illustration of a skin or a coin. Pets have none, so their framed picture is shown whole.
	 *
	 * @param string              $kind  Collection.
	 * @param array<string,mixed> $item  Listing row.
	 * @param int                 $index Loading order.
	 */
	private static function art( string $kind, array $item, int $index ): string {
		if ( 'pets' === $kind ) {
			return self::picture( $item['image'], $item['name'], $index );
		}
		$base = 'https://art.hearthstonejson.com/v1/';
		$file = 'x/' . rawurlencode( $item['id'] ) . '.webp';
		return '<img src="' . esc_url( $base . '256' . $file ) . '" srcset="' . esc_url( $base . '256' . $file ) . ' 256w, ' . esc_url( $base . '512' . $file ) . ' 512w"'
			. ' sizes="(max-width: 767px) 58vw, 290px" width="512" height="512" alt="' . esc_attr( $item['name'] ) . '" decoding="async"'
			. self::loading( $index ) . HS_Card_Image::attributes( $item['image'] ) . '>';
	}

	/**
	 * The first row loads at once, the rest on scroll.
	 *
	 * @param int $index Loading order.
	 */
	private static function loading( int $index ): string {
		return ( $index < 5 ? ' loading="eager" data-no-lazy="1"' : ' loading="lazy"' ) . ( 0 === $index ? ' fetchpriority="high"' : '' );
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
		return '<img class="hsc-image" width="320" height="420" referrerpolicy="no-referrer" decoding="async" src="' . esc_url( $url ) . '" alt="' . esc_attr( $name ) . '"' . self::loading( $index ) . HS_Card_Image::attributes( '' ) . '>';
	}

	/**
	 * Show the selected item and available media.
	 *
	 * @param array<string,mixed> $view Detail page.
	 */
	private static function detail( array $view ): string {
		$row    = $view['item'];
		$record = $view['detail'];
		$media  = '';
		if ( 'pets' !== $view['kind'] ) {
			$full  = 'https://art.hearthstonejson.com/v1/512x/' . rawurlencode( $row['id'] ) . '.webp';
			$media = '<a class="hsc-zoom hsc-profile__art hs-cover" data-hs-lightbox href="' . esc_url( $full ) . '">' . self::art( $view['kind'], $row, 0 ) . '</a>';
		}
		if ( $row['animated'] ) {
			$media .= '<video controls muted loop playsinline preload="none" width="320" height="420" aria-label="Анимация" poster="' . esc_url( $row['image'] ) . '" src="' . esc_url( $row['animated'] ) . '"></video>';
		} else {
			$media .= self::zoom( $row['image'], self::picture( $row['image'], $row['name'], $media ? 1 : 0 ) );
		}
		$html  = '<div class="hsc-profile hsc-profile--' . esc_attr( $view['kind'] ) . '">' . $media . '<dl>' . self::facts( $row, $record ) . '</dl></div>';
		$html .= self::gallery( $record, $row['animated'] ? $row['image'] : '' );
		if ( $view['items'] ) {
			$index = 5;
			$html .= HS_Tool_Controls::section( 'Другие расцветки' ) . self::grid( 'pets', $view['items'], $index );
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
	 * @param string              $card   Still picture of an animated card.
	 */
	private static function gallery( array $record, string $card ): string {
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
		$add( $card, 'Карта' );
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
		$html = HS_Tool_Controls::section( 'Галерея' ) . '<div class="hsc-grid hscl-gallery">';
		foreach ( $images as $url => $caption ) {
			$inner = '<span class="hsc-art">' . self::picture( $url, $caption, 5 ) . '</span><span class="hsc-caption">' . esc_html( $caption ) . '</span>';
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
				$url   = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id, 512 ) : '';
				$url   = '' !== $url ? $url : 'https://art.hearthstonejson.com/v1/render/latest/ruRU/512x/' . $id . '.png';
				$html .= '<a class="hsc-card hs-card-tooltip" data-image="' . esc_url( $url ) . '" data-hs-lightbox href="' . esc_url( $url ) . '"><span class="hsc-art">' . self::picture( $url, $name, 5 ) . '</span><strong class="hsc-title">' . esc_html( $name ) . '</strong></a>';
			}
			$html .= '</div></details>';
		}
		return $html;
	}

	/**
	 * Search and collection-specific fields of the toolbar.
	 *
	 * @param array<string,mixed> $view Catalogue.
	 */
	private static function fields( array $view ): string {
		$args = $view['args'];
		$html = HS_Card_Library_Render::search_field( $args['q'] ?? '', 'heroes' === $view['kind'] ? 'Герой или облик' : 'Название' );
		if ( 'heroes' === $view['kind'] ) {
			$html .= HS_Card_Library_Render::select( 'rarity', 'Редкость', array( '' => 'Любая редкость' ) + HS_Cosmetics_Data::RARITIES, $args['rarity'] ?? '' )
				. HS_Card_Library_Render::select( 'category', 'Получение', array( '' => 'Любой способ получить' ) + HS_Cosmetics_Data::CATEGORIES, $args['category'] ?? '' )
				. HS_Card_Library_Render::hidden( array( 'class' => $args['class'] ?? '' ) );
		}
		return $html;
	}

	/**
	 * Class crests of the hero catalogue.
	 *
	 * @param array<string,mixed> $view Catalogue.
	 */
	private static function classes( array $view ): string {
		if ( 'heroes' !== $view['kind'] ) {
			return '';
		}
		$args    = array_map( 'rawurlencode', array_diff_key( $view['args'], array_flip( array( 'page', 'class' ) ) ) );
		$options = array( '' => array( 'Все', add_query_arg( $args, $view['path'] ), '' ) );
		foreach ( HS_Card_Taxonomy::CLASSES as $slug => $class ) {
			if ( 'neutral' !== $slug ) {
				$options[ $slug ] = array( $class[1], add_query_arg( $args + array( 'class' => $slug ), $view['path'] ), HS_Archetypes_Render_Parts::crest_url( $slug ) );
			}
		}
		return HS_Tool_Controls::crests( $options, $view['args']['class'] ?? '' );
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
