<?php
/**
 * Advertising slots: a private report page the advertiser opens without an account.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-static-assets/version.php';

/**
 * Each creative has a secret link derived from the site salt; the page shows
 * the place, the creative, its dates and the views and clicks by day.
 *
 * @phpstan-import-type Creative from HS_Ad_Slots_Model
 */
final class HS_Ad_Slots_Report {

	public const BASE = '/reklama-otchet/';

	/** Days in the daily table. */
	private const DAYS = 30;

	/**
	 * Secret part of the report link of one creative.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	public static function token( array $creative ): string {
		return substr( hash_hmac( 'sha256', 'hs-ad-report|' . $creative['id'] . '|' . $creative['created'], wp_salt( 'auth' ) ), 0, 24 );
	}

	/**
	 * Report link of one creative.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	public static function url( array $creative ): string {
		return home_url( self::BASE . self::token( $creative ) . '/' );
	}

	/**
	 * Token from /reklama-otchet/{token}/ or null.
	 *
	 * @param string $path Request path.
	 */
	public static function token_from_path( string $path ): ?string {
		return 1 === preg_match( '#^' . preg_quote( self::BASE, '#' ) . '([a-f0-9]{24})/?$#', $path, $match ) ? $match[1] : null;
	}

	/**
	 * Creative whose report link carries this token, current or archived.
	 *
	 * @param string $token Token from the link.
	 * @return Creative|null
	 */
	public static function find( string $token ): ?array {
		$all = array_merge( array_values( HS_Ad_Slots_Model::store()['slots'] ), HS_Ad_Slots_Model::archived() );
		foreach ( $all as $creative ) {
			if ( $creative['id'] > 0 && hash_equals( self::token( $creative ), $token ) ) {
				return $creative;
			}
		}
		return null;
	}

