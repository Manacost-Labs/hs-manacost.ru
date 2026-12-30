<?php
/**
 * Plugin Name: Manacost Boosty Icon
 * Description: Keeps the Boosty social mark centered and consistent with the white social icon theme.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Returns the public-site link to the official Telegram channel.
 *
 * @return string
 */
function manacost_telegram_news_strip_markup(): string {
	return <<<'HTML'
<aside class="manacost-telegram-news td-container-wrap" aria-label="Новости Manacost в Telegram">
	<a class="manacost-telegram-news__link" href="https://t.me/manacost_ru" target="_blank" rel="noopener noreferrer" aria-label="Открыть канал Manacost в Telegram">
		<svg class="manacost-telegram-news__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M21.8 3.4 18.5 20c-.2 1.2-1 1.5-1.9.9l-5.4-4-2.6 2.5c-.3.3-.5.5-1 .5l.4-5.5 10.1-9.1c.4-.4-.1-.6-.7-.2L4.9 13 1 11.8c-1.1-.3-1.1-1.1.2-1.6L20.1 3c.9-.3 1.9.2 1.7.4Z"/></svg>
		<span>Актуальные и быстрые новости в Telegram</span>
	</a>
</aside>
HTML;
}

/**
 * Returns the public-site link to the official Boosty support page.
 *
 * @return string
 */
function manacost_boosty_footer_strip_markup(): string {
	return <<<'HTML'
<aside class="manacost-boosty-footer td-container-wrap" aria-label="Поддержка Manacost на Boosty">
	<a class="manacost-boosty-footer__link" href="https://boosty.to/kolodahearthstone" target="_blank" rel="noopener noreferrer" aria-label="Поддержать Manacost на Boosty">
		<span class="manacost-boosty-footer__icon" aria-hidden="true"></span>
		<span>Поддержите Manacost на Boosty</span>
	</a>
</aside>
HTML;
}

/**
 * Find the end of Newspaper's nested header before any page-specific banner.
 * Only walk the header. Comments and raw script/style text may contain literal divs.
 *
 * @param string $html Rendered public-page markup.
 */
