<?php
/**
 * Card library: titles, descriptions and images of every page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Page facts: breadcrumb trail, title, description and image for each route.
 */
final class HS_Card_Library_Meta {


	/**
	 * Breadcrumbs of the current route: shown in the banner and described in the schema.
	 *
	 * @param array<string, mixed>|null $route Route; the current one when null.
	 * @return list<array{0: string, 1: string}>
	 */
	public static function trail( ?array $route = null ): array {
		$route = $route ?? HS_Card_Library_Page::route() ?? array(
			'view'   => 'list',
			'format' => 'standard',
		);
		$trail = array(
			array( 'Главная', home_url( '/' ) ),
			array( 'Библиотека карт', home_url( HS_Card_Library_Page::PATH ) ),
		);
		$view  = (string) $route['view'];
		if ( 'list' === $view && 'wild' === $route['format'] ) {
			$trail[] = array( 'Вольный', home_url( HS_Card_Library_Page::WILD_PATH ) );
		}
		if ( 'card' === $view ) {
			$card = HS_Card_Library_Snapshot::card( (int) $route['dbf'] );
			if ( null !== $card ) {
				if ( ! $card['std'] ) {
					$trail[] = array( 'Вольный', home_url( HS_Card_Library_Page::WILD_PATH ) );
				}
				$trail[] = array( (string) $card['name'], home_url( HS_Card_Library_Page::card_path( $card ) ) );
			}
		}
		if ( in_array( $view, array( 'bg', 'kind', 'bgcard' ), true ) ) {
			$trail[] = array( 'Поля сражений', home_url( HS_Card_Library_Page::BG_PATH ) );
		}
		if ( in_array( $view, array( 'kind', 'bgcard' ), true ) ) {
			$trail[] = array( HS_Card_Library_Data::BG_KINDS[ $route['kind'] ][1], home_url( HS_Card_Library_Page::BG_PATH . $route['kind'] . '/' ) );
		}
		if ( 'bgcard' === $view ) {
			$card = self::bg_card( $route );
			if ( null !== $card ) {
				$trail[] = array( (string) $card['name'], home_url( HS_Card_Library_Page::bg_card_path( $card ) ) );
			}
		}
		return $trail;
	}

	/**
	 * Battlegrounds card of a route.
	 *
	 * @param array<string, mixed> $route Route.
	 * @return array<string, mixed>|null
	 */
	public static function bg_card( array $route ): ?array {
		return HS_Card_Library_Snapshot::bg_card( HS_Card_Library_Data::BG_KINDS[ $route['kind'] ][0], (int) $route['dbf'] );
	}

	/**
	 * Fit a title into 65 characters: the first candidate that fits wins.
	 *
	 * @param string[] $candidates Titles without the brand, longest first.
	 */
	private static function fit( array $candidates ): string {
		foreach ( $candidates as $candidate ) {
			if ( mb_strlen( $candidate . HS_Card_Library_Seo::BRAND ) <= 65 ) {
				return $candidate . HS_Card_Library_Seo::BRAND;
			}
		}
		return mb_substr( (string) end( $candidates ), 0, 65 - mb_strlen( HS_Card_Library_Seo::BRAND ) - 1 ) . '…' . HS_Card_Library_Seo::BRAND;
	}

	/**
	 * Build a distinct heading.
	 *
	 * @param array<string, mixed> $card Card row.
	 */
	public static function card_heading( array $card ): string {
		$variant = HS_Card_Library_Snapshot::variant( $card );
		return $card['name'] . ( '' === $variant ? '' : ' — ' . $variant );
	}

	/**
	 * English name of a card, or '' when it is unknown or the same.
	 *
	 * @param array<string, mixed> $card Card row.
	 */
	public static function english_name( array $card ): string {
		$name = $card['en'] ?? ( (array) json_decode( (string) ( $card['media'] ?? '' ), true ) )['en'] ?? '';
		return is_string( $name ) && $name !== $card['name'] ? $name : '';
	}

	/**
	 * Russian name with the English one players also search for.
	 *
	 * @param array<string, mixed> $card Card row.
	 */
	private static function both_names( array $card ): string {
		$english = self::english_name( $card );
		return $card['name'] . ( '' === $english ? '' : ' (' . $english . ')' );
	}

