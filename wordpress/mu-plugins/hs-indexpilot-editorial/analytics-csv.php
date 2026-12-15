<?php
/**
 * Local IndexPilot snapshots. No original query text leaves the parser.
 *
 * @package HS_Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Parse a complete batch before changing the option.
 *
 * @phpstan-type Slice array{source:string,date:string,version:string,country:string,device:string,page:string,rows:array<string,array{clicks:int,impressions:int}|array{state:string,url:string,visits:int}>}
 */
final class HS_IndexPilot_Analytics_CSV {
	public const SEARCH = array(
		'gsc'    => 'Google Search Console',
		'yandex' => 'Яндекс Вебмастер',
	);
	public const GEO    = array(
		'alice'      => 'Алиса',
		'chatgpt'    => 'ChatGPT',
		'gemini'     => 'Gemini',
		'perplexity' => 'Perplexity',
	);

	private const HEADERS = array(
		'query'       => array( 'запрос', 'запросы', 'поисковый запрос', 'популярные запросы', 'топ запросов', 'query', 'top queries' ),
		'clicks'      => array( 'клики', 'кликов', 'clicks' ),
		'impressions' => array( 'показы', 'показов', 'impressions' ),
		'date'        => array( 'дата', 'date' ),
		'country'     => array( 'страна', 'регион', 'country', 'region' ),
		'device'      => array( 'устройство', 'device' ),
		'page'        => array( 'страница', 'url', 'page', 'url страницы' ),
		'question'    => array( 'вопрос' ),
		'state'       => array( 'статус' ),
		'citation'    => array( 'цитата' ),
		'visits'      => array( 'переходы' ),
	);

	/**
	 * Read one CSV line per record. Accept a short report preamble.
	 *
	 * @param string $csv CSV text.
	 * @param string $source Selected provider.
	 * @param string $date Snapshot date when rows are undated.
	 * @param string $version Markup version.
	 * @return array<string,Slice>
	 * @throws InvalidArgumentException Invalid batch.
	 */
	public static function parse( string $csv, string $source, string $date, string $version ): array {
		$search = isset( self::SEARCH[ $source ] );
		if ( ! ( $search || isset( self::GEO[ $source ] ) ) || ! preg_match( '/^[a-zA-Z0-9._-]{1,48}$/D', $version ) ) {
			throw new InvalidArgumentException( 'Проверьте источник и версию разметки.' );
		}
		if ( strlen( $csv ) > 4194304 || substr_count( $csv, "\n" ) > 10004 ) {
			throw new InvalidArgumentException( 'Сократите CSV до 4 МиБ и 10 000 строк.' );
		}
		$lines                               = explode( "\n", str_replace( "\r\n", "\n", $csv ) );
		$required                            = $search ? array( 'query', 'impressions', 'clicks' ) : array( 'question', 'state', 'citation', 'visits' );
		list( $start, $separator, $columns ) = self::header( $lines, $required );
		$batch                               = array();
		$salt                                = wp_salt( 'auth' );
		foreach ( $lines as $offset => $line ) {
			if ( $offset <= $start || '' === trim( $line ) ) {
				continue;
			}
			try {
				$fields = self::fields( $line, $separator, $columns );
				$slice  = self::slice( $source, $date, $version, $fields );
				if ( $offset - $start > 10000 ) {
					throw new InvalidArgumentException();
				}
				self::insert( $batch, $slice, $search ? self::query( $fields, $salt ) : self::observation( $fields ) );
			} catch ( InvalidArgumentException $exception ) {
				throw new InvalidArgumentException( 'Проверьте поля и уникальность записи в строке ' . absint( $offset + 1 ) . '.' );
			}
		}
		if ( ! $batch ) {
			throw new InvalidArgumentException( 'В CSV нет записей.' );
		}
		return $batch;
	}

	/**
	 * Enforce one observation per identity in the incoming batch.
	 *
	 * @param array<string,Slice>                                                                       $batch Current batch.
	 * @param array{source:string,date:string,version:string,country:string,device:string,page:string}  $slice Dimensions.
	 * @param array{string,array{clicks:int,impressions:int}|array{state:string,url:string,visits:int}} $record Identity and metrics.
	 * @throws InvalidArgumentException Duplicate record.
	 */
	private static function insert( array &$batch, array $slice, array $record ): void {
		$key                  = hash( 'sha256', implode( '|', $slice ) );
		list( $id, $metrics ) = $record;
		if ( isset( $batch[ $key ]['rows'][ $id ] ) ) {
			throw new InvalidArgumentException();
		}
		$batch[ $key ]              ??= $slice + array( 'rows' => array() );
		$batch[ $key ]['rows'][ $id ] = $metrics;
	}

	/**
	 * Find the first matching header, retaining ignored column offsets.
	 *
	 * @param string[] $lines CSV lines.
	 * @param string[] $required Required fields.
	 * @return array{int,string,array<int,string>}
	 * @throws InvalidArgumentException Unknown or ambiguous columns.
	 */
	private static function header( array $lines, array $required ): array {
		foreach ( array_slice( $lines, 0, 4 ) as $index => $line ) {
			if ( strlen( $line ) > 8192 ) {
				break;
			}
			foreach ( array( ',', ';' ) as $separator ) {
				$columns = array_map( array( self::class, 'column' ), str_getcsv( $line, $separator, '"', '' ) );
				if ( ! array_diff( $required, $columns ) ) {
					$known = array_filter( $columns );
					if ( count( array_unique( $known ) ) !== count( $known ) ) {
						throw new InvalidArgumentException( 'Удалите повторяющиеся столбцы.' );
					}
					return array( $index, $separator, $columns );
				}
			}
		}
		throw new InvalidArgumentException( 'Проверьте заголовок CSV в первых четырёх строках и выбранный источник.' );
	}

