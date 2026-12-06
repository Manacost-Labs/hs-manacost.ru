<?php
/**
 * Frontend card renderer, content filter and shortcode for HS Author Profile.
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the public author card under published posts and via [hs_author_card].
 */
final class HS_Author_Profile_Render {

	public const STYLE_HANDLE = 'hs-author-profile-card';
	public const SHORTCODE    = 'hs_author_card';
	private const MARKER      = 'class="hs-author-card';

	/**
	 * Registers frontend rendering hooks and shortcode.
	 */
	public static function register(): void {
		add_filter( 'the_content', array( self::class, 'append_to_content' ), 25 );
		add_action( 'wp_enqueue_scripts', array( self::class, 'maybe_enqueue_singular_style' ), 30 );
		add_shortcode( self::SHORTCODE, array( self::class, 'shortcode' ) );
	}

	/**
	 * Enqueues card CSS in the document head only on singular posts whose author has a visible card.
	 */
	public static function maybe_enqueue_singular_style(): void {
		$author_id = self::queried_post_author_id();
		if ( $author_id <= 0 ) {
			return;
		}
		$profile = HS_Author_Profile_Store::get( $author_id );
		if ( $profile['is_visible'] ) {
			self::enqueue_card_style();
		}
	}

	/**
	 * Enqueues the scoped author card stylesheet.
	 */
	public static function enqueue_card_style(): void {
		$file    = __DIR__ . '/card.css';
		$version = file_exists( $file ) ? (string) filemtime( $file ) : '1.0.0';
		wp_enqueue_style( self::STYLE_HANDLE, plugins_url( 'card.css', __FILE__ ), array(), $version );
	}

	/**
	 * Appends the author card after singular published article content.
	 *
	 * @param mixed $content Filtered post content.
	 * @return mixed
	 */
	public static function append_to_content( $content ) {
		if (
			! is_string( $content )
			|| ! in_the_loop()
			|| ! is_main_query()
			|| get_the_ID() !== get_queried_object_id()
			|| str_contains( $content, self::MARKER )
		) {
			return $content;
		}

		$author_id = self::queried_post_author_id();
		if ( $author_id <= 0 ) {
			return $content;
		}

		$profile = HS_Author_Profile_Store::get( $author_id );
		if ( ! $profile['is_visible'] ) {
			return $content;
		}

		self::enqueue_card_style();
		return $content . self::render_card( $profile );
	}

	/**
	 * Handles the [hs_author_card user="..."] shortcode.
	 *
	 * @param array<string, mixed>|string $atts Shortcode attributes.
	 */
	public static function shortcode( $atts = array() ): string {
		$attrs     = shortcode_atts( array( 'user' => '' ), is_array( $atts ) ? $atts : array(), self::SHORTCODE );
		$author_id = self::resolve_shortcode_user_id( (string) $attrs['user'] );
		if ( $author_id <= 0 ) {
			return '';
		}

		$profile = HS_Author_Profile_Store::get( $author_id );
		if ( ! $profile['is_visible'] ) {
			return '';
		}

		self::enqueue_card_style();
		return self::render_card( $profile );
	}

	/**
	 * Renders the author card HTML.
	 *
	 * @param array<string, mixed> $profile    Normalized author profile.
	 * @param bool                 $is_preview Whether rendering inside the admin live preview.
	 * @phpstan-param array{
	 *     user_id: int,
	 *     wp_display_name: string,
	 *     custom_name: string,
	 *     display_name: string,
	 *     avatar_id: int,
	 *     avatar_url: string,
	 *     initials: string,
	 *     title: string,
	 *     bio: string,
	 *     social_url: string,
	 *     social_label: string,
	 *     links: array<string, string>,
	 *     enabled: bool,
	 *     has_content: bool,
	 *     is_visible: bool
	 * } $profile
	 */
	public static function render_card( array $profile, bool $is_preview = false ): string {
		$name        = '' !== $profile['display_name'] ? $profile['display_name'] : $profile['wp_display_name'];
		$title       = $profile['title'];
		$bio         = $profile['bio'];
		$social_url  = $profile['social_url'];
		$social_text = '' !== $profile['social_label'] ? $profile['social_label'] : HS_Author_Profile_Store::DEFAULT_SOCIAL_LABEL;
		$extra_links = self::deduplicate_extra_links( $profile['links'], $social_url );

		$classes = $is_preview ? 'hs-author-card hs-author-card--preview' : 'hs-author-card';
		$attr    = $is_preview ? ' data-hs-author-preview="1"' : '';

		$html  = '<aside class="' . esc_attr( $classes ) . '" aria-label="Об авторе"' . $attr . '>';
		$html .= '<div class="hs-author-card__avatar-wrap">' . self::render_avatar( $profile, $name, $is_preview ) . '</div>';
		$html .= '<div class="hs-author-card__body">';
		$html .= '<div class="hs-author-card__name" data-hs-preview-field="name">' . esc_html( $name ) . '</div>';

		if ( '' !== $title || $is_preview ) {
			$hidden = '' === $title ? ' hidden' : '';
			$html  .= '<div class="hs-author-card__title" data-hs-preview-field="title"' . $hidden . '>' . esc_html( $title ) . '</div>';
		}

		if ( '' !== $bio || $is_preview ) {
			$hidden = '' === $bio ? ' hidden' : '';
			$html  .= '<p class="hs-author-card__bio" data-hs-preview-field="bio"' . $hidden . '>' . nl2br( esc_html( $bio ) ) . '</p>';
		}

		$html .= self::render_actions( $social_url, $social_text, $extra_links, $is_preview );
		$html .= '</div></aside>';

		return $html;
	}