	/**
	 * Build a search title for this mode.
	 *
	 * @param array<string, mixed> $card Card row.
	 * @param string               $mode Game mode.
	 */
	private static function card_title( array $card, string $mode ): string {
		$name    = $card['name'];
		$variant = HS_Card_Library_Snapshot::variant( $card );
		if ( '' === $variant ) {
			$both = self::both_names( $card );
			if ( isset( $card['kind'] ) ) {
				$slug = HS_Card_Library_Data::bg_kind_slug( $card['kind'] );
				$kind = mb_strtolower( HS_Card_Library_Data::BG_KINDS[ $slug ][2] );
				return self::fit( array( $both . ' — ' . $kind . ' Полей сражений', $both . ' — Поля сражений', $name . ' — ' . $kind . ' Полей сражений', $name . ' — Поля сражений Hearthstone', $name . ' — Поля сражений', $name ) );
			}
			return self::fit( array( $both . ' — карта Hearthstone', $name . ' — карта Hearthstone: текст и статистика', $name . ' — карта Hearthstone', $name ) );
		}
		$limit   = 65 - mb_strlen( HS_Card_Library_Seo::BRAND );
		$heading = self::card_heading( $card );
		if ( mb_strlen( $heading ) > $limit ) {
			$room   = min( mb_strlen( $variant ), $limit - 14 );
			$suffix = mb_strlen( $variant ) > $room ? '…' . mb_substr( $variant, 1 - $room ) : $variant;
			// Long names may share their entire prefix, e.g. two timewarped spawns.
			$length  = $limit - mb_strlen( $suffix ) - 4;
			$end     = intdiv( $length, 2 );
			$heading = mb_substr( $name, 0, $length - $end ) . '…' . mb_substr( $name, -$end ) . ' — ' . $suffix;
		}
		return self::fit( array( $heading . ' · ' . $mode, $heading ) );
	}

	/**
	 * Cut a description at a word boundary within 165 characters.
	 *
	 * @param string $text Text.
	 */
	private static function clip( string $text ): string {
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		if ( mb_strlen( $text ) <= 165 ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, 164 );
		$end = mb_strrpos( $cut, ' ' );
		return preg_replace( '/[ ,.;:—-]+$/u', '', false === $end ? $cut : mb_substr( $cut, 0, $end ) ) . '…';
	}

	/**
	 * Title, description, canonical path, image and indexability of a route.
	 *
	 * @param array<string, mixed> $route Route.
	 * @return array{title: string, description: string, path: string, image: array{0: string, 1: int, 2: int, 3: string}, data: bool, modified: int}
	 */
	public static function meta( array $route ): array {
		$view = (string) $route['view'];
		$card = null;
		if ( 'card' === $view ) {
			$card = HS_Card_Library_Snapshot::card( (int) $route['dbf'] );
		} elseif ( 'bgcard' === $view ) {
			$card = self::bg_card( $route );
		}
		if ( null !== $card ) {
			$meta          = 'card' === $view ? self::card_meta( $card ) : self::bg_card_meta( $card );
			$meta['image'] = self::card_preview( $card ) ?? $meta['image'];
			return $meta;
		}
		if ( 'kind' === $view ) {
			return self::kind_meta( (string) $route['kind'] );
		}
		if ( 'bg' === $view || 'bgcard' === $view ) {
			return self::bg_meta();
		}
		return self::list_meta( 'wild' === ( $route['format'] ?? '' ) ? 'wild' : 'standard' );
	}

	/**
	 * Shared preview for social tags and schema. Keep the existing cover without a known size.
	 *
	 * @param array<string, mixed> $card Library card.
	 * @return array{string, int, int, string}|null
	 */
	private static function card_preview( array $card ): ?array {
		$id  = (string) ( $card['id'] ?? '' );
		$url = class_exists( 'HS_Card_Renders' ) ? HS_Card_Renders::url( $id, 512 ) : '';
		if ( '' === $url ) {
			return null;
		}
		static $heights = null;
		if ( null === $heights ) {
			$file = __DIR__ . '/render-heights.json';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bundled offline API metadata.
			$heights = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array();
		}
		$height = $heights[ substr( explode( '#', $url, 2 )[0], -12 ) ] ?? null;
		return is_int( $height ) && $height > 0 ? array( $url, 512, $height, $card['name'] . ' — карта Hearthstone на Манакост' ) : null;
	}

