<?php
/**
 * Plugin Name: Manacost Partner Placements
 * Description: Renders transparent first-party partner placements outside ad-network wrappers.
 * Version: 1.3.1
 * Author: Manacost
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns the direct Playerok and Sirus placements on public Manacost pages.
 *
 * @phpstan-type PartnerItem array{name: string, link: string, href: string, src: string, webp?: string, alt: string, label: string, id: int}
 */
final class Manacost_Partner_Placements {
	private const PLAYEROK_URL    = 'https://bit.ly/hsmanacostru1811';
	private const SIRUS_URL       = 'https://sirus.cc/hsmanacost';
	private const PLAYEROK_IMAGE  = '/site-media/primary-mark/';
	private const PLAYEROK_SOURCE = 'https://hs-manacost.ru/wp-content/uploads/2026/07/728x90.jpg.webp';
	private const SIRUS_IMAGE     = '/site-media/secondary-mark/';
	private const SIRUS_CREATIVE  = self::SIRUS_IMAGE . '?v=neverest-wide';
	private const SIRUS_LINK      = '/site-link/secondary/';
	private const BRAND_IMAGE     = '/wp-content/uploads/2026/01/unnamed.png';

	/**
	 * Prevents themes that fire the header hook twice from duplicating the placement.
	 *
	 * @var bool
	 */
	private static bool $rendered = false;

	/** Registers supported public extension points before regular plugins and the theme load. */
	public static function boot(): void {
		if ( in_array( self::request_path(), array( self::PLAYEROK_IMAGE, self::SIRUS_IMAGE, self::SIRUS_LINK ), true ) && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}

		add_filter( 'option_td_011', array( __CLASS__, 'suppress_legacy_header' ), 100 );
		add_filter( 'option_ad_inserter', array( __CLASS__, 'suppress_legacy_article_block' ), 100 );
		add_filter( 'the_content', array( __CLASS__, 'prepend_article_placement' ), 8 );
		foreach ( array( 'rocket_delay_js_exclusions', 'perfmatters_delay_js_exclusions', 'rocket_rucss_external_exclusions', 'perfmatters_rucss_excluded_stylesheets' ) as $hook ) {
			add_filter( $hook, array( __CLASS__, 'preserve_assets' ) );
		}
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_styles' ) );
		add_action( 'td_wp_booster_after_header', array( __CLASS__, 'render_header' ), 20 );
		add_action( 'template_redirect', array( __CLASS__, 'maybe_serve_first_party_route' ), -1000 );

		// The disposable integration theme omits Standard Pack, which owns the production hook.
		if ( function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type() ) {
			add_action( 'wp_body_open', array( __CLASS__, 'render_header' ), 100 );
		}
	}

	/**
	 * Removes only the known direct-partner header code from Newspaper's runtime copy.
	 *
	 * @param mixed $options Newspaper theme options.
	 * @return mixed
	 */
	public static function suppress_legacy_header( $options ) {
		if ( ! self::should_filter_legacy_options() || ! is_array( $options ) ) {
			return $options;
		}

		$code = $options['td_ads']['header']['ad_code'] ?? '';
		if ( ! is_string( $code ) || ! self::is_legacy_header_code( $code ) ) {
			return $options;
		}

		$options['td_ads']['header']['ad_code'] = '';

		return $options;
	}

	/**
	 * Removes only Ad Inserter block 2 when it is still the known duplicate Sirus creative.
	 *
	 * Ad Inserter stores its array in a versioned string, so the filtered return value must
	 * retain that format. This changes only the frontend copy and never writes the option.
	 *
	 * @param mixed $stored_value Raw Ad Inserter option.
	 * @return mixed
	 */
	public static function suppress_legacy_article_block( $stored_value ) {
		if ( ! self::should_filter_legacy_options() ) {
			return $stored_value;
		}

		$encoded = is_string( $stored_value ) && str_starts_with( $stored_value, ':AI:' );
		$value   = $encoded ? self::decode_ad_inserter_option( $stored_value ) : $stored_value;
		$code    = is_array( $value ) && isset( $value[2]['code'] ) && is_string( $value[2]['code'] )
			? $value[2]['code']
			: '';

		if ( ! self::is_legacy_article_code( $code ) ) {
			return $stored_value;
		}

		$value[2]['code'] = '';

		return $encoded ? ':AI:' . base64_encode( serialize( $value ) ) : $value; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize,WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Required by Ad Inserter's trusted option format.
	}

