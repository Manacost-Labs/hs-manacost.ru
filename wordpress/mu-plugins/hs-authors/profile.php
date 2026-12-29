<?php
/**
 * Author card stored on a post tag.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Guests of the site have no WordPress account: their articles share a tag with the name of the author.
 * One term meta row turns such a tag into an author and holds the card.
 *
 * @phpstan-type AuthorCard array{enabled: bool, avatar_id: int, title: string, bio: string, art: string, links: array<string, string>}
 */
final class HS_Authors_Profile {

	public const META = '_hs_author_card';

	/** Local art of HS_Category_Archive::art() offered for the cover. */
	public const ARTS = array(
		'battlegrounds'     => 'Поля сражений',
		'gurubashi'         => 'Арена Гурубаши',
		'kelthuzad'         => 'Кел’Тузад',
		'millhouse'         => 'Миллхаус Манашторм',
		'ragnaros'          => 'Рагнарос',
		'reno'              => 'Рено Джексон',
		'sylvanas'          => 'Сильвана',
		'malygos'           => 'Малигос',
		'ysera'             => 'Изера',
		'class-deathknight' => 'Рыцарь смерти',
		'class-demonhunter' => 'Охотник на демонов',
		'class-druid'       => 'Друид',
		'class-hunter'      => 'Охотник',
		'class-mage'        => 'Маг',
		'class-paladin'     => 'Паладин',
		'class-priest'      => 'Жрец',
		'class-rogue'       => 'Разбойник',
		'class-shaman'      => 'Шаман',
		'class-warlock'     => 'Чернокнижник',
		'class-warrior'     => 'Воин',
	);

	/**
	 * Card of a tag; a tag without the row is not an author.
	 *
	 * @param int $term_id Post tag.
	 * @return array<string, mixed>
	 * @phpstan-return AuthorCard
	 */
	public static function get( int $term_id ): array {
		$stored = get_term_meta( $term_id, self::META, true );
		return self::validate( is_array( $stored ) ? $stored : array() )['card'];
	}

	/**
	 * Validate a submitted or a stored card with the rules of the staff profile.
	 *
	 * @param array<mixed> $raw Unslashed fields.
	 * @return array{card: array<string, mixed>, errors: array<string, string>}
	 * @phpstan-return array{card: AuthorCard, errors: array<string, string>}
	 */
	public static function validate( array $raw ): array {
		$result = HS_Author_Profile_Store::sanitize_and_validate(
			array(
				'enabled'    => $raw['enabled'] ?? false,
				'avatar_id'  => is_scalar( $raw['avatar_id'] ?? null ) ? $raw['avatar_id'] : 0,
				'title'      => $raw['title'] ?? '',
				'bio'        => $raw['bio'] ?? '',
				'links'      => $raw['links'] ?? array(),
				// The card of a guest has no main button.
				'social_url' => '',
			)
		);
		$data  = $result['data'];
		$art   = is_string( $raw['art'] ?? null ) ? $raw['art'] : '';
		$links = array();
		foreach ( $data['links'] as $network => $url ) {
			// The store returns a refused address as typed, so that a form can show it again.
			if ( '' !== $url && ! isset( $result['errors'][ 'link_' . $network ] ) ) {
				$links[ $network ] = $url;
			}
		}
		return array(
			'card'   => array(
				'enabled'   => $data['enabled'],
				'avatar_id' => isset( $result['errors']['avatar_id'] ) ? 0 : $data['avatar_id'],
				'title'     => $data['title'],
				'bio'       => $data['bio'],
				'art'       => isset( self::ARTS[ $art ] ) ? $art : '',
				'links'     => $links,
			),
			'errors' => $result['errors'],
		);
	}

	/**
	 * Chosen art, or a constant one for the tag.
	 *
	 * @param string $art     Stored key or ''.
	 * @param int    $term_id Post tag.
	 */
	public static function art( string $art, int $term_id ): string {
		if ( isset( self::ARTS[ $art ] ) ) {
			return $art;
		}
		$keys = array_keys( self::ARTS );
		return $keys[ $term_id % count( $keys ) ];
	}
}
