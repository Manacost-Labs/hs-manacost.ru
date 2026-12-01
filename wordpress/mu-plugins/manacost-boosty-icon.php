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
 * Inserts the Telegram strip directly beneath the Newspaper header.
 *
 * @param string $html Rendered public-page markup.
 * @return string
 */
function manacost_inject_telegram_news_strip( string $html ): string {
	$header_pattern = '/(<div\b[^>]*\bclass=(?:["\'])[^"\']*\btd-header-wrap\b[^"\']*(?:["\'])[^>]*>.*?)(<aside\b[^>]*\bclass=(?:["\'])[^"\']*\bsite-partnership\b[^"\']*(?:["\'])[^>]*>)/is';
	$injected       = preg_replace( $header_pattern, '$1' . manacost_telegram_news_strip_markup() . '$2', $html, 1 );

	if ( is_string( $injected ) && $injected !== $html ) {
		$html = $injected;
	} else {
		$main_pattern = '/(<div\b[^>]*\bclass=(?:["\'])[^"\']*\btd-main-content-wrap\b[^"\']*(?:["\'])[^>]*>)/i';
		$injected     = preg_replace( $main_pattern, manacost_telegram_news_strip_markup() . '$1', $html, 1 );

		if ( is_string( $injected ) ) {
			$html = $injected;
		}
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
