<?php
/**
 * Initial HTML for standalone decks in articles.
 *
 * @package Unified_HS_Plugins
 */

defined( 'ABSPATH' ) || exit;

/** Article shortcodes have no feed view switch. Keep the card names and links available without JavaScript. */
final class Unified_HS_Article_Deck {

	/**
	 * Published prices from the original Manacost diagrams at
	 * /top-10-byudzhetnyh-kolod-temnoj-imperii-za-5000-pyli/ (December 2026).
	 * The source images are in uploads/2026/12. Match the complete deckstring
	 * so an edited list never inherits a price from a title or a post ID.
	 * A rarity sum would count free cards and miss the historical Core set.
	 */
	private const DIAGRAM_DUST = array(
		'AAECAZICBN3YB/zuB+X2B6f3Bw31gQfXlwfIrgeqrwfWwAffwAep2Af92QfK5wet9gep+AeggQicgggAAA=='     => 4360, // koloda-druid-11.jpg.
		'AAECAf0EBLKHB4i+B63aB+H2Bw2zhwf5mwfopQeLsQfWsgfWvAeSxAesxgeqyQed2QeT2gf79Qe/jAgAAA=='     => 3580, // koloda-mage-10.jpg.
		'AAECAfHhBALtnweI3QcOkeQEhfYEsvcE1J4G1uUGyIwHupUHopcH0q0H4rEH/78H9sEHrNoHptwHAAA='         => 2400, // koloda-deathknight-10.jpg.
		'AAECAR8EmacHmqcHm6cHhesHDamfBM6bB+6fB7TAB9faB9vaB8XwB4D2B5z2B532B572B6SBCNGICAAA'         => 4640, // koloda-hunter-5.jpg.
		'AAECAQcE4+YG69YHstgH3fEHDaWFB8eHB+iHB9CyB5XCB5vCB5zCB6ngB/vgB5L3B5v3B4f8B7WLCAAA'         => 4640, // koloda-warrior-9.jpg.
		'AAECAea5AwLTngbziQgO4fgF0J4G3v8GtpcH4rEH6LEHkr8Hlb8H1+kH+PwHqf0HvoEI6III+4kIAAA='         => 4480, // koloda-demonhunter-6.jpg.
		'AAECAea5AwaYoASongbjyAeD2gen9wfziQgM4fgF0J4G3v8GtpcHzpsHm7AHlb8H1+kHqvoHqf0HvoEI+4kIAAA=' => 5000, // koloda-demonhunter-1-7.jpg.
		'AAECAaoIBOCdB9DbB4jdB6f3Bw3t5gbIhwfOmweYrAexsAe1wAfJwAfI5Qe16AfX6Qfm/Qe3/gfA/wcAAA=='     => 4300, // koloda-shaman-8.jpg.
		'AAECAaoIBNPAB83bB9DbB+D2Bw2vnwTRmwfQnQfwqgf8rQe8sQfLtgfDwAfH2wfK2wfa3we3/gf1/wcAAA=='     => 4800, // koloda-shaman-1-5.jpg.
		'AAECAa0GAqiWB9z7Bw7FlAfkngfSrwebvweyxQevyQeT3wew3wfV4AfZ4Af04Afo8Qfh+gfk+gcAAA=='         => 4540, // koloda-priest-8.jpg.
	);

	/**
	 * A positive price saved by the editor always takes precedence.
	 *
	 * @param string $code   The deckstring of the rendered deck.
	 * @param mixed  $stored Saved dust cost, possibly absent or zero.
	 */
	public static function dust( string $code, $stored ): ?int {
		$cost = filter_var( $stored, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		return false !== $cost ? $cost : ( self::DIAGRAM_DUST[ trim( $code ) ] ?? null );
	}

	/**
	 * One text link per card, with any extra copies outside the link.
	 *
	 * @param array $card A decoded card with local name and copy count.
	 */
	private static function card( array $card ): string {
		$dbf  = (int) $card['dbf_id'];
		$name = esc_html( '' !== $card['name'] ? $card['name'] : 'DBF ' . $dbf );
		$path = esc_url( apply_filters( 'hs_deck_card_path', '', $dbf ) );
		$text = '' !== $path ? '<a href="' . $path . '">' . $name . '</a>' : $name;
		return $text . ( $card['count'] > 1 ? ' ×' . (int) $card['count'] : '' );
	}

	/**
	 * Keep sideboards with their owner, separate from the main deck.
	 *
	 * @param array $deck Cards and sideboards from get_deck_list_cards().
	 */
	public static function contents( array $deck ): string {
		if ( empty( $deck['cards'] ) ) {
			return '';
		}

		$label = empty( $deck['incomplete'] ) ? 'Состав колоды' : 'Известные карты';
		$html  = '<details class="deck-contents"><summary>' . $label . '</summary><ul>';
		foreach ( $deck['cards'] as $card ) {
			$html .= '<li>' . self::card( $card );
			if ( ! empty( $deck['sideboards'][ $card['dbf_id'] ] ) ) {
				$html .= '<ul aria-label="Дополнительные карты">';
				foreach ( $deck['sideboards'][ $card['dbf_id'] ] as $extra ) {
					$html .= '<li>' . self::card( $extra ) . '</li>';
				}
				$html .= '</ul>';
			}
			$html .= '</li>';
		}
		return $html . '</ul></details>';
	}
}
