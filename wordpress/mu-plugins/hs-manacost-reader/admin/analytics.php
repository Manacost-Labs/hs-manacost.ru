<?php
/**
 * Administrator-only reading reports. No personal data in URLs or cached pages.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** The list of readers, its search and one reader's report share a screen. */
final class HS_Reader_Analytics {
	private const PAGE   = 'hs-reader-analytics';
	private const ASSETS = '2.0.0';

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
		wp_enqueue_style( self::PAGE, plugins_url( 'analytics.css', __FILE__ ), array(), self::ASSETS );
		wp_enqueue_script( self::PAGE . '-card', plugins_url( 'analytics-card.js', __FILE__ ), array(), self::ASSETS, true );
		wp_enqueue_script( self::PAGE, plugins_url( 'analytics.js', __FILE__ ), array( self::PAGE . '-card' ), self::ASSETS, true );
	}

	/** Check both screen and direct AJAX access. */
	private static function authorize(): void {
		hs_manacost_reader_send_private_headers();
		if ( ! self::allowed() ) {
			wp_die( 'Недостаточно прав.', 403 );
		}
	}

	/** POST keeps a nickname out of the address even without JavaScript. */
	public static function screen(): void {
		self::authorize();
		require_once __DIR__ . '/lists.php';
		?>
		<div class="wrap hs-report" data-avatar="<?php echo esc_url( hs_manacost_reader_default_avatar_url() ); ?>" data-icons="<?php echo esc_url( plugins_url( 'class-icons/small/', __DIR__ ) ); ?>">
			<h1>Аналитика читателей</h1>
			<form class="hs-report-bar" method="post" autocomplete="off" role="search">
				<?php wp_nonce_field( self::PAGE, 'hs_report_nonce', false ); ?>
				<input type="search" name="search" maxlength="80" placeholder="Ник или номер профиля" aria-label="Ник или номер профиля">
				<?php
				self::select( 'hero', 'Любимый класс', array( '' => 'Все классы' ) + HS_Reader_Report_Lists::HEROES );
				self::select( 'days', 'Последнее чтение', HS_Reader_Report_Lists::DAYS );
				self::select( 'sort', 'Сортировка', HS_Reader_Report_Lists::SORTS );
				?>
				<button type="reset" class="button-link" hidden>Сбросить</button>
			</form>
			<p class="screen-reader-text" role="status"></p>
			<div class="hs-report-result"><noscript>Для просмотра включите JavaScript.</noscript></div>
		</div>
		<?php
	}

	/**
	 * One control of the filter bar.
	 *
	 * @param string                   $name    Field name.
	 * @param string                   $label   Accessible name.
	 * @param array<string|int,string> $choices Options by value.
	 */
	private static function select( string $name, string $label, array $choices ): void {
		printf( '<select name="%s" aria-label="%s">', esc_attr( $name ), esc_attr( $label ) );
		foreach ( $choices as $value => $text ) {
			printf( '<option value="%s">%s</option>', esc_attr( (string) $value ), esc_html( $text ) );
		}
		echo '</select>';
	}

	/** Verify the intent before reading the request. */
	public static function lookup(): void {
		self::authorize();
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			wp_send_json_error( null, 405 );
		}
		check_ajax_referer( self::PAGE, 'hs_report_nonce' );
		$fields = array();
		foreach ( array( 'number', 'page', 'hero', 'days', 'sort', 'search' ) as $name ) {
			$fields[ $name ] = isset( $_POST[ $name ] ) && is_string( $_POST[ $name ] ) ? filter_var( wp_unslash( $_POST[ $name ] ), FILTER_VALIDATE_REGEXP, array( 'options' => array( 'regexp' => '/\A[^\p{Cc}]{0,80}\z/u' ) ) ) : '';
		}
		require_once __DIR__ . '/lists.php';
		$input = in_array( false, $fields, true ) ? array() : self::selector( $fields );
		if ( ! $input ) {
			wp_send_json_error( null, 400 );
		}
		$data = self::request( $input );
		if ( isset( $input['directory'] ) ) {
			wp_send_json_success( HS_Reader_Report_Lists::directory( $data ) );
		}
		if ( ! array_key_exists( 'report', $data ) ) {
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
	 * A public profile number opens one report, anything else is a page of the list.
	 *
	 * @param array<string,string> $fields Submitted controls.
	 * @return array<string,mixed>
	 */
	private static function selector( array $fields ): array {
		if ( '' === $fields['number'] ) {
			return HS_Reader_Report_Lists::selector( $fields );
		}
		$number = filter_var(
			$fields['number'],
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => 1,
					'max_range' => 9007199254740991,
				),
			)
		);
		return $number ? array( 'number' => $number ) : array();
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
		$public                    = array_intersect_key( $report, array_flip( array( 'number', 'nickname', 'avatarVersion', 'favoriteClass', 'articles', 'classes', 'topics', 'activity', 'activeSeconds', 'activeDays' ) ) );
		$public['reading']         = HS_Reader_Report_Lists::reading( $report['reading'] );
		$public['recommendations'] = HS_Reader_Suggestions::select( $report );
		return $public;
	}
}
