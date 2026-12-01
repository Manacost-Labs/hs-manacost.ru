<?php
/**
 * Text rules shared by indexing and querying: normalisation, Russian stemming, keyboard layout swap.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stateless helpers. The stemmer follows the Snowball Russian algorithm; Latin words are only lowercased.
 */
final class HS_Search_Text {

	private const VOWELS = 'аеиоуыэюя';
	private const STOP   = array( 'и', 'в', 'во', 'не', 'на', 'с', 'со', 'по', 'к', 'ко', 'а', 'о', 'у', 'за', 'из', 'от', 'до', 'для', 'это', 'как', 'что', 'the', 'of', 'a' );

	private const GERUND_1     = array( 'вшись', 'вши', 'в' );
	private const GERUND_2     = array( 'ившись', 'ывшись', 'ивши', 'ывши', 'ив', 'ыв' );
	private const ADJECTIVE    = array( 'ими', 'ыми', 'его', 'ого', 'ему', 'ому', 'ее', 'ие', 'ые', 'ое', 'ей', 'ий', 'ый', 'ой', 'ем', 'им', 'ым', 'ом', 'их', 'ых', 'ую', 'юю', 'ая', 'яя', 'ою', 'ею' );
	private const PARTICIPLE_1 = array( 'ем', 'нн', 'вш', 'ющ', 'щ' );
	private const PARTICIPLE_2 = array( 'ивш', 'ывш', 'ующ' );
	private const REFLEXIVE    = array( 'ся', 'сь' );
	private const VERB_1       = array( 'ете', 'йте', 'ешь', 'нно', 'ла', 'на', 'ли', 'ем', 'ло', 'но', 'ет', 'ют', 'ны', 'ть', 'й', 'л', 'н' );
	private const VERB_2       = array( 'ейте', 'уйте', 'ила', 'ыла', 'ена', 'ите', 'или', 'ыли', 'ило', 'ыло', 'ено', 'ует', 'уют', 'ены', 'ить', 'ыть', 'ишь', 'ей', 'уй', 'ил', 'ыл', 'им', 'ым', 'ен', 'ят', 'ит', 'ыт', 'ую', 'ю' );
	private const NOUN         = array( 'иями', 'ями', 'ами', 'ией', 'иям', 'ием', 'иях', 'ев', 'ов', 'ие', 'ье', 'еи', 'ии', 'ей', 'ой', 'ий', 'ям', 'ем', 'ам', 'ом', 'ах', 'ях', 'ию', 'ью', 'ия', 'ья', 'а', 'е', 'и', 'й', 'о', 'у', 'ы', 'ь', 'ю', 'я' );
	private const DERIVATIONAL = array( 'ость', 'ост' );

	private const LATIN    = 'qwertyuiop[]asdfghjkl;\'zxcvbnm,.`';
	private const CYRILLIC = 'йцукенгшщзхъфывапролджэячсмитьбюё';

	/**
	 * Lowercase, ё→е, everything except letters and digits becomes one space.
	 *
	 * @param string $text Any text.
	 */
	public static function normalize( string $text ): string {
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( 'ё', 'е', mb_strtolower( $text, 'UTF-8' ) );
		$text = (string) preg_replace( '/[^\p{L}\p{N}]+/u', ' ', $text );
		return trim( $text );
	}

	/**
	 * Normalised words without stop words, in order.
	 *
	 * @param string $text Any text.
	 * @return array<int, string>
	 */
	public static function words( string $text ): array {
		$words = array();
		foreach ( explode( ' ', self::normalize( $text ) ) as $word ) {
			if ( '' !== $word && ! in_array( $word, self::STOP, true ) ) {
				$words[] = $word;
			}
		}
		return $words;
	}

	/**
	 * Unique stems of a text.
	 *
	 * @param string $text Any text.
	 * @return array<int, string>
	 */
	public static function stems( string $text ): array {
		return array_values( array_unique( array_map( array( self::class, 'stem' ), self::words( $text ) ) ) );
	}

	/**
	 * Space-padded stem string as stored in the index, so `LIKE '% stem%'` means "a word starting with stem".
	 *
	 * @param string $text Any text.
	 */
	public static function stem_field( string $text ): string {
		$stems = self::stems( $text );
		return array() === $stems ? '' : ' ' . implode( ' ', $stems ) . ' ';
	}

	/**
	 * Stem of one normalised word.
	 *
	 * @param string $word Lowercase word.
	 */
	public static function stem( string $word ): string {
		if ( 1 !== preg_match( '/[а-я]/u', $word ) ) {
			return strlen( $word ) > 4 && str_ends_with( $word, 's' ) && ! str_ends_with( $word, 'ss' ) ? substr( $word, 0, -1 ) : $word;
		}
		if ( mb_strlen( $word ) < 3 ) {
			return $word;
		}
		$rv_start = self::rv_start( $word );
		if ( null === $rv_start ) {
			return $word;
		}
		$head = mb_substr( $word, 0, $rv_start );
		$rv   = mb_substr( $word, $rv_start );
		$rv   = self::step_one( $rv );
		$rv   = self::strip_any( $rv, array( 'и' ) );
		$r2   = self::r2_start( $head . $rv );
		if ( null !== $r2 && $r2 >= $rv_start ) {
			$rv = self::strip_any( $rv, self::DERIVATIONAL, $r2 - $rv_start );
		}
		return $head . self::step_four( $rv );
	}

