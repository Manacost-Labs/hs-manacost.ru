<?php
/**
 * Feedback: storage table, public intake endpoint, anti-spam, retention and the optional e-mail alert.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns the feedback records. Messages and contacts live only in this table; the alert e-mail carries none of them.
 */
final class HS_Feedback {
	use HS_Feedback_Records;
	use HS_Feedback_Rate;

	public const TABLE         = 'hs_feedback';
	public const SCHEMA        = '1';
	public const SCHEMA_OPTION = 'hs_feedback_schema';
	public const NOTIFY_OPTION = 'hs_feedback_notify_email';
	public const CAP           = 'manage_hs_feedback';
	public const ADMIN_PAGE    = 'hs-feedback';
	public const REST_NS       = 'hs-feedback/v1';
	public const REST_ROUTE    = '/messages';
	public const CRON          = 'hs_feedback_daily';
	public const CONSENT       = 'v1-2026-12-02';

	/** Days a message is kept; spam is removed sooner. Attachments: HS_Feedback_Files::RETENTION_DAYS. */
	public const RETENTION_DAYS = 365;
	public const SPAM_DAYS      = 30;

	/** Messages accepted from one address per hour; the same text again within 10 minutes is a duplicate. */
	public const RATE_LIMIT      = 5;
	public const DUPLICATE_MIN   = 10;
	public const MIN_FILL_MS     = 3000;
	private const RATE_TRANSIENT = 'hs_feedback_rate_';

	/** Kind => label. */
	public const KINDS = array(
		'bug'  => 'Ошибка',
		'idea' => 'Идея',
	);

	/** Field => maximum length in characters. */
	public const FIELDS = array(
		'title'    => 120,
		'body'     => 4000,
		'page_url' => 300,
		'telegram' => 32,
		'client'   => 400,
	);

	/** Status => label, in workflow order. */
	public const STATUSES = array(
		'new'      => 'Новое',
		'seen'     => 'Прочитано',
		'progress' => 'В работе',
		'done'     => 'Сделано',
		'declined' => 'Не будем делать',
		'spam'     => 'Спам',
	);

	/** Hook registration. */
	public static function register(): void {
		add_filter( 'user_has_cap', array( self::class, 'grant_capability' ) );
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
		add_action( 'admin_init', array( self::class, 'install' ) );
		add_action( 'admin_init', array( self::class, 'privacy_policy' ) );
		add_action( self::CRON, array( self::class, 'daily' ) );
	}

	/**
	 * Administrators read feedback; other roles need the capability granted explicitly.
	 *
	 * @param array<string, bool> $allcaps Capabilities of the user.
	 * @return array<string, bool>
	 */
	public static function grant_capability( array $allcaps ): array {
		if ( ! empty( $allcaps['manage_options'] ) ) {
			$allcaps[ self::CAP ] = true;
		}
		return $allcaps;
	}

	/** Daily cron: retention of messages and attachments. */
	public static function daily(): void {
		self::expire();
	}

	/** Table name with the site prefix. */
	public static function table(): string {
		global $wpdb;
		return $wpdb->prefix . self::TABLE;
	}

	/** Relative intake URL, so the mirror and staging post to their own host. */
	public static function endpoint(): string {
		return wp_make_link_relative( rest_url( self::REST_NS . self::REST_ROUTE ) );
	}

