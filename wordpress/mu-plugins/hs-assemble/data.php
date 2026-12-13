<?php
/**
 * Project one bounded Koloda Assemble response into display data.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** No remote URLs or HTML are carried over from the provider. */
final class HS_Assemble_Data {

	/**
	 * Russian class names keyed by the provider enum.
	 *
	 * @var array<string, string>
	 */
	public const CLASSES = array(
		'DEATHKNIGHT' => 'Рыцарь смерти',
		'DEMONHUNTER' => 'Охотник на демонов',
		'DRUID'       => 'Друид',
		'HUNTER'      => 'Охотник',
		'MAGE'        => 'Маг',
		'PALADIN'     => 'Паладин',
		'PRIEST'      => 'Жрец',
		'ROGUE'       => 'Разбойник',
		'SHAMAN'      => 'Шаман',
		'WARLOCK'     => 'Чернокнижник',
		'WARRIOR'     => 'Воин',
		'NEUTRAL'     => 'Нейтральная',
	);

	/**
	 * Keep only the plain text used by the interface.
	 *
	 * @param mixed $value Untrusted name or half.
	 */
	private static function plain( $value ): string {
		return is_string( $value ) && strlen( $value ) <= 2000 ? trim( wp_strip_all_tags( $value, true ) ) : '';
	}

	/**
	 * Accept percentages as numbers in the range from zero to one hundred.
	 *
	 * @param mixed $value Percentage, including zero.
	 */
	private static function rate( $value ): ?float {
		return ( is_int( $value ) || is_float( $value ) ) && $value >= 0 && $value <= 100 ? (float) $value : null;
	}

