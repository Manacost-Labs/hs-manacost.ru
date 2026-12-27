<?php
/**
 * Card library: validation of provider rows.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure projections of provider rows into compact display rows. A row with anything essential missing
 * or malformed becomes null; a dataset that looks cut or mislabelled becomes null as a whole.
 */
final class HS_Card_Library_Parse {

	/** Card art hosts used directly by the browser (never through the site's image proxy). */
	private const IMAGE = '#^https://(?:api\.kolodahearthstone\.com/uploads/|art\.hearthstonejson\.com/v1/)[A-Za-z0-9_./%@-]+(?:\?v=[A-Za-z0-9%._-]{1,40})?$#D';

	/** Codes the provider sends instead of a mechanic name: code => wording of the cards' own texts. */
	private const MECHANIC_CODES = array(
		'ADAPT'                   => 'Адаптация',
		'BACON_ACTIVATE_TOOLTIP'  => 'Активация',
		'BACON_BLOOD_GEM_TOOLTIP' => 'Кровавый самоцвет',
		'BACON_MISSION'           => 'Цель',
		'BACON_PASS_TOOLTIP'      => 'Передача',
		'BACON_REFRESH_TOOLTIP'   => 'Обновление таверны',
		'CHARGE'                  => 'Рывок',
		'FRENZY'                  => 'Бешенство',
		'IMMUNE'                  => 'Неуязвимость',
		'KEYWORD_RESILIENT'       => 'Стойкость',
		'OVERKILL'                => 'Сверхурон',
		'SECRET'                  => 'Секрет',
	);