	/** Schema version 1: one additive table; never changes WordPress tables. */
	public static function install(): void {
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			self::create_table();
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 600, 'daily', self::CRON );
		}
	}

	/** Create or upgrade the table; the schema option is set only when the table exists. */
	private static function create_table(): bool {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$collate = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			kind varchar(10) NOT NULL DEFAULT 'bug',
			title varchar(120) NOT NULL DEFAULT '',
			body text NOT NULL,
			page_url varchar(300) NOT NULL DEFAULT '',
			telegram varchar(32) NOT NULL DEFAULT '',
			client varchar(400) NOT NULL DEFAULT '',
			files text NOT NULL,
			files_bytes bigint(20) unsigned NOT NULL DEFAULT 0,
			digest char(32) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'new',
			note text NOT NULL,
			consent varchar(40) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status,created_at),
			KEY kind (kind,created_at),
			KEY digest (digest),
			KEY created (created_at)
			) $collate;"
		);
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the owned table needs a fresh existence check.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
			return false;
		}
		update_option( self::SCHEMA_OPTION, self::SCHEMA, false );
		return true;
	}

	/** Whether the table exists; creates it on first use after a deploy. */
	private static function ready(): bool {
		return self::SCHEMA === get_option( self::SCHEMA_OPTION ) || self::create_table();
	}

	/** Public intake route. */
	public static function register_route(): void {
		register_rest_route(
			self::REST_NS,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'submit' ),
				// Public by design: anyone may report a bug. Validation, honeypot, timing and a per-address limit guard it.
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Normalize a Telegram username from «@name», «t.me/name» or a full link.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function telegram( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = trim( (string) $value );
		$value = (string) preg_replace( '#^(?:https?://)?(?:www\.)?(?:t\.me|telegram\.me)/#i', '', $value );
		return ltrim( rtrim( $value, '/' ), '@' );
	}

	/**
	 * Validate and normalize submitted fields.
	 *
	 * @param array<string, mixed> $raw   Submitted values.
	 * @param string               $agent Browser User-Agent, stored for bugs when the visitor allows it.
	 * @return array{0: array<string, string>, 1: list<string>} Clean data and the names of invalid fields.
	 */
	public static function validate( array $raw, string $agent ): array {
		$kind = is_string( $raw['kind'] ?? null ) && isset( self::KINDS[ $raw['kind'] ] ) ? $raw['kind'] : '';
		$link = is_string( $raw['page_url'] ?? null ) ? trim( $raw['page_url'] ) : '';
		// A link is checked as a URL: text sanitizing would strip its %-encoded characters.
		$url    = '' !== $link ? self::web_link( $link ) : '';
		$data   = array(
			'kind'     => $kind,
			'title'    => self::text( $raw['title'] ?? '', self::FIELDS['title'] ),
			'body'     => self::text( $raw['body'] ?? '', self::FIELDS['body'], true ),
			'page_url' => (string) $url,
			'telegram' => self::telegram( $raw['telegram'] ?? '' ),
			'client'   => 'bug' === $kind && self::checked( $raw['with_client'] ?? false ) ? self::client( $agent, $raw['screen'] ?? '' ) : '',
		);
		$errors = array_keys(
			array_filter(
				array(
					'kind'     => '' === $kind,
					'title'    => mb_strlen( $data['title'] ) < 5,
					'body'     => mb_strlen( $data['body'] ) < 10,
					'page_url' => null === $url,
					'telegram' => '' !== $data['telegram'] && ! preg_match( '/^[A-Za-z0-9_]{5,32}$/D', $data['telegram'] ),
					'agree'    => ! self::checked( $raw['agree'] ?? false ),
				)
			)
		);
		return array( $data, $errors );
	}

	/**
	 * Whether a checkbox value means «on».
	 *
	 * @param mixed $value Raw value.
	 */
	private static function checked( $value ): bool {
		return in_array( $value, array( true, 1, '1', 'on', 'true' ), true );
	}

	/**
	 * Browser and screen size for a bug report.
	 *
	 * @param string $agent  User-Agent header.
	 * @param mixed  $screen «WIDTHxHEIGHT@DPR» from the page.
	 */
	private static function client( string $agent, $screen ): string {
		$screen = is_string( $screen ) && preg_match( '/^\d{2,5}x\d{2,5}(?:@\d(?:\.\d{1,2})?)?$/D', $screen ) ? ' · экран ' . $screen : '';
		return mb_substr( trim( self::text( $agent, 300 ) . $screen ), 0, self::FIELDS['client'] );
	}

	/**
	 * Plain text limited to a character count; non-scalar input becomes empty.
	 *
	 * @param mixed $value     Raw value.
	 * @param int   $max       Maximum characters.
	 * @param bool  $multiline Keep line breaks.
	 */
	private static function text( $value, int $max, bool $multiline = false ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}
		$value = $multiline ? sanitize_textarea_field( (string) $value ) : sanitize_text_field( (string) $value );
		return mb_substr( trim( $value ), 0, $max );
	}

	/**
	 * An http(s) link with a host, or null.
	 *
	 * @param string $value Candidate URL.
	 */
	private static function web_link( string $value ): ?string {
		$scheme = strtolower( (string) wp_parse_url( $value, PHP_URL_SCHEME ) );
		$host   = (string) wp_parse_url( $value, PHP_URL_HOST );
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || mb_strlen( $value ) > self::FIELDS['page_url'] ) {
			return null;
		}
		return esc_url_raw( $value, array( 'http', 'https' ) );
	}

	/**
	 * Intake endpoint: multipart form with optional «files[]».
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function submit( WP_REST_Request $request ) {
		$raw = $request->get_body_params();
		if ( ! $raw ) {
			$raw = (array) $request->get_json_params();
		}
		// The hidden field is filled or the form went out instantly: probably a bot. Such a message is kept as «Спам»
		// without its files (reviewable, removed after 30 days) and answered like any other.
		$honeypot = $raw['website'] ?? '';
		$elapsed  = is_numeric( $raw['elapsed'] ?? null ) ? (int) $raw['elapsed'] : 0;
		$suspect  = ( is_scalar( $honeypot ) && '' !== trim( (string) $honeypot ) ) || $elapsed < self::MIN_FILL_MS;

		$agent                 = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		list( $data, $errors ) = self::validate( $raw, $agent );
		if ( $errors ) {
			return $suspect ? self::accepted() : self::error( 'hs_feedback_invalid', 'Проверьте поля, отмеченные красным.', 400, $errors );
		}
		$digest = md5( $data['kind'] . '|' . $data['title'] . '|' . $data['body'] );
		if ( self::is_duplicate( $digest ) ) {
			return self::accepted();
		}
		if ( self::over_limit() ) {
			return self::error( 'hs_feedback_rate', 'Слишком много сообщений подряд. Попробуйте снова через час.', 429 );
		}
		$files = array();
		if ( ! $suspect ) {
			try {
				$files = self::store_files( HS_Feedback_Files::normalize( $request->get_file_params() ) );
			} catch ( HS_Feedback_Reject $reject ) {
				return self::error( 'hs_feedback_file', $reject->getMessage(), 400, array( 'files' ) );
			}
		}
		$id = self::insert( $data, $files, $digest, $suspect ? 'spam' : 'new' );
		if ( $id < 1 ) {
			HS_Feedback_Files::delete( $files );
			return self::error( 'hs_feedback_store', 'Не удалось сохранить сообщение. Попробуйте ещё раз чуть позже.', 500 );
		}
		if ( ! $suspect ) {
			self::notify( $id, $data['kind'] );
		}
		return self::accepted();
	}

	/**
	 * Check every upload first, then write them; nothing is written when any file is refused.
	 *
	 * @param list<array{name: string, tmp_name: string, error: int, size: int}> $uploads Uploads.
	 * @return list<array{key: string, name: string, mime: string, kind: string, size: int, w: int, h: int}>
	 * @throws HS_Feedback_Reject When a file or the store refuses.
	 */
	private static function store_files( array $uploads ): array {
		if ( ! $uploads ) {
			return array();
		}
		if ( count( $uploads ) > HS_Feedback_Files::MAX_FILES ) {
			throw new HS_Feedback_Reject( sprintf( 'Можно прикрепить не больше %d файлов.', (int) HS_Feedback_Files::MAX_FILES ) );
		}
		$prepared = array();
		$total    = 0;
		foreach ( $uploads as $upload ) {
			$file       = HS_Feedback_Files::prepare( $upload );
			$total     += $file['size'];
			$prepared[] = $file;
		}
		if ( $total > HS_Feedback_Files::TOTAL_MAX ) {
			throw new HS_Feedback_Reject( sprintf( 'Все файлы вместе должны быть не больше %d МБ.', (int) ( HS_Feedback_Files::TOTAL_MAX / MB_IN_BYTES ) ) );
		}
		if ( ! HS_Feedback_Files::has_room( $total, self::stored_bytes() ) ) {
			throw new HS_Feedback_Reject( 'Сейчас мы не можем принять файлы. Отправьте сообщение без них — мы попросим прислать их в Telegram.' );
		}
		$saved = array();
		try {
			foreach ( $prepared as $file ) {
				$saved[] = HS_Feedback_Files::save( $file );
			}
		} catch ( HS_Feedback_Reject $reject ) {
			HS_Feedback_Files::delete( $saved );
			throw $reject;
		}
		return $saved;
	}

	/**
	 * REST error with the list of invalid fields for the form.
	 *
	 * @param string   $code    Error code.
	 * @param string   $message Text shown to the visitor.
	 * @param int      $status  HTTP status.
	 * @param string[] $fields  Invalid fields.
	 */
	private static function error( string $code, string $message, int $status, array $fields = array() ): WP_Error {
		return new WP_Error(
			$code,
			$message,
			array(
				'status' => $status,
				'fields' => $fields,
			)
		);
	}

	/** Uniform success response; never cached. */
	private static function accepted(): WP_REST_Response {
		$response = new WP_REST_Response( array( 'ok' => true ), 201 );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * A double click or a retry must not create a second record.
	 *
	 * @param string $digest Hash of kind, title and text.
	 */
	private static function is_duplicate( string $digest ): bool {
		global $wpdb;
		if ( ! self::ready() ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- owned table, fresh read.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE digest = %s AND created_at > %s LIMIT 1',
				self::table(),
				$digest,
				gmdate( 'Y-m-d H:i:s', time() - self::DUPLICATE_MIN * MINUTE_IN_SECONDS )
			)
		);
	}

	/**
	 * Store one message.
	 *
	 * @param array<string, string>      $data   Clean fields.
	 * @param list<array<string, mixed>> $files  Stored attachments.
	 * @param string                     $digest Duplicate key.
	 * @param string                     $status Initial status.
	 * @return int New ID or 0.
	 */
	private static function insert( array $data, array $files, string $digest, string $status ): int {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- owned table; core offers no storage API.
		$ok = $wpdb->insert(
			self::table(),
			array(
				'kind'        => $data['kind'],
				'title'       => $data['title'],
				'body'        => $data['body'],
				'page_url'    => $data['page_url'],
				'telegram'    => $data['telegram'],
				'client'      => $data['client'],
				'files'       => (string) wp_json_encode( $files, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ),
				'files_bytes' => (int) array_sum( array_column( $files, 'size' ) ),
				'digest'      => $digest,
				'status'      => $status,
				'note'        => '',
				'consent'     => self::CONSENT,
				'created_at'  => $now,
				'updated_at'  => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Optional e-mail alert: only the kind and an admin link, never the visitor's text or contacts.
	 *
	 * @param int    $id   Message ID.
	 * @param string $kind bug or idea.
	 */
	private static function notify( int $id, string $kind ): void {
		$to = (string) get_option( self::NOTIFY_OPTION, '' );
		// At most one letter per 10 minutes, so a burst cannot flood the inbox; the admin counter shows everything.
		if ( ! is_email( $to ) || get_transient( 'hs_feedback_notify_sent' ) ) {
			return;
		}
		set_transient( 'hs_feedback_notify_sent', 1, 10 * MINUTE_IN_SECONDS );
		$what = 'bug' === $kind ? 'сообщение об ошибке' : 'идея';
		$url  = admin_url( 'admin.php?page=' . self::ADMIN_PAGE . '&message=' . $id );
		wp_mail(
			$to,
			'Обратная связь: новое — ' . $what,
			"На сайте новое обращение: {$what}.\n\nОткрыть в админке: {$url}\n\nТекст, вложения и контакты в письмо не попадают — они только в админке, раздел «Обратная связь». Письма приходят не чаще раза в 10 минут, поэтому новых обращений может быть больше."
		);
	}
}
