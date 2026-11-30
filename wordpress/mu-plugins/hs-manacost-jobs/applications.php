<?php
/**
 * Applications: storage table, public intake endpoint, retention, deadline cache refresh and privacy tools.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns the application records. Personal data lives only in this table; e-mail alerts carry no applicant data.
 */
final class HS_Jobs_Applications {
	use HS_Jobs_Application_Records;

	public const TABLE         = 'hs_job_applications';
	public const SCHEMA        = '1';
	public const SCHEMA_OPTION = 'hs_jobs_schema';
	public const NOTIFY_OPTION = 'hs_jobs_notify_email';
	public const CLOSED_OPTION = 'hs_jobs_closed_signature';
	public const REST_NS       = 'hs-jobs/v1';
	public const REST_ROUTE    = '/applications';
	public const CRON          = 'hs_jobs_hourly';
	public const CONSENT       = 'v1-2026-11-30';

	/** Days an application is kept; spam is removed sooner. */
	public const RETENTION_DAYS = 365;
	public const SPAM_DAYS      = 30;

	/** Applications accepted from one address per hour; a repeat to the same vacancy within 10 minutes is a duplicate. */
	public const RATE_LIMIT      = 5;
	public const DUPLICATE_MIN   = 10;
	public const MIN_FILL_MS     = 2500;
	private const RATE_TRANSIENT = 'hs_jobs_rate_';

	/** Field => maximum length in characters. */
	public const FIELDS = array(
		'name'      => 80,
		'telegram'  => 32,
		'email'     => 120,
		'portfolio' => 300,
		'about'     => 800,
	);

	/** Status => label, in workflow order. */
	public const STATUSES = array(
		'new'      => 'Новый',
		'review'   => 'На рассмотрении',
		'test'     => 'Тестовое',
		'hired'    => 'Принят',
		'rejected' => 'Отказ',
		'spam'     => 'Спам',
	);

