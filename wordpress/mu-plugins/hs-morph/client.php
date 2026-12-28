<?php
/**
 * Morph: client of the local archetype service.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Asks the loopback service which archetype a deck code is. Never called while a public page is rendered.
 *
 * @phpstan-type Answer array{archetype: string, label: string, class: string, format: string, source: string, confidence: string}
 */
final class HS_Morph_Client {

	/** Off switch: any non-empty value stops requests and hides everything learned from them. */
	public const DISABLED = 'hs_morph_disabled';

	/** Set for a minute after a failure, so a broken service costs one timeout and not one per deck. */
	public const DOWN = 'hs_morph_down';

	/** Time of the last answer, and time and reason of the last failure. Kept without a term: a dead service must be seen. */
	public const LAST_OK    = 'hs_morph_last_ok';
	public const LAST_ERROR = 'hs_morph_last_error';

	private const DEFAULT_URL  = 'http://127.0.0.1:18096';
	private const PAUSE        = 60;
	private const NOTE_EVERY   = 300;
	private const MAX_CODES    = 100;
	private const MAX_CODE     = 1000;
	private const MAX_REQUEST  = 60000;
	private const MAX_RESPONSE = 1048576;

	/** A deck of the game itself: any revision of the service can read it. */
	private const PROBE = 'AAECAea5AwSongbDgweD2gfziQgN4fgF0J4G3v8G/oMHqocHtpcHzpsHm7AHlb8Ht+EH1+kHvoEI+4kIAAA=';

	private const FORMATS    = array( 'standard', 'wild', 'classic', 'twist' );
	private const SOURCES    = array( 'rule', 'similar', 'unknown', 'outdated' );
	private const CONFIDENCE = array( 'high', 'medium', 'low', 'none' );

	/** Whether the switch is on. */
	public static function disabled(): bool {
		return (bool) get_option( self::DISABLED );
	}

	/**
	 * Requests are made by cron, WP-CLI, and a signed-in user saving a deck through wp-admin or REST.
	 */
	public static function allowed(): bool {
		if ( self::disabled() || '' === self::url() ) {
			return false;
		}
		if ( wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return true;
		}
		$writes = in_array( $_SERVER['REQUEST_METHOD'] ?? '', array( 'POST', 'PUT', 'PATCH' ), true );
		return $writes && ( is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) && is_user_logged_in();
	}

