<?php
/**
 * Reviewed phrase examples and per-site dictionary selection.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Keep the same matching logic for the editor and IndexPilot templates. */
final class HS_IndexPilot_Topics {

	/** Selected from the November–December 2026 query export. */
	public const QUERIES = array(
		'decks'              => array( 'колоды хс', 'топ колоды хс', 'колоды хартстоун', 'колода хс' ),
		'zhrec'              => array( 'колода жреца hearthstone', 'колода жреца', 'топ колоды жреца' ),
		'bg'                 => array( 'поля сражений сборки', 'hearthstone поля сражений сборки', 'хартстоун поля сражений сборки' ),
		'death-knight'       => array( 'колода рыцаря смерти', 'колода рыцаря смерти хартстоун' ),
		'oxotnik-na-demonov' => array( 'колода охотника на демонов' ),
		'druid'              => array( 'колода друида', 'колода друида хс' ),
		'oxotnik'            => array( 'колоды охотника хс', 'колода охотника' ),
		'mag'                => array( 'колода мага хс', 'колода мага', 'колода на мага' ),
		'paladin'            => array( 'колода паладина', 'колоды паладина хс' ),
		'razbojnik'          => array( 'колода разбойника', 'колоды разбойника хс' ),
		'shaman'             => array( 'колода шамана хс', 'колоды шамана хс' ),
		'chernoknizhnik'     => array( 'колода чернокнижника', 'колоды чернокнижника' ),
		'voin'               => array( 'колоды воина хс', 'топ колоды воина', 'колода воина' ),
		'arena'              => array( 'хс арена', 'арена хс', 'арена хартстоун' ),
		'wild'               => array( 'hs wild decks', 'wild meta', 'wild meta hearthstone' ),
	);

	/**
	 * All configured terms must match. Never resolve a tie by storage order.
	 *
	 * @param array<int,array<string,mixed>> $rules Reviewed rules.
	 * @param int[]                          $categories Selected category IDs.
	 * @param int[]                          $tags Selected tag IDs.
	 * @return array<string,mixed>
	 */
	public static function match_rules( array $rules, array $categories, array $tags ): array {
		$best  = array();
		$score = array( 0, 0 );
		foreach ( $rules as $rule ) {
			$terms  = count( $rule['categories'] ) + count( $rule['tags'] );
			$weight = array( $terms, $rule['priority'] ?? 0 );
			if ( ! $terms || $weight < $score || array_diff( $rule['categories'], $categories ) || array_diff( $rule['tags'], $tags ) ) {
				continue;
			}
			$best  = $score === $weight ? array( 'conflict' => true ) : $rule;
			$score = $weight;
		}
		unset( $best['priority'] );
		return $best;
	}

	/**
	 * Use only public brief fields. Administrative notes and version history stay private.
	 *
	 * @param WP_Term[] $categories Selected categories.
	 * @param WP_Term[] $tags Selected tags.
	 * @param string[]  $pending New tag names.
	 * @return array<string,mixed>
	 */
	public static function selection( array $categories, array $tags, array $pending = array() ): array {
		$tags  = array_filter( $tags, static fn( $tag ): bool => 'home' !== $tag->slug );
		$rule  = self::match_rules(
			HS_IndexPilot_Dictionary::rules(),
			array_column( $categories, 'term_id' ),
			array_column( $tags, 'term_id' )
		);
		$slugs = array_column( $categories, 'slug', 'term_id' );
		// Class aliases can be pending or already saved. Only refine the single general decks rule.
		if ( ! $rule || ( ( $pending || $tags ) && empty( $rule['tags'] ) && array_keys( $slugs, 'top-decks-article', true ) === ( $rule['categories'] ?? null ) ) ) {
			$names = array_merge( array_column( $tags, 'name' ), $pending );
			$names = array_map( static fn( string $name ): string => mb_strtolower( trim( $name ), 'UTF-8' ), $names );
			$brief = HS_IndexPilot_Editorial::brief( array_values( $slugs ), $names );
			if ( ! $rule ) {
				return $brief;
			}
			// A category alone must not turn an unrelated tag into a class match.
			$tag_group = HS_IndexPilot_Editorial::brief( array( 'top-decks-article' ), $names )['group'] ?? 'decks';
			if ( 'decks' !== $tag_group && $tag_group === ( $brief['group'] ?? null ) ) {
				return $brief;
			}
		}
		return array_intersect_key( $rule, array_flip( array( 'conflict', 'topic', 'hub', 'queries', 'questions', 'intent', 'synonyms' ) ) );
	}
}