	/**
	 * Address slug of a card: the English name in Latin letters, then its dbf id. It always ends
	 * with digits, so it can never be one of the reserved segments of the library.
	 *
	 * @param string $english English name.
	 * @param int    $dbf     Card dbf id.
	 */
	public static function slug( string $english, int $dbf ): string {
		$ascii = function_exists( 'remove_accents' ) ? remove_accents( $english ) : $english;
		$base  = strtolower( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', $ascii ) );
		$base  = trim( substr( trim( $base, '-' ), 0, 60 ), '-' );
		return ( '' === $base ? 'card' : $base ) . '-' . $dbf;
	}

	/**
	 * Plain single-line text.
	 *
	 * @param mixed $value Untrusted text.
	 * @param int   $max   Longest accepted value in bytes.
	 */
	public static function plain( $value, int $max = 600 ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 4 * $max ) {
			return '';
		}
		$text = wp_strip_all_tags( str_replace( array( '[x]', '\\n' ), array( '', ' ' ), $value ) );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );
		return strlen( $text ) > $max ? '' : $text;
	}

	/**
	 * Card text keeping only bold and italic marks, the way the game prints keywords.
	 *
	 * @param mixed $value Untrusted provider HTML.
	 */
	public static function rich( $value ): string {
		if ( ! is_string( $value ) || strlen( $value ) > 3000 ) {
			return '';
		}
		$value = str_replace( array( '[x]', "\n", '\\n' ), array( '', ' ', ' ' ), $value );
		$value = (string) preg_replace( '#<(/?)(b|i|strong|em)\b[^>]*>#i', "\x01$1$2\x02", $value );
		$value = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $value ) ) );
		$value = htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', false );
		$value = (string) preg_replace_callback(
			"#\x01(/?)(b|i|strong|em)\x02#i",
			static function ( array $tag ): string {
				$name = in_array( strtolower( $tag[2] ), array( 'b', 'strong' ), true ) ? 'b' : 'i';
				return '<' . $tag[1] . $name . '>';
			},
			$value
		);
		return function_exists( 'force_balance_tags' ) ? force_balance_tags( $value ) : $value;
	}

	/**
	 * Image URL on an allowed art host, or ''.
	 *
	 * @param mixed $url Untrusted URL.
	 */
	public static function image( $url ): string {
		return is_string( $url ) && strlen( $url ) <= 300 && 1 === preg_match( self::IMAGE, $url ) ? $url : '';
	}

	/**
	 * Card art: the provider render with a version that follows what the card shows (the address
	 * changes when a patch changes the card and stays cacheable between patches, unlike the
	 * provider's render time), or the public 256 px render when the provider has none.
	 *
	 * @param string               $image  Validated provider art URL or ''.
	 * @param string               $id     Card id.
	 * @param array<int, string>   $fields Name, text and set.
	 * @param array<string, mixed> $row    Provider row (cost, attack and health).
	 */
	private static function art( string $image, string $id, array $fields, array $row ): string {
		if ( '' === $image ) {
			return 'https://art.hearthstonejson.com/v1/render/latest/ruRU/256x/' . $id . '.png';
		}
		foreach ( array( 'mana_cost', 'attack', 'health' ) as $key ) {
			$fields[] = is_scalar( $row[ $key ] ?? null ) ? (string) $row[ $key ] : '';
		}
		return strtok( $image, '?' ) . '?v=' . substr( md5( implode( '|', $fields ) ), 0, 10 );
	}

	/**
	 * Bounded integer.
	 *
	 * @param mixed $value Untrusted number.
	 * @param int   $min   Minimum.
	 * @param int   $max   Maximum.
	 */
	public static function int( $value, int $min = 0, int $max = 100 ): ?int {
		return is_int( $value ) && $value >= $min && $value <= $max ? $value : null;
	}

	/**
	 * Percentage given as a number or a string such as «52.26%».
	 *
	 * @param mixed $value Untrusted rate.
	 */
	public static function rate( $value ): ?float {
		if ( is_string( $value ) ) {
			$value = trim( str_replace( array( '%', ',' ), array( '', '.' ), $value ) );
			$value = is_numeric( $value ) ? (float) $value : null;
		}
		return ( is_int( $value ) || is_float( $value ) ) && $value >= 0 && $value <= 100 ? round( (float) $value, 2 ) : null;
	}

	/**
	 * Non-negative decimal (average copies, turns, places).
	 *
	 * @param mixed $value Untrusted number.
	 * @param float $max   Maximum.
	 */
	public static function decimal( $value, float $max ): ?float {
		if ( is_string( $value ) && is_numeric( $value ) ) {
			$value = (float) $value;
		}
		return ( is_int( $value ) || is_float( $value ) ) && $value >= 0 && $value <= $max ? round( (float) $value, 2 ) : null;
	}

	/**
	 * Card id and dbf of a provider row, or null when either is malformed.
	 *
	 * @param array<string, mixed> $row Provider row.
	 * @return array{0: string, 1: int}|null
	 */
	public static function identity( array $row ): ?array {
		$id  = $row['card_id'] ?? null;
		$dbf = $row['dbf'] ?? null;
		if ( ! is_string( $id ) || 1 !== preg_match( HS_Card_Library_Data::CARD_ID, $id ) || ! is_int( $dbf ) || $dbf < 1 || $dbf > 10000000 ) {
			return null;
		}
		return array( $id, $dbf );
	}

	/**
	 * Upper-case value when it is one of the allowed ones, otherwise ''.
	 *
	 * @param mixed    $value   Untrusted value.
	 * @param string[] $allowed Allowed values.
	 */
	public static function known( $value, array $allowed ): string {
		$value = strtoupper( is_string( $value ) ? $value : '' );
		return in_array( $value, $allowed, true ) ? $value : '';
	}

	/**
	 * Public formats of a constructed row.
	 *
	 * @param array<string, mixed> $row Provider row.
	 * @return string[]
	 */
	private static function formats( array $row ): array {
		$formats = array();
		foreach ( (array) ( $row['formats'] ?? array() ) as $format ) {
			if ( is_array( $format ) && isset( HS_Card_Library_Data::FORMATS[ $format['slug'] ?? '' ] ) ) {
				$formats[] = $format['slug'];
			}
		}
		return $formats;
	}

	/**
	 * Main class and every class of a constructed row; cards without a class take their first
	 * multi-class entry, then NEUTRAL.
	 *
	 * @param array<string, mixed> $row Provider row.
	 * @return array{0: string, 1: list<string>}
	 */
	private static function card_classes( array $row ): array {
		$known   = array_column( HS_Card_Library_Data::CLASSES, 0 );
		$classes = array();
		foreach ( (array) ( $row['multi_class'] ?? array() ) as $multi ) {
			$multi = self::known( $multi, $known );
			if ( '' !== $multi ) {
				$classes[] = $multi;
			}
		}
		$classes = array_values( array_unique( $classes ) );
		$main    = self::known( $row['class'] ?? null, $known );
		if ( '' === $main ) {
			$main = array() === $classes ? 'NEUTRAL' : $classes[0];
		}
		return array( $main, $classes );
	}

	/**
	 * Optional fields of a constructed card: unknown values become '' or null.
	 *
	 * @param array<string, mixed> $row Provider row.
	 * @return array<string, mixed>
	 */
	private static function card_details( array $row ): array {
		return array(
			'rarity' => self::known( $row['rarity'] ?? null, array_column( HS_Card_Library_Data::RARITIES, 0 ) ),
			'race'   => self::known( $row['minion_type'] ?? null, array_keys( HS_Card_Library_Data::RACES ) ),
			'school' => self::known( $row['spell_school'] ?? null, array_keys( HS_Card_Library_Data::SCHOOLS ) ),
			// The Ceaseless Expanse costs 100: a two-digit cap would print it without a cost.
			'cost'   => self::int( $row['mana_cost'] ?? null, 0, 999 ),
			'atk'    => self::int( $row['attack'] ?? null, 0, 99 ),
			'hp'     => self::int( $row['health'] ?? null, 0, 999 ) ?? self::int( $row['durability'] ?? null, 0, 99 ),
			'armor'  => self::int( $row['armor'] ?? null, 0, 99 ),
		);
	}

	/**
	 * Bounded, plain Russian token details for the card being viewed.
	 *
	 * @param array<string, mixed> $row Provider detail.
	 * @return array<string, array<string, string>>
	 */
	public static function tokens( array $row ): array {
		$result = array();
		foreach ( (array) ( $row['related_cards_localized'] ?? array() ) as $group ) {
			foreach ( (array) ( $group['cards'] ?? array() ) as $token ) {
				$id   = $token['card_id'] ?? '';
				$name = self::plain( $token['name']['ru'] ?? null, 150 );
				if ( ! is_string( $id ) || ! preg_match( '/^[A-Za-z0-9_]{2,40}$/D', $id ) || '' === $name ) {
					continue;
				}
				$result[ $id ] = array(
					'name' => $name,
					'text' => self::plain( $token['text']['ru'] ?? null, 600 ),
					'img'  => self::image( $token['images']['card'] ?? null ),
					'art'  => self::image( $token['images']['art'] ?? null ),
				);
				if ( count( $result ) >= 40 ) {
					break 2;
				}
			}
		}
		return $result;
	}

	/**
	 * Keep compact detail fields only. Raw wiki documents can be larger than the entire card index.
	 *
	 * @param array<string, mixed> $row Provider record.
	 * @param string               $id Current card.
	 */
	public static function media( array $row, string $id ): string {
		$wiki = is_array( $row['wiki'] ?? null ) ? $row['wiki'] : array();
		$data = array();
		foreach ( array( 'art', 'golden', 'signature', 'diamond' ) as $key ) {
			$url = self::image( $row['images'][ $key ] ?? null );
			if ( '' !== $url ) {
				$data[ $key ] = $url;
			}
		}
		$data['related']   = self::media_ids( $wiki['related_card_ids'] ?? array(), array( $id ) );
		$data['generated'] = self::media_ids( $wiki['generated_card_ids'] ?? array(), array_merge( array( $id ), $data['related'] ) );
		$data['patches']   = self::patches( $wiki['patch_changes'] ?? $wiki['card_changes'] ?? array() );
		$data['artist']    = self::plain( $wiki['artist'] ?? $row['artist'] ?? null, 80 );
		$data             += self::premium( $row ) + self::extras( $wiki );
		$data['terms']     = self::terms( $row, $wiki );
		return (string) wp_json_encode( array_filter( $data ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Only compact filenames from the fixed media directory. Never proxy external files.
	 *
	 * @param array<string, mixed> $wiki Provider metadata.
	 * @return array<string, mixed>
	 */
	private static function extras( array $wiki ): array {
		$data = array();
		foreach ( (array) ( $wiki['gallery'] ?? array() ) as $entry ) {
			$url = $entry['file_url'] ?? '';
			if ( 'Signature art' === ( $entry['caption'] ?? '' ) && is_string( $url ) && preg_match( '#^https://hearthstone\.wiki\.gg/images/([A-Za-z0-9_%.-]{1,160}\.(?:jpg|png|webp)(?:\?[a-f0-9]{1,12})?)$#D', $url, $match ) ) {
				$data['special'] = $match[1];
			}
		}
		$clips = array();
		foreach ( (array) ( $wiki['sounds'] ?? array() ) as $group ) {
			foreach ( (array) ( $group['clips'] ?? array() ) as $clip ) {
				$url = $clip['file_url'] ?? '';
				if ( is_string( $url ) && preg_match( '#^https://hearthstone\.wiki\.gg/images/([A-Za-z0-9_.-]{1,110}\.(?:wav|ogg|mp3)(?:\?[a-f0-9]{1,12})?)$#D', $url, $match ) ) {
					$clips[ $match[1] ] = self::plain( $clip['group'] ?? null, 24 );
				}
				if ( count( $clips ) >= 12 ) {
					break 2;
				}
			}
		}
		$data['clips'] = $clips;
		return $data;
	}

	/**
	 * Localized mechanics without duplicate labels.
	 *
	 * @param array<string, mixed> $row  Provider row.
	 * @param array<string, mixed> $wiki Extra mechanics.
	 */
	private static function terms( array $row, array $wiki ): string {
		$terms = array();
		foreach ( (array) ( $row['mechanics'] ?? array() ) as $mechanic ) {
			$terms[] = self::plain( $mechanic['name_ru'] ?? null, 50 );
		}
		foreach ( array( 'wiki_mechanics_localized', 'wiki_tags_localized' ) as $key ) {
			foreach ( (array) ( $wiki[ $key ] ?? array() ) as $term ) {
				$terms[] = self::plain( $term['name_ru'] ?? null, 50 );
			}
		}
		return self::plain( self::mechanics( implode( ', ', array_filter( $terms ) ) ), 250 );
	}

	/**
	 * Mechanic names for the player: a provider code gets its Russian name, an unknown code is left out.
	 * Detail pages call this too, because snapshots keep the codes of earlier imports.
	 *
	 * @param string $terms Names and codes joined by commas.
	 */
	public static function mechanics( string $terms ): string {
		$names = array();
		foreach ( explode( ', ', $terms ) as $term ) {
			$names[] = self::MECHANIC_CODES[ $term ] ?? ( 1 === preg_match( '/\p{Cyrillic}/u', $term ) ? $term : '' );
		}
		return implode( ', ', array_unique( array_filter( $names ) ) );
	}

	/**
	 * Golden Battlegrounds minion stats and localized ability.
	 *
	 * @param array<string, mixed> $row Provider record.
	 * @return array<string, string>
	 */
	private static function premium( array $row ): array {
		$data = array();
		if ( isset( $row['variant'] ) || isset( $row['golden_variant'] ) ) {
			$data['en'] = self::plain( $row['name']['en'] ?? null, 150 );
		}
		$gold = $row['golden_variant'] ?? null;
		if ( is_array( $gold ) ) {
			$data['ability'] = HS_Card_Library_Parse_Bg::bg_text( $gold['text_ru'] ?? null );
			$atk             = self::int( $gold['attack'] ?? null, 0, 999 );
			$hp              = self::int( $gold['health'] ?? null, 0, 999 );
			if ( null !== $atk && null !== $hp ) {
				$data['premium'] = $atk . ' / ' . $hp;
			}
		}
		return $data;
	}

	/**
	 * Keep distinct renderable card IDs.
	 *
	 * @param mixed              $rows Card ids.
	 * @param array<int, string> $exclude Already shown.
	 * @return list<string>
	 */
	private static function media_ids( $rows, array $exclude ): array {
		$ids = array();
		foreach ( (array) $rows as $id ) {
			if ( is_string( $id ) && preg_match( '/^[A-Za-z0-9_]{2,40}$/D', $id ) && ! in_array( $id, $exclude, true ) ) {
				$ids[] = $id;
			}
		}
		return array_slice( array_unique( $ids ), 0, 40 );
	}

	/**
	 * Keep dated patch numbers without raw third-party HTML.
	 *
	 * @param mixed $groups Patch groups.
	 * @return array<string, string>
	 */
	private static function patches( $groups ): array {
		$patches = array();
		foreach ( (array) $groups as $group ) {
			foreach ( (array) ( $group['entries'] ?? array() ) as $entry ) {
				$date  = self::plain( $entry['date'] ?? null, 10 );
				$patch = self::plain( $entry['patch'] ?? null, 40 );
				if ( preg_match( '/^Patch ([0-9]+(?:[.][0-9]+){1,4})$/D', $patch, $version ) && preg_match( '/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $date, $parts ) && checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
					$patches[ $version[1] ] = $parts[3] . '.' . $parts[2] . '.' . $parts[1];
				}
			}
		}
		return array_slice( $patches, 0, 16, true );
	}

	/**
	 * Use the verified Manacost wording only for the exact unresolved Koloda text.
	 * Some templates have lost the number itself, so inferring the form is unsafe.
	 *
	 * @param string $id Game ID.
	 * @param int    $dbf Card number.
	 * @param mixed  $value Provider text.
	 */
	private static function constructed_text( string $id, int $dbf, $value ): string {
		$text = self::rich( $value );
		if ( substr_count( $text, ',' ) < 2 ) {
			return $text;
		}
		static $forms = null;
		if ( null === $forms ) {
			$file = __DIR__ . '/plural-forms.json';
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bundled local JSON only.
			$forms = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array();
		}
		$row = $forms[ $id ] ?? null;
		if ( ( $row[0] ?? null ) !== $dbf || self::rich( $row[1] ?? null ) !== $text ) {
			return $text;
		}
		$replacement = self::rich( $row[2] ?? null );
		return '' === $replacement ? $text : $replacement;
	}

	/**
	 * One collectible constructed card, or null when anything essential is missing or malformed.
	 *
	 * @param mixed $row Provider row of /api/v1/constructed-cards.
	 * @return array{card: array<string, mixed>, texts: array<string, string>}|null
	 */
	public static function constructed( $row ): ?array {
		if ( ! is_array( $row ) || true !== ( $row['collectible'] ?? null ) ) {
			return null;
		}
		$identity = self::identity( $row );
		$name     = self::plain( $row['name']['ru'] ?? null, 120 );
		$type     = self::known( $row['card_type']['slug'] ?? null, array_column( HS_Card_Library_Data::TYPES, 0 ) );
		$formats  = self::formats( $row );
		if ( null === $identity || '' === $name || '' === $type || ! in_array( 'wild', $formats, true ) ) {
			return null;
		}
		list( $id, $dbf )       = $identity;
		list( $main, $classes ) = self::card_classes( $row );
		$set                    = strtoupper( (string) ( $row['card_set'] ?? '' ) );
		$image                  = self::image( $row['images']['card'] ?? null );
		$en                     = self::plain( $row['name']['en'] ?? null, 120 );
		$text                   = self::constructed_text( $id, $dbf, $row['text']['ru'] ?? null );
		return array(
			'card'  => array(
				'id'      => $id,
				'dbf'     => $dbf,
				'slug'    => self::slug( $en, $dbf ),
				'name'    => $name,
				'en'      => $en,
				'set'     => 1 === preg_match( '/^[A-Z0-9_]{1,40}$/D', $set ) ? $set : '',
				'type'    => $type,
				'class'   => $main,
				'classes' => $classes,
				'std'     => in_array( 'standard', $formats, true ),
				'txt'     => '' !== $text,
				'img'     => self::art( $image, $id, array( $name, $text, $set ), $row ),
			) + self::card_details( $row ),
			'texts' => array(
				'text'   => $text,
				'flavor' => self::plain( $row['flavor']['ru'] ?? null, 600 ),
				'artist' => self::plain( $row['artist'] ?? null, 80 ),
				'media'  => self::media( $row, $id ),
			),
		);
	}

	/**
	 * Deck statistics of one dataset keyed by dbf; null when the dataset is not a full card list of
	 * the expected format and rank.
	 *
	 * @param mixed  $payload Dataset document.
	 * @param string $format  Public format.
	 * @param string $rank    Public rank.
	 * @param string $period Public period.
	 * @return array{fetched: int, rows: array<int, array<string, mixed>>}|null
	 */
	public static function deck_stats( $payload, string $format, string $rank, string $period = '7' ): ?array {
		$structured = is_array( $payload ) ? ( $payload['data']['structured'] ?? null ) : null;
		if ( ! is_array( $structured ) || 'card_stats' !== ( $structured['type'] ?? null ) || ! is_array( $structured['cards'] ?? null ) ) {
			return null;
		}
		$expected = array(
			'time_range' => HS_Card_Library_Snapshot::WINDOWS[ $period ] ?? null,
			'game_type'  => HS_Card_Library_Data::FORMATS[ $format ][1],
			'rank_range' => HS_Card_Library_Data::RANKS[ $rank ][2],
		);
		foreach ( $expected as $field => $value ) {
			if ( null === $value || ( $structured[ $field ] ?? '' ) !== $value ) {
				return null;
			}
		}
		$fetched = strtotime( (string) ( $payload['fetched_at'] ?? '' ) );
		$rows    = array();
		$extreme = 0;
		foreach ( $structured['cards'] as $row ) {
			$parsed = self::deck_row( $row );
			if ( null === $parsed ) {
				continue;
			}
			$extreme           += $parsed[1]['pop'] >= 80 ? 1 : 0;
			$rows[ $parsed[0] ] = $parsed[1];
		}
		// A wrong column or a cut list would publish nonsense: keep the previous snapshot instead.
		if ( count( $rows ) < 100 || $extreme >= 10 || false === $fetched ) {
			return null;
		}
		return array(
			'fetched' => (int) $fetched,
			'rows'    => $rows,
		);
	}

	/**
	 * One statistics row: dbf and values; rates only from MIN_GAMES plays.
	 *
	 * @param mixed $row Dataset row.
	 * @return array{0: int, 1: array<string, mixed>}|null
	 */
	private static function deck_row( $row ): ?array {
		$dbf     = is_array( $row ) ? ( $row['dbfId'] ?? null ) : null;
		$played  = is_array( $row ) ? self::int( $row['times_played'] ?? null, 0, 1000000000 ) : null;
		$popular = is_array( $row ) ? self::rate( $row['deck_popularity'] ?? null ) : null;
		if ( ! is_int( $dbf ) || $dbf < 1 || null === $popular || null === $played ) {
			return null;
		}
		$rates = array(
			'deck'  => 'deck_winrate',
			'play'  => 'winrate_when_played',
			'drawn' => 'winrate_when_drawn',
			'keep'  => 'keep_percentage',
			'hand'  => 'opening_hand_winrate',
		);
		$out   = array(
			'pop'    => $popular,
			'copies' => self::decimal( $row['avg_copies'] ?? null, 2 ),
			'played' => $played,
		);
		foreach ( $rates as $key => $field ) {
			$out[ $key ] = $played >= HS_Card_Library_Data::MIN_GAMES ? self::rate( $row[ $field ] ?? null ) : null;
		}
		$out['turn'] = $played >= HS_Card_Library_Data::MIN_GAMES ? self::decimal( $row['avg_turn_played_on'] ?? null, 40 ) : null;
		return array( $dbf, $out );
	}
}
