<?php
/**
 * Battlegrounds games: purchases and chronomal (Black Market) picks read from an HSReplay archive.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Streams replay.xml once. Memory is bounded by the entity map, not by the 20+ MB document.
 *
 * @phpstan-type TierBuys array{minions: array<string, int>, spells: array<string, int>}
 * @phpstan-type Parsed array{tiers: array<int, TierBuys>, timewarp: list<array{tier: int, id: string}>, power: string}
 */
final class HS_BG_Games_Replay {

	private const ENTRY        = 'replay.xml';
	private const MAX_XML      = 134217728;
	private const MAX_NODES    = 10000000;
	private const MAX_ROWS     = 600;
	private const MAX_ENTITIES = 200000;
	private const TIER_TAG     = '1377';
	private const PLAY_BLOCK   = '7';
	private const BUY_MINION   = 'TB_BaconShop_DragBuy';
	private const BUY_SPELL    = 'TB_BaconShop_DragBuy_Spell';
	private const BLACK_MARKET = 'BG34_BlackMarket';
	private const CARDTYPE     = '202';
	private const CONTROLLER   = '50';
	private const HERO_POWER   = '10';

	/**
	 * Purchases per tavern tier and chronomal picks of the recording player.
	 *
	 * A purchase is the drag-to-buy play of a shop card; the tier is the player's
	 * tavern tier at that moment. A chronomal pick is a choice the player made in
	 * the Black Market (the timewarped tavern).
	 *
	 * @param string $file Local ZIP archive with replay.xml.
	 * @phpstan-return Parsed|WP_Error
	 * @return array<string, mixed>|WP_Error
	 */
	public static function parse( string $file ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $file, ZipArchive::RDONLY ) ) {
			return self::invalid();
		}
		$stat = $zip->statName( self::ENTRY );
		$zip->close();
		if ( ! is_array( $stat ) || $stat['size'] > self::MAX_XML ) {
			return self::invalid();
		}

		$previous = libxml_use_internal_errors( true );
		// Errors left by other code in this process (for example a sitemap parser) are not ours.
		libxml_clear_errors();
		$reader = new XMLReader();
		$result = $reader->open( 'zip://' . $file . '#' . self::ENTRY, null, LIBXML_NONET | LIBXML_COMPACT )
			? self::read( $reader )
			: self::invalid();
		$reader->close();
		$broken = array() !== libxml_get_errors();
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		return $broken ? self::invalid() : $result;
	}

	/**
	 * Single forward pass over the document.
	 *
	 * @param XMLReader $reader Opened reader.
	 * @phpstan-return Parsed|WP_Error
	 * @return array<string, mixed>|WP_Error
	 */
	private static function read( XMLReader $reader ) {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- native XMLReader properties.
		$state = array(
			'cards'    => array(),
			'me'       => null,
			'tier'     => 1,
			'source'   => '',
			'chosen'   => false,
			'rows'     => 0,
			'tiers'    => array(),
			'timewarp' => array(),
			'player'   => null,
			'entity'   => '',
			'bits'     => 0,
			'powers'   => array(),
			'used'     => array(),
		);
		$nodes = 0;
		while ( $reader->read() ) {
			if ( ++$nodes > self::MAX_NODES || $state['rows'] > self::MAX_ROWS || count( $state['cards'] ) > self::MAX_ENTITIES ) {
				return self::invalid();
			}
			if ( XMLReader::ELEMENT === $reader->nodeType ) {
				self::element( $reader, $state );
			} elseif ( XMLReader::END_ELEMENT === $reader->nodeType && 'ChosenEntities' === $reader->name ) {
				$state['chosen'] = false;
				$state['source'] = '';
			}
		}
		if ( null === $state['me'] ) {
			return self::invalid();
		}
		$tiers = $state['tiers'];
		ksort( $tiers );
		foreach ( $tiers as $number => $buys ) {
			$tiers[ $number ] = array(
				'minions' => $buys['minions'] ?? array(),
				'spells'  => $buys['spells'] ?? array(),
			);
		}
		arsort( $state['used'] );
		return array(
			'tiers'    => $tiers,
			'timewarp' => $state['timewarp'],
			'power'    => (string) ( array_key_first( $state['used'] ) ?? '' ),
		);
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * Apply one opening element to the parser state.
	 *
	 * @param XMLReader            $reader Reader on an element.
	 * @param array<string, mixed> $state  Parser state.
	 */
	private static function element( XMLReader $reader, array &$state ): void {
		if ( in_array( $reader->name, array( 'Block', 'Choices', 'ChosenEntities', 'Choice' ), true ) ) {
			self::action( $reader, $state );
			return;
		}
		switch ( $reader->name ) {
			case 'Player':
				if ( 'true' === $reader->getAttribute( 'isMainPlayer' ) ) {
					$state['me']     = $reader->getAttribute( 'id' );
					$state['player'] = $reader->getAttribute( 'playerID' );
				}
				break;
			case 'FullEntity':
			case 'ShowEntity':
			case 'ChangeEntity':
				$entity          = (string) ( $reader->getAttribute( 'id' ) ?? $reader->getAttribute( 'entity' ) );
				$state['entity'] = $entity;
				$state['bits']   = 0;
				$card            = (string) $reader->getAttribute( 'cardID' );
				if ( self::valid_id( $card ) ) {
					$state['cards'][ $entity ] = $card;
				}
				break;
			case 'Tag':
				self::power_tag( $reader, $state );
				break;
			case 'TagChange':
				if ( self::TIER_TAG === $reader->getAttribute( 'tag' ) && self::mine( $reader, 'entity', $state ) ) {
					$state['tier'] = max( 1, min( 7, (int) $reader->getAttribute( 'value' ) ) );
				}
				break;
		}
	}

	/**
	 * Purchases (play blocks) and the recording player's choices.
	 *
	 * @param XMLReader            $reader Reader on an element.
	 * @param array<string, mixed> $state  Parser state.
	 */
	private static function action( XMLReader $reader, array &$state ): void {
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- native XMLReader property.
		$cards = $state['cards'];
		switch ( $reader->name ) {
			case 'Block':
				$entity = (string) $reader->getAttribute( 'entity' );
				$type   = (string) $reader->getAttribute( 'type' );
				$kind   = self::purchase_kind( $cards[ $entity ] ?? '', $type );
				self::add( $state, $kind, $cards[ (string) $reader->getAttribute( 'target' ) ] ?? '' );
				if ( self::PLAY_BLOCK === $type && isset( $state['powers'][ $entity ], $cards[ $entity ] ) && count( $state['used'] ) < 20 ) {
					$state['used'][ $cards[ $entity ] ] = ( $state['used'][ $cards[ $entity ] ] ?? 0 ) + 1;
				}
				break;
			case 'Choices':
				if ( self::mine( $reader, 'playerID', $state ) ) {
					$state['source'] = $cards[ (string) $reader->getAttribute( 'source' ) ] ?? '';
				}
				break;
			case 'ChosenEntities':
				$state['chosen'] = self::mine( $reader, 'playerID', $state ) && ! $reader->isEmptyElement;
				break;
			default:
				$picked = $state['chosen'] && self::BLACK_MARKET === $state['source'];
				self::add( $state, $picked ? 'timewarp' : '', $cards[ (string) $reader->getAttribute( 'entity' ) ] ?? '' );
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * Marks the entity being described as the main player's hero power once both its type and controller are seen.
	 *
	 * @param XMLReader            $reader Reader on a Tag element.
	 * @param array<string, mixed> $state  Parser state.
	 */
	private static function power_tag( XMLReader $reader, array &$state ): void {
		if ( '' === $state['entity'] || null === $state['player'] ) {
			return;
		}
		$tag   = (string) $reader->getAttribute( 'tag' );
		$value = (string) $reader->getAttribute( 'value' );
		if ( self::CARDTYPE === $tag && self::HERO_POWER === $value ) {
			$state['bits'] |= 1;
		} elseif ( self::CONTROLLER === $tag && $value === $state['player'] ) {
			$state['bits'] |= 2;
		}
		if ( 3 === $state['bits'] && count( $state['powers'] ) < 50 ) {
			$state['powers'][ $state['entity'] ] = true;
		}
	}

	/**
	 * Whether an attribute names the recording player.
	 *
	 * @param XMLReader            $reader    Reader on an element.
	 * @param string               $attribute Attribute holding a player entity id.
	 * @param array<string, mixed> $state     Parser state.
	 */
	private static function mine( XMLReader $reader, string $attribute, array $state ): bool {
		return null !== $state['me'] && $reader->getAttribute( $attribute ) === $state['me'];
	}

	/**
	 * Record a purchase (minions/spells) or a chronomal pick (timewarp) at the current tier.
	 *
	 * @param array<string, mixed> $state Parser state.
	 * @param string               $kind  minions|spells|timewarp, or empty to ignore.
	 * @param string               $card  Card id.
	 */
	private static function add( array &$state, string $kind, string $card ): void {
		if ( '' === $kind || ! self::valid_id( $card ) ) {
			return;
		}
		if ( 'timewarp' === $kind ) {
			$state['timewarp'][] = array(
				'tier' => $state['tier'],
				'id'   => $card,
			);
		} else {
			$state['tiers'][ $state['tier'] ][ $kind ][ $card ] = ( $state['tiers'][ $state['tier'] ][ $kind ][ $card ] ?? 0 ) + 1;
		}
		++$state['rows'];
	}

	/**
	 * Purchase type of a play block, or an empty string for any other block.
	 *
	 * @param string $tool Card id of the played entity.
	 * @param string $type Block type.
	 */
	private static function purchase_kind( string $tool, string $type ): string {
		if ( self::PLAY_BLOCK !== $type ) {
			return '';
		}
		if ( self::BUY_MINION === $tool ) {
			return 'minions';
		}
		return self::BUY_SPELL === $tool ? 'spells' : '';
	}

	/**
	 * Whether a value is a Hearthstone card id.
	 *
	 * @param string $card Candidate id.
	 */
	public static function valid_id( string $card ): bool {
		return 1 === preg_match( '/^[A-Za-z0-9_]{1,64}$/D', $card );
	}

	/** Safe parse error without file paths or document fragments. */
	private static function invalid(): WP_Error {
		return new WP_Error( 'hs_bg_replay_invalid', 'The replay archive could not be read.' );
	}
}
