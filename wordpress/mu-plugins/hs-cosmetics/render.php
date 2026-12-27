<?php
/**
 * Catalogue and detail views.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;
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
		$head = HS_Archetypes_Render_Parts::section_head( $view['title'], 'elise', HS_Cosmetics_Seo::trail( $view ), $view['fetched'] ? 'Данные на ' . wp_date( 'd.m.Y', $view['fetched'] ) : '' );
		$html = HS_Tool_Controls::filter( 'kind', 'Коллекция', $links, $view['kind'] );
		if ( ! $view['fetched'] || 503 === $view['status'] ) {
			$html .= '<p role="status">Каталог временно недоступен. <a href="' . esc_url( $view['path'] ) . '">Попробовать снова</a></p>';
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
		$args = $view['args'];
		$kind = $view['kind'];
		$html = self::form( $view );
		if ( ! $view['items'] ) {
			return $html . '<p role="status">Ничего не найдено. Измените запрос или сбросьте фильтры.</p>';
		}
		$html .= '<p role="status">Найдено: ' . (int) $view['total'] . '</p>';
		if ( 'coins' === $kind ) {
			$html .= self::relations( $view['relations'] );
		}
		if ( 'pets' === $kind ) {
			$families = array();
			foreach ( $view['items'] as $row ) {
				$families[ $row['pet'] ][] = $row;
			}
			foreach ( $families as $family ) {
				$html .= self::heading( $family[0]['family'] ) . self::grid( $kind, $family );
			}
		} else {
			$html .= self::grid( $kind, $view['items'] );
		}
		if ( $view['pages'] > 1 ) {
			$links = array();
			for ( $i = 1; $i <= $view['pages']; ++$i ) {
				$args['page'] = (string) $i;
				if ( 1 === $i ) {
					unset( $args['page'] );
				}
				$links[ $i ] = array( (string) $i, add_query_arg( array_map( 'rawurlencode', $args ), $view['path'] ) );
			}
			$html .= HS_Tool_Controls::filter( 'pages', 'Страница', $links, (string) $view['page'] );
		}
		return $html;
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
	 * @param string                 $kind Collection.
	 * @param array<array-key,mixed> $items Visible rows.
	 */
	private static function grid( string $kind, array $items ): string {
		if ( 'pets' === $kind ) {
			usort( $items, static fn( $a, $b ) => $a['level'] <=> $b['level'] );
		}
		$html  = '<div class="hsc-grid">';
		$index = 0;
		foreach ( $items as $item ) {
			$video = $item['animated'] ? ' data-hsc-video="' . esc_url( $item['animated'] ) . '"' : '';
			$html .= '<a href="' . esc_url( '/cosmetics/' . $kind . '/' . $item['id'] . '/' ) . '"' . $video . '>' . self::picture( $item['image'], $item['name'], $index++ ) . '<strong>' . esc_html( $item['name'] ) . '</strong>';
			$class = $item['class'];
			if ( isset( HS_Card_Taxonomy::CLASSES[ $class ] ) ) {
				$html .= '<span><img src="' . esc_url( HS_Archetypes_Render_Parts::crest_url( $class ) ) . '" width="24" height="24" alt="' . esc_attr( HS_Card_Taxonomy::CLASSES[ $class ][1] ) . '" loading="lazy"> ' . esc_html( HS_Cosmetics_Data::RARITIES[ $item['rarity'] ] ?? '' ) . '</span>';
			}
			$html .= '</a>';
		}
		return $html . '</div>';
	}

	/**
	 * Reserve space for art and prioritize the first image.
	 *
	 * @param string $url Safe image.
	 * @param string $name Image name.
	 * @param int    $index Loading order.
	 */
	private static function picture( string $url, string $name, int $index ): string {
		if ( ! $url ) {
			return '';
		}
		$priority = 0 === $index ? ' fetchpriority="high"' : ( $index > 1 ? ' loading="lazy"' : '' );
		return '<img class="hsc-image" width="320" height="420" referrerpolicy="no-referrer" decoding="async" src="' . esc_url( $url ) . '" alt="' . esc_attr( $name ) . '"' . $priority . '>';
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
		$html   = '<div class="hsc-profile"><div>' . self::zoom( $row['image'], $image ) . '</div><dl>';
		$html  .= self::facts( $row, $record );
		$html  .= '</dl></div>';
		if ( $row['animated'] ) {
			$html .= self::heading( 'Анимация' ) . '<video controls muted loop playsinline preload="none" width="320" height="420" poster="' . esc_url( $row['image'] ) . '" src="' . esc_url( $row['animated'] ) . '"></video>';
		}
		$html .= self::gallery( $record );
		if ( $view['items'] ) {
			$html .= self::heading( 'Другие расцветки' ) . self::grid( 'pets', $view['items'] );
		}
		return $html . HS_Cosmetics_Sounds::render( (array) ( $record['sounds'] ?? array() ) ) . self::relations( $view['relations'] );
	}

	/**
	 * Delegate image viewing to the shared lightbox.
	 *
	 * @param string $url Media URL.
	 * @param string $image Escaped thumbnail.
	 */
	private static function zoom( string $url, string $image ): string {
		if ( ! $url ) {
			return '';
		}
		if ( str_starts_with( $url, 'https://api.kolodahearthstone.com/' ) ) {
			return '<span data-hs-lightbox>' . $image . '</span>';
		}
		return '<a data-hs-lightbox href="' . esc_url( $url ) . '">' . $image . '</a>';
	}

	/**
	 * Deduplicate full art and extra images.
	 *
	 * @param array<string,mixed> $record Detail media.
	 */
	private static function gallery( array $record ): string {
		$images = array();
		foreach ( array(
			'full_art'              => 'Полная иллюстрация',
			'crop'                  => 'Иллюстрация',
			'golden'                => 'Золотая версия',
			'wiki'                  => 'Карта',
			'end_screen_background' => 'Экран конца матча',
		) as $key => $label ) {
			$images[ HS_Cosmetics_Data::media( $record['images'][ $key ] ?? null ) ] = $label;
		}
		foreach ( (array) ( $record['gallery'] ?? array() ) as $entry ) {
			$images[ HS_Cosmetics_Data::media( $entry['file_url'] ?? null ) ] = HS_Cosmetics_Data::text( $entry['caption'] ?? 'Иллюстрация' );
		}
		unset( $images[''] );
		if ( ! $images ) {
			return '';
		}
		$html = self::heading( 'Галерея' ) . '<div class="hsc-grid hscl-gallery">';
		foreach ( $images as $url => $caption ) {
			$html .= self::zoom( $url, self::picture( $url, $caption, 2 ) . esc_html( $caption ) );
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
			$html .= '<details><summary>' . esc_html( $title ) . '</summary><div class="hsc-grid">';
			foreach ( (array) $relations[ $key ] as $card ) {
				$id = HS_Cosmetics_Data::text( $card['card_id'] ?? '' );
				if ( ! preg_match( '/^[A-Za-z0-9_-]+$/D', $id ) ) {
					continue;
				}
				$name  = HS_Cosmetics_Data::text( $card['name_ru'] ?? $card['name_en'] ?? $id );
				$url   = 'https://art.hearthstonejson.com/v1/render/latest/ruRU/512x/' . $id . '.png';
				$html .= '<a class="hs-card-tooltip" data-image="' . esc_url( $url ) . '" data-hs-lightbox href="' . esc_url( $url ) . '">' . self::picture( $url, $name, 2 ) . esc_html( $name ) . '</a>';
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
		$args = $view['args'];
		$kind = $view['kind'];
		$html = '<form method="get" action="' . esc_url( $view['path'] ) . '">' . HS_Card_Library_Render::search_field( $args['q'] ?? '', 'Название или ID' );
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
		$html .= '<button type="submit">Найти</button><a data-hs-soft href="' . esc_url( $view['path'] ) . '">Сбросить</a></form>';
		return $html;
	}

	/**
	 * Render only known facts.
	 *
	 * @param array<string,mixed> $row Summary.
	 * @param array<string,mixed> $record Detail.
	 */
	private static function facts( array $row, array $record ): string {
		$html  = '';
		$facts = array(
			'Название на английском' => $row['name'] !== $row['en'] ? $row['en'] : '',
			'Класс'                  => HS_Card_Taxonomy::CLASSES[ $row['class'] ][1] ?? '',
			'Редкость'               => HS_Cosmetics_Data::RARITIES[ $row['rarity'] ] ?? '',
			'Получение'              => implode( ', ', array_intersect_key( HS_Cosmetics_Data::CATEGORIES, array_flip( $row['categories'] ) ) ),
			'Персонаж'               => $record['character'] ?? $row['family'],
			'Уровень'                => $row['level'] ? $row['level'] : '',
			'Здоровье'               => $record['health'] ?? '',
			'Художник'               => $record['artist'] ?? '',
			'Озвучка'                => $record['actor'] ?? '',
			'Дата выхода'            => $row['date'],
			'Эффект'                 => $record['text']['ru'] ?? '',
			'Текст на английском'    => $record['text']['en'] ?? '',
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