	/**
	 * Null means no observations. Reject a bad percentage instead of erasing a valid one.
	 *
	 * @param mixed $row Provider statistics.
	 */
	private static function valid_rates( $row ): bool {
		foreach ( array( 'win_rate', 'offer_rate', 'pick_rate' ) as $key ) {
			if ( isset( $row[ $key ] ) && null === self::rate( $row[ $key ] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Validate a public Hearthstone reference.
	 *
	 * @param mixed $raw Provider card.
	 * @return array<string, mixed>|null
	 */
	private static function card( $raw ): ?array {
		$id    = $raw['card_id'] ?? null;
		$dbf   = $raw['dbf_id'] ?? null;
		$class = $raw['card_class'] ?? null;
		$name  = self::plain( $raw['name_ru'] ?? $raw['name'] ?? null );
		if ( ! is_string( $id ) || is_numeric( $id ) || ! preg_match( '/^[A-Za-z0-9_]{2,40}$/D', $id ) || ! is_int( $dbf ) || $dbf < 1 || $dbf > 999999999999 ) {
			return null;
		}
		if ( '' === $name || ! is_string( $class ) || ! isset( self::CLASSES[ $class ] ) ) {
			return null;
		}
		$cost = $raw['cost'] ?? null;
		return array(
			'id'    => $id,
			'dbf'   => $dbf,
			'name'  => $name,
			'class' => $class,
			'cost'  => is_int( $cost ) && $cost >= 0 && $cost <= 100 ? $cost : null,
		);
	}

	/**
	 * Validate the full list and reject duplicate ids.
	 *
	 * @param mixed  $packet Complete collection response.
	 * @param string $format Selected game format.
	 * @return array<string, array<string, mixed>>
	 */
	public static function catalog( $packet, string $format ): array {
		$rows = $packet['data'] ?? null;
		if ( ! is_array( $rows ) || count( $rows ) > 40 || ( $packet['meta']['count'] ?? null ) !== count( $rows ) ) {
			return array();
		}
		$list = array();
		foreach ( $rows as $item ) {
			$card    = self::card( $item['card'] ?? null );
			$formats = $item['formats'] ?? null;
			if ( 'ok' !== ( $item['state'] ?? null ) || ! is_int( $item['bases_total'] ?? null ) || null === $card || isset( $list[ $card['id'] ] ) || ! is_array( $formats ) || ! in_array( $format, $formats, true ) ) {
				return array();
			}
			$list[ $card['id'] ] = $card + array( 'count' => (int) ( $item['bases_total'] ?? 0 ) );
		}
		return $list;
	}

	/**
	 * Retain the complete assembled ability for one choice.
	 *
	 * @param mixed $item One half of a donor.
	 * @param bool  $observed Has underlying choice statistics.
	 * @return array<string, mixed>|null
	 */
	private static function option( $item, bool $observed ): ?array {
		$text    = $item['text']['ru'] ?? $item['text']['en'] ?? null;
		$trigger = self::plain( $text['trigger'] ?? null );
		$effect  = self::plain( $text['effect'] ?? null );
		$picks   = $observed ? ( $item['picks'] ?? null ) : 0;
		$win     = $observed ? self::rate( $item['win_rate'] ?? null ) : null;
		$pick    = $observed ? self::rate( $item['pick_rate'] ?? null ) : null;
		if ( ! self::valid_rates( $item ) || '' === $trigger || '' === $effect || ! is_int( $picks ) || $picks < 0 || ( $observed && null === $pick ) || ( $picks > 0 && null === $win ) ) {
			return null;
		}
		return array(
			'half'    => $item['half'],
			'trigger' => $trigger,
			'effect'  => $effect,
			'win'     => $picks ? $win : null,
			'pick'    => $pick,
			'picks'   => $picks,
			'low'     => $picks < 10 || ! empty( $item['low_sample'] ),
		);
	}

	/**
	 * Keep the two choices in play order and reject a partial pair.
	 *
	 * @param array<mixed> $options Candidate pair.
	 * @param bool         $observed With statistics.
	 * @return array<int, array<string, mixed>>
	 */
	private static function choices( array $options, bool $observed ): array {
		$choices = array();
		foreach ( array( 'effect', 'trigger' ) as $index => $half ) {
			if ( ( $options[ $index ]['half'] ?? null ) !== $half ) {
				return array();
			}
			$choice = self::option( $options[ $index ], $observed );
			if ( null === $choice ) {
				return array();
			}
			$choices[] = $choice;
		}
		return $choices;
	}

	/**
	 * Index both halves of every donor by its database id.
	 *
	 * @param mixed $rows Observed or possible donors.
	 * @param bool  $observed With statistics.
	 * @return array<int, array<string, mixed>>
	 */
	private static function donors( $rows, bool $observed ): array {
		if ( ! is_array( $rows ) || count( $rows ) > 300 ) {
			return array();
		}
		$result = array();
		foreach ( $rows as $row ) {
			$card    = self::card( $row['card'] ?? null );
			$options = $row['options'] ?? null;
			if ( null === $card || isset( $result[ $card['dbf'] ] ) || ! is_array( $options ) || count( $options ) !== 2 ) {
				return array();
			}
			$stats         = $observed ? $row : array();
			$card['offer'] = self::rate( $stats['offer_rate'] ?? null );
			$card['pick']  = self::rate( $stats['pick_rate'] ?? null );
			$card['win']   = self::rate( $stats['win_rate'] ?? null );
			if ( ! self::valid_rates( $stats ) ) {
				return array();
			}
			$card['options'] = self::choices( $options, $observed );
			if ( ! $card['options'] ) {
				return array();
			}
			if ( null === $card['win'] && array_sum( array_column( $card['options'], 'picks' ) ) > 0 ) {
				return array();
			}
			$result[ $card['dbf'] ] = $card;
		}
		return $result;
	}

	/**
	 * Require one matching, dated response with complete counts.
	 *
	 * @param mixed  $packet Detail response with only one expanded base.
	 * @param string $format Game format.
	 * @param string $id     Requested card.
	 * @param string $base   Top or a particular dbf id.
	 * @return array<string, mixed>|null
	 */
	public static function detail( $packet, string $format, string $id, string $base ): ?array {
		$data = $packet['data'] ?? null;
		$rows = $data['bases'] ?? null;
		if ( ( $data['format'] ?? null ) !== $format || ( $data['card']['card_id'] ?? null ) !== $id || ( $data['time_range'] ?? null ) !== 'LAST_7_DAYS' ) {
			return null;
		}
		if ( ! is_array( $rows ) || ! $rows || count( $rows ) > 300 || count( $rows ) !== ( $data['summary']['bases_total'] ?? null ) || count( $rows ) !== ( $packet['meta']['count'] ?? null ) ) {
			return null;
		}
		$time = self::snapshot_time( $packet );
		if ( ! $time || ! self::valid_rates( $data['summary'] ) ) {
			return null;
		}
		$tree = self::tree( $rows, $base, ( $data['donor_pool_status']['state'] ?? null ) === 'ok' );
		if ( null === $tree ) {
			return null;
		}
		return $tree + array(
			'id'         => $id,
			'sourceText' => self::plain( $data['card']['text_ru'] ?? null ),
			'format'     => $format,
			'time'       => $time,
			'stale'      => ! empty( $packet['meta']['stale'] ) || ! empty( $data['stats']['stale'] ),
			'win'        => self::rate( $data['summary']['win_rate'] ?? null ),
			'dependent'  => ! empty( $data['donor_pool_status']['class_dependent'] ),
		);
	}

	/**
	 * Reject undated and future results.
	 *
	 * @param array<string, mixed> $packet Provider response.
	 */
	private static function snapshot_time( array $packet ): int {
		$stats = $packet['data']['stats'] ?? null;
		$date  = $stats['as_of'] ?? $stats['checked_at'] ?? null;
		$time  = is_string( $date ) ? strtotime( $date ) : false;
		if ( ! $time || $time > time() + HOUR_IN_SECONDS || ( $stats['state'] ?? null ) !== 'ok' ) {
			return 0;
		}
		return $time;
	}

	/**
	 * Extract the requested branch and the list of all possible bases.
	 *
	 * @param array<int, mixed> $rows All bases in offer order.
	 * @param string            $base Requested selection.
	 * @param bool              $complete Full pool verified by the provider.
	 * @return array<string, mixed>|null
	 */
	private static function tree( array $rows, string $base, bool $complete ): ?array {
		$bases  = array();
		$target = 'top' === $base ? ( $rows[0]['card']['dbf_id'] ?? null ) : (int) $base;
		$chosen = null;
		foreach ( $rows as $row ) {
			$card = self::card( $row['card'] ?? null );
			if ( null === $card || isset( $bases[ $card['dbf'] ] ) || ! self::valid_rates( $row ) ) {
				return null;
			}
			$card['offer']         = self::rate( $row['offer_rate'] ?? null );
			$card['win']           = self::rate( $row['win_rate'] ?? null );
			$bases[ $card['dbf'] ] = $card;
			if ( $target === $card['dbf'] ) {
				$chosen = $row;
			}
		}
		$donors = self::donors( $chosen['donors'] ?? null, true );
		if ( ! $donors || count( $donors ) !== ( $chosen['donors_total'] ?? null ) ) {
			return null;
		}
		$pool = $complete ? self::donors( $chosen['donor_pool'] ?? null, false ) : array();
		if ( $complete && ! $pool ) {
			return null;
		}
		return array(
			'base'   => $target,
			'bases'  => array_values( $bases ),
			'donors' => array_values( $donors + $pool ),
		);
	}
}