	/**
	 * Same text typed with the other keyboard layout (ЙЦУКЕН ↔ QWERTY), or '' when nothing maps.
	 *
	 * @param string $text Lowercase text.
	 */
	public static function swap_layout( string $text ): string {
		$latin    = preg_split( '//u', self::LATIN, -1, PREG_SPLIT_NO_EMPTY );
		$cyrillic = preg_split( '//u', self::CYRILLIC, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $latin ) || ! is_array( $cyrillic ) ) {
			return '';
		}
		$map = 1 === preg_match( '/[a-z]/', $text ) ? array_combine( $latin, $cyrillic ) : array_combine( $cyrillic, $latin );
		$out = strtr( mb_strtolower( $text, 'UTF-8' ), $map );
		return $out === $text ? '' : $out;
	}

	/**
	 * Character offset where RV begins (after the first vowel), null if there is no vowel.
	 *
	 * @param string $word Word.
	 */
	private static function rv_start( string $word ): ?int {
		$length = mb_strlen( $word );
		for ( $i = 0; $i < $length; $i++ ) {
			if ( false !== mb_strpos( self::VOWELS, mb_substr( $word, $i, 1 ) ) ) {
				return $i + 1;
			}
		}
		return null;
	}

	/**
	 * Character offset of R2, null if empty.
	 *
	 * @param string $word Word.
	 */
	private static function r2_start( string $word ): ?int {
		$r1 = self::region_after_consonant( $word, 0 );
		return null === $r1 ? null : self::region_after_consonant( $word, $r1 );
	}

	/**
	 * Region start after the first non-vowel that follows a vowel, searching from $from.
	 *
	 * @param string $word Word.
	 * @param int    $from Start offset.
	 */
	private static function region_after_consonant( string $word, int $from ): ?int {
		$length = mb_strlen( $word );
		for ( $i = $from + 1; $i < $length; $i++ ) {
			$prev_vowel = false !== mb_strpos( self::VOWELS, mb_substr( $word, $i - 1, 1 ) );
			$vowel      = false !== mb_strpos( self::VOWELS, mb_substr( $word, $i, 1 ) );
			if ( $prev_vowel && ! $vowel ) {
				return $i + 1;
			}
		}
		return null;
	}

	/**
	 * Step 1: perfective gerund, or reflexive + adjectival / verb / noun.
	 *
	 * @param string $rv RV region.
	 */
	private static function step_one( string $rv ): string {
		$stripped = self::strip_after_a( $rv, self::GERUND_1, self::GERUND_2 );
		if ( null !== $stripped ) {
			return $stripped;
		}
		$rv        = self::strip_any( $rv, self::REFLEXIVE );
		$adjective = self::strip_suffix( $rv, self::ADJECTIVE );
		if ( null !== $adjective ) {
			return self::strip_after_a( $adjective, self::PARTICIPLE_1, self::PARTICIPLE_2 ) ?? $adjective;
		}
		return self::strip_after_a( $rv, self::VERB_1, self::VERB_2 ) ?? self::strip_any( $rv, self::NOUN );
	}

	/**
	 * Step 4: undouble н, superlative, soft sign.
	 *
	 * @param string $rv RV region.
	 */
	private static function step_four( string $rv ): string {
		if ( str_ends_with( $rv, 'нн' ) ) {
			return mb_substr( $rv, 0, -1 );
		}
		$superlative = self::strip_suffix( $rv, array( 'ейше', 'ейш' ) );
		if ( null !== $superlative ) {
			return str_ends_with( $superlative, 'нн' ) ? mb_substr( $superlative, 0, -1 ) : $superlative;
		}
		return str_ends_with( $rv, 'ь' ) ? mb_substr( $rv, 0, -1 ) : $rv;
	}

	/**
	 * Removes a group-1 ending that follows а/я, else a group-2 ending; null when none matches.
	 *
	 * @param string             $rv      Region.
	 * @param array<int, string> $group_1 Endings that must follow а or я.
	 * @param array<int, string> $group_2 Free endings.
	 */
	private static function strip_after_a( string $rv, array $group_1, array $group_2 ): ?string {
		$best = '';
		foreach ( $group_1 as $ending ) {
			$before = mb_substr( $rv, 0, mb_strlen( $rv ) - mb_strlen( $ending ) );
			if ( str_ends_with( $rv, $ending ) && ( str_ends_with( $before, 'а' ) || str_ends_with( $before, 'я' ) ) && mb_strlen( $ending ) > mb_strlen( $best ) ) {
				$best = $ending;
			}
		}
		foreach ( $group_2 as $ending ) {
			if ( str_ends_with( $rv, $ending ) && mb_strlen( $ending ) > mb_strlen( $best ) ) {
				$best = $ending;
			}
		}
		return '' === $best ? null : mb_substr( $rv, 0, mb_strlen( $rv ) - mb_strlen( $best ) );
	}

	/**
	 * Removes the longest matching ending; null when none matches.
	 *
	 * @param string             $text    Text.
	 * @param array<int, string> $endings Endings.
	 */
	private static function strip_suffix( string $text, array $endings ): ?string {
		$best = '';
		foreach ( $endings as $ending ) {
			if ( str_ends_with( $text, $ending ) && mb_strlen( $ending ) > mb_strlen( $best ) ) {
				$best = $ending;
			}
		}
		return '' === $best ? null : mb_substr( $text, 0, mb_strlen( $text ) - mb_strlen( $best ) );
	}

	/**
	 * Removes the longest matching ending that lies at or after $min, or returns the text unchanged.
	 *
	 * @param string             $text    Text.
	 * @param array<int, string> $endings Endings.
	 * @param int                $min     Earliest allowed start of the ending.
	 */
	private static function strip_any( string $text, array $endings, int $min = 0 ): string {
		$stripped = self::strip_suffix( $text, $endings );
		if ( null === $stripped || mb_strlen( $stripped ) < $min ) {
			return $text;
		}
		return $stripped;
	}
}