	/**
	 * Normalize Russian and English headers.
	 *
	 * @param string|null $name Raw label.
	 */
	private static function column( ?string $name ): string {
		$label = mb_strtolower( trim( str_replace( "\u{feff}", '', (string) $name ) ), 'UTF-8' );
		foreach ( self::HEADERS as $field => $names ) {
			if ( in_array( $label, $names, true ) ) {
				return $field;
			}
		}
		return '';
	}

	/**
	 * Reject malformed quoting instead of silently consuming subsequent fields.
	 *
	 * @param string   $line Data line.
	 * @param string   $separator Delimiter.
	 * @param string[] $columns Parsed header.
	 * @return array<string,string>
	 * @throws InvalidArgumentException Bad CSV.
	 */
	private static function fields( string $line, string $separator, array $columns ): array {
		if ( strlen( $line ) > 8192 || ! preg_match( '/^(?:"(?:[^"]++|"")*"|[^"' . $separator . ']*)(?:' . $separator . '(?:"(?:[^"]++|"")*"|[^"' . $separator . ']*))*$/D', $line ) ) {
			throw new InvalidArgumentException();
		}
		$cells = str_getcsv( $line, $separator, '"', '' );
		if ( count( $cells ) !== count( $columns ) ) {
			throw new InvalidArgumentException();
		}
		return array_combine( $columns, array_map( static fn( $cell ) => trim( (string) $cell ), $cells ) );
	}

	/**
	 * Separate domain and page totals, dates, devices and countries.
	 *
	 * @param string   $source Provider.
	 * @param string   $date Snapshot date.
	 * @param string   $version Markup version.
	 * @param string[] $fields Parsed row.
	 * @return array{source:string,date:string,version:string,country:string,device:string,page:string}
	 * @throws InvalidArgumentException Invalid dimension.
	 */
	private static function slice( string $source, string $date, string $version, array $fields ): array {
		$date    = $fields['date'] ?? $date;
		$country = $fields['country'] ?? '';
		$device  = $fields['device'] ?? '';
		$page    = self::url( $fields['page'] ?? '' );
		if ( ! preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/D', $date, $parts ) || ! checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] ) ) {
			throw new InvalidArgumentException();
		}
		foreach ( array( $device, $country ) as $dimension ) {
			if ( ! preg_match( '/^[\p{L} .()_-]{0,64}$/uD', $dimension ) ) {
				throw new InvalidArgumentException();
			}
		}
		return compact( 'source', 'date', 'version', 'country', 'device', 'page' );
	}

	/**
	 * Only public site paths without parameters or fragments.
	 *
	 * @param string $url Supplied page or citation.
	 * @throws InvalidArgumentException Invalid URL.
	 */
	private static function url( string $url ): string {
		if ( '' !== $url && ! preg_match( '~^https://hs-manacost\.ru/[\p{L}0-9./_-]{0,384}$~uD', $url ) ) {
			throw new InvalidArgumentException();
		}
		return $url;
	}

	/**
	 * Read integers with optional thousands separators.
	 *
	 * @param string $value Raw metric.
	 * @throws InvalidArgumentException Invalid number.
	 */
	private static function metric( string $value ): int {
		$value = str_replace( array( "\u{a0}", "\u{202f}" ), ' ', $value );
		if ( ! preg_match( '/^(?:[0-9]{1,9}|[0-9]{1,3}(?: [0-9]{3}){1,2})$/D', $value ) ) {
			throw new InvalidArgumentException();
		}
		return (int) str_replace( ' ', '', $value );
	}

	/**
	 * Keep a keyed identifier for corrections and replays.
	 *
	 * @param string[] $fields Search row.
	 * @param string   $salt Site key.
	 * @return array{string,array{clicks:int,impressions:int}}
	 * @throws InvalidArgumentException Empty or oversized query.
	 */
	private static function query( array $fields, string $salt ): array {
		$query = mb_strtolower( $fields['query'], 'UTF-8' );
		if ( '' === $query || mb_strlen( $query, 'UTF-8' ) > 512 ) {
			throw new InvalidArgumentException();
		}
		return array(
			hash_hmac( 'sha256', $query, $salt ),
			array(
				'clicks'      => self::metric( $fields['clicks'] ),
				'impressions' => self::metric( $fields['impressions'] ),
			),
		);
	}

	/**
	 * One observation per fixed question code and slice.
	 *
	 * @param string[] $fields GEO row.
	 * @return array{string,array{state:string,url:string,visits:int}}
	 * @throws InvalidArgumentException Inconsistent observation.
	 */
	private static function observation( array $fields ): array {
		$state  = $fields['state'];
		$url    = self::url( $fields['citation'] );
		$visits = self::metric( $fields['visits'] );
		if ( ! preg_match( '/^[a-z][a-z0-9_-]{0,39}$/D', $fields['question'] )
			|| ! in_array( $state, array( 'нет', 'ответ', 'упоминание', 'цитата' ), true )
			|| ( 'цитата' === $state ) !== ( '' !== $url )
			|| ( $visits && ! $url ) ) {
			throw new InvalidArgumentException();
		}
		return array( $fields['question'], compact( 'state', 'url', 'visits' ) );
	}
}