	/**
	 * Renders avatar image or initials fallback.
	 *
	 * @param array{avatar_url: string, initials: string} $profile    Profile data.
	 * @param string                                      $name       Display name.
	 * @param bool                                        $is_preview Admin preview flag.
	 */
	private static function render_avatar( array $profile, string $name, bool $is_preview ): string {
		$url      = $profile['avatar_url'];
		$initials = $profile['initials'];
		$alt      = '' !== $name ? 'Аватар ' . $name : 'Аватар автора';

		if ( $is_preview ) {
			$img_hidden = '' === $url ? ' hidden' : '';
			$ini_hidden = '' !== $url ? ' hidden' : '';
			return '<img class="hs-author-card__avatar" data-hs-preview-field="avatar-img" src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '" width="84" height="84" loading="lazy" decoding="async"' . $img_hidden . ' />'
				. '<span class="hs-author-card__initials" data-hs-preview-field="avatar-initials" aria-hidden="true"' . $ini_hidden . '>' . esc_html( $initials ) . '</span>';
		}

		if ( '' !== $url ) {
			return '<img class="hs-author-card__avatar" src="' . esc_url( $url ) . '" alt="' . esc_attr( $alt ) . '" width="84" height="84" loading="lazy" decoding="async" />';
		}

		return '<span class="hs-author-card__initials" aria-hidden="true">' . esc_html( $initials ) . '</span>';
	}

	/**
	 * Renders primary subscribe button and extra social links.
	 *
	 * @param string                $social_url  Primary social URL.
	 * @param string                $social_text Primary button label.
	 * @param array<string, string> $extra_links Deduplicated extra links.
	 * @param bool                  $is_preview  Admin preview flag.
	 */
	private static function render_actions( string $social_url, string $social_text, array $extra_links, bool $is_preview ): string {
		$has_actions = '' !== $social_url || ! empty( $extra_links );
		if ( ! $has_actions && ! $is_preview ) {
			return '';
		}

		$row_hidden = ! $has_actions ? ' hidden' : '';
		$html       = '<div class="hs-author-card__actions" data-hs-preview-field="actions"' . $row_hidden . '>';

		if ( '' !== $social_url || $is_preview ) {
			$cta_hidden = '' === $social_url ? ' hidden' : '';
			$href       = '' !== $social_url ? $social_url : '#';
			$html      .= '<a class="hs-author-card__cta" data-hs-preview-field="cta" href="' . esc_url( $href ) . '" target="_blank" rel="noopener noreferrer"' . $cta_hidden . '>' . esc_html( $social_text ) . '</a>';
		}

		$html .= self::render_social_links( $extra_links, $is_preview );
		$html .= '</div>';

		return $html;
	}

	/**
	 * Renders secondary social links as subtle icon pills.
	 *
	 * @param array<string, string> $extra_links Extra links map.
	 * @param bool                  $is_preview  Admin preview flag.
	 */
	private static function render_social_links( array $extra_links, bool $is_preview ): string {
		if ( empty( $extra_links ) && ! $is_preview ) {
			return '';
		}

		$wrap_hidden = empty( $extra_links ) ? ' hidden' : '';
		$html        = '<div class="hs-author-card__socials" data-hs-preview-field="socials"' . $wrap_hidden . '>';

		foreach ( HS_Author_Profile_Store::EXTRA_SOCIALS as $network => $label ) {
			$url = $extra_links[ $network ] ?? '';
			if ( '' === $url && ! $is_preview ) {
				continue;
			}
			$hidden = '' === $url ? ' hidden' : '';
			$href   = '' !== $url ? $url : '#';
			$html  .= '<a class="hs-author-card__social hs-author-card__social--' . esc_attr( $network ) . '"'
				. ' data-hs-preview-social="' . esc_attr( $network ) . '"'
				. ' href="' . esc_url( $href ) . '" target="_blank" rel="noopener noreferrer"'
				. ' aria-label="' . esc_attr( $label ) . '"' . $hidden . '>'
				. self::social_icon_svg( $network )
				. '<span>' . esc_html( $label ) . '</span></a>';
		}

		$html .= '</div>';
		return $html;
	}