	/** Loads the small layout stylesheet only on eligible public requests. */
	public static function enqueue_styles(): void {
		if ( ! self::should_render_public_request() ) {
			return;
		}

		wp_enqueue_style(
			'manacost-partner-placements',
			plugin_dir_url( __FILE__ ) . 'manacost-partner-placements/partner-placements.css',
			array(),
			'1.3.1'
		);
		wp_enqueue_script(
			'manacost-partner-placements',
			plugin_dir_url( __FILE__ ) . 'manacost-partner-placements/partner-placements.js',
			array(),
			'1.3.1',
			array( 'in_footer' => true )
		);
		wp_script_add_data( 'manacost-partner-placements', 'strategy', 'defer' );
	}

	/**
	 * Keeps first-interaction controls and runtime state selectors out of optimizers.
	 *
	 * @param mixed $exclusions Existing optimizer rules.
	 * @return mixed
	 */
	public static function preserve_assets( $exclusions ) {
		if ( ! is_array( $exclusions ) ) {
			return $exclusions;
		}

		$exclusions[] = '/wp-content/mu-plugins/manacost-partner-placements/partner-placements.js';
		$exclusions[] = '/wp-content/mu-plugins/manacost-partner-placements/partner-placements.css';

		return array_values( array_unique( $exclusions ) );
	}

	/**
	 * Adds the direct Sirus placement before the main body of a single article.
	 *
	 * @param string $content Main article content.
	 */
	public static function prepend_article_placement( string $content ): string {
		if (
			! self::should_render_public_request()
			|| ! is_singular( 'post' )
			|| ! in_the_loop()
			|| ! is_main_query()
			|| false !== strpos( $content, 'class="site-opening-note"' )
		) {
			return $content;
		}

		return self::sirus_placement_markup() . $content;
	}