	/** Hook registration. */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_route' ) );
		add_action( 'admin_init', array( self::class, 'install' ) );
		add_action( 'admin_init', array( self::class, 'privacy_policy' ) );
		add_action( self::CRON, array( self::class, 'hourly' ) );
		add_action( 'save_post_' . HS_Jobs_Model::POST_TYPE, array( self::class, 'remember_closed' ), 20 );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'exporters' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'erasers' ) );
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

	/**
	 * Schema version 1: one additive table; never changes WordPress tables.
	 */
	public static function install(): void {
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			self::create_table();
		}
		if ( ! wp_next_scheduled( self::CRON ) ) {
			wp_schedule_event( time() + 300, 'hourly', self::CRON );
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
			vacancy_id bigint(20) unsigned NOT NULL DEFAULT 0,
			vacancy_title varchar(200) NOT NULL DEFAULT '',
			name varchar(80) NOT NULL DEFAULT '',
			telegram varchar(32) NOT NULL DEFAULT '',
			email varchar(120) NOT NULL DEFAULT '',
			portfolio varchar(300) NOT NULL DEFAULT '',
			about text NOT NULL,
			status varchar(20) NOT NULL DEFAULT 'new',
			note text NOT NULL,
			consent varchar(40) NOT NULL DEFAULT '',
			created_at datetime NOT NULL,
			updated_at datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY status (status,created_at),
			KEY vacancy (vacancy_id,created_at),
			KEY telegram (telegram),
			KEY email (email),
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

	/** Public intake route. */
	public static function register_route(): void {
		register_rest_route(
			self::REST_NS,
			self::REST_ROUTE,
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'submit' ),
				// Public by design: anyone may apply. Validation, honeypot, timing and a per-address limit guard it.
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
	 * @param array<string, mixed> $raw Submitted values.
	 * @return array{0: array<string, string>, 1: list<string>} Clean data and the names of invalid fields.
	 */
	public static function validate( array $raw ): array {
		$data   = array(
			'name'      => self::text( $raw['name'] ?? '', self::FIELDS['name'] ),
			'telegram'  => self::telegram( $raw['telegram'] ?? '' ),
			'email'     => self::text( $raw['email'] ?? '', self::FIELDS['email'] ),
			// A link is checked as a URL: text sanitizing would strip its %-encoded characters.
			'portfolio' => is_string( $raw['portfolio'] ?? null ) ? trim( $raw['portfolio'] ) : '',
			'about'     => self::text( $raw['about'] ?? '', self::FIELDS['about'], true ),
		);
		$errors = array();
		if ( mb_strlen( $data['name'] ) < 2 ) {
			$errors[] = 'name';
		}
		if ( ! preg_match( '/^[A-Za-z0-9_]{5,32}$/D', $data['telegram'] ) ) {
			$errors[] = 'telegram';
		}
		if ( '' !== $data['email'] ) {
			$data['email'] = strtolower( sanitize_email( $data['email'] ) );
			if ( ! is_email( $data['email'] ) ) {
				$errors[] = 'email';
			}
		}
		if ( '' !== $data['portfolio'] ) {
			$url = self::web_link( $data['portfolio'] );
			if ( null === $url ) {
				$errors[] = 'portfolio';
			} else {
				$data['portfolio'] = $url;
			}
		}
		if ( ! in_array( $raw['agree'] ?? false, array( true, 1, '1', 'on', 'true' ), true ) ) {
			$errors[] = 'agree';
		}
		return array( $data, $errors );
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
		if ( ! in_array( $scheme, array( 'http', 'https' ), true ) || '' === $host || mb_strlen( $value ) > self::FIELDS['portfolio'] ) {
			return null;
		}
		return esc_url_raw( $value, array( 'http', 'https' ) );
	}

	/**
	 * Resolve the vacancy an application is for.
	 *
	 * @param mixed $value Vacancy ID or «open».
	 * @return array{id: int, title: string}|WP_Error
	 */
	public static function target( $value ) {
		if ( in_array( $value, array( 'open', '', 0, '0', null ), true ) ) {
			return array(
				'id'    => 0,
				'title' => 'Свободный отклик',
			);
		}
		$id   = is_numeric( $value ) ? (int) $value : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		$ok   = $post instanceof WP_Post && HS_Jobs_Model::POST_TYPE === $post->post_type && '' === $post->post_password
			&& ( 'publish' === $post->post_status || ( 'private' === $post->post_status && current_user_can( HS_Jobs_Model::CAP ) ) );
		if ( ! $ok ) {
			return new WP_Error( 'hs_jobs_not_found', 'Вакансия не найдена. Обновите страницу и попробуйте ещё раз.', array( 'status' => 404 ) );
		}
		if ( ! HS_Jobs_Model::is_open( HS_Jobs_Model::fields( $post->ID ), HS_Jobs_Model::today() ) ) {
			return new WP_Error( 'hs_jobs_closed', 'Набор на эту вакансию уже закрыт. Посмотрите другие вакансии или отправьте свободный отклик.', array( 'status' => 409 ) );
		}
		return array(
			'id'    => $post->ID,
			'title' => mb_substr( $post->post_title, 0, 200 ),
		);
	}

	/**
	 * Intake endpoint.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function submit( WP_REST_Request $request ) {
		$raw = $request->get_json_params();
		if ( ! $raw ) {
			$raw = $request->get_body_params();
		}

		// The hidden field is filled or the form went out instantly: probably a bot, but possibly a password manager.
		// Such an application is kept as «Спам» (reviewable, removed after 30 days) and answered like any other.
		$honeypot = $raw['website'] ?? '';
		$elapsed  = is_numeric( $raw['elapsed'] ?? null ) ? (int) $raw['elapsed'] : 0;
		$suspect  = ( is_scalar( $honeypot ) && '' !== trim( (string) $honeypot ) ) || $elapsed < self::MIN_FILL_MS;

		$target = self::target( $raw['vacancy'] ?? '' );
		if ( is_wp_error( $target ) ) {
			return $suspect ? self::accepted() : $target;
		}
		list( $data, $errors ) = self::validate( $raw );
		if ( $errors ) {
			return $suspect ? self::accepted() : new WP_Error(
				'hs_jobs_invalid',
				'Проверьте поля, отмеченные красным.',
				array(
					'status' => 400,
					'fields' => $errors,
				)
			);
		}
		if ( self::is_duplicate( $target['id'], $data['telegram'] ) ) {
			return self::accepted();
		}
		if ( self::over_limit() ) {
			return new WP_Error( 'hs_jobs_rate', 'Слишком много откликов подряд. Попробуйте снова через час.', array( 'status' => 429 ) );
		}
		$id = self::insert( $target, $data, $suspect ? 'spam' : 'new' );
		if ( $id < 1 ) {
			return new WP_Error( 'hs_jobs_store', 'Не удалось сохранить отклик. Попробуйте ещё раз чуть позже.', array( 'status' => 500 ) );
		}
		if ( ! $suspect ) {
			self::notify( $id, $target['title'] );
		}
		return self::accepted();
	}

	/**
	 * Count this attempt against the per-address hourly limit. Editors checking a vacancy are not limited.
	 * With the persistent object cache (Redis in production) the counter is atomic; a fixed one-hour window.
	 */
	private static function over_limit(): bool {
		if ( current_user_can( HS_Jobs_Model::CAP ) ) {
			return false;
		}
		$key = self::client_key();
		if ( wp_using_ext_object_cache() ) {
			wp_cache_add( $key, 0, 'hs_jobs_rate', HOUR_IN_SECONDS );
			$count = wp_cache_incr( $key, 1, 'hs_jobs_rate' );
			// The key expired between add and incr: restart the window so the counter never lives forever.
			if ( false === $count || 1 === $count ) {
				wp_cache_set( $key, 1, 'hs_jobs_rate', HOUR_IN_SECONDS );
				return false;
			}
			return $count > self::RATE_LIMIT;
		}
		$count = (int) get_transient( self::RATE_TRANSIENT . $key ) + 1;
		set_transient( self::RATE_TRANSIENT . $key, $count, HOUR_IN_SECONDS );
		return $count > self::RATE_LIMIT;
	}

	/** Uniform success response; never cached. */
	private static function accepted(): WP_REST_Response {
		$response = new WP_REST_Response( array( 'ok' => true ), 201 );
		$response->header( 'Cache-Control', 'no-store, private' );
		return $response;
	}

	/**
	 * Pseudonymous rate-limit key. REMOTE_ADDR is already the real client: nginx resolves it only from trusted proxies,
	 * while forwarded headers could be forged by anyone.
	 */
	private static function client_key(): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		return substr( hash_hmac( 'sha256', self::network( $ip ), wp_salt( 'nonce' ) ), 0, 32 );
	}

	/**
	 * IPv4 address as is; IPv6 reduced to its /64, which one subscriber usually controls entirely.
	 *
	 * @param string $ip Client address.
	 */
	public static function network( string $ip ): string {
		if ( ! filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return $ip;
		}
		$packed = inet_pton( $ip );
		return false === $packed ? $ip : bin2hex( substr( $packed, 0, 8 ) ) . '::/64';
	}

	/**
	 * A double click or a retry must not create a second record.
	 *
	 * @param int    $vacancy_id Vacancy.
	 * @param string $telegram   Username.
	 */
	private static function is_duplicate( int $vacancy_id, string $telegram ): bool {
		global $wpdb;
		if ( ! self::ready() ) {
			return false;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- owned table, fresh read.
		return (bool) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT id FROM %i WHERE vacancy_id = %d AND telegram = %s AND created_at > %s LIMIT 1',
				self::table(),
				$vacancy_id,
				$telegram,
				gmdate( 'Y-m-d H:i:s', time() - self::DUPLICATE_MIN * MINUTE_IN_SECONDS )
			)
		);
	}

	/** Whether the table exists; creates it on first use after a deploy. */
	private static function ready(): bool {
		return self::SCHEMA === get_option( self::SCHEMA_OPTION ) || self::create_table();
	}

	/**
	 * Store one application.
	 *
	 * @param array{id: int, title: string} $target Vacancy.
	 * @param array<string, string>         $data   Clean fields.
	 * @param string                        $status Initial status.
	 * @return int New ID or 0.
	 */
	private static function insert( array $target, array $data, string $status ): int {
		global $wpdb;
		if ( ! self::ready() ) {
			return 0;
		}
		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- owned table; core offers no storage API.
		$ok = $wpdb->insert(
			self::table(),
			array(
				'vacancy_id'    => $target['id'],
				'vacancy_title' => $target['title'],
				'name'          => $data['name'],
				'telegram'      => $data['telegram'],
				'email'         => $data['email'],
				'portfolio'     => $data['portfolio'],
				'about'         => $data['about'],
				'status'        => $status,
				'note'          => '',
				'consent'       => self::CONSENT,
				'created_at'    => $now,
				'updated_at'    => $now,
			),
			array( '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' )
		);
		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Optional e-mail alert: only the vacancy and an admin link, never the applicant's data.
	 *
	 * @param int    $id    Application ID.
	 * @param string $title Vacancy title.
	 */
	private static function notify( int $id, string $title ): void {
		$to = (string) get_option( self::NOTIFY_OPTION, '' );
		// At most one letter per 10 minutes, so a burst cannot flood the inbox; the admin counter shows everything.
		if ( ! is_email( $to ) || get_transient( 'hs_jobs_notify_sent' ) ) {
			return;
		}
		set_transient( 'hs_jobs_notify_sent', 1, 10 * MINUTE_IN_SECONDS );
		$url = admin_url( 'edit.php?post_type=' . HS_Jobs_Model::POST_TYPE . '&page=' . HS_Jobs_Applications_Admin::PAGE . '&application=' . $id );
		wp_mail(
			$to,
			'Новый отклик: ' . $title,
			"На сайте новый отклик: «{$title}».\n\nОткрыть в админке: {$url}\n\nДанные кандидата в письмо не попадают — они только в админке, раздел «Вакансии → Отклики». Письма приходят не чаще раза в 10 минут, поэтому новых откликов может быть больше."
		);
	}

	/**
	 * Hourly: refresh page caches when a deadline closes a vacancy, and apply retention.
	 */
	public static function hourly(): void {
		$signature = self::closed_signature();
		$previous  = get_option( self::CLOSED_OPTION );
		if ( $signature !== $previous ) {
			update_option( self::CLOSED_OPTION, $signature, false );
			// The first run only records the state; later changes mean a deadline passed without an edit.
			if ( false !== $previous && class_exists( 'Manacost_Cache_Purge' ) ) {
				Manacost_Cache_Purge::run_async_purge( 'jobs_deadline' );
			}
		}
		self::expire();
	}

	/** Fingerprint of the set of closed published vacancies. */
	private static function closed_signature(): string {
		$closed = HS_Jobs_Model::closed_ids();
		sort( $closed );
		return md5( implode( ',', $closed ) );
	}

	/** An edit already purges caches on save, so the hourly job must not purge for the same change again. */
	public static function remember_closed(): void {
		if ( false !== get_option( self::CLOSED_OPTION ) ) {
			update_option( self::CLOSED_OPTION, self::closed_signature(), false );
		}
	}

	/** Delete applications past their retention period. */
	public static function expire(): int {
		global $wpdb;
		if ( self::SCHEMA !== get_option( self::SCHEMA_OPTION ) ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- owned table retention.
		$deleted = (int) $wpdb->query(
			$wpdb->prepare(
				'DELETE FROM %i WHERE created_at < %s OR ( status = %s AND created_at < %s )',
				self::table(),
				gmdate( 'Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_IN_SECONDS ),
				'spam',
				gmdate( 'Y-m-d H:i:s', time() - self::SPAM_DAYS * DAY_IN_SECONDS )
			)
		);
		return $deleted;
	}
}
