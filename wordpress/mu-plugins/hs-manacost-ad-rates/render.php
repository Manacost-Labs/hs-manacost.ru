<?php
/**
 * Public output of advertising formats and prices.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Shortcodes for the advertiser page. Markup matches the page's own `.hsad` styles.
 *
 * [hs_ad_formats platform="site|telegram|vk"] — format table with prices.
 * [hs_ad_value key="package_discount|response_time|vk_subscribers|vk_views"] — one value.
 *
 * @phpstan-import-type AdData from HS_Ad_Rates_Model
 * @phpstan-import-type AdFormat from HS_Ad_Rates_Model
 */
final class HS_Ad_Rates_Render {

	/** Static schematic thumbnails; the content is code-owned and contains no user data. */
	private const MOCKS = array(
		'brand'  => '<span class="hl" style="left:0;top:0;bottom:0;width:14%"></span><span class="hl" style="right:0;top:0;bottom:0;width:14%"></span><span class="hl" style="left:14%;right:14%;top:0;height:22%"></span><span class="pg" style="left:18%;right:18%;top:30%;bottom:0"></span><span class="ln" style="left:20%;right:20%;top:42%"></span><span class="ln" style="left:20%;right:20%;top:55%"></span><span class="ln" style="left:20%;right:20%;top:68%"></span>',
		'inline' => '<span class="pg" style="left:14%;right:14%;top:0;bottom:0"></span><span class="ln" style="left:20%;right:20%;top:12%"></span><span class="ln" style="left:20%;right:20%;top:25%"></span><span class="hl" style="left:20%;right:20%;top:40%;height:24%"></span><span class="ln" style="left:20%;right:20%;top:74%"></span><span class="ln" style="left:20%;right:20%;top:87%"></span>',
		'popup'  => '<span class="pg" style="left:14%;right:14%;top:0;bottom:0"></span><span class="ln" style="left:20%;right:20%;top:12%"></span><span class="ln" style="left:20%;right:20%;top:28%"></span><span class="ln" style="left:20%;right:20%;top:44%"></span><span class="ln" style="left:20%;right:20%;top:60%"></span><span class="ln" style="left:20%;right:20%;top:76%"></span><span class="dim"></span><span class="hl" style="left:30%;right:30%;top:22%;bottom:22%"></span>',
		'native' => '<span class="pg" style="left:8%;right:8%;top:0;bottom:0"></span><span class="cd" style="left:12%;width:22%;top:16%;bottom:16%"></span><span class="hl" style="left:39%;width:22%;top:16%;bottom:16%"></span><span class="cd" style="left:66%;width:22%;top:16%;bottom:16%"></span>',
		'decks'  => '<span class="pg" style="left:12%;right:12%;top:0;bottom:0"></span><span class="cd" style="left:16%;right:16%;top:8%;height:14%"></span><span class="cd" style="left:16%;right:16%;top:28%;height:14%"></span><span class="cd" style="left:16%;right:16%;top:68%;height:14%"></span><span class="hl" style="left:16%;right:16%;top:48%;height:14%"></span>',
		'tg'     => '<span class="ph"></span><span class="bb" style="top:18%;width:20%"></span><span class="hl" style="left:38%;width:24%;top:42%;height:40%"></span>',
		'tgn'    => '<span class="ph"></span><span class="bb" style="top:18%;width:20%"></span><span class="bb" style="top:42%;width:24%;height:40%"></span><span class="hl" style="left:38%;width:24%;top:70%;height:12%"></span>',
		'vk'     => '<span class="pg" style="left:18%;right:18%;top:0;bottom:0"></span><span class="av"></span><span class="hl" style="left:22%;right:22%;top:30%;height:44%"></span><span class="ln" style="left:22%;right:40%;top:82%"></span>',
	);

	/** Hook registration. */
	public static function register(): void {
		add_shortcode( 'hs_ad_formats', array( self::class, 'formats_shortcode' ) );
		add_shortcode( 'hs_ad_value', array( self::class, 'value_shortcode' ) );
	}