	/** Serves fixed first-party partner images and the existing Sirus outbound route. */
	public static function maybe_serve_first_party_route(): void {
		if ( ! self::should_filter_legacy_options() ) {
			return;
		}

		$path = self::request_path();
		if ( self::SIRUS_LINK === $path ) {
			nocache_headers();
			wp_redirect( self::SIRUS_URL, 302, 'Manacost' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}

		if ( self::SIRUS_IMAGE === $path ) {
			$file = __DIR__ . '/manacost-partner-placements/sirus-neverest.webp';
			if ( ! is_readable( $file ) ) {
				self::render_asset_error();
			}
			$body = file_get_contents( $file, false, null, 0, 1048577 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bundled local image.
			self::render_webp( $body );
		}

		if ( self::PLAYEROK_IMAGE !== $path ) {
			return;
		}

		$response = wp_safe_remote_get(
			self::PLAYEROK_SOURCE,
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 1048576,
				'headers'             => array( 'Accept' => 'image/webp' ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			self::render_asset_error();
		}

		$body                = wp_remote_retrieve_body( $response );
		$content_type_header = wp_remote_retrieve_header( $response, 'content-type' );
		$content_type        = is_string( $content_type_header )
			? strtolower( trim( $content_type_header ) )
			: '';
		if ( 'image/webp' !== $content_type ) {
			self::render_asset_error();
		}

		self::render_webp( $body );
	}

	/**
	 * Sends the WebP bytes through the first-party image route.
	 *
	 * @param string|false $body Image bytes or local file read failure.
	 */
	private static function render_webp( string|false $body ): never {
		if ( false === $body || strlen( $body ) < 1024 || strlen( $body ) > 1048576 ) {
			self::render_asset_error();
		}

		status_header( 200 );
		header( 'Content-Type: image/webp' );
		header( 'Content-Length: ' . strlen( $body ) );
		header( 'Cache-Control: public, max-age=86400, stale-if-error=604800' );
		header( 'ETag: "' . hash( 'sha256', $body ) . '"' );
		header( 'X-Content-Type-Options: nosniff' );
		echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Validated binary WebP response.
		exit;
	}

	/** Renders both direct partners once after the public Newspaper header. */
	public static function render_header(): void {
		if ( self::$rendered || ! self::should_render_public_request() ) {
			return;
		}

		self::$rendered = true;
		$slides         = self::slides();
		// Extra slide from the «Рекламные места» admin; the filter returns escaped markup.
		$extra = (string) apply_filters( 'manacost_partner_header_extra_items', '' );
		if ( array() === $slides && '' === $extra ) {
			return;
		}
		$first = true;
		?>
		<aside class="site-partnership" data-interval="<?php echo esc_attr( (string) ( self::rotation_seconds() * 1000 ) ); ?>" aria-label="<?php echo esc_attr( 'Партнёры сайта' ); ?>">
			<a class="site-masthead-mark" href="<?php echo esc_url( home_url( '/' ) ); ?>" aria-label="<?php echo esc_attr( 'Манакост — главная' ); ?>">
				<img src="<?php echo esc_url( self::BRAND_IMAGE ); ?>" width="321" height="234" alt="" decoding="async">
			</a>
			<div class="site-partnership__inner">
				<div class="site-partnership__items">
					<?php
					// Preload every creative: a hidden later slide must not wait for lazy loading.
					foreach ( $slides as $slide ) {
						echo self::slide_markup( $slide, $first ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
						$first = false;
					}
					echo $extra; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts by HS_Ad_Slots_Render.
					?>
				</div>
				<div class="site-partnership__links">
					<?php foreach ( $slides as $slide ) : ?>
						<a href="<?php echo esc_url( $slide['href'] ); ?>" target="_blank" rel="sponsored noopener noreferrer"><?php echo esc_html( $slide['name'] ); ?></a>
					<?php endforeach; ?>
				</div>
			</div>
		</aside>
		<?php
	}

	/**
	 * Seconds each header slide stays on screen; the «Рекламные места» admin may change it.
	 */
	public static function rotation_seconds(): int {
		$seconds = (int) apply_filters( 'manacost_partner_rotation_seconds', 6 );
		return max( 3, min( 30, $seconds ) );
	}

	/**
	 * Built-in header slides and the article opening banner. The «Рекламные места»
	 * admin may replace a link or picture, add an erid label, or hide an item.
	 *
	 * @return array{primary: PartnerItem, secondary: PartnerItem, opening: PartnerItem}
	 */
	public static function defaults(): array {
		$sirus = array(
			'name'  => 'Sirus',
			'link'  => self::SIRUS_URL,
			'href'  => self::SIRUS_LINK,
			'src'   => self::SIRUS_CREATIVE,
			'alt'   => 'Sirus',
			'label' => '',
			'id'    => 0,
		);
		return array(
			'primary'   => array(
				'name'  => 'Playerok',
				'link'  => self::PLAYEROK_URL,
				'href'  => self::PLAYEROK_URL,
				'src'   => self::PLAYEROK_IMAGE,
				'alt'   => 'Playerok',
				'label' => '',
				'id'    => 0,
			),
			'secondary' => $sirus,
			'opening'   => array_merge( $sirus, array( 'alt' => '' ) ),
		);
	}

	/**
	 * Header slides after the admin overrides, in display order.
	 *
	 * @return list<PartnerItem>
	 */
	private static function slides(): array {
		$defaults = self::defaults();
		$slides   = array();
		foreach ( array( 'primary', 'secondary' ) as $key ) {
			$slide = self::item( $key, $defaults[ $key ] );
			if ( null !== $slide ) {
				$slides[] = $slide;
			}
		}
		return $slides;
	}

	/**
	 * One item passed through the override filter; null hides it.
	 *
	 * @param string               $key     primary, secondary or opening.
	 * @param array<string, mixed> $fallback Built-in values.
	 * @phpstan-param PartnerItem $fallback
	 * @return PartnerItem|null
	 */
	private static function item( string $key, array $fallback ): ?array {
		$item = apply_filters( 'manacost_partner_item', $fallback, $key );
		if ( ! is_array( $item ) ) {
			return null;
		}
		foreach ( array( 'name', 'href', 'src' ) as $field ) {
			if ( ! isset( $item[ $field ] ) || ! is_string( $item[ $field ] ) || '' === $item[ $field ] ) {
				return $fallback;
			}
		}
		return array(
			'name'  => $item['name'],
			'link'  => is_string( $item['link'] ?? null ) ? $item['link'] : '',
			'href'  => $item['href'],
			'src'   => $item['src'],
			'webp'  => is_string( $item['webp'] ?? null ) ? $item['webp'] : '',
			'alt'   => is_string( $item['alt'] ?? null ) ? $item['alt'] : '',
			'label' => is_string( $item['label'] ?? null ) ? $item['label'] : '',
			'id'    => is_int( $item['id'] ?? null ) ? $item['id'] : 0,
		);
	}

	/**
	 * One carousel slide.
	 *
	 * @param array<string, mixed> $slide Slide.
	 * @phpstan-param PartnerItem $slide
	 * @param bool                 $first Whether it is shown first.
	 */
	private static function slide_markup( array $slide, bool $first ): string {
		$priority = $first ? '' : ' fetchpriority="low"';
		if ( $first && ( ! function_exists( 'is_singular' ) || ! is_singular() ) ) {
			$priority = ' fetchpriority="high"';
		}
		$image = '<img src="' . esc_url( $slide['src'] ) . '" width="729" height="90" alt="' . esc_attr( $slide['alt'] ) . '" decoding="async" loading="eager"' . $priority . ' data-no-lazy="1">';
		return '<a class="site-partnership__item" href="' . esc_url( $slide['href'] ) . '" target="_blank" rel="sponsored noopener noreferrer" aria-label="' . esc_attr( $slide['name'] . ' — партнёр Manacost' ) . '"' . self::tracking( $slide ) . '>'
			. '<span class="site-partnership__fallback">' . esc_html( $slide['name'] ) . '</span>'
			. self::picture( $image, $slide['webp'] ?? '' )
			. ( '' !== $slide['label'] ? '<span class="site-partnership__erid">' . esc_html( $slide['label'] ) . '</span>' : '' )
			. '</a>';
	}

	/**
	 * View counter attribute for items managed in the admin.
	 *
	 * @param array{id: int} $item Item.
	 */
	private static function tracking( array $item ): string {
		return $item['id'] > 0 ? ' data-hs-ad="' . esc_attr( (string) $item['id'] ) . '"' : '';
	}

	/**
	 * Retain the original image for browsers without WebP support.
	 *
	 * @param string $image Escaped image markup.
	 * @param string $webp  Optional optimized URL.
	 */
	private static function picture( string $image, string $webp ): string {
		return '' === $webp ? $image : '<picture><source type="image/webp" srcset="' . esc_url( $webp ) . '">' . $image . '</picture>';
	}

	/** Builds the visible first-party placement used at the article opening. */
	private static function sirus_placement_markup(): string {
		$item = self::item( 'opening', self::defaults()['opening'] );
		if ( null === $item ) {
			return '';
		}
		$image = '<img src="' . esc_url( $item['src'] ) . '" width="729" height="90" alt="' . esc_attr( $item['alt'] ) . '" decoding="async" loading="lazy">';
		return '<aside class="site-opening-note" aria-label="' . esc_attr( 'Реклама: ' . $item['name'] ) . '"' . self::tracking( $item ) . '>'
			. '<a class="site-opening-note__link" href="' . esc_url( $item['href'] ) . '" target="_blank" rel="sponsored noopener noreferrer" aria-label="' . esc_attr( $item['name'] . ' — партнёр Manacost' ) . '">'
			. self::picture( $image, $item['webp'] ?? '' )
			. '</a>'
			. ( '' !== $item['label'] ? '<span class="site-opening-note__erid">' . esc_html( $item['label'] ) . '</span>' : '' )
			. '</aside>';
	}

	/**
	 * Opening banner markup for the trial page of the «Рекламные места» admin.
	 */
	public static function opening_markup(): string {
		return self::sirus_placement_markup();
	}

	/** Returns the normalized request path without trusting query input. */
	private static function request_path(): string {
		$request_uri = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] )
			? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) )
			: '/';
		$path        = wp_parse_url( $request_uri, PHP_URL_PATH );

		return is_string( $path ) ? $path : '/';
	}

