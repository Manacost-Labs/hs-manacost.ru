<?php
/**
 * Administrator-only reading reports. No personal data in URLs or cached pages.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** A single lookup is made only after an administrator submits the search. */
final class HS_Reader_Analytics {
	private const PAGE = 'hs-reader-analytics';

	/** Do not extend access to custom roles that can manage site options. */
	private static function allowed(): bool {
		return current_user_can( 'manage_options' ) && in_array( 'administrator', (array) wp_get_current_user()->roles, true );
	}

	/** Register only on the canonical Reader site. */
	public static function menu(): void {
		if ( ! self::allowed() ) {
			return;
		}
		$hook = add_users_page( 'Аналитика читателей', 'Аналитика читателей', 'manage_options', self::PAGE, array( self::class, 'screen' ) );
		if ( $hook ) {
			add_action( 'load-' . $hook, array( self::class, 'load' ) );
		}
	}

	/** Load assets for this screen only. */
	public static function load(): void {
		self::authorize();
		wp_enqueue_style( self::PAGE, plugins_url( 'analytics.css', __FILE__ ), array(), '1.2.0' );
		wp_enqueue_script( self::PAGE, plugins_url( 'analytics.js', __FILE__ ), array(), '1.2.0', true );
	}

	/** Check both screen and direct AJAX access. */
	private static function authorize(): void {
		hs_manacost_reader_send_private_headers();
		if ( ! self::allowed() ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
	}

	/** The form never sends a nickname through a query string, even without JavaScript. */
	public static function screen(): void {
		self::authorize();
		?>
		<div class="wrap hs-report">
			<h1>Аналитика читателей</h1>
			<form method="post" autocomplete="off">
				<?php wp_nonce_field( self::PAGE, 'hs_report_nonce', false ); ?>
				<label for="hs-report-query">Поиск читателя</label>
				<select name="mode" aria-label="Искать по">
					<option value="number">Номер профиля</option>
					<option value="nickname">Точный ник</option>
				</select>
				<div class="hs-report-search">
					<input type="search" class="regular-text" id="hs-report-query" name="query" maxlength="80" required>
					<button type="submit" class="button button-primary">Найти</button>
				</div>
				<p class="description">Номер указан в адресе профиля после /account/id. Для поиска по нику выберите «Точный ник», даже если ник состоит из цифр.</p>
				<button type="button" class="button hs-report-back" hidden>К списку читателей</button>
			</form>
			<div class="hs-report-filters"></div>
			<p role="status" aria-live="polite"></p>
			<div class="hs-report-result"></div>
		</div>
		<?php
	}

	/** Verify the intent before accepting either type of selector. */
	public static function lookup(): void {
		self::authorize();
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_send_json_error( null, 405 );
		}
		check_ajax_referer( self::PAGE, 'hs_report_nonce' );
		$query = isset( $_POST['query'] ) && is_string( $_POST['query'] ) ? filter_var( wp_unslash( $_POST['query'] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[^\p{Cc}]{1,81}\z/u' ) ) ) : '';
		$mode  = isset( $_POST['mode'] ) && is_string( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';
		require_once __DIR__ . '/lists.php';
		$input = 'directory' === $mode ? HS_Reader_Report_Lists::selector( (string) $query ) : self::selector( trim( (string) $query ), $mode );
		if ( ! $input ) {
			wp_send_json_error( null, 400 );
		}
		$data = self::request( $input );
		if ( isset( $input['directory'] ) ) {
			wp_send_json_success( HS_Reader_Report_Lists::directory( $data ) );
		}
		if ( isset( $input['nickname'] ) && isset( $data['matches'] ) && is_array( $data['matches'] ) ) {
			wp_send_json_success( array( 'matches' => array_slice( array_filter( $data['matches'], 'is_int' ), 0, 10 ) ) );
		}
		if ( ! isset( $input['number'] ) || ! array_key_exists( 'report', $data ) ) {
			wp_send_json_error( null, 503 );
		}
		$report = $data['report'];
		if ( null !== $report ) {
			if ( ! is_array( $report ) || ( $report['number'] ?? null ) !== $input['number'] ) {
				wp_send_json_error( null, 503 );
			}
			$report = self::prepare( $report );
		}
		wp_send_json_success( array( 'report' => $report ) );
	}

	/**
	 * Parse a public number or exact nickname.
	 *
	 * @param string $query Submitted search.
	 * @param string $mode  Explicit lookup type.
	 * @return array<string,int|string>
	 */
	private static function selector( string $query, string $mode ): array {
		if ( 'number' === $mode && preg_match( '/^([0-9]+)$/D', $query, $match ) ) {
			$id = filter_var(
				$match[1],
				FILTER_VALIDATE_INT,
				array(
					'options' => array(
						'min_range' => 1,
						'max_range' => 9007199254740991,
					),
				)
			);
			return $id ? array( 'number' => $id ) : array();
		}
		return 'nickname' === $mode && preg_match( '/^.{1,40}$/uD', $query ) ? array( 'nickname' => $query ) : array();
	}

	/**
	 * Fixed local service, no redirects or browser credentials.
	 *
	 * @param array<string,mixed> $input Single selector.
	 * @return array<string,mixed>
	 */
	private static function request( array $input ): array {
		$key  = defined( 'HS_MANACOST_READER_EDITORIAL_KEY' ) ? HS_MANACOST_READER_EDITORIAL_KEY : '';
		$body = wp_json_encode( $input );
		if ( ! is_string( $key ) || strlen( $key ) < 43 || ! $body ) {
			return array();
		}
		$time  = (string) time();
		$nonce = bin2hex( random_bytes( 16 ) );
		if ( defined( 'WP_PROXY_HOST' ) && defined( 'WP_PROXY_PORT' ) ) {
			return array();
		}
		$reply = wp_remote_post(
			'http://127.0.0.1:18183/reader-internal/interest-report',
			array(
				'timeout'             => 3,
				'redirection'         => 0,
				'limit_response_size' => 32768,
				'body'                => $body,
				'headers'             => array(
					'Host'               => 'hs-manacost.ru',
					'Content-Type'       => 'application/json',
					'X-Reader-Time'      => $time,
					'X-Reader-Nonce'     => $nonce,
					'X-Reader-Signature' => hash_hmac( 'sha256', "reader-admin-report-v1\n$time\n$nonce\n$body", $key ),
				),
			)
		);
		if ( is_wp_error( $reply ) || 200 !== (int) wp_remote_retrieve_response_code( $reply ) ) {
			return array();
		}
		$data = json_decode( wp_remote_retrieve_body( $reply ), true, 12 );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Limit private fields to the local recommendation step.
	 *
	 * @param array<string,mixed> $report Private service response.
	 * @return array<string,mixed>
	 */
	private static function prepare( array $report ): array {
		foreach ( array( 'classes', 'topics', 'activity', 'readIds', 'reading' ) as $field ) {
			if ( ! isset( $report[ $field ] ) || ! is_array( $report[ $field ] ) || ! array_is_list( $report[ $field ] ) || count( $report[ $field ] ) > 100 ) {
				wp_send_json_error( null, 503 );
			}
		}
		$days = $report['activeDays'] ?? array();
		if ( ! is_array( $days ) || ! array_is_list( $days ) || count( $days ) > 45 || ! is_int( $report['activeSeconds'] ?? 0 ) ) {
			wp_send_json_error( null, 503 );
		}
		foreach ( $days as $day ) {
			if ( ! is_array( $day ) || count( $day ) !== 2 || ! is_int( $day['seconds'] ?? null ) || ! is_string( $day['date'] ?? null ) || ! preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D', $day['date'] ) ) {
				wp_send_json_error( null, 503 );
			}
		}
		require_once __DIR__ . '/suggestions.php';
		$public                    = array_intersect_key( $report, array_flip( array( 'number', 'nickname', 'favoriteClass', 'articles', 'classes', 'topics', 'activity', 'activeSeconds', 'activeDays' ) ) );
		$public['reading']         = HS_Reader_Report_Lists::reading( $report['reading'] );
		$public['recommendations'] = HS_Reader_Suggestions::select( $report );
		return $public;
	}
}