	/**
	 * Removes extra social links that duplicate the primary URL.
	 *
	 * @param array<string, string> $links       Extra links.
	 * @param string                $primary_url Primary CTA URL.
	 * @return array<string, string>
	 */
	private static function deduplicate_extra_links( array $links, string $primary_url ): array {
		$normalized_primary = rtrim( strtolower( $primary_url ), '/' );
		$result             = array();
		foreach ( $links as $network => $url ) {
			if ( '' === $url ) {
				continue;
			}
			if ( '' !== $normalized_primary && rtrim( strtolower( $url ), '/' ) === $normalized_primary ) {
				continue;
			}
			$result[ $network ] = $url;
		}
		return $result;
	}

	/**
	 * Returns a compact inline SVG icon for supported social networks.
	 *
	 * @param string $network Network identifier.
	 */
	private static function social_icon_svg( string $network ): string {
		$paths = array(
			'telegram' => '<path d="M21.4 3.6 2.9 10.7c-1.3.5-1.3 1.2-.2 1.6l4.7 1.5 1.8 5.6c.2.6.1.9.8.9.5 0 .8-.2 1.1-.6l2.6-2.5 5.4 4c1 .5 1.7.3 1.9-.9l3.5-16.4c.4-1.4-.5-2-1.5-1.5Z"/>',
			'youtube'  => '<path d="M23 7.1a3 3 0 0 0-2.1-2.1C19 4.5 12 4.5 12 4.5s-7 0-8.9.5A3 3 0 0 0 1 7.1 31.3 31.3 0 0 0 .5 12c0 1.7.2 3.3.5 4.9A3 3 0 0 0 3.1 19c1.9.5 8.9.5 8.9.5s7 0 8.9-.5a3 3 0 0 0 2.1-2.1c.3-1.6.5-3.2.5-4.9 0-1.7-.2-3.3-.5-4.9ZM9.7 15.2V8.8l5.8 3.2-5.8 3.2Z"/>',
			'twitch'   => '<path d="M4.3 2 2 5.4v14.1h5.1V22h3l2.5-2.5h3.9l5.5-5.5V2H4.3Zm15.7 11-3.1 3.1h-4.7l-2.6 2.6v-2.6H5.5V4h14.5v9Zm-4.5-6.2h-2v5.2h2V6.8Zm-5 0h-2v5.2h2V6.8Z"/>',
			'vk'       => '<path d="M21.5 6.8c.1-.5 0-.8-.7-.8h-2.2c-.6 0-.8.3-1 .6 0 0-1.1 2.7-2.7 4.4-.5.5-.7.7-1 .7-.1 0-.3-.2-.3-.7V6.8c0-.6-.2-.8-.6-.8H9.5c-.4 0-.6.3-.6.5 0 .5.8.7.9 2.2v3.3c0 .7-.1.9-.4.9-.7 0-2.5-2.7-3.6-5.8-.2-.6-.4-.8-1-.8H2.6c-.6 0-.8.3-.8.6 0 .6.7 3.5 3.5 7.3 1.8 2.6 4.4 4 6.7 4 1.4 0 1.6-.3 1.6-.9v-2c0-.6.1-.8.6-.8.3 0 .9.2 2.2 1.4 1.5 1.5 1.8 2.2 2.6 2.2h2.2c.6 0 1-.3.8-.9-.2-.6-1-1.5-2-2.6-.5-.6-1.3-1.3-1.6-1.6-.3-.4-.2-.6 0-1 .1 0 2.7-3.8 3-5Z"/>',
		);
		$path  = $paths[ $network ] ?? '';
		if ( '' === $path ) {
			return '';
		}
		return '<svg class="hs-author-card__icon" width="15" height="15" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true" focusable="false">' . $path . '</svg>';
	}

	/**
	 * Resolves the post author ID when rendering a public singular published article.
	 */
	private static function queried_post_author_id(): int {
		if (
			is_admin()
			|| is_feed()
			|| is_preview()
			|| wp_doing_ajax()
			|| wp_is_json_request()
			|| defined( 'MANACOST_GUIDE_PDF_RENDERING' )
			|| ! is_singular( 'post' )
		) {
			return 0;
		}

		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			return 0;
		}
		return (int) $post->post_author;
	}

	/**
	 * Resolves a shortcode `user` attribute (ID, login, slug, or current post author).
	 *
	 * @param string $raw Raw `user` attribute value.
	 */
	private static function resolve_shortcode_user_id( string $raw ): int {
		$trimmed = trim( $raw );
		if ( '' === $trimmed ) {
			$post_id = get_the_ID();
			return is_int( $post_id ) && $post_id > 0 ? (int) get_post_field( 'post_author', $post_id ) : 0;
		}
		if ( ctype_digit( $trimmed ) ) {
			return absint( $trimmed );
		}
		$user = get_user_by( 'login', $trimmed );
		if ( ! $user instanceof WP_User ) {
			$user = get_user_by( 'slug', $trimmed );
		}
		return $user instanceof WP_User ? (int) $user->ID : 0;
	}
}