	/**
	 * Sends the report page, or a plain 404 for an unknown link.
	 *
	 * @param string $token Token from the link.
	 */
	public static function serve( string $token ): never {
		$creative = self::find( $token );
		if ( null !== $creative && isset( $_GET['csv'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The secret token is the access check.
			self::send_csv( $creative );
		}
		status_header( null === $creative ? 404 : 200 );
		header( 'Content-Type: text/html; charset=utf-8' );
		echo self::document( $creative ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built from escaped parts.
		exit;
	}

	/**
	 * Address of the CSV file with the numbers by day.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	public static function csv_url( array $creative ): string {
		return add_query_arg( 'csv', '1', self::url( $creative ) );
	}

	/**
	 * Views and clicks by day since the placement started, newest first, for Excel.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	public static function csv( array $creative ): string {
		$days  = min( 400, max( 1, (int) ceil( ( time() - max( $creative['starts'], $creative['created'] ) ) / DAY_IN_SECONDS ) + 1 ) );
		$lines = array( 'Дата;Показы;Клики;CTR' );
		foreach ( HS_Ad_Slots_Stats::daily( $creative['id'], $days ) as $day ) {
			$lines[] = implode( ';', array( $day['day'], (string) $day['views'], (string) $day['clicks'], HS_Ad_Slots_Stats::ctr( $day['views'], $day['clicks'] ) ) );
		}
		// A byte order mark makes Excel read the file as UTF-8.
		return "\xEF\xBB\xBF" . implode( "\r\n", $lines ) . "\r\n";
	}

	/**
	 * Sends the CSV file as a download.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function send_csv( array $creative ): never {
		status_header( 200 );
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="reklama-' . sanitize_file_name( $creative['slot'] ) . '-' . gmdate( 'Y-m-d' ) . '.csv"' );
		echo self::csv( $creative ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Plain-text CSV of numbers and dates.
		exit;
	}

	/**
	 * Standalone page in the style of the showcase.
	 *
	 * @param array<string, mixed>|null $creative Creative or null for an unknown link.
	 * @phpstan-param Creative|null $creative
	 */
	public static function document( ?array $creative ): string {
		$css  = plugins_url( 'showcase.css', __FILE__ ) . '?ver=' . rawurlencode( hs_static_asset_version( __DIR__ . '/showcase.css', HS_Ad_Slots_Render::VERSION ) );
		$icon = get_site_icon_url( 64 );
		$body = null === $creative
			? '<section class="hs-ad-sc-hero"><h1>Отчёт не найден</h1><p>Ссылка устарела или в ней опечатка. Попросите у редакции новую ссылку: ' . esc_html( HS_Ad_Slots_Showcase::CONTACT_EMAIL ) . '.</p></section>'
			: self::body( $creative );
		return '<!doctype html><html lang="ru"><head><meta charset="utf-8">'
			. '<meta name="viewport" content="width=device-width, initial-scale=1">'
			. '<meta name="robots" content="noindex, nofollow">'
			. '<meta name="referrer" content="no-referrer">'
			. '<title>Отчёт о размещении — Манакост</title>'
			. ( '' !== $icon ? '<link rel="icon" href="' . esc_url( $icon ) . '">' : '' )
			. '<link rel="stylesheet" href="' . esc_url( $css ) . '">' // phpcs:ignore WordPress.WP.EnqueuedResources.NonEnqueuedStylesheet -- Standalone page outside the theme, no wp_head().
			. '</head><body class="hs-ad-showcase-page">'
			. '<header class="hs-ad-sc-top"><a class="hs-ad-sc-home" href="' . esc_url( home_url( '/' ) ) . '">Манакост</a>'
			. '<a class="hs-ad-sc-button" href="' . esc_url( 'mailto:' . HS_Ad_Slots_Showcase::CONTACT_EMAIL ) . '">Написать редакции</a></header>'
			. '<main class="hs-ad-sc-main hs-ad-sc-report">' . $body . '</main></body></html>';
	}

	/**
	 * Place, creative, totals and the daily table.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function body( array $creative ): string {
		$def    = HS_Ad_Slots_Catalog::get( $creative['slot'] );
		$title  = null !== $def ? $def['title'] : $creative['slot'];
		$since  = max( 1, (int) ceil( ( time() - max( $creative['starts'], $creative['created'] ) ) / DAY_IN_SECONDS ) );
		$all    = HS_Ad_Slots_Stats::totals( array( $creative['id'] ), min( 400, $since ) )[ $creative['id'] ];
		$month  = HS_Ad_Slots_Stats::totals( array( $creative['id'] ), self::DAYS )[ $creative['id'] ];
		$html   = '<section class="hs-ad-sc-hero"><h1>Отчёт о размещении</h1>'
			. '<p class="hs-ad-sc-report__place"><strong>' . esc_html( $title ) . '</strong>'
			. ( null !== $def ? ' — ' . esc_html( $def['where'] ) : '' ) . '</p>'
			. '<p>' . esc_html( self::state( $creative ) ) . ' · ссылка: <a href="' . esc_url( $creative['link'] ) . '" rel="noopener noreferrer" target="_blank">' . esc_html( (string) preg_replace( '#^https?://(www\.)?#', '', $creative['link'] ) ) . '</a>'
			. ( null !== $def ? ' · <a href="' . esc_url( HS_Ad_Slots_Route::showcase_url() . '#mesto-' . $def['n'] ) . '">как выглядит место</a>' : '' ) . '</p></section>';
		$html  .= self::creative( $creative );
		$html  .= '<section class="hs-ad-sc-report__totals">'
			. self::tile( 'За всё время', $all )
			. self::tile( 'За 30 дней', $month )
			. '</section>';
		$html  .= self::daily( $creative['id'] );
		$method = 'branding' === $creative['slot']
			? HS_Ad_Slots_Stats::WALLPAPER_NOTE
			: 'Показ засчитывается, когда блок не меньше чем наполовину виден на экране хотя бы секунду.';
		$html  .= '<p class="hs-ad-sc-report__note">' . esc_html( $method ) . ' Повторный показ в течение 2 минут и события поисковых роботов не учитываются.</p>';
		return $html;
	}

	/**
	 * Status and dates in words.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function state( array $creative ): string {
		$labels = array(
			'live'      => 'Показывается',
			'scheduled' => 'Запланировано',
			'ended'     => 'Закончилось',
			'off'       => 'Приостановлено',
		);
		$state  = HS_Ad_Slots_Model::state( $creative );
		$text   = $labels[ $state ] ?? $state;
		$from   = $creative['starts'] > 0 ? $creative['starts'] : $creative['created'];
		$text  .= ' · с ' . (string) wp_date( 'j F Y', $from );
		if ( $creative['ends'] > 0 ) {
			$text .= ' по ' . (string) wp_date( 'j F Y', $creative['ends'] );
		}
		return $text;
	}

	/**
	 * The creative as it is shown: picture or title and text.
	 *
	 * @param array<string, mixed> $creative Creative.
	 * @phpstan-param Creative $creative
	 */
	private static function creative( array $creative ): string {
		$image = $creative['image_id'] > 0 ? HS_Ad_Slots_Render::image_url( $creative ) : '';
		$text  = trim( $creative['title'] . ' ' . $creative['text'] );
		if ( '' === $image && '' === $text ) {
			return '';
		}
		return '<section class="hs-ad-sc-report__creative"><h2>Ваша реклама</h2>'
			. ( '' !== $image ? '<img src="' . esc_url( $image ) . '" alt="" loading="lazy">' : '' )
			. ( '' !== $text ? '<p>' . esc_html( $text ) . '</p>' : '' )
			. '</section>';
	}

	/**
	 * One block of numbers.
	 *
	 * @param string                         $label  Period.
	 * @param array{views: int, clicks: int} $totals Views and clicks.
	 */
	private static function tile( string $label, array $totals ): string {
		return '<div class="hs-ad-sc-report__tile"><h2>' . esc_html( $label ) . '</h2><dl>'
			. '<div><dt>Показы</dt><dd>' . esc_html( number_format_i18n( $totals['views'] ) ) . '</dd></div>'
			. '<div><dt>Клики</dt><dd>' . esc_html( number_format_i18n( $totals['clicks'] ) ) . '</dd></div>'
			. '<div><dt>CTR</dt><dd>' . esc_html( HS_Ad_Slots_Stats::ctr( $totals['views'], $totals['clicks'] ) ) . '</dd></div>'
			. '</dl></div>';
	}

	/**
	 * Views and clicks by day, newest first, with a bar for the views.
	 *
	 * @param int $id Creative id.
	 */
	private static function daily( int $id ): string {
		$days = HS_Ad_Slots_Stats::daily( $id, self::DAYS );
		$max  = max( 1, ...array_map( static fn( array $day ): int => $day['views'], $days ) );
		$rows = '';
		foreach ( $days as $day ) {
			$rows .= '<tr><th scope="row">' . esc_html( (string) wp_date( 'j M', (int) strtotime( $day['day'] . ' 12:00:00' ) ) ) . '</th>'
				. '<td><span class="hs-ad-sc-report__bar" style="width:' . esc_attr( (string) round( 100 * $day['views'] / $max ) ) . '%"></span>' . esc_html( number_format_i18n( $day['views'] ) ) . '</td>'
				. '<td>' . esc_html( number_format_i18n( $day['clicks'] ) ) . '</td>'
				. '<td>' . esc_html( HS_Ad_Slots_Stats::ctr( $day['views'], $day['clicks'] ) ) . '</td></tr>';
		}
		return '<section class="hs-ad-sc-report__days"><h2>По дням <a class="hs-ad-sc-report__csv" href="' . esc_url( add_query_arg( 'csv', '1' ) ) . '">Скачать CSV</a></h2><div class="hs-ad-sc-report__scroll"><table>'
			. '<thead><tr><th scope="col">День</th><th scope="col">Показы</th><th scope="col">Клики</th><th scope="col">CTR</th></tr></thead>'
			. '<tbody>' . $rows . '</tbody></table></div></section>';
	}
}
