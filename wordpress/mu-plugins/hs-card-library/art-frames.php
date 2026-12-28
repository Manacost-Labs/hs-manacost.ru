<?php
/**
 * Card library: pictures of whole cards must have a transparent background.
 *
 * The HearthstoneJSON renders of about 30 cards («Повелитель кошмаров Ксавий», EDR_856) are drawn on solid
 * black. The job looks at the two upper corners of every card it downloads, where no card has a frame, and
 * takes our picture of the same card instead, or the provider's one. The pictures stored before that check are looked
 * through once, a part on every run of the job.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Finds card pictures without transparency and replaces the stored ones.
 */
final class HS_Card_Library_Art_Frames {

	/** Provider's picture of a card id. */
	private const PROVIDER = 'https://api.kolodahearthstone.com/uploads/constructed-related/';

	/** Where the pass over the stored pictures stopped: after which card id, and whether it is over. */
	private const STATE_OPTION = 'hs_card_library_art_frames';

	/** Kind of sources the pass asked. Another one starts the pass again. */
	private const SOURCES = 'own';

	/** GD alpha (0 opaque … 127 clear) up to which a corner counts as painted over. */
	private const PAINTED = 32;

	/** Seconds of one run of the job given to the pass, and runs that wait for a provider that does not answer. */
	private const BUDGET = 10;
	private const TRIES  = 3;

	/** Cards kept on a painted background until the provider has a better picture. */
	private const LATER_MAX = 200;

	/** Address of a card render: the id is its name. */
	private const RENDER = '~/v1/render/latest/ruRU/(?:256|512)x/([A-Za-z0-9_]{2,40})\.png$~D';

	/**
	 * Whether the picture under a key shows a whole card. The other pictures (art, board portraits,
	 * cosmetics) may fill their rectangle.
	 *
	 * @param string $key    Cache key.
	 * @param string $source Address of the picture.
	 */
	public static function expected( string $key, string $source ): bool {
		return 'c' === $key[0] || str_contains( $source, '/v1/render/latest/' );
	}