	/** Sends a bounded failure response without exposing the upstream error. */
	private static function render_asset_error(): never {
		status_header( 503 );
		header( 'Cache-Control: no-store' );
		header( 'Content-Type: text/plain; charset=utf-8' );
		echo 'Asset temporarily unavailable';
		exit;
	}

	/**
	 * Decodes Ad Inserter's trusted database format without allowing object creation.
	 *
	 * @param string $stored_value Encoded option value.
	 * @return mixed
	 */
	private static function decode_ad_inserter_option( string $stored_value ) {
		$serialized = base64_decode( substr( $stored_value, 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Required by Ad Inserter's trusted option format.
		if ( false === $serialized ) {
			return null;
		}

		return unserialize( $serialized, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize
	}

	/**
	 * Checks whether the Newspaper slot still contains the direct-partner rotator.
	 *
	 * @param string $code Stored Newspaper header code.
	 */
	private static function is_legacy_header_code( string $code ): bool {
		return false !== strpos( $code, 'banner-rotator' )
			&& (
				false !== strpos( $code, 'plrk.co/p/' )
				|| false !== strpos( $code, 'sirus.cc/hsmanacost' )
			);
	}

	/**
	 * Checks whether Ad Inserter block 2 is still the known Sirus duplicate.
	 *
	 * @param string $code Stored Ad Inserter block code.
	 */
	private static function is_legacy_article_code( string $code ): bool {
		return false !== strpos( $code, 'sirus.cc/hsmanacost' )
			&& false !== strpos( $code, '728h90.png' );
	}

	/** Returns whether the current request is a public page on a project host. */
	private static function should_render_public_request(): bool {
		if ( ! self::should_filter_legacy_options() ) {
			return false;
		}

		if (
			is_feed()
			|| is_preview()
			|| is_robots()
			|| is_trackback()
		) {
			return false;
		}

		return true;
	}

	/**
	 * Checks only request state that is safe while regular plugins load options.
	 *
	 * Query-dependent conditional tags belong in should_render_public_request().
	 */
	private static function should_filter_legacy_options(): bool {
		if (
			! self::feature_enabled()
			|| is_admin()
			|| wp_doing_ajax()
			|| ( defined( 'REST_REQUEST' ) && REST_REQUEST )
		) {
			return false;
		}

		$host = self::request_host();
		if ( in_array( $host, array( 'hs-manacost.ru', 'www.hs-manacost.ru', 'hs-manacost.com', 'www.hs-manacost.com', 'test.hs-manacost.ru' ), true ) ) {
			return true;
		}

		return function_exists( 'wp_get_environment_type' )
			&& 'local' === wp_get_environment_type()
			&& in_array( $host, array( '127.0.0.1', 'localhost' ), true );
	}

	/** Gets the current request host without assuming the shared WordPress home URL. */
	private static function request_host(): string {
		$host = isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] )
			? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) )
			: (string) wp_parse_url( home_url(), PHP_URL_HOST );
		$host = (string) wp_parse_url( 'https://' . $host, PHP_URL_HOST );

		return strtolower( rtrim( $host, '.' ) );
	}

	/** Reads the emergency kill switch, which defaults to enabled. */
	private static function feature_enabled(): bool {
		if ( ! defined( 'MANACOST_PARTNER_PLACEMENTS_ENABLED' ) ) {
			return true;
		}

		$value = constant( 'MANACOST_PARTNER_PLACEMENTS_ENABLED' );
		if ( is_bool( $value ) ) {
			return $value;
		}

		return ! in_array( strtolower( trim( (string) $value ) ), array( '0', 'false', 'off', 'no' ), true );
	}
}

Manacost_Partner_Placements::boot();
