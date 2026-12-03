<?php
/**
 * Advertising slots: creative storage, validation and scheduling state.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * One option holds the current creative of every slot plus a bounded archive,
 * so the public render path reads a single autoloaded value.
 *
 * Demo creatives of the trial page carry a bundled picture in `src` instead of an attachment.
 *
 * @phpstan-type Creative array{id: int, slot: string, enabled: bool, advertiser: string, erid: string, link: string, image_id: int, alt: string, title: string, text: string, cta: string, code: string, starts: int, ends: int, created: int, updated: int, src?: string, src_compact?: string}
 * @phpstan-type Store array{next_id: int, slots: array<string, Creative>}
 */
final class HS_Ad_Slots_Model {

	public const OPTION         = 'hs_ad_slots';
	public const ARCHIVE_OPTION = 'hs_ad_slots_archive';
	public const CAP            = 'manage_options';
	public const ARCHIVE_MAX    = 200;
	public const ROTATION       = 'hs_ad_slots_rotation';
	public const ENDING_DAYS    = 3;

	/** Text fields and their maximum lengths. */
	public const LIMITS = array(
		'advertiser' => 80,
		'erid'       => 40,
		'link'       => 500,
		'alt'        => 120,
		'title'      => 80,
		'text'       => 200,
		'cta'        => 24,
		'code'       => 32,
	);

	/** Fields that, when changed, start a new campaign with its own statistics. */
	private const IDENTITY = array( 'link', 'image_id' );

	/**
	 * Raw option the memoized store was built from.
	 *
	 * @var array<mixed>|null
	 */
	private static ?array $memo_raw = null;

	/**
	 * Normalized store for the current request.
	 *
	 * @var array{next_id: int, slots: array<string, array<string, mixed>>}|null
	 * @phpstan-var Store|null
	 */
	private static ?array $memo = null;

	/**
	 * Stored data with safe defaults.
	 *
	 * @return Store
	 */
	public static function store(): array {
		$raw = get_option( self::OPTION, array() );
		$raw = is_array( $raw ) ? $raw : array();
		if ( null !== self::$memo && $raw === self::$memo_raw ) {
			return self::$memo;
		}
		$slots = array();
		foreach ( (array) ( $raw['slots'] ?? array() ) as $key => $creative ) {
			if ( is_string( $key ) && is_array( $creative ) && null !== HS_Ad_Slots_Catalog::get( $key ) ) {
				$slots[ $key ] = self::normalize( $creative, $key );
			}
		}
		self::$memo_raw = $raw;
		self::$memo     = array(
			'next_id' => max( 1, (int) ( $raw['next_id'] ?? 1 ) ),
			'slots'   => $slots,
		);
		return self::$memo;
	}

	/**
	 * Earlier creatives, oldest first; kept out of autoload because pages never read them.
	 *
	 * @return list<Creative>
	 */
	public static function archived(): array {
		$raw = get_option( self::ARCHIVE_OPTION, array() );
		$out = array();
		foreach ( is_array( $raw ) ? $raw : array() as $creative ) {
			if ( is_array( $creative ) ) {
				$out[] = self::normalize( $creative, (string) ( $creative['slot'] ?? '' ) );
			}
		}
		return $out;
	}

	/**
	 * Current creative of a slot, whatever its state.
	 *
	 * @param string $slot Slot key.
	 * @return Creative|null
	 */
	public static function current( string $slot ): ?array {
		return self::store()['slots'][ $slot ] ?? null;
	}

	/**
	 * Creative shown right now in a wired slot.
	 *
	 * @param string   $slot Slot key.
	 * @param int|null $now  Unix time.
	 * @return Creative|null
	 */
	public static function live( string $slot, ?int $now = null ): ?array {
		$def      = HS_Ad_Slots_Catalog::get( $slot );
		$creative = self::current( $slot );
		if ( null === $def || ! $def['wired'] || null === $creative ) {
			return null;
		}
		return 'live' === self::state( $creative, $now ) ? $creative : null;
	}

	/**
	 * Finds a creative by id among current slots and the archive.
	 *
	 * @param int $id Creative id.
	 * @return Creative|null
	 */
	public static function find( int $id ): ?array {
		if ( $id < 1 ) {
			return null;
		}
		foreach ( self::store()['slots'] as $creative ) {
			if ( $creative['id'] === $id ) {
				return $creative;
			}
		}
		foreach ( self::archived() as $creative ) {
			if ( $creative['id'] === $id ) {
				return $creative;
			}
		}
		return null;
	}

