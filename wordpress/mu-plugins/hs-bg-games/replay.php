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
 * @phpstan-type Parsed array{tiers: array<int, TierBuys>, timewarp: list<array{tier: int, id: string}>}
 */
final class HS_BG_Games_Replay {

	private const ENTRY        = 'replay.xml';
	private const MAX_XML      = 134217728;
	private const MAX_NODES    = 10000000;
	private const MAX_ROWS     = 600;
	private const TIER_TAG     = '1377';
	private const PLAY_BLOCK   = '7';
	private const BUY_MINION   = 'TB_BaconShop_DragBuy';
	private const BUY_SPELL    = 'TB_BaconShop_DragBuy_Spell';
	private const BLACK_MARKET = 'BG34_BlackMarket';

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
		$reader   = new XMLReader();
		$result   = $reader->open( 'zip://' . $file . '#' . self::ENTRY, null, LIBXML_NONET | LIBXML_COMPACT )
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
		$cards    = array();
		$me       = null;
		$tier     = 1;
		$source   = '';
		$chosen   = false;
		$nodes    = 0;
		$rows     = 0;
		$tiers    = array();
		$timewarp = array();

		while ( $reader->read() ) {
			if ( ++$nodes > self::MAX_NODES || $rows > self::MAX_ROWS ) {
				return self::invalid();
			}
			if ( XMLReader::END_ELEMENT === $reader->nodeType ) {
				if ( 'ChosenEntities' === $reader->name ) {
					$chosen = false;
					$source = '';
				}
				continue;
			}
			if ( XMLReader::ELEMENT !== $reader->nodeType ) {
				continue;
			}
			switch ( $reader->name ) {
				case 'Player':
					if ( 'true' === $reader->getAttribute( 'isMainPlayer' ) ) {
						$me = $reader->getAttribute( 'id' );
					}
					break;
				case 'FullEntity':
				case 'ShowEntity':
				case 'ChangeEntity':
					$card = (string) $reader->getAttribute( 'cardID' );
					if ( '' !== $card ) {
						$cards[ (string) ( $reader->getAttribute( 'id' ) ?? $reader->getAttribute( 'entity' ) ) ] = $card;
					}
					break;
				case 'TagChange':
					if ( null !== $me && $reader->getAttribute( 'entity' ) === $me && self::TIER_TAG === $reader->getAttribute( 'tag' ) ) {
						$tier = max( 1, min( 7, (int) $reader->getAttribute( 'value' ) ) );
					}
					break;
				case 'Block':
					$kind = self::purchase_kind( $cards[ (string) $reader->getAttribute( 'entity' ) ] ?? '', (string) $reader->getAttribute( 'type' ) );
					$card = $cards[ (string) $reader->getAttribute( 'target' ) ] ?? '';
					if ( '' !== $kind && self::valid_id( $card ) ) {
						$tiers[ $tier ][ $kind ][ $card ] = ( $tiers[ $tier ][ $kind ][ $card ] ?? 0 ) + 1;
						++$rows;
					}
					break;
				case 'Choices':
					if ( null !== $me && $reader->getAttribute( 'playerID' ) === $me ) {
						$source = $cards[ (string) $reader->getAttribute( 'source' ) ] ?? '';
					}
					break;
				case 'ChosenEntities':
					$chosen = null !== $me && $reader->getAttribute( 'playerID' ) === $me && ! $reader->isEmptyElement;
					break;
				case 'Choice':
					$card = $cards[ (string) $reader->getAttribute( 'entity' ) ] ?? '';
					if ( $chosen && self::BLACK_MARKET === $source && self::valid_id( $card ) ) {
						$timewarp[] = array(
							'tier' => $tier,
							'id'   => $card,
						);
						++$rows;
					}
					break;
			}
		}
		if ( null === $me ) {
			return self::invalid();
		}
		ksort( $tiers );
		foreach ( $tiers as $number => $buys ) {
			$tiers[ $number ] = array(
				'minions' => $buys['minions'] ?? array(),
				'spells'  => $buys['spells'] ?? array(),
			);
		}
		return array(
			'tiers'    => $tiers,
			'timewarp' => $timewarp,
		);
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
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
