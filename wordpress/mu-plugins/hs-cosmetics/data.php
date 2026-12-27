<?php
/**
 * Cosmetics projection and catalogue filters.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;
require_once __DIR__ . '/../common-card-data/taxonomy.php';

/** Read compact listings independently of media chunks. */
final class HS_Cosmetics_Data {
	public const KINDS      = array(
		'heroes' => 'Облики героев',
		'coins'  => 'Монеты',
		'pets'   => 'Питомцы',
	);
	public const RARITIES   = array(
		'basic'     => 'Базовый',
		'lite'      => 'Обычный',
		'full'      => 'Полный',
		'diamond'   => 'Алмазный',
		'legendary' => 'Легендарный',
		'mythic'    => 'Мифический',
	);
	public const CATEGORIES = array(
		'battle_pass'               => 'Боевой пропуск',
		'events_promos'             => 'События и акции',
		'money'                     => 'Покупка в наборе',
		'expansion_preorder_heroes' => 'Предзаказ',
		'tavern_regular_portraits'  => 'Завсегдатай таверны',
		'2500_runestone_skins'      => '2500 рунических камней',
		'1800_gold_skins'           => '1800 золота',
		'1200_gold_skins'           => '1200 золота',
		'unavailable'               => 'Недоступны',
	);
	private const GROUPS    = array(
		'battle_pass'   => array( 'paid_track_skins', 'free_track_skins', 'rewards_track_portraits' ),
		'events_promos' => array( 'event_track_skins', 'promotional_special_events_heroes' ),
		'money'         => array( 'bundle_skins' ),
	);
	private const TAGS      = array(
		'2500 runestone skins'                  => '2500_runestone_skins',
		'rewards track portraits'               => 'rewards_track_portraits',
		'promotional and special events heroes' => 'promotional_special_events_heroes',
		'expansion pre-order heroes'            => 'expansion_preorder_heroes',
		'bundle purchasable heroes'             => 'bundle_skins',
		'unavailable skins'                     => 'unavailable',
		'tavern regular portraits'              => 'tavern_regular_portraits',
		'1800 gold skins'                       => '1800_gold_skins',
		'1200 gold skins'                       => '1200_gold_skins',
	);

	/**
	 * Keep plain scalar text only, turning HTML breaks into spaces.
	 *
	 * @param mixed $value Provider text.
	 */
	public static function text( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$broken = preg_replace( '#<br\s*/?>#i', ' ', (string) $value );
		$plain  = wp_strip_all_tags( is_string( $broken ) ? $broken : (string) $value );
		$clean  = preg_replace( '/[ \t\r\n]+/', ' ', $plain );
		return trim( is_string( $clean ) ? $clean : $plain );
	}

	/**
	 * Allow HTTPS media from known art providers.
	 *
	 * @param mixed $url Provider asset.
	 */
	public static function media( $url ): string {
		if ( ! is_string( $url ) ) {
			return '';
		}
		if ( str_starts_with( $url, '/uploads/' ) ) {
			return 'https://api.kolodahearthstone.com' . $url;
		}
		return preg_match( '#^https://(?:api\.kolodahearthstone\.com|art\.hearthstonejson\.com|hearthstone\.wiki\.gg)/#D', $url ) ? $url : '';
	}

	/**
	 * Merge acquisition tags with provider categories.
	 *
	 * @param array<string,mixed> $row Provider record.
	 * @return list<string>
	 */
	private static function categories( array $row ): array {
		$slugs = array_column( (array) ( $row['categories'] ?? array() ), 'slug' );
		foreach ( (array) ( $row['tags'] ?? array() ) as $tag ) {
			$slugs[] = self::TAGS[ strtolower( self::text( $tag ) ) ] ?? '';
		}
		$slugs = array_filter( $slugs, 'is_string' );
		foreach ( self::GROUPS as $group => $members ) {
			if ( array_intersect( $members, $slugs ) ) {
				$slugs[] = $group;
			}
		}
		return array_values( array_filter( array_unique( $slugs ) ) );
	}