	/**
	 * [hs_ad_formats platform="site"].
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public static function formats_shortcode( $atts ): string {
		$atts     = shortcode_atts( array( 'platform' => 'site' ), is_array( $atts ) ? $atts : array(), 'hs_ad_formats' );
		$platform = sanitize_key( (string) $atts['platform'] );
		if ( ! isset( HS_Ad_Rates_Model::PLATFORMS[ $platform ] ) ) {
			return '';
		}
		return self::table( HS_Ad_Rates_Model::get(), $platform );
	}

	/**
	 * [hs_ad_value key="response_time"].
	 *
	 * @param mixed $atts Shortcode attributes.
	 */
	public static function value_shortcode( $atts ): string {
		$atts = shortcode_atts( array( 'key' => '' ), is_array( $atts ) ? $atts : array(), 'hs_ad_value' );
		return esc_html( self::value( HS_Ad_Rates_Model::get(), sanitize_key( (string) $atts['key'] ) ) );
	}

	/**
	 * Plain-text value for one allowlisted key.
	 *
	 * @param array<string, mixed> $data Rates data.
	 * @phpstan-param AdData $data
	 * @param string               $key  Setting key.
	 */
	public static function value( array $data, string $key ): string {
		$settings = $data['settings'];
		if ( 'package_discount' === $key ) {
			return HS_Ad_Rates_Model::discount_label( $settings['package_discount'] );
		}
		if ( ! isset( HS_Ad_Rates_Model::SETTING_TEXTS[ $key ] ) ) {
			return '';
		}
		$text = $settings[ $key ];
		if ( '' === $text ) {
			return 'response_time' === $key ? HS_Ad_Rates_Model::default_settings()['response_time'] : '—';
		}
		return $text;
	}

	/**
	 * Format table for one platform; hidden formats are skipped.
	 *
	 * @param array<string, mixed> $data     Rates data.
	 * @phpstan-param AdData $data
	 * @param string               $platform Platform key.
	 */
	public static function table( array $data, string $platform ): string {
		$rows = '';
		foreach ( $data['formats'] as $format ) {
			if ( $platform === $format['platform'] && $format['enabled'] ) {
				$rows .= self::row( $format );
			}
		}
		if ( '' === $rows ) {
			return '<p class="hsad-note">Сейчас здесь нет открытых форматов — напишите нам, подберём размещение.</p>';
		}
		return '<table class="hsad-fmt"><thead><tr><th>Формат</th><th>Охват</th><th>Цена</th></tr></thead><tbody>' . $rows . '</tbody></table>';
	}

	/**
	 * One table row.
	 *
	 * @param array<string, mixed> $format Format.
	 * @phpstan-param AdFormat $format
	 */
	private static function row( array $format ): string {
		$mock  = self::MOCKS[ $format['mock'] ] ?? '';
		$desc  = '' !== $format['description'] ? '<small>' . esc_html( $format['description'] ) . '</small>' : '';
		$reach = '' !== $format['reach'] ? esc_html( self::keep_units( $format['reach'] ) ) : '—';
		$price = '<b class="hsad-price">' . esc_html( HS_Ad_Rates_Model::price_label( $format['price'] ) ) . '</b>';
		if ( null !== $format['price'] ) {
			$price .= '<small class="hsad-unit">' . esc_html( HS_Ad_Rates_Model::UNITS[ $format['unit'] ] ?? '' ) . '</small>';
		}
		return '<tr><td class="hsad-f"><span class="hsad-mock" aria-hidden="true">' . $mock . '</span><span><b>' . esc_html( $format['title'] ) . '</b>' . $desc . '</span></td>'
			. '<td data-label="Охват">' . $reach . '</td><td data-label="Цена">' . $price . '</td></tr>';
	}

	/**
	 * Keeps numbers attached to their units («106 тыс.», «4–5,6 тыс.») on narrow screens.
	 *
	 * @param string $text Plain text.
	 */
	private static function keep_units( string $text ): string {
		return (string) preg_replace( '/(\d) (тыс\.|млн|₽|%)/u', "\$1\u{00A0}\$2", $text );
	}
}
