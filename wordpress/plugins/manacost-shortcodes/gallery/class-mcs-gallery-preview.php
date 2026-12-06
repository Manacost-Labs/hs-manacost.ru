<?php
/**
 * Shortcode gallery: preview of one example inside the site's front-end shell.
 *
 * @package Manacost_Shortcodes
 */

defined( 'ABSPATH' ) || exit;

/**
 * `/?mcs_sc_preview=<tag>&mcs_nonce=<nonce>` renders the gallery example of one shortcode with
 * the theme's wp_head()/wp_footer(), so the real styles and scripts run: spoilers open, tabs
 * switch, carousels and animations play.
 *
 * Only for users who can edit posts, with a nonce from the gallery. The answer is never
 * cached (no-store, DONOTCACHEPAGE) or indexed (noindex), shows no admin bar, and loads no
 * analytics, advertising or service worker. On the server the preview writes no post meta and no
 * option (transients aside). Inside, a guard stops requests that would write data (votes, copy
 * counters, unlock attempts, forms) and leaving the preview by a link.
 * Each preview is its own request: a fatal error in one shortcode breaks only its card.
 * Static and not yet reviewed shortcodes are refused with 403 and the reason, like their cards.
 */
final class MCS_Gallery_Preview {

	public const QUERY_VAR    = 'mcs_sc_preview';
	public const NONCE_ARG    = 'mcs_nonce';
	public const NONCE_ACTION = 'mcs_shortcode_preview';
	public const CAPABILITY   = 'edit_posts';

	/** Front-end hooks whose analytics, advertising and service-worker callbacks are removed. */
	private const MUTED_HOOKS = array( 'wp_head', 'wp_body_open', 'wp_footer', 'wp_enqueue_scripts', 'wp_print_footer_scripts' );

	/** Callbacks that count visits, show ads or register a service worker. */
	private const MUTED_CALLBACKS = '/^(?:ai_\w+|manacost_render_umami_tracker|hs_manacost_pwa_\w+|td_header_analytics_code|td_footer_script_code|td_bottom_code|(?:Manacost_Plausible_Analytics|Manacost_Web_Vitals|Manacost_Rsya_Inline_Banner|Manacost_Partner_Placements|HS_Ad_Slots_\w+|td_more_article_box)::\w+)$/';

	/** Second line of defence: scripts with these markers are cut from the answer. */
	private const TRACKER_MARKERS = '~/mc[av]/script|mc\.yandex\.ru|yandex\.ru/ads|an\.yandex\.ru|googlesyndication\.com|googletagmanager\.com|google-analytics\.com|doubleclick\.net|yaContextCb|adsbygoogle|\bym\(|serviceWorker\.register~i';

	/** Scripts may come only from the site and the video/map players the shortcodes embed. */
	private const CSP = "script-src 'self' 'unsafe-inline' 'unsafe-eval' blob: https://www.youtube.com https://s.ytimg.com https://player.vimeo.com https://maps.googleapis.com https://maps.gstatic.com; form-action 'none'; frame-ancestors 'self'; base-uri 'self'";