	/**
	 * Keep detailed media out of the listing.
	 *
	 * @param string              $kind Collection.
	 * @param array<string,mixed> $row Full record.
	 * @return array<string,mixed>
	 */
	public static function summary( string $kind, array $row ): array {
		$id                     = self::text( $row['card_id'] ?? '' );
		list( $name, $english ) = self::names( $kind, $row );
		$image                  = self::media( $row['images']['static'] ?? $row['images']['card'] ?? $row['gallery'][0]['file_url'] ?? '' );
		if ( ! preg_match( '/^[A-Za-z0-9_-]{1,100}$/D', $id ) || ( '' === $name && '' === $english ) || ( 'pets' === $kind && empty( $row['pet']['id'] ) ) ) {
			return array();
		}
		return array(
			'id'         => $id,
			'name'       => $name,
			'en'         => $english,
			'image'      => $image,
			'animated'   => self::media( $row['images']['animated'] ?? '' ),
			'class'      => self::text( $row['class']['slug'] ?? '' ),
			'rarity'     => self::text( $row['rarity']['slug'] ?? '' ),
			'categories' => self::categories( $row ),
		) + self::chronology( $row );
	}

	/**
	 * Pets may supply their translated name directly in the variant field.
	 *
	 * @param string              $kind Collection.
	 * @param array<string,mixed> $row  Provider record.
	 * @return array{string,string}
	 */
	private static function names( string $kind, array $row ): array {
		if ( 'pets' !== $kind ) {
			return array(
				self::text( $row['name']['ru'] ?? '' ),
				self::text( $row['name']['coin_en'] ?? $row['name']['en'] ?? $row['name']['card_en'] ?? '' ),
			);
		}
		$variant = self::text( $row['variant']['name'] ?? '' );
		$ru      = self::text( $row['variant']['name_ru'] ?? $row['name']['ru'] ?? '' );
		return '' === $ru && preg_match( '/[А-Яа-яЁё]/u', $variant ) ? array( $variant, '' ) : array( $ru, $variant );
	}

	/**
	 * Stable sorting and pet family keys.
	 *
	 * @param array<string,mixed> $row Provider record.
	 * @return array<string,mixed>
	 */
	private static function chronology( array $row ): array {
		return array(
			'family'  => self::text( $row['pet']['name'] ?? '' ),
			'pet'     => (int) ( $row['pet']['id'] ?? 0 ),
			'level'   => (int) ( $row['variant']['level'] ?? 0 ),
			'date'    => self::text( $row['release_date'] ?? '' ),
			'created' => self::text( $row['created_at'] ?? '' ),
			'dbf'     => (int) ( $row['dbf'] ?? 0 ),
			'updated' => self::text( $row['updated_at'] ?? '' ),
		);
	}

	/**
	 * Validate public search and pagination parameters.
	 *
	 * @param array<string,mixed> $input Query.
	 * @return array<string,string>
	 */
	public static function filters( array $input ): array {
		$out = array();
		foreach ( array(
			'class'    => HS_Card_Taxonomy::CLASSES,
			'rarity'   => self::RARITIES,
			'category' => self::CATEGORIES,
		) as $key => $values ) {
			$value = $input[ $key ] ?? '';
			if ( is_string( $value ) && isset( $values[ $value ] ) ) {
				$out[ $key ] = $value;
			}
		}
		if ( is_string( $input['q'] ?? null ) ) {
			$query = trim( mb_substr( sanitize_text_field( $input['q'] ), 0, 60 ) );
			if ( '' !== $query ) {
				$out['q'] = $query;
			}
		}
		if ( is_numeric( $input['page'] ?? null ) && (int) $input['page'] > 1 ) {
			$out['page'] = (string) min( 1000, (int) $input['page'] );
		}
		return $out;
	}

	/**
	 * Normalize Cyrillic case and ё/е for predictable Russian search.
	 *
	 * @param string $text Input text.
	 */
	private static function fold( string $text ): string {
		return str_replace( 'ё', 'е', mb_strtolower( $text ) );
	}

	/**
	 * Apply all selected filters together.
	 *
	 * @param array<string,mixed>  $row Summary.
	 * @param array<string,string> $args Filters.
	 */
	private static function matches( array $row, array $args ): bool {
		foreach ( array( 'class', 'rarity' ) as $key ) {
			if ( isset( $args[ $key ] ) && $args[ $key ] !== $row[ $key ] ) {
				return false;
			}
		}
		if ( isset( $args['category'] ) && ! in_array( $args['category'], $row['categories'], true ) ) {
			return false;
		}
		$query = $args['q'] ?? '';
		if ( '' === $query ) {
			return true;
		}
		$haystack = implode( ' ', array( $row['name'], $row['en'], $row['id'], $row['family'] ) );
		return str_contains( self::fold( $haystack ), self::fold( $query ) );
	}

