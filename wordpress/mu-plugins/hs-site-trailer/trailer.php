<?php
/**
 * Trailer of the site's new features.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Prints the same markup for everybody, so page caches stay shared. What a reader sees is decided in the browser by
 * state.js: a reader who has watched or put the trailer away gets the Telegram strip back in its place.
 */
final class HS_Site_Trailer {

	public const DISABLE_OPTION = 'hs_site_trailer_disabled';
	/** Browser storage name; also keeps the inline script out of the optimizers. */
	public const KEY = 'hs-site-trailer';
	/** Folder of the videos in uploads: they are too large for Git, the names carry a hash of the content. */
	public const FOLDER = 'hs-site-trailer';
	public const FILES  = array(
		'film' => array(
			'wide' => 'film-16x9-18db71ded8.mp4',
			'tall' => 'film-9x16-d09ca5b38d.mp4',
		),
		'loop' => array(
			'wide' => 'loop-16x9-9f8b479dac.mp4',
			'tall' => 'loop-9x16-f48b97d73a.mp4',
		),
	);
	/** The trailer runs through 13 January 2027, Moscow time. */
	private const UNTIL = '2027-01-14T00:00:00+03:00';

	/** Hook registration. */
	public static function register(): void {
		add_action( 'wp_head', array( self::class, 'head' ), 1 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'enqueue' ), 30 );
		foreach ( array( 'rocket_delay_js_exclusions', 'rocket_excluded_inline_js_content', 'perfmatters_delay_js_exclusions' ) as $hook ) {
			add_filter( $hook, array( self::class, 'keep' ) );
		}
		foreach ( array( 'add_option_', 'update_option_', 'delete_option_' ) as $prefix ) {
			add_action( $prefix . self::DISABLE_OPTION, array( self::class, 'switched' ) );
		}
	}

	/** Whether this response carries the trailer. */
	public static function active(): bool {
		return self::ends() > time() && ! get_option( self::DISABLE_OPTION ) && self::is_public_page() && self::has_files();
	}

	/** Strip under the menu; empty when there is nothing to show. The link leads to the video itself, for a new tab. */
	public static function strip(): string {
		if ( ! self::active() ) {
			return '';
		}
		return '<aside class="hs-trailer-strip td-container-wrap" aria-label="' . esc_attr( 'Ролик о новинках сайта' ) . '">'
			. '<a class="hs-trailer-strip__open" href="' . esc_url( self::media( 'film', 'wide' ) ) . '" data-hs-trailer="open">'
			. '<span class="hs-trailer-strip__text"><span class="hs-trailer-strip__site">' . esc_html( 'Манакост обновился:' ) . ' </span>'
			. '<span class="hs-trailer-strip__what">' . esc_html( 'семь новинок за 55 секунд' ) . '</span></span>'
			. '<span class="hs-trailer-strip__play"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M8 5v14l11-7z"/></svg>' . esc_html( 'Смотреть' ) . '</span></a>'
			. '<button class="hs-trailer-strip__hide" type="button" data-hs-trailer="hide" aria-label="' . esc_attr( 'Скрыть полоску' ) . '">'
			. '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M19 6.4 17.6 5 12 10.6 6.4 5 5 6.4l5.6 5.6L5 17.6 6.4 19l5.6-5.6 5.6 5.6 1.4-1.4-5.6-5.6z"/></svg></button></aside>';
	}

	/** Strip styles and the script that chooses between the two strips before the header is painted. */
	public static function head(): void {
		if ( ! self::active() ) {
			return;
		}
		$url    = plugin_dir_url( __FILE__ );
		$config = array(
			'key'   => self::KEY,
			'until' => self::ends() * 1000,
			// The sign-up page is no place for a window in the corner.
			'quiet' => is_page( 'account' ),
			'style' => $url . 'trailer.css?ver=' . self::version( 'trailer.css' ),
			'film'  => self::sources( 'film' ),
			'loop'  => self::sources( 'loop' ),
		);
		$style  = str_replace( '__ICON__', esc_url( $url . 'img/crystal.webp' ), self::source( 'strip.css' ) );
		$script = str_replace( '__CONFIG__', (string) wp_json_encode( $config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ), self::source( 'state.js' ) );
		echo '<style id="hs-site-trailer-strip">' . $style . "</style>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bundled stylesheet with an escaped address.
		echo '<script id="hs-site-trailer-state" data-cfasync="false" data-no-minify="1">' . $script . "</script>\n"; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- bundled script with an encoded configuration.
	}

	/** Window, player and their events. */
	public static function enqueue(): void {
		if ( self::active() ) {
			wp_enqueue_script(
				'hs-site-trailer',
				plugin_dir_url( __FILE__ ) . 'trailer.js',
				array(),
				self::version( 'trailer.js' ),
				array(
					'strategy'  => 'defer',
					'in_footer' => true,
				)
			);
		}
	}

	/**
	 * Run the scripts at once.
	 *
	 * @param mixed $rules Optimizer rules.
	 * @return mixed
	 */
	public static function keep( $rules ) {
		if ( is_array( $rules ) ) {
			$rules[] = self::KEY;
		}
		return $rules;
	}

	/** Cached pages lose or get the trailer right after the switch. */
	public static function switched(): void {
		if ( class_exists( 'Manacost_Cache_Purge' ) ) {
			Manacost_Cache_Purge::purge_after_ad_slots_change();
		}
	}

	/** Unix time of the end. */
	private static function ends(): int {
		/**
		 * End of the trailer. Tests move it, the site keeps the constant.
		 *
		 * @param int $ends Unix time.
		 */
		return (int) apply_filters( 'hs_site_trailer_ends', (int) strtotime( self::UNTIL ) );
	}

	/** Pages for readers only: no feeds, drafts, frames, editors or PDF copies of guides. */
	private static function is_public_page(): bool {
		return ! ( is_admin() || is_feed() || is_preview() || is_customize_preview() || is_embed() || is_robots()
			|| defined( 'MANACOST_GUIDE_PDF_RENDERING' )
			|| isset( $_GET['td_action'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- presence only, tagDiv Composer's frame.
	}

	/** The videos are uploaded apart from the code; without one of them nothing is shown. */
	private static function has_files(): bool {
		$folder = wp_get_upload_dir()['basedir'] . '/' . self::FOLDER . '/';
		foreach ( self::FILES as $files ) {
			foreach ( $files as $file ) {
				if ( ! is_file( $folder . $file ) ) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Address of a video on the host the reader is on.
	 *
	 * @param string $kind  Film or loop.
	 * @param string $shape Wide or tall.
	 */
	private static function media( string $kind, string $shape ): string {
		return wp_make_link_relative( wp_get_upload_dir()['baseurl'] ) . '/' . self::FOLDER . '/' . self::FILES[ $kind ][ $shape ];
	}

	/**
	 * Both shapes of a video with their still pictures.
	 *
	 * @param string $kind Film or loop.
	 * @return array<string, array{src: string, poster: string}>
	 */
	private static function sources( string $kind ): array {
		$sources = array();
		foreach (
			array(
				'wide' => '16x9',
				'tall' => '9x16',
			) as $shape => $ratio
		) {
			$sources[ $shape ] = array(
				'src'    => self::media( $kind, $shape ),
				'poster' => plugin_dir_url( __FILE__ ) . 'img/' . $kind . '-' . $ratio . '.webp',
			);
		}
		return $sources;
	}

	/**
	 * Text of a bundled file.
	 *
	 * @param string $file File of this folder.
	 */
	private static function source( string $file ): string {
		return trim( (string) file_get_contents( __DIR__ . '/' . $file ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- bundled local file.
	}

	/**
	 * Version of a bundled asset.
	 *
	 * @param string $file File of this folder.
	 */
	private static function version( string $file ): string {
		return (string) filemtime( __DIR__ . '/' . $file );
	}
}