	/**
	 * Scheduling state: off, scheduled, live or ended.
	 *
	 * @param array{enabled: bool, starts: int, ends: int} $creative Creative.
	 * @param int|null                                     $now      Unix time.
	 */
	public static function state( array $creative, ?int $now = null ): string {
		$now = $now ?? time();
		if ( ! $creative['enabled'] ) {
			return 'off';
		}
		if ( $creative['starts'] > $now ) {
			return 'scheduled';
		}
		if ( $creative['ends'] > 0 && $creative['ends'] <= $now ) {
			return 'ended';
		}
		return 'live';
	}

	/**
	 * Whole days a live placement has left, or null when it has no end date
	 * or is not live; 0 means it ends within a day.
	 *
	 * @param array{enabled: bool, starts: int, ends: int} $creative Creative.
	 * @param int|null                                     $now      Unix time.
	 */
	public static function days_left( array $creative, ?int $now = null ): ?int {
		$now = $now ?? time();
		if ( 'live' !== self::state( $creative, $now ) || $creative['ends'] <= 0 ) {
			return null;
		}
		return intdiv( $creative['ends'] - $now, DAY_IN_SECONDS );
	}

	/**
	 * Saved placements that need a decision: ending within ENDING_DAYS days
	 * or already ended, keyed by slot.
	 *
	 * @param int|null $now Unix time.
	 * @return array<string, array{state: string, ends: int, days: int}>
	 */
	public static function attention( ?int $now = null ): array {
		$now  = $now ?? time();
		$list = array();
		foreach ( self::store()['slots'] as $slot => $creative ) {
			$state = self::state( $creative, $now );
			$days  = self::days_left( $creative, $now );
			if ( 'ended' === $state || ( null !== $days && $days < self::ENDING_DAYS ) ) {
				$list[ (string) $slot ] = array(
					'state' => 'ended' === $state ? 'ended' : 'ending',
					'ends'  => $creative['ends'],
					'days'  => $days ?? 0,
				);
			}
		}
		return $list;
	}

	/**
	 * Saves a validated creative; a new link or image starts a new campaign.
	 *
	 * @param string               $slot Slot key.
	 * @param array<string, mixed> $data Validated creative.
	 * @phpstan-param Creative $data
	 * @return Creative Saved creative with its id.
	 */
	public static function save( string $slot, array $data ): array {
		$store   = self::store();
		$current = $store['slots'][ $slot ] ?? null;
		$now     = time();
		if ( null !== $current && self::same_campaign( $current, $data ) ) {
			$data['id']      = $current['id'];
			$data['created'] = $current['created'];
		} else {
			if ( null !== $current ) {
				self::archive( $current );
			}
			$data['id']       = $store['next_id'];
			$data['created']  = $now;
			$store['next_id'] = $data['id'] + 1;
		}
		$data['slot']            = $slot;
		$data['updated']         = $now;
		$store['slots'][ $slot ] = $data;
		self::write( $store );
		return $data;
	}

	/**
	 * Removes the creative from a slot and keeps it in the archive for statistics.
	 *
	 * @param string $slot Slot key.
	 */
	public static function remove( string $slot ): bool {
		$store = self::store();
		if ( ! isset( $store['slots'][ $slot ] ) ) {
			return false;
		}
		self::archive( $store['slots'][ $slot ] );
		unset( $store['slots'][ $slot ] );
		self::write( $store );
		return true;
	}

	/**
	 * Earlier creatives of one slot, newest first.
	 *
	 * @param string $slot Slot key.
	 * @return list<Creative>
	 */
	public static function history( string $slot ): array {
		$items = array_values( array_filter( self::archived(), static fn( array $c ): bool => $c['slot'] === $slot ) );
		return array_reverse( $items );
	}

