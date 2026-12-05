<?php
/**
 * Battlegrounds timewarp: card mechanics and plain Russian card text from the provider row.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Keywords players filter by, with the wording the Russian client uses, and the card text
 * reduced to one plain line (HearthstoneJSON markup, plural forms and number markers resolved).
 */
final class HS_BG_Timewarp_Card {

	/** HearthstoneJSON mechanic or referenced tag => Russian keyword. */
	public const MECHANICS = array(
		'BATTLECRY'               => 'Боевой клич',
		'DEATHRATTLE'             => 'Предсмертный хрип',
		'DIVINE_SHIELD'           => 'Божественный щит',
		'TAUNT'                   => 'Провокация',
		'REBORN'                  => 'Перерождение',
		'WINDFURY'                => 'Неистовство ветра',
		'VENOMOUS'                => 'Токсичность',
		'STEALTH'                 => 'Маскировка',
		'MAGNETIC'                => 'Магнетизм',
		'AVENGE'                  => 'Месть',
		'START_OF_COMBAT'         => 'Начало боя',
		'END_OF_TURN_TRIGGER'     => 'В конце хода',
		'BACON_RALLY'             => 'Боевой раж',
		'BACON_ACTIVATE_TOOLTIP'  => 'Активация',
		'BACON_SPELLCRAFT_ID'     => 'Чародейство',
		'DISCOVER'                => 'Раскопка',
		'BACON_BLOOD_GEM_TOOLTIP' => 'Кровавые самоцветы',
		'BACON_REFRESH_TOOLTIP'   => 'Обновление таверны',
	);

	private const MAX_TEXT = 320;

	/**
	 * Known mechanics of a card, in the order of MECHANICS.
	 *
	 * @param mixed $mechanics Provider list of HearthstoneJSON keys.
	 * @return list<string>
	 */
	public static function mechanics( $mechanics ): array {
		if ( ! is_array( $mechanics ) ) {
			return array();
		}
		$present = array_flip( array_map( 'strval', array_filter( $mechanics, 'is_scalar' ) ) );
		return array_keys( array_intersect_key( self::MECHANICS, $present ) );
	}

	/**
	 * One plain line of Russian card text: «Предсмертный хрип: вы получаете 2 кровавых самоцвета».
	 *
	 * @param mixed $text HearthstoneJSON ruRU text.
	 */
	public static function text( $text ): string {
		if ( ! is_string( $text ) || '' === $text ) {
			return '';
		}
		// Entity-encoded markup is markup too: decode before the tags are dropped.
		$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = str_replace( array( '[x]', '$', '#', '@' ), '', $text );
		// «3 |4(раз,раза,раз)» takes the form for its number; a bare plural takes the «many» form.
		$text = (string) preg_replace_callback(
			'/(\d+)(\s*)\|4\(([^,()]*),([^,()]*),([^,()]*)\)/u',
			static fn( array $found ): string => $found[1] . ' ' . HS_BG_Timewarp_Render::plural( (int) $found[1], $found[3], $found[4], $found[5] ),
			$text
		);
		$text = (string) preg_replace( '/\|4\(([^,()]*),([^,()]*),([^,()]*)\)/u', '$3', $text );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( $text ) ) );
		return mb_strlen( $text ) > self::MAX_TEXT ? rtrim( mb_substr( $text, 0, self::MAX_TEXT - 1 ) ) . '…' : $text;
	}
}