	/** Hooks the endpoint in for a preview request only; other requests pay one isset(). */
	public static function register(): void {
		// The nonce and the capability are checked in serve(); here only the route is detected.
		if ( is_admin() || wp_doing_ajax() || ! isset( $_GET[ self::QUERY_VAR ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}
		self::keep_out_of_caches();
		add_action( 'template_redirect', array( self::class, 'serve' ), PHP_INT_MIN );
	}

	/**
	 * Preview address for the gallery.
	 *
	 * @param string $tag   Shortcode tag.
	 * @param string $nonce Nonce created once for the whole gallery page.
	 */
	public static function url( string $tag, string $nonce = '' ): string {
		return add_query_arg(
			array(
				self::QUERY_VAR => rawurlencode( $tag ),
				self::NONCE_ARG => '' !== $nonce ? $nonce : wp_create_nonce( self::NONCE_ACTION ),
			),
			home_url( '/' )
		);
	}

	/** Answer the preview request and stop. */
	public static function serve(): void {
		self::send_headers();
		if ( ! is_user_logged_in() || ! current_user_can( self::CAPABILITY ) ) {
			self::fail( 403, 'Нет доступа', 'Предпросмотр шорткодов открывается только из галереи в админке.' );
		}
		$nonce = isset( $_GET[ self::NONCE_ARG ] ) ? sanitize_key( wp_unslash( $_GET[ self::NONCE_ARG ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			self::fail( 403, 'Ссылка устарела', 'Обновите страницу галереи и откройте предпросмотр снова.' );
		}

		$tag   = sanitize_text_field( wp_unslash( $_GET[ self::QUERY_VAR ] ?? '' ) );
		$entry = '' === $tag ? null : MCS_Gallery_Catalog::entry( $tag );
		if ( null === $entry ) {
			self::fail( 404, 'Шорткод не найден', 'На сайте нет такого шорткода. Обновите страницу галереи.' );
		}
		if ( MCS_Gallery_Catalog::MODE_STATIC === $entry['mode'] ) {
			self::fail( 403, 'Предпросмотр отключён', $entry['reason'] );
		}

		self::read_only();
		self::virtual_page( $entry['example'] );
		self::mute();
		$result = self::render( $entry['example'] );
		self::document( $entry, $result );
		exit;
	}

	/** Constants WP Rocket, Perfmatters and other page caches respect. */
	private static function keep_out_of_caches(): void {
		foreach ( array( 'DONOTCACHEPAGE', 'DONOTROCKETOPTIMIZE', 'DONOTMINIFY', 'DONOTCDN' ) as $constant ) {
			if ( ! defined( $constant ) ) {
				define( $constant, true );
			}
		}
		add_filter( 'perfmatters_allow_buffer', '__return_false' );
	}

	/** No caching anywhere (WP Rocket, edges, browser), no indexing, no framing by other sites. */
	private static function send_headers(): void {
		if ( headers_sent() ) {
			return;
		}
		nocache_headers();
		header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0, private' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'X-Frame-Options: SAMEORIGIN' );
		header( 'Referrer-Policy: same-origin' );
		header( 'Content-Security-Policy: ' . self::CSP );
	}

	/**
	 * The main query becomes one unsaved page (ID 0) holding the example, so plugins that load
	 * their assets only on pages containing their shortcode load them here too. ID 0 keeps
	 * per-post bookkeeping (VIP code maps, view counters) from attaching to a real post.
	 *
	 * @param string $content Example.
	 */
	private static function virtual_page( string $content ): void {
		global $wp_query, $post;

		$now     = current_time( 'mysql' );
		$virtual = new WP_Post(
			(object) array(
				'ID'                    => 0,
				'post_author'           => (string) get_current_user_id(),
				'post_date'             => $now,
				'post_date_gmt'         => current_time( 'mysql', true ),
				'post_content'          => $content,
				'post_title'            => 'Предпросмотр шорткода',
				'post_excerpt'          => '',
				'post_status'           => 'publish',
				'comment_status'        => 'closed',
				'ping_status'           => 'closed',
				'post_password'         => '',
				'post_name'             => 'mcs-shortcode-preview',
				'to_ping'               => '',
				'pinged'                => '',
				'post_modified'         => $now,
				'post_modified_gmt'     => current_time( 'mysql', true ),
				'post_content_filtered' => '',
				'post_parent'           => 0,
				'guid'                  => '',
				'menu_order'            => 0,
				'post_type'             => 'page',
				'post_mime_type'        => '',
				'comment_count'         => '0',
				'filter'                => 'raw',
			)
		);

		$wp_query->init();
		$wp_query->is_page           = true;
		$wp_query->is_singular       = true;
		$wp_query->posts             = array( $virtual );
		$wp_query->post              = $virtual;
		$wp_query->post_count        = 1;
		$wp_query->found_posts       = 1;
		$wp_query->max_num_pages     = 1;
		$wp_query->queried_object    = $virtual;
		$wp_query->queried_object_id = 0;
		$post                        = $virtual; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The preview is a virtual page.
		setup_postdata( $virtual );
	}

	/**
	 * While the preview runs, post meta and options keep their stored values: tagDiv blocks, for
	 * example, save a view counter of 0 for every post they show that has none. Transients may
	 * change, they are caches.
	 */
	private static function read_only(): void {
		foreach ( array( 'add_post_metadata', 'update_post_metadata', 'delete_post_metadata' ) as $hook ) {
			add_filter( $hook, '__return_false', PHP_INT_MAX );
		}
		add_filter( 'pre_update_option', array( self::class, 'keep_option' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Filter: the stored value of an option, so update_option() writes nothing.
	 *
	 * @param mixed  $value     New value.
	 * @param string $option    Option name.
	 * @param mixed  $old_value Stored value.
	 * @return mixed
	 */
	public static function keep_option( $value, $option, $old_value ) {
		return 1 === preg_match( '/^_(?:site_)?transient_/', (string) $option ) ? $value : $old_value;
	}

	/** Remove what would count a visit, show an ad or install something in the browser. */
	private static function mute(): void {
		global $wp_filter;

		add_filter( 'show_admin_bar', '__return_false', PHP_INT_MAX );
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
		add_filter( 'wp_speculation_rules_configuration', '__return_null' );
		add_filter( 'aioseo_disable', '__return_true' );

		foreach ( self::MUTED_HOOKS as $hook ) {
			if ( ! isset( $wp_filter[ $hook ] ) || ! $wp_filter[ $hook ] instanceof WP_Hook ) {
				continue;
			}
			foreach ( $wp_filter[ $hook ]->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( 1 === preg_match( self::MUTED_CALLBACKS, self::callback_name( $callback['function'] ) ) ) {
						remove_action( $hook, $callback['function'], $priority );
					}
				}
			}
		}
	}

	/**
	 * Name of a hook callback: `function` or `Class::method`.
	 *
	 * @param mixed $callback Callback.
	 */
	private static function callback_name( $callback ): string {
		if ( is_string( $callback ) ) {
			return $callback;
		}
		if ( is_array( $callback ) && isset( $callback[0], $callback[1] ) ) {
			$class = is_object( $callback[0] ) ? get_class( $callback[0] ) : (string) $callback[0];
			return $class . '::' . (string) $callback[1];
		}
		return '';
	}

	/**
	 * Run the example the way the_content does (paragraphs, then shortcodes) without the
	 * content filters that insert advertising. Any exception becomes an error state.
	 *
	 * @param string $example Example.
	 * @return array{html:string,error:string}
	 */
	private static function render( string $example ): array {
		$level = ob_get_level();
		ob_start();
		try {
			$html  = do_shortcode( shortcode_unautop( wpautop( $example ) ) );
			$stray = (string) ob_get_clean();
			return array(
				'html'  => $stray . $html,
				'error' => '',
			);
		} catch ( Throwable $error ) {
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
			error_log( sprintf( 'Manacost Shortcodes gallery: preview failed with %s in %s:%d', get_class( $error ), $error->getFile(), $error->getLine() ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Server log for the failing shortcode.
			return array(
				'html'  => '',
				'error' => get_class( $error ),
			);
		}
	}

	/**
	 * Output the preview page.
	 *
	 * @param array<string,mixed>             $entry  Card.
	 * @param array{html:string,error:string} $result Rendered example.
	 */
	private static function document( array $entry, array $result ): void {
		if ( '' !== $result['error'] ) {
			self::fail( 500, 'Шорткод завершился с ошибкой', 'Ошибка ' . $result['error'] . ' записана в журнал сервера. Остальные шорткоды галереи работают.' );
		}

		$base = plugin_dir_url( __FILE__ ) . 'assets/';
		$path = plugin_dir_path( __FILE__ ) . 'assets/';
		wp_enqueue_style( 'mcs-gallery-preview', $base . 'preview.css', array(), (string) filemtime( $path . 'preview.css' ) );
		wp_enqueue_script( 'mcs-gallery-preview', $base . 'preview.js', array(), (string) filemtime( $path . 'preview.js' ), true );
		wp_add_inline_script(
			'mcs-gallery-preview',
			'window.mcsPreview=' . wp_json_encode(
				array(
					'tag'      => $entry['tag'],
					'animated' => $entry['animated'],
					'blocked'  => 'Переход по ссылкам и отправка данных в предпросмотре отключены.',
				)
			) . ';',
			'before'
		);

		status_header( 200 );
		ob_start( array( self::class, 'strip_trackers' ) );
		?>
<!DOCTYPE html>
<html <?php language_attributes(); ?> class="mcs-preview-html">
<head>
<meta charset="<?php bloginfo( 'charset' ); ?>">
<meta name="viewport" content="width=device-width, initial-scale=1">
<script id="mcs-preview-guard"><?php echo self::guard_script(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Static script. ?></script>
		<?php wp_head(); ?>
</head>
<body <?php body_class( 'mcs-preview' ); ?>>
<div class="td-theme-wrap mcs-preview__wrap">
	<main id="mcs-preview" class="td-container mcs-preview__frame" data-tag="<?php echo esc_attr( $entry['tag'] ); ?>">
		<div class="td-post-content tagdiv-type mcs-preview__content">
		<?php echo $result['html']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Shortcode output, escaped by its owner as on the site. ?>
		</div>
	</main>
</div>
		<?php wp_footer(); ?>
</body>
</html>
		<?php
		ob_end_flush();
	}

	/**
	 * Stop requests that write (anything but GET/HEAD/OPTIONS) and beacons. Runs before every
	 * other script of the page, so plugin code sees the guarded fetch and XMLHttpRequest.
	 */
	private static function guard_script(): string {
		return '(function(){function b(){try{window.dispatchEvent(new Event("mcs-preview-blocked"))}catch(e){}}'
			. 'function s(m){return !m||/^(GET|HEAD|OPTIONS)$/i.test(m)}'
			. 'if(window.fetch){var f=window.fetch;window.fetch=function(i,n){var m=(n&&n.method)||(i&&i.method)||"GET";if(!s(m)){b();return Promise.reject(new TypeError("blocked"))}return f.apply(this,arguments)}}'
			. 'var X=XMLHttpRequest.prototype,op=X.open,se=X.send;X.open=function(m){this.mcsMethod=m;return op.apply(this,arguments)};'
			. 'X.send=function(){if(!s(this.mcsMethod)){b();var x=this;setTimeout(function(){try{x.abort()}catch(e){}},0);return}return se.apply(this,arguments)};'
			. 'if(navigator.sendBeacon){navigator.sendBeacon=function(){b();return false}}})();';
	}

	/**
	 * Output buffer callback: cut tracker and advertising scripts that a plugin printed
	 * without a hook the endpoint knows.
	 *
	 * @param string $html Page HTML.
	 */
	public static function strip_trackers( string $html ): string {
		return (string) preg_replace_callback(
			'#<script\b[^>]*>.*?</script>#is',
			static function ( array $script ): string {
				return 1 === preg_match( self::TRACKER_MARKERS, $script[0] ) && false === strpos( $script[0], 'mcs-preview-guard' ) ? '' : $script[0];
			},
			$html
		);
	}

	/**
	 * Small error page; inside the gallery it turns the card into its error state.
	 *
	 * @param int    $status HTTP status.
	 * @param string $title  Short title.
	 * @param string $text   What to do next.
	 * @return never
	 */
	private static function fail( int $status, string $title, string $text ): void {
		status_header( $status );
		if ( ! headers_sent() ) {
			header( 'Content-Type: text/html; charset=utf-8' );
		}
		$message = wp_json_encode(
			array(
				'type'  => 'mcs-preview',
				'state' => 'error',
				'title' => $title,
				'text'  => $text,
			)
		);
		echo '<!DOCTYPE html><html lang="ru"><head><meta charset="utf-8"><meta name="robots" content="noindex, nofollow">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . esc_html( $title ) . '</title>'
			. '<style>body{margin:0;font:14px/1.5 -apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,sans-serif;color:#1d2327;background:#fff}'
			. '.e{margin:16px;padding:12px 14px;border-left:4px solid #d63638;background:#fcf0f1}.e strong{display:block;margin-bottom:4px}.e p{margin:0}</style>'
			. '</head><body><div class="e" role="alert"><strong>' . esc_html( $title ) . '</strong><p>' . esc_html( $text ) . '</p></div>'
			. '<script>try{parent!==window&&parent.postMessage(' . $message . ',location.origin)}catch(e){}</script></body></html>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- wp_json_encode() of fixed strings.
		exit;
	}
}