	/**
	 * Validates raw form input for one slot.
	 *
	 * @param string $slot Slot key.
	 * @param mixed  $raw  Unslashed form values.
	 * @return array{data: Creative, errors: array<string, string>, input: array<string, string>}
	 */
	public static function sanitize( string $slot, $raw ): array {
		$raw   = is_array( $raw ) ? $raw : array();
		$input = array();
		foreach ( array_merge( array_keys( self::LIMITS ), array( 'image_id', 'starts', 'ends' ) ) as $field ) {
			$input[ $field ] = is_scalar( $raw[ $field ] ?? null ) ? trim( (string) $raw[ $field ] ) : '';
		}
		$input['enabled'] = empty( $raw['enabled'] ) ? '' : '1';

		$data = self::normalize(
			array(
				'enabled'    => '1' === $input['enabled'],
				// The admin asks only for the link; the site name shown in the lists comes from it.
				'advertiser' => self::site_name( self::url( $input['link'] ) ),
				'erid'       => '',
				'link'       => self::url( $input['link'] ),
				'image_id'   => absint( $input['image_id'] ),
				'alt'        => self::text( $input['alt'], self::LIMITS['alt'] ),
				'title'      => self::text( $input['title'], self::LIMITS['title'] ),
				'text'       => self::text( $input['text'], self::LIMITS['text'] ),
				'cta'        => self::text( $input['cta'], self::LIMITS['cta'] ),
				'code'       => self::text( $input['code'], self::LIMITS['code'] ),
				'starts'     => self::time( $input['starts'] ),
				'ends'       => self::time( $input['ends'] ),
			),
			$slot
		);
		return array(
			'data'   => $data,
			'errors' => self::errors( $slot, $data, $input ),
			'input'  => $input,
		);
	}

	/**
	 * Converts a stored timestamp to the value of a datetime-local field.
	 *
	 * @param int $time Unix time or 0.
	 */
	public static function field_time( int $time ): string {
		return $time > 0 ? ( new DateTimeImmutable( '@' . $time ) )->setTimezone( wp_timezone() )->format( 'Y-m-d\TH:i' ) : '';
	}

	/**
	 * Field errors for one creative.
	 *
	 * @param string                $slot  Slot key.
	 * @param array<string, mixed>  $data  Normalized creative.
	 * @phpstan-param Creative $data
	 * @param array<string, string> $input Raw input.
	 * @return array<string, string>
	 */
	private static function errors( string $slot, array $data, array $input ): array {
		$def    = HS_Ad_Slots_Catalog::get( $slot );
		$kind   = null === $def ? '' : $def['kind'];
		$errors = array();
		if ( null === $def ) {
			$errors['slot'] = 'Такого рекламного места нет.';
		}
		if ( '' === $data['link'] ) {
			$errors['link'] = 'Укажите ссылку, которая начинается с https:// или http://.';
		}
		// A place with a built-in partner keeps its current picture when none is chosen.
		$image_optional = HS_Ad_Slots_Catalog::builtin( $slot ) && 0 === $data['image_id'];
		if ( in_array( $kind, array( 'banner', 'card' ), true ) && ! $image_optional && ! self::is_image( $data['image_id'] ) ) {
			$errors['image_id'] = 'Выберите картинку в медиатеке.';
		}
		if ( in_array( $kind, array( 'line', 'tip' ), true ) && '' === $data['text'] ) {
			$errors['text'] = 'line' === $kind ? 'Напишите текст строки, например «Раздел при поддержке …».' : 'Напишите текст совета.';
		}
		if ( in_array( $kind, array( 'promo', 'sticky', 'tip' ), true ) && '' === $data['title'] ) {
			$errors['title'] = 'Напишите заголовок.';
		}
		if ( 'promo' === $kind && '' === $data['code'] ) {
			$errors['code'] = 'Укажите промокод.';
		}
		$errors += self::date_errors( $data, $input );
		return $errors;
	}

	/**
	 * Date field errors.
	 *
	 * @param array<string, mixed>  $data  Normalized creative.
	 * @phpstan-param Creative $data
	 * @param array<string, string> $input Raw input.
	 * @return array<string, string>
	 */
	private static function date_errors( array $data, array $input ): array {
		$errors = array();
		foreach ( array( 'starts', 'ends' ) as $field ) {
			if ( '' !== $input[ $field ] && 0 === $data[ $field ] ) {
				$errors[ $field ] = 'Дата не распознана: выберите её в календаре.';
			}
		}
		if ( ! isset( $errors['ends'] ) && $data['ends'] > 0 && $data['ends'] <= $data['starts'] ) {
			$errors['ends'] = 'Окончание должно быть позже начала.';
		}
		return $errors;
	}