	/**
	 * Whether both upper corners are painted over. A picture that cannot be read is not judged.
	 *
	 * @param string $body Bytes of the picture.
	 */
	public static function opaque( string $body ): bool {
		$size = getimagesizefromstring( $body );
		if ( ! is_array( $size ) || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > 4000000 || ! function_exists( 'imagecreatefromstring' ) ) {
			return false;
		}
		$image = @imagecreatefromstring( $body ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- A codec GD does not know leaves the picture as it is.
		if ( false === $image ) {
			return false;
		}
		foreach ( array( 0, $size[0] - 1 ) as $x ) {
			$color = imagecolorsforindex( $image, (int) imagecolorat( $image, $x, 0 ) );
			if ( $color['alpha'] > self::PAINTED ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Sources of a card with ours and the provider's picture added, for a render that came without transparency.
	 *
	 * @param string[] $sources Addresses in order.
	 * @return string[]
	 */
	public static function with_provider( array $sources ): array {
		if ( 1 !== preg_match( self::RENDER, (string) reset( $sources ), $parts ) ) {
			return $sources;
		}
		$first  = array_shift( $sources );
		$better = self::better( $parts[1] );
		foreach ( $sources as $source ) {
			if ( str_contains( $source, self::PROVIDER ) ) {
				array_pop( $better );
				break;
			}
		}
		// The first address is the one being read: the rest follow it.
		return array_values( array_unique( array_merge( array( $first ), $better, $sources ) ) );
	}

	/**
	 * Addresses of a transparent picture of a card: our server first, then the provider.
	 *
	 * @param string $id Card id.
	 * @return string[]
	 */
	private static function better( string $id ): array {
		$own = class_exists( 'HS_Card_Renders' ) ? strtok( HS_Card_Renders::url( $id, 512 ), '#' ) : '';
		return array_values( array_filter( array( (string) $own, self::PROVIDER . $id . '.png' ) ) );
	}

	/**
	 * Remember a card stored on a painted background: every run of the job asks the provider about one of them.
	 *
	 * @param string[] $sources Addresses of the card in order.
	 */
	public static function later( array $sources ): void {
		if ( 1 !== preg_match( self::RENDER, (string) reset( $sources ), $parts ) ) {
			return;
		}
		$state          = self::state();
		$state['later'] = array_slice( array_values( array_unique( array_merge( $state['later'], array( $parts[1] ) ) ) ), 0, self::LATER_MAX );
		update_option( self::STATE_OPTION, $state, false );
	}

	/**
	 * Progress of the pass.
	 *
	 * @return array{sources: string, after: string, over: bool, replaced: int, tries: int, later: string[]}
	 */
	private static function state(): array {
		$state = get_option( self::STATE_OPTION, array() );
		$state = is_array( $state ) && self::SOURCES === ( $state['sources'] ?? '' ) ? $state : array();
		return array(
			'sources'  => self::SOURCES,
			'after'    => (string) ( $state['after'] ?? '' ),
			'over'     => (bool) ( $state['over'] ?? false ),
			'replaced' => (int) ( $state['replaced'] ?? 0 ),
			'tries'    => (int) ( $state['tries'] ?? 0 ),
			'later'    => array_values( array_filter( (array) ( $state['later'] ?? array() ), 'is_string' ) ),
		);
	}

	/**
	 * Look through the next part of the stored cards and store a transparent picture beside each opaque one.
	 *
	 * @param float $until Deadline of the job.
	 * @return array{replaced: int, over: bool}
	 */
	public static function repair( float $until ): array {
		$state = self::state();
		$wild  = $state['over'] && array() === $state['later'] ? array() : array_column( HS_Card_Library_Snapshot::cards( 'wild' ), null, 'id' );
		// Without the catalog the addresses of the pictures are unknown: the next import wakes the job.
		if ( array() === $wild ) {
			return array(
				'replaced' => 0,
				'over'     => true,
			);
		}
		$before = $state['replaced'];
		$until  = min( $until, microtime( true ) + self::BUDGET );
		$over   = true;
		foreach ( $state['over'] ? array() : self::ids( $wild ) as $id ) {
			if ( strcmp( $id, $state['after'] ) <= 0 ) {
				continue;
			}
			if ( microtime( true ) >= $until ) {
				$over = false;
				break;
			}
			$stored = self::replace( $id, $wild[ $id ] ?? array( 'id' => $id ) );
			if ( null === $stored && ++$state['tries'] < self::TRIES ) {
				$over = false;
				break;
			}
			if ( null === $stored ) {
				$state['later'][] = $id;
			}
			$state['after']     = $id;
			$state['tries']     = 0;
			$state['replaced'] += (int) $stored;
		}
		$state['over'] = $over;
		if ( $over ) {
			$state = self::retry( $state, $wild );
		}
		update_option( self::STATE_OPTION, $state, false );
		return array(
			'replaced' => $state['replaced'] - $before,
			'over'     => $over,
		);
	}

	/**
	 * Ask the provider about the first waiting card; without an answer the card goes to the end of the line.
	 *
	 * @param array{sources: string, after: string, over: bool, replaced: int, tries: int, later: string[]} $state Progress.
	 * @param array<string, array<string, mixed>>                                                           $wild  Cards by id.
	 * @return array{sources: string, after: string, over: bool, replaced: int, tries: int, later: string[]}
	 */
	private static function retry( array $state, array $wild ): array {
		$state['later'] = array_slice( array_values( array_unique( $state['later'] ) ), 0, self::LATER_MAX );
		$id             = array_shift( $state['later'] );
		if ( null === $id ) {
			return $state;
		}
		$stored = self::replace( $id, $wild[ $id ] ?? array( 'id' => $id ) );
		if ( null === $stored ) {
			$state['later'][] = $id;
		}
		$state['replaced'] += (int) $stored;
		return $state;
	}

	/**
	 * Ids of every card a page can show: the indexed renders (tokens too) and the constructed library.
	 *
	 * @param array<string, array<string, mixed>> $wild Cards by id.
	 * @return string[]
	 */
	private static function ids( array $wild ): array {
		$file  = __DIR__ . '/renders.json';
		$index = is_readable( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : array(); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bundled local JSON only.
		$ids   = array_map( 'strval', array_keys( ( is_array( $index ) ? $index : array() ) + $wild ) );
		sort( $ids, SORT_STRING );
		return array_values( array_filter( $ids, static fn( string $id ): bool => 1 === preg_match( '/^[A-Za-z0-9_]{2,40}$/D', $id ) ) );
	}

	/**
	 * Replace the opaque pictures of one card.
	 *
	 * @param string               $id   Card id.
	 * @param array<string, mixed> $card Card row.
	 * @return int|null Pictures replaced, or null when none fits and a server did not answer.
	 */
	private static function replace( string $id, array $card ): ?int {
		$opaque = array();
		foreach ( HS_Card_Library_Art::card_keys( $id, $card ) as $key ) {
			$file = HS_Card_Library_Art::path( $key );
			if ( '' === $file || ! is_file( $file ) || is_file( HS_Card_Library_Art::path( $key, true ) ) ) {
				continue;
			}
			$body = file_get_contents( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A picture of the library's uploads folder.
			if ( is_string( $body ) && self::opaque( $body ) ) {
				$opaque[] = $key;
			}
		}
		if ( array() === $opaque ) {
			return 0;
		}
		$silent = false;
		foreach ( self::better( $id ) as $url ) {
			$body = HS_Card_Library_Art_Files::download( array( $id => $url ), array( (string) wp_parse_url( $url, PHP_URL_HOST ) ) )[ $id ];
			if ( '' === $body || self::opaque( $body ) ) {
				$silent = $silent || '' === $body;
				continue;
			}
			$replaced = 0;
			foreach ( $opaque as $key ) {
				$replaced += (int) HS_Card_Library_Art_Files::store( HS_Card_Library_Art::path( $key, true ), $body, null );
			}
			return $replaced;
		}
		return $silent ? null : 0;
	}
}