	/**
	 * Social image of an expansion band: the 1400 px file when it exists, else the 700 px one.
	 *
	 * @param array<int, string> $band Band URLs by width.
	 * @param string             $alt  Alternative text.
	 * @return array{0: string, 1: int, 2: int, 3: string}
	 */
	private static function band_image( array $band, string $alt ): array {
		$small = 1 === count( $band );
		return array( (string) end( $band ), $small ? 700 : 1400, $small ? 233 : 467, $alt );
	}

	/**
	 * Social image of the Battlegrounds pages.
	 *
	 * @return array{0: string, 1: int, 2: int, 3: string}
	 */
	private static function bg_image(): array {
		if ( class_exists( 'HS_BG_Heroes_Page' ) ) {
			return array( HS_BG_Heroes_Page::asset( 'banner-1640.webp' ), 1640, 630, 'Библиотека Полей сражений' );
		}
		return self::band_image( HS_Card_Library_Render::band( '' ), 'Библиотека Полей сражений' );
	}

	/**
	 * Meta of a constructed card page.
	 *
	 * @param array<string, mixed> $card Card.
	 * @return array{title: string, description: string, path: string, image: array{0: string, 1: int, 2: int, 3: string}, data: bool, modified: int}
	 */
	private static function card_meta( array $card ): array {
		$set   = HS_Card_Library_Data::SETS[ $card['set'] ] ?? array( HS_Card_Library_Data::set_name( (string) $card['set'] ), '' );
		$type  = HS_Card_Library_Data::slug_of( HS_Card_Library_Data::TYPES, (string) $card['type'] );
		$class = HS_Card_Library_Data::class_slug( (string) $card['class'] );
		$stats = self::card_stats( $card );
		$what  = mb_strtolower( '' === $type ? 'Карта' : HS_Card_Library_Data::TYPES[ $type ][1] ) . ( 'neutral' === $class ? ', нейтральная' : ' ' . HS_Card_Library_Data::CLASSES[ $class ][2] );
		$name  = str_contains( HS_Card_Library_Snapshot::variant( $card ), '№' ) ? self::card_heading( $card ) : self::both_names( $card );
		$text  = $name . ': ' . $what . ( null === $card['cost'] ? '' : ', ' . $card['cost'] . ' маны' ) . ( '' === $set[0] ? '' : ', набор «' . $set[0] . '»' ) . '.';
		$plain = wp_strip_all_tags( HS_Card_Library_Snapshot::texts( (int) $card['dbf'] )['text'] );
		$tail  = '';
		if ( null !== $stats ) {
			$tail = ' Доля колод ' . HS_Card_Library_Render::percent( $stats['pop'] ) . ( null !== $stats['deck'] ? ', винрейт ' . HS_Card_Library_Render::percent( $stats['deck'] ) : '' ) . '.';
		}
		$desc = $text . ( '' === $plain ? '' : ' ' . $plain ) . $tail;
		if ( mb_strlen( $desc ) < 80 ) {
			$desc .= ' Текст карты, статистика в колодах и похожие карты.';
		}
		return array(
			'title'       => self::card_title( $card, 'карта Hearthstone' ),
			'description' => self::clip( $desc ),
			'path'        => HS_Card_Library_Page::card_path( $card ),
			'image'       => self::band_image( HS_Card_Library_Render::band( $set[1] ), 'Набор «' . $set[0] . '»' ),
			'data'        => ! empty( $card['txt'] ) || null !== $stats,
			'modified'    => max( HS_Card_Library_Snapshot::cards_fetched(), (int) ( HS_Card_Library_Snapshot::stats_info( $card['std'] ? 'standard' : 'wild' )['fetched'] ?? 0 ) ),
		);
	}