	/**
	 * Read the last complete collection.
	 *
	 * @param string $kind Collection.
	 * @return array<string,mixed>
	 */
	public static function snapshot( string $kind ): array {
		$data = get_option( 'hs_cosmetics_' . $kind, array() );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Art of one bright skin of the class, the same for the same seed.
	 *
	 * @param string $image Picture from an earlier filter.
	 * @param string $hero  Class key.
	 * @param string $seed  Any stable text, for example a channel name.
	 */
	public static function class_art( string $image, string $hero, string $seed ): string {
		static $ids = null;
		if ( null === $ids ) {
			$ids = array();
			foreach ( self::snapshot( 'heroes' )['items'] ?? array() as $row ) {
				if ( in_array( $row['rarity'], array( 'mythic', 'full', 'legendary', 'diamond' ), true ) ) {
					$ids[ $row['class'] ][] = (string) $row['id'];
				}
			}
		}
		$pool = $ids[ $hero ] ?? array();
		return $pool ? 'https://art.hearthstonejson.com/v1/512x/' . rawurlencode( $pool[ crc32( $seed ) % count( $pool ) ] ) . '.webp' : $image;
	}

	/**
	 * Resolve an offline catalogue or detail page.
	 *
	 * @param string               $kind Collection.
	 * @param string               $id Detail key.
	 * @param array<string,string> $args Filters.
	 * @return array<string,mixed>
	 */
	public static function view( string $kind, string $id, array $args ): array {
		$path  = '/cosmetics/' . ( $kind ? $kind . '/' : '' );
		$title = self::KINDS[ $kind ] ?? 'Косметика Hearthstone';
		$kind  = $kind ? $kind : 'heroes';
		if ( 'heroes' !== $kind ) {
			unset( $args['class'], $args['category'], $args['rarity'] );
		}
		$data           = self::snapshot( $kind );
		$rows           = $data['items'] ?? array();
		$names          = (array) get_option( 'hs_cosmetics_names', array() );
		$localize_names = in_array( $kind, array( 'heroes', 'pets' ), true );
		foreach ( $rows as $key => $row ) {
			$local                = $localize_names && isset( $names[ $key ] ) && is_string( $names[ $key ] ) ? $names[ $key ] : '';
			$rows[ $key ]['name'] = '' !== $row['name'] ? $row['name'] : ( '' !== $local ? $local : $row['en'] );
		}
		$view = compact( 'kind', 'title', 'path', 'args', 'id' ) + array(
			'fetched'   => $data['fetched'] ?? 0,
			'relations' => $data['relations'] ?? array(),
			'items'     => array(),
			'status'    => 200,
		);
		if ( '' !== $id ) {
			return self::detail( $view, $rows, $id, $names );
		}
		$filtered = array_filter( $rows, static fn( $row ) => self::matches( $row, $args ) );
		$size     = 'heroes' === $kind ? 50 : 100;
		// A month can continue on the next page, so its heading counts the whole selection.
		$view['months'] = array_count_values( array_map( static fn( $row ) => substr( $row['date'], 0, 7 ), $filtered ) );
		$view['total']  = count( $filtered );
		$view['pages']  = max( 1, (int) ceil( count( $filtered ) / $size ) );
		$view['page']   = min( $view['pages'], max( 1, (int) ( $args['page'] ?? 1 ) ) );
		$view['items']  = array_slice( $filtered, ( $view['page'] - 1 ) * $size, $size, true );
		return $view;
	}

	/**
	 * Resolve a detail from its batch only.
	 *
	 * @param array<string,mixed>    $view Base view.
	 * @param array<array-key,mixed> $rows Listing.
	 * @param string                 $id Provider identifier.
	 * @param array<array-key,mixed> $names Localized card fields.
	 * @return array<string,mixed>
	 */
	private static function detail( array $view, array $rows, string $id, array $names ): array {
		$view['path'] .= $id . '/';
		if ( ! isset( $rows[ $id ] ) ) {
			$view['status'] = $rows ? 404 : 503;
			return $view;
		}
		$item  = $rows[ $id ];
		$chunk = get_option( $item['chunk'], array() );
		if ( empty( $chunk[ $id ] ) ) {
			$view['status'] = 503;
			return $view;
		}
		$detail = $chunk[ $id ];
		if ( 'coins' === $view['kind'] && ! empty( $names[ 'flavor:' . $id ] ) && is_string( $names[ 'flavor:' . $id ] ) ) {
			$detail['flavor'] = $names[ 'flavor:' . $id ];
		}
		$view['title']  = $item['name'];
		$view['detail'] = $detail;
		$view['item']   = $item;
		$view['items']  = array_filter( $rows, static fn( $other ) => $item['pet'] && $other['pet'] === $item['pet'] && $other['id'] !== $id );
		return $view;
	}
}