	/**
	 * Fills every field with a typed value.
	 *
	 * @param array<string, mixed> $raw  Stored or validated values.
	 * @param string               $slot Slot key.
	 * @return Creative
	 */
	private static function normalize( array $raw, string $slot ): array {
		$out = array(
			'id'       => (int) ( $raw['id'] ?? 0 ),
			'slot'     => $slot,
			'enabled'  => ! empty( $raw['enabled'] ),
			'image_id' => (int) ( $raw['image_id'] ?? 0 ),
			'starts'   => (int) ( $raw['starts'] ?? 0 ),
			'ends'     => (int) ( $raw['ends'] ?? 0 ),
			'created'  => (int) ( $raw['created'] ?? 0 ),
			'updated'  => (int) ( $raw['updated'] ?? 0 ),
		);
		foreach ( array_keys( self::LIMITS ) as $field ) {
			$out[ $field ] = is_scalar( $raw[ $field ] ?? null ) ? (string) $raw[ $field ] : '';
		}
		return $out;
	}

	/**
	 * Whether two creatives belong to the same campaign.
	 *
	 * @param array<string, mixed> $a First.
	 * @phpstan-param Creative $a
	 * @param array<string, mixed> $b Second.
	 * @phpstan-param Creative $b
	 */
	private static function same_campaign( array $a, array $b ): bool {
		foreach ( self::IDENTITY as $field ) {
			if ( $a[ $field ] !== $b[ $field ] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Appends a creative leaving its slot to the bounded archive.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function archive( array $creative ): void {
		$archive   = self::archived();
		$archive[] = $creative;
		update_option( self::ARCHIVE_OPTION, array_slice( $archive, -self::ARCHIVE_MAX ), false );
	}

	/**
	 * Persists the store; autoloaded because every public page reads it.
	 *
	 * @param array<string, mixed> $store Store.
	 * @phpstan-param Store $store
	 */
	private static function write( array $store ): void {
		update_option( self::OPTION, $store, true );
	}

	/**
	 * Single-line plain text.
	 *
	 * @param string $value Raw value.
	 * @param int    $limit Max characters.
	 */
	private static function text( string $value, int $limit ): string {
		return mb_substr( sanitize_text_field( $value ), 0, $limit );
	}

	/**
	 * Absolute http(s) URL or ''.
	 *
	 * @param string $value Raw value.
	 */
	private static function url( string $value ): string {
		$value  = trim( $value );
		$scheme = strtolower( (string) wp_parse_url( $value, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $value, PHP_URL_HOST );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || strlen( $value ) > self::LIMITS['link'] ) {
			return '';
		}
		return esc_url_raw( $value, array( 'http', 'https' ) );
	}

	/** Seconds each header slide stays on screen. */
	public static function rotation(): int {
		$seconds = (int) get_option( self::ROTATION, 6 );
		return max( 3, min( 30, $seconds ) );
	}

	/**
	 * Stores how long each header slide stays on screen.
	 *
	 * @param int $seconds Seconds, kept within 3–30.
	 */
	public static function save_rotation( int $seconds ): int {
		$seconds = max( 3, min( 30, $seconds ) );
		update_option( self::ROTATION, $seconds, true );
		return $seconds;
	}

	/**
	 * Short site name of a link: «playerok.com» for https://www.playerok.com/x.
	 *
	 * @param string $url Absolute URL or ''.
	 */
	public static function site_name( string $url ): string {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		return mb_substr( (string) preg_replace( '/^www\./', '', $host ), 0, self::LIMITS['advertiser'] );
	}

	/**
	 * Parses a datetime-local value in the site time zone.
	 *
	 * @param string $value Y-m-d\TH:i.
	 */
	private static function time( string $value ): int {
		if ( '' === $value ) {
			return 0;
		}
		$date = DateTimeImmutable::createFromFormat( '!Y-m-d\TH:i', $value, wp_timezone() );
		return false === $date ? 0 : $date->getTimestamp();
	}

	/**
	 * Whether the attachment is an image.
	 *
	 * @param int $id Attachment id.
	 */
	private static function is_image( int $id ): bool {
		return $id > 0 && wp_attachment_is_image( $id );
	}
}