	/**
	 * Deck code inside a stored field, which may be the game's multi-line export with # comments.
	 *
	 * @param mixed $raw Stored text.
	 * @return string One clean code or ''.
	 */
	public static function code( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}
		foreach ( array_merge( array( $raw ), (array) preg_split( '/\R+/', $raw ) ) as $line ) {
			$line = (string) preg_replace( '/\s+/', '', (string) $line );
			if ( strlen( $line ) <= self::MAX_CODE && 1 === preg_match( '~^AA[A-Za-z0-9+/]{8,}={0,2}$~D', $line ) ) {
				return $line;
			}
		}
		return '';
	}

	/**
	 * Answers for deck codes. A code the service cannot read is answered with the source "invalid".
	 *
	 * @param string[] $codes   Clean deck codes.
	 * @param int      $timeout Seconds for one request.
	 * @param int      $budget  Seconds for all requests together.
	 * @return array{complete: bool, answers: array<string, Answer>} Incomplete when the service did not answer everything.
	 */
	public static function detect( array $codes, int $timeout = 2, int $budget = 10 ): array {
		$codes   = array_values( array_unique( array_filter( array_map( array( self::class, 'code' ), $codes ) ) ) );
		$answers = array();
		if ( array() === $codes ) {
			return array(
				'complete' => true,
				'answers'  => $answers,
			);
		}
		$failed = array(
			'complete' => false,
			'answers'  => $answers,
		);
		if ( ! self::allowed() || false !== get_transient( self::DOWN ) ) {
			return $failed;
		}
		$deadline = time() + $budget;
		foreach ( self::batches( $codes ) as $batch ) {
			if ( time() > $deadline ) {
				$failed['answers'] = $answers;
				return $failed;
			}
			$result = self::ask( $batch, $timeout );
			if ( is_string( $result ) ) {
				self::note( $result, count( $batch ) );
				$failed['answers'] = $answers;
				return $failed;
			}
			self::note( 'ok', count( $batch ) );
			$answers += $result;
		}
		return array(
			'complete' => true,
			'answers'  => $answers,
		);
	}

	/**
	 * Ask the service now, also during the pause after a failure.
	 *
	 * @return string "ok", "disabled", or the reason of the failure.
	 */
	public static function ping(): string {
		if ( ! self::allowed() ) {
			return 'disabled';
		}
		$result = self::ask( array( self::PROBE ), 5 );
		$reason = is_string( $result ) ? $result : ( '' === $result[ self::PROBE ]['class'] ? 'malformed' : 'ok' );
		self::note( $reason, 1 );
		return $reason;
	}

	/**
	 * Last answer and last failure.
	 *
	 * @return array{ok: int, error: int, reason: string} Times, 0 for never.
	 */
	public static function health(): array {
		$error = get_option( self::LAST_ERROR );
		return array(
			'ok'     => (int) get_option( self::LAST_OK ),
			'error'  => is_array( $error ) ? (int) ( $error['time'] ?? 0 ) : 0,
			'reason' => is_array( $error ) ? (string) ( $error['reason'] ?? '' ) : '',
		);
	}

	/**
	 * Report the outcome of a request. An answer is written down once in five minutes, or right after a failure.
	 *
	 * @param string $outcome "ok" or the reason of the failure.
	 * @param int    $codes   Codes in the request.
	 */
	private static function note( string $outcome, int $codes ): void {
		$now = time();
		if ( 'ok' !== $outcome ) {
			set_transient( self::DOWN, $outcome, self::PAUSE );
			update_option(
				self::LAST_ERROR,
				array(
					'time'   => $now,
					'reason' => $outcome,
				),
				false
			);
		} else {
			$health = self::health();
			if ( $health['ok'] <= $health['error'] || $now - $health['ok'] >= self::NOTE_EVERY ) {
				update_option( self::LAST_OK, $now, false );
			}
		}
		do_action( 'hs_morph_result', $outcome, $codes );
	}

	/**
	 * Whether an answer names the archetype well enough to use.
	 *
	 * @param array<string, string>|null $answer Answer.
	 */
	public static function usable( ?array $answer ): bool {
		return null !== $answer && '' !== $answer['archetype']
			&& in_array( $answer['source'], array( 'rule', 'similar' ), true )
			&& in_array( $answer['confidence'], array( 'high', 'medium' ), true );
	}

	/** Address of the service; only plain HTTP on this machine is accepted. */
	private static function url(): string {
		$url   = defined( 'HS_MORPH_URL' ) ? rtrim( (string) constant( 'HS_MORPH_URL' ), '/' ) : self::DEFAULT_URL;
		$valid = 1 === preg_match( '~^http://(?:127\.0\.0\.1|localhost|\[::1\]):([1-9][0-9]{1,4})$~D', $url, $match );
		return $valid && (int) $match[1] <= 65535 ? $url : '';
	}

	/**
	 * Split codes by both limits of the service: their number and the size of the request.
	 *
	 * @param array $codes Clean codes.
	 * @phpstan-param list<string> $codes
	 * @return list<list<string>>
	 */
	private static function batches( array $codes ): array {
		$batches = array();
		$batch   = array();
		$size    = 0;
		foreach ( $codes as $code ) {
			// The slash of base64 is escaped in JSON, so a code can take twice its length.
			$length = 2 * strlen( $code ) + 3;
			if ( $batch && ( count( $batch ) >= self::MAX_CODES || $size + $length > self::MAX_REQUEST ) ) {
				$batches[] = $batch;
				$batch     = array();
				$size      = 0;
			}
			$batch[] = $code;
			$size   += $length;
		}
		if ( $batch ) {
			$batches[] = $batch;
		}
		return $batches;
	}

	/**
	 * One request.
	 *
	 * @param array $codes   Codes of one batch.
	 * @phpstan-param list<string> $codes
	 * @param int   $timeout Seconds.
	 * @return array<string, Answer>|string Answers by code, or the reason of the failure.
	 */
	private static function ask( array $codes, int $timeout ) {
		// wp_safe_remote_post() refuses loopback addresses; url() allows nothing but them.
		$response = wp_remote_post(
			self::url() . '/detect',
			array(
				'timeout'             => max( 1, min( 10, $timeout ) ),
				'redirection'         => 0,
				'limit_response_size' => self::MAX_RESPONSE + 1,
				'headers'             => array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
				'body'                => (string) wp_json_encode( array( 'codes' => $codes ) ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return 'unavailable';
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return 'http_error';
		}
		$body = wp_remote_retrieve_body( $response );
		$data = strlen( $body ) <= self::MAX_RESPONSE ? json_decode( $body, true ) : null;
		$rows = is_array( $data ) ? ( $data['results'] ?? null ) : null;
		if ( ! is_array( $rows ) || count( $rows ) !== count( $codes ) ) {
			return 'malformed';
		}
		$answers = array();
		foreach ( array_values( $rows ) as $index => $row ) {
			$answer = is_array( $row ) ? self::answer( $row ) : null;
			if ( null === $answer ) {
				return 'malformed';
			}
			$answers[ $codes[ $index ] ] = $answer;
		}
		return $answers;
	}

	/**
	 * Keep only the checked fields of one result.
	 *
	 * @param array<mixed> $row Result.
	 * @return Answer|null Null for a result outside the contract.
	 */
	private static function answer( array $row ): ?array {
		$answer = array(
			'archetype'  => '',
			'label'      => '',
			'class'      => '',
			'format'     => '',
			'source'     => 'invalid',
			'confidence' => 'none',
		);
		if ( isset( $row['error'] ) ) {
			return $answer;
		}
		$format     = $row['format'] ?? null;
		$source     = $row['source'] ?? null;
		$confidence = $row['confidence'] ?? null;
		if ( ! in_array( $format, self::FORMATS, true ) || ! in_array( $source, self::SOURCES, true ) || ! in_array( $confidence, self::CONFIDENCE, true ) ) {
			return null;
		}
		$name = $row['archetype'] ?? '';
		if ( ! is_string( $name ) || ( '' !== $name && 1 !== preg_match( "~^['A-Za-z0-9][A-Za-z0-9 '.,:&!/-]{1,79}$~D", $name ) ) ) {
			return null;
		}
		$label = is_string( $row['archetype_ru'] ?? null ) ? trim( wp_strip_all_tags( $row['archetype_ru'] ) ) : '';
		$class = is_string( $row['hero_class'] ?? null ) ? (string) preg_replace( '/[^a-z]/', '', strtolower( $row['hero_class'] ) ) : '';
		return array(
			'archetype'  => $name,
			'label'      => mb_strlen( $label ) <= 80 ? $label : '',
			'class'      => substr( $class, 0, 20 ),
			'format'     => (string) $format,
			'source'     => (string) $source,
			'confidence' => (string) $confidence,
		);
	}
}