function manacost_header_end( string $html ): int {
	if ( ! preg_match( '~<div\b[^>]*\bclass=["\'][^"\']*\btd-header-wrap\b[^"\']*["\'][^>]*>~i', $html, $header, PREG_OFFSET_CAPTURE ) ) {
		return 0;
	}

	$offset = $header[0][1] + strlen( $header[0][0] );
	$depth  = 1;
	$token  = '~<!--.*?-->|<(script|style|textarea|title)\b[^>]*>.*?</\1\s*>|</?div(?=[\s>])(?:[^>"\']++|"[^"]*"|\'[^\']*\')*>~is';
	while ( preg_match( $token, $html, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
		list( $tag, $position ) = $match[0];
		$offset                 = $position + strlen( $tag );
		if ( 0 === stripos( $tag, '<div' ) ) {
			++$depth;
		} elseif ( 0 === stripos( $tag, '</div' ) && 0 === --$depth ) {
			return $offset;
		}
	}
	return 0;
}

/**
 * Insert the strip once, with a fallback for templates without the theme header.
 *
 * @param string $html Rendered public-page markup.
 * @return string
 */
function manacost_insert_telegram_news_strip( string $html ): string {
	if ( str_contains( $html, '<aside class="manacost-telegram-news ' ) ) {
		return $html;
	}
	$strips = manacost_telegram_news_strip_markup();
	if ( class_exists( 'HS_Site_Trailer' ) ) {
		// The trailer of new features stands in for the Telegram strip until the reader has seen it (hs-site-trailer).
		$strips .= HS_Site_Trailer::strip();
	}
	$end = manacost_header_end( $html );
	if ( $end ) {
		return substr_replace( $html, $strips, $end, 0 );
	}

	$main_pattern = '/(<div\b[^>]*\bclass=(?:["\'])[^"\']*\btd-main-content-wrap\b[^"\']*(?:["\'])[^>]*>)/i';
	$injected     = preg_replace( $main_pattern, $strips . '$1', $html, 1 );

	return is_string( $injected ) ? $injected : $html;
}

/**
 * Inserts the Telegram strip directly beneath the Newspaper header.
 *
 * @param string $html Rendered public-page markup.
 * @return string
 */
function manacost_inject_telegram_news_strip( string $html ): string {
	if ( ! manacost_telegram_news_strip_hidden() ) {
		$html = manacost_insert_telegram_news_strip( $html );
	}

	$footer_pattern = '/(<div\b[^>]*\bclass=(?:["\'])[^"\']*\btd-footer-wrapper\b[^"\']*(?:["\'])[^>]*>)/i';
	$injected       = preg_replace( $footer_pattern, manacost_boosty_footer_strip_markup() . '$1', $html, 1 );

	return is_string( $injected ) ? $injected : $html;
}

/**
 * Starts public-page output buffering after WordPress has resolved the query.
 *
 * @return void
 */
function manacost_start_telegram_news_strip_buffer(): void {
	if ( is_admin() || is_feed() || is_preview() ) {
		return;
	}

	ob_start( 'manacost_inject_telegram_news_strip' );
}

/**
 * Prints styles for the public-site Telegram news strip.
 *
 * @return void
 */
function manacost_render_telegram_news_strip_style(): void {
	if ( is_admin() ) {
		return;
	}
	?>
	<style id="manacost-telegram-news-strip-style">
		.manacost-telegram-news {
			background: #2a77bf;
			box-sizing: border-box;
			clear: both;
			color: #fff;
			margin: 0 auto;
			width: 100%;
		}

		.manacost-telegram-news__link {
			align-items: center;
			color: inherit;
			display: flex;
			font-family: Arial, "Helvetica Neue", sans-serif;
			box-sizing: border-box;
			font-size: 13px;
			font-weight: 700;
			gap: 7px;
			justify-content: center;
			line-height: 1.2;
			min-height: 40px;
			padding: 0 14px;
			text-align: center;
			text-decoration: none;
		}

		.manacost-boosty-footer {
			background: #f15f2c;
			box-sizing: border-box;
			clear: both;
			color: #fff;
			margin: 0 auto;
			width: 100%;
		}

		.manacost-boosty-footer__link {
			align-items: center;
			box-sizing: border-box;
			color: inherit;
			display: flex;
			font-family: Arial, "Helvetica Neue", sans-serif;
			font-size: 13px;
			font-weight: 700;
			gap: 7px;
			justify-content: center;
			line-height: 1.2;
			min-height: 40px;
			padding: 0 14px;
			text-align: center;
			text-decoration: none;
		}

		.manacost-telegram-news__link:hover {
			background: #1f679f;
			color: #fff;
		}

		.manacost-boosty-footer__link:hover {
			background: #d94f20;
			color: #fff;
		}

		.manacost-telegram-news__link:focus-visible,
		.manacost-boosty-footer__link:focus-visible {
			outline: 3px solid #fff;
			outline-offset: -3px;
		}

		.manacost-telegram-news__icon {
			fill: currentColor;
			flex: 0 0 14px;
			height: 14px;
			width: 14px;
		}

		.manacost-boosty-footer__icon {
			background: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='80 45 165 205'%3E%3Cpath fill='%23fff' d='M87.5,163.9L120.2,51h50.1l-10.1,35c-.1.2-.2.4-.3.6L133.3,179h24.8c-10.4,25.9-18.5,46.2-24.3,60.9-45.8-.5-58.6-33.3-47.4-72.1M133.9,240l60.4-86.9h-25.6l22.3-55.7c38.2,4,56.2,34.1,45.6,70.5-11.3,39.1-57.2,72.1-101.8,72.1h-.9z'/%3E%3C/svg%3E") center / contain no-repeat;
			flex: 0 0 12px;
			height: 16px;
			width: 12px;
		}

		@media (max-width: 767px) {
			.manacost-telegram-news__link {
				font-size: 12px;
				gap: 7px;
				padding-inline: 14px;
			}
		}
	</style>
	<?php
}

add_action( 'template_redirect', 'manacost_start_telegram_news_strip_buffer', 0 );
add_action( 'wp_head', 'manacost_render_telegram_news_strip_style', 100 );

/**
 * Whether an editor has hidden the Telegram strip («Настройки → Общие → Полоска Telegram»).
 *
 * @return bool
 */
function manacost_telegram_news_strip_hidden(): bool {
	return '1' === (string) get_option( 'manacost_telegram_strip_hidden', '0' );
}

/**
 * Adds the «Полоска Telegram» checkbox to «Настройки → Общие».
 *
 * @return void
 */
function manacost_register_telegram_news_strip_setting(): void {
	register_setting(
		'general',
		'manacost_telegram_strip_hidden',
		array(
			'type'              => 'string',
			'default'           => '0',
			'show_in_rest'      => false,
			'sanitize_callback' => 'manacost_sanitize_telegram_news_strip_hidden',
		)
	);
	add_settings_field(
		'manacost_telegram_strip_hidden',
		'Полоска Telegram',
		'manacost_render_telegram_news_strip_setting',
		'general'
	);
}

/**
 * Stores the checkbox as '1' or '0'; an unchecked box is not posted at all.
 *
 * @param mixed $value Submitted value.
 * @return string
 */
function manacost_sanitize_telegram_news_strip_hidden( $value ): string {
	return is_scalar( $value ) && '' !== (string) $value && '0' !== (string) $value ? '1' : '0';
}

/**
 * Prints the checkbox in «Настройки → Общие».
 *
 * @return void
 */
function manacost_render_telegram_news_strip_setting(): void {
	printf(
		'<fieldset><legend class="screen-reader-text"><span>Полоска Telegram</span></legend><label for="%1$s"><input type="checkbox" id="%1$s" name="%1$s" value="1"%2$s> %3$s</label><p class="description">%4$s</p></fieldset>',
		'manacost_telegram_strip_hidden',
		checked( manacost_telegram_news_strip_hidden(), true, false ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- core attribute helper.
		esc_html( 'Скрыть полоску «Актуальные и быстрые новости в Telegram» под шапкой' ),
		esc_html( 'Оранжевая полоска Boosty над подвалом остаётся. Кэш страниц сбросится сам после сохранения.' )
	);
}

/**
 * Purges the page caches when the strip is hidden or shown again.
 *
 * @param mixed $old_value Previous value; '' when the option did not exist.
 * @param mixed $new_value New value.
 * @return void
 */
function manacost_purge_after_telegram_news_strip_change( $old_value, $new_value ): void {
	$was_hidden = '1' === (string) $old_value;
	$is_hidden  = '1' === (string) $new_value;
	if ( $was_hidden === $is_hidden || ! class_exists( 'Manacost_Cache_Purge' ) ) {
		return;
	}

	// The theme-option purge defers instead of dropping a change made inside the throttle window.
	Manacost_Cache_Purge::purge_after_newspaper_options_change( $was_hidden, $is_hidden, 'manacost_telegram_strip_hidden' );
}

/**
 * The first save creates the option, which fires add_option_* instead of update_option_*.
 *
 * @param string $option Option name.
 * @param mixed  $value  Saved value.
 * @return void
 */
function manacost_purge_after_telegram_news_strip_added( string $option, $value ): void {
	unset( $option );
	manacost_purge_after_telegram_news_strip_change( '0', $value );
}

add_action( 'admin_init', 'manacost_register_telegram_news_strip_setting' );
add_action( 'update_option_manacost_telegram_strip_hidden', 'manacost_purge_after_telegram_news_strip_change', 10, 2 );
add_action( 'add_option_manacost_telegram_strip_hidden', 'manacost_purge_after_telegram_news_strip_added', 10, 2 );

/**
 * Replaces the icon-font glyph with the official Boosty mark while preserving
 * Newspaper's existing social-link markup and hover behavior.
 *
 * @return void
 */
function manacost_render_boosty_icon_style(): void {
	if ( is_admin() ) {
		return;
	}
	?>
	<style id="manacost-boosty-social-icon">
		/* Sized in em so the mark matches the icon-font glyphs (12px desktop, 14px mobile) and takes the link colour. */
		.td-social-icon-wrap a[href*="boosty.to"] .td-icon-boosty {
			display: inline-flex;
			align-items: center;
			justify-content: center;
			line-height: 1;
			vertical-align: middle;
		}

		.td-social-icon-wrap a[href*="boosty.to"] .td-icon-boosty::before {
			content: "";
			display: block;
			flex: 0 0 auto;
			width: 0.84em;
			height: 1.04em;
			/* Shorthand also clears the gradient image manacost-social-links.php puts on the same pseudo-element. */
			background: currentColor;
			-webkit-mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='80 45 165 205'%3E%3Cpath fill='%23fff' d='M87.5,163.9L120.2,51h50.1l-10.1,35c-.1.2-.2.4-.3.6L133.3,179h24.8c-10.4,25.9-18.5,46.2-24.3,60.9-45.8-.5-58.6-33.3-47.4-72.1M133.9,240l60.4-86.9h-25.6l22.3-55.7c38.2,4,56.2,34.1,45.6,70.5-11.3,39.1-57.2,72.1-101.8,72.1h-.9z'/%3E%3C/svg%3E") center / contain no-repeat;
			mask: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='80 45 165 205'%3E%3Cpath fill='%23fff' d='M87.5,163.9L120.2,51h50.1l-10.1,35c-.1.2-.2.4-.3.6L133.3,179h24.8c-10.4,25.9-18.5,46.2-24.3,60.9-45.8-.5-58.6-33.3-47.4-72.1M133.9,240l60.4-86.9h-25.6l22.3-55.7c38.2,4,56.2,34.1,45.6,70.5-11.3,39.1-57.2,72.1-101.8,72.1h-.9z'/%3E%3C/svg%3E") center / contain no-repeat;
		}
	</style>
	<?php
}

add_action( 'wp_head', 'manacost_render_boosty_icon_style', 100 );