	/**
	 * Meta of a Battlegrounds card page.
	 *
	 * @param array<string, mixed> $card Card.
	 * @return array{title: string, description: string, path: string, image: array{0: string, 1: int, 2: int, 3: string}, data: bool, modified: int}
	 */
	private static function bg_card_meta( array $card ): array {
		$info  = HS_Card_Library_Data::BG_KINDS[ HS_Card_Library_Data::bg_kind_slug( (string) $card['kind'] ) ];
		$stats = $card['pool'] && 'trinket' !== $card['kind'] ? ( HS_Card_Library_Snapshot::bg_stats( (string) $card['kind'] )['rows'][ $card['dbf'] ] ?? null ) : null;
		$tier  = in_array( $card['kind'], array( 'minion', 'timewarped', 'spell' ), true ) && null !== $card['tier'] ? ', таверна ' . $card['tier'] : '';
		$lead  = self::both_names( $card ) . ' — ' . mb_strtolower( $info[2] ) . ' Полей сражений Hearthstone' . $tier . '.';
		if ( '' !== HS_Card_Library_Snapshot::variant( $card ) ) {
			$lead = self::card_heading( $card ) . '. Поля сражений Hearthstone.';
		}
		$tail = is_array( $stats ) && null !== ( $stats['place'] ?? null ) ? ' Среднее место ' . HS_Card_Library_Render::decimal( $stats['place'] ) . '.' : '';
		$desc = $lead . ( '' === $card['text'] ? '' : ' ' . $card['text'] ) . $tail;
		if ( mb_strlen( $desc ) < 80 ) {
			$desc .= 'trinket' === $card['kind'] ? ' Эффект и похожие аксессуары.' : ' Эффект, статистика и похожие карты.';
		}
		return array(
			'title'       => self::card_title( $card, 'Поля сражений' ),
			'description' => self::clip( $desc ),
			'path'        => HS_Card_Library_Page::bg_card_path( $card ),
			'image'       => self::bg_image(),
			'data'        => '' !== $card['text'] || is_array( $stats ),
			'modified'    => HS_Card_Library_Snapshot::bg()['fetched'],
		);
	}

	/**
	 * Meta of a Battlegrounds kind list.
	 *
	 * @param string $slug Kind slug.
	 * @return array{title: string, description: string, path: string, image: array{0: string, 1: int, 2: int, 3: string}, data: bool, modified: int}
	 */
	private static function kind_meta( string $slug ): array {
		$info    = HS_Card_Library_Data::BG_KINDS[ $slug ];
		$cards   = HS_Card_Library_Snapshot::bg_cards( $info[0] );
		$pool    = count( array_filter( $cards, static fn( array $card ): bool => $card['pool'] ) );
		$details = array(
			'minion'     => ' по уровню таверны и типу, среднее место и влияние на итог партии.',
			'timewarped' => ' по типу и уровню таверны, частота выбора и среднее место.',
			'trinket'    => ' по виду аксессуара и архив прошлых сезонов.',
		);
		$desc    = $info[3] . ' Hearthstone: ' . ( $pool > 0 ? $pool . ' ' . HS_Card_Library_Render::plural( $pool, 'карта', 'карты', 'карт' ) . ( 'timewarped' === $info[0] ? ' в библиотеке' : ' в текущем пуле' ) : 'архив карт' ) . ', поиск, фильтры' . ( $details[ $info[0] ] ?? ' и архив прошлых сезонов.' );
		return array(
			'title'       => self::fit( array( $info[3] . ' Hearthstone — список карт', $info[3] . ' — список карт', $info[3] ) ),
			'description' => self::clip( $desc ),
			'path'        => HS_Card_Library_Page::BG_PATH . $slug . '/',
			'image'       => self::bg_image(),
			'data'        => array() !== $cards,
			'modified'    => HS_Card_Library_Snapshot::bg()['fetched'],
		);
	}

	/**
	 * Meta of the Battlegrounds overview.
	 *
	 * @return array{title: string, description: string, path: string, image: array{0: string, 1: int, 2: int, 3: string}, data: bool, modified: int}
	 */
	private static function bg_meta(): array {
		$bg = HS_Card_Library_Snapshot::bg();
		return array(
			'title'       => self::fit( array( 'Библиотека карт Полей сражений Hearthstone' ) ),
			'description' => 'Библиотека Полей сражений Hearthstone: обычные и хрономальные существа, заклинания таверны, аксессуары, аномалии, задания, награды и призы Ярмарки.',
			'path'        => HS_Card_Library_Page::BG_PATH,
			'image'       => self::bg_image(),
			'data'        => array() !== $bg['counts'],
			'modified'    => $bg['fetched'],
		);
	}

	/**
	 * Meta of a constructed list.
	 *
	 * @param string $format Public format.
	 * @return array{title: string, description: string, path: string, image: array{0: string, 1: int, 2: int, 3: string}, data: bool, modified: int}
	 */
	private static function list_meta( string $format ): array {
		$wild  = 'wild' === $format;
		$count = HS_Card_Library_Snapshot::card_count( $format );
		$stats = HS_Card_Library_Snapshot::stats_info( $format );
		$image = $wild ? self::band_image( HS_Card_Library_Render::band( 'caverns-of-time' ), 'Карты Вольного формата Hearthstone' ) : self::band_image( HS_Card_Library_Render::band( '' ), 'Библиотека карт Hearthstone' );
		$desc  = ( $count > 0 ? 'Все ' . $count . ' ' . HS_Card_Library_Render::plural( $count, 'карта', 'карты', 'карт' ) : 'Все карты' ) . ( $wild ? ' Вольного формата' : ' Стандарта' ) . ' Hearthstone: поиск, фильтры по классу, мане, редкости, типу и набору'
			. ( null !== $stats ? ', доля колод и винрейт по рейтинговым играм за ' . HS_Card_Library_Snapshot::default_period_label( $format ) . '.' : '.' );
		return array(
			'title'       => self::fit( array( $wild ? 'Карты Вольного формата Hearthstone со статистикой' : 'Все карты Hearthstone Стандарта со статистикой' ) ),
			'description' => self::clip( $desc ),
			'path'        => $wild ? HS_Card_Library_Page::WILD_PATH : HS_Card_Library_Page::PATH,
			'image'       => $image,
			'data'        => $count > 0,
			'modified'    => max( HS_Card_Library_Snapshot::cards_fetched(), (int) ( $stats['fetched'] ?? 0 ) ),
		);
	}

	/**
	 * Default statistics row of a card in its main format.
	 *
	 * @param array<string, mixed> $card Card.
	 * @return array<string, mixed>|null
	 */
	private static function card_stats( array $card ): ?array {
		foreach ( $card['std'] ? array( 'standard', 'wild' ) : array( 'wild' ) as $format ) {
			$row = HS_Card_Library_Snapshot::stat( $format, HS_Card_Library_Data::DEFAULT_RANK, (int) $card['dbf'] );
			if ( is_array( $row ) && $row['played'] > 0 ) {
				return $row;
			}
		}
		return null;
	}

	/**
	 * Meta of the current request.
	 *
	 * @return array<string, mixed>|null
	 */
	public static function current(): ?array {
		$route = HS_Card_Library_Page::route();
		return null === $route ? null : self::shown( $route );
	}

	/**
	 * Meta of the current route with the list page on screen.
	 *
	 * @param array<string, mixed> $route Current route.
	 * @return array{title: string, description: string, path: string, image: array{0: string, 1: int, 2: int, 3: string}, data: bool, modified: int}
	 */
	public static function shown( array $route ): array {
		$page = HS_Card_Library_Page::list_page();
		return $page > 1 ? self::numbered( $route, $page ) : self::meta( $route );
	}

	/**
	 * Meta of a list page beyond the first: its own title, description and address.
	 *
	 * @param array<string, mixed> $route Route of a list.
	 * @param int                  $page  Page number.
	 * @return array{title: string, description: string, path: string, image: array{0: string, 1: int, 2: int, 3: string}, data: bool, modified: int}
	 */
	private static function numbered( array $route, int $page ): array {
		$meta = self::meta( $route );
		$name = 'Карты Стандарта';
		if ( 'kind' === $route['view'] ) {
			$name = HS_Card_Library_Data::BG_KINDS[ $route['kind'] ][3];
		} elseif ( 'wild' === $route['format'] ) {
			$name = 'Карты Вольного формата';
		}
		$number              = ' — страница ' . $page;
		$meta['title']       = self::fit( array( $name . ' Hearthstone' . $number, $name . $number ) );
		$meta['description'] = self::clip( 'Страница ' . $page . ' из ' . HS_Card_Library_Page::list_pages() . '. ' . $meta['description'] );
		$meta['path']       .= '?page=' . $page;
		return $meta;
	}

	/** Whether the current page may be indexed. */
	public static function indexable(): bool {
		$meta = self::current();
		return null !== $meta && $meta['data'] && HS_Card_Library_Page::is_clean();
	}
}
