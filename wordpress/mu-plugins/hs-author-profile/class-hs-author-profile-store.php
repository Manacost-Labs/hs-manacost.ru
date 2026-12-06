<?php
/**
 * Storage, validation and access helpers for public author profiles.
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads, validates and saves `_hs_author_*` user meta fields.
 *
 * @phpstan-type AuthorProfile array{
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
 * }
 * @phpstan-type AuthorProfileInput array{
 *     custom_name: string,
 *     avatar_id: int,
 *     title: string,
 *     bio: string,
 *     social_url: string,
 *     social_label: string,
 *     links: array<string, string>,
 *     enabled: bool
 * }
 */
final class HS_Author_Profile_Store {

	public const META_DISPLAY_NAME = '_hs_author_display_name';
	public const META_AVATAR_ID    = '_hs_author_avatar_id';
	public const META_TITLE        = '_hs_author_title';
	public const META_BIO          = '_hs_author_bio';
	public const META_SOCIAL_URL   = '_hs_author_social_url';
	public const META_SOCIAL_LABEL = '_hs_author_social_label';
	public const META_SOCIAL_LINKS = '_hs_author_social_links';
	public const META_CARD_ENABLED = '_hs_author_card_enabled';

	public const MAX_NAME_LENGTH  = 80;
	public const MAX_TITLE_LENGTH = 80;
	public const MAX_BIO_LENGTH   = 600;
	public const MAX_LABEL_LENGTH = 40;

	public const DEFAULT_SOCIAL_LABEL = 'Подписаться';

	/**
	 * Quick-pick author role/title chips.
	 *
	 * @var list<string>
	 */
	public const TITLE_PRESETS = array(
		'Автор',
		'Редактор',
		'Ютубер',
		'Стример',
		'Игрок',
		'Комментатор',
	);

	/**
	 * Supported extra social links.
	 *
	 * @var array<string, string>
	 */
	public const EXTRA_SOCIALS = array(
		'telegram' => 'Telegram',
		'youtube'  => 'YouTube',
		'twitch'   => 'Twitch',
		'vk'       => 'VK',
	);

	/**
	 * Checks whether the actor may edit the target user's public author profile.
	 *
	 * @param int $actor_id  Acting user ID.
	 * @param int $target_id Target user ID.
	 */
	public static function can_edit_user( int $actor_id, int $target_id ): bool {
		if ( $actor_id <= 0 || $target_id <= 0 ) {
			return false;
		}
		if ( $actor_id === $target_id ) {
			return user_can( $actor_id, 'edit_posts' ) || user_can( $actor_id, 'edit_user', $target_id );
		}
		return user_can( $actor_id, 'edit_users' ) && user_can( $actor_id, 'edit_user', $target_id );
	}

	/**
	 * Returns a normalized author profile array for a user.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array<string, mixed>
	 * @phpstan-return AuthorProfile
	 */
	public static function get( int $user_id ): array {
		$user            = $user_id > 0 ? get_userdata( $user_id ) : false;
		$wp_display_name = $user instanceof WP_User ? trim( (string) $user->display_name ) : '';

		if ( ! $user instanceof WP_User ) {
			return self::empty_profile( 0 );
		}

		$custom_name  = trim( (string) get_user_meta( $user_id, self::META_DISPLAY_NAME, true ) );
		$display_name = '' !== $custom_name ? $custom_name : $wp_display_name;
		$avatar_id    = absint( get_user_meta( $user_id, self::META_AVATAR_ID, true ) );
		$title        = trim( (string) get_user_meta( $user_id, self::META_TITLE, true ) );
		$bio          = trim( (string) get_user_meta( $user_id, self::META_BIO, true ) );
		$social_url   = self::safe_stored_url( (string) get_user_meta( $user_id, self::META_SOCIAL_URL, true ), 'primary' );
		$social_label = trim( (string) get_user_meta( $user_id, self::META_SOCIAL_LABEL, true ) );
		$links        = self::read_extra_links( $user_id );

		$raw_enabled = get_user_meta( $user_id, self::META_CARD_ENABLED, true );
		$enabled     = '0' !== (string) $raw_enabled;
		$has_content = self::has_profile_content( $avatar_id, $title, $bio, $social_url, $links );

		return array(
			'user_id'         => $user_id,
			'wp_display_name' => $wp_display_name,
			'custom_name'     => $custom_name,
			'display_name'    => $display_name,
			'avatar_id'       => $avatar_id,
			'avatar_url'      => self::resolve_avatar_url( $user_id, $avatar_id ),
			'initials'        => self::build_initials( $display_name ),
			'title'           => $title,
			'bio'             => $bio,
			'social_url'      => $social_url,
			'social_label'    => '' !== $social_label ? $social_label : self::DEFAULT_SOCIAL_LABEL,
			'links'           => $links,
			'enabled'         => $enabled,
			'has_content'     => $has_content,
			'is_visible'      => $enabled && $has_content,
		);
	}

	/**
	 * Sanitizes and validates raw form submission fields.
	 *
	 * @param array<string, mixed> $raw Raw input fields.
	 * @return array<string, mixed>
	 * @phpstan-return array{data: AuthorProfileInput, errors: array<string, string>}
	 */
	public static function sanitize_and_validate( array $raw ): array {
		$errors       = array();
		$custom_name  = self::clean_single_line( $raw['custom_name'] ?? '' );
		$avatar_id    = absint( $raw['avatar_id'] ?? 0 );
		$title        = self::clean_single_line( $raw['title'] ?? '' );
		$bio          = self::clean_multiline( $raw['bio'] ?? '' );
		$social_raw   = trim( is_scalar( $raw['social_url'] ?? '' ) ? (string) $raw['social_url'] : '' );
		$social_label = self::clean_single_line( $raw['social_label'] ?? '' );
		$enabled      = ! empty( $raw['enabled'] );

		self::validate_length( $custom_name, self::MAX_NAME_LENGTH, 'custom_name', 'Отображаемое имя', $errors );
		self::validate_length( $title, self::MAX_TITLE_LENGTH, 'title', 'Титул', $errors );
		self::validate_length( $bio, self::MAX_BIO_LENGTH, 'bio', 'Описание «О себе»', $errors );
		self::validate_length( $social_label, self::MAX_LABEL_LENGTH, 'social_label', 'Текст кнопки', $errors );

		if ( $avatar_id > 0 && ! wp_attachment_is_image( $avatar_id ) ) {
			$errors['avatar_id'] = 'Выберите изображение из медиабиблиотеки WordPress.';
		}

		$social_url = self::validate_optional_url( $social_raw, 'primary', 'social_url', $errors );
		$links      = self::validate_extra_links( $raw['links'] ?? array(), $errors );

		return array(
			'data'   => array(
				'custom_name'  => $custom_name,
				'avatar_id'    => $avatar_id,
				'title'        => $title,
				'bio'          => $bio,
				'social_url'   => $social_url,
				'social_label' => $social_label,
				'links'        => $links,
				'enabled'      => $enabled,
			),
			'errors' => $errors,
		);
	}

	/**
	 * Persists validated author profile data into user meta.
	 *
	 * @param int                  $user_id Target user ID.
	 * @param array<string, mixed> $data    Validated data.
	 * @phpstan-param AuthorProfileInput $data
	 */
	public static function save( int $user_id, array $data ): void {
		if ( $user_id <= 0 ) {
			return;
		}

		self::write_string_meta( $user_id, self::META_DISPLAY_NAME, $data['custom_name'] );
		self::write_string_meta( $user_id, self::META_TITLE, $data['title'] );
		self::write_string_meta( $user_id, self::META_BIO, $data['bio'] );
		self::write_string_meta( $user_id, self::META_SOCIAL_URL, $data['social_url'] );
		self::write_string_meta( $user_id, self::META_SOCIAL_LABEL, $data['social_label'] );

		if ( $data['avatar_id'] > 0 ) {
			update_user_meta( $user_id, self::META_AVATAR_ID, $data['avatar_id'] );
		} else {
			delete_user_meta( $user_id, self::META_AVATAR_ID );
		}

		$clean_links = array_filter(
			$data['links'],
			static function ( string $value ): bool {
				return '' !== $value;
			}
		);
		if ( ! empty( $clean_links ) ) {
			update_user_meta( $user_id, self::META_SOCIAL_LINKS, $clean_links );
		} else {
			delete_user_meta( $user_id, self::META_SOCIAL_LINKS );
		}

		update_user_meta( $user_id, self::META_CARD_ENABLED, $data['enabled'] ? '1' : '0' );
	}

	/**
	 * Validates an HTTPS URL against the allowlist for a primary or extra social link.
	 *
	 * @param string $raw     Raw URL string.
	 * @param string $network Network key (`primary`, `telegram`, `youtube`, `twitch`, `vk`).
	 * @return string|null Valid normalized HTTPS URL, or null when invalid.
	 */
	public static function validate_url( string $raw, string $network = 'primary' ): ?string {
		return HS_Author_Profile_Url::validate( $raw, $network );
	}

	/**
	 * Detects the social network identifier from an HTTPS URL.
	 *
	 * @param string $url Validated HTTPS URL.
	 */
	public static function detect_network( string $url ): string {
		return HS_Author_Profile_Url::detect_network( $url );
	}

	/**
	 * Resolves custom avatar attachment URL or falls back to WordPress avatar URL.
	 *
	 * @param int $user_id   User ID.
	 * @param int $avatar_id Attachment ID.
	 */
	public static function resolve_avatar_url( int $user_id, int $avatar_id ): string {
		if ( $avatar_id > 0 ) {
			$custom = wp_get_attachment_image_url( $avatar_id, 'thumbnail' );
			if ( is_string( $custom ) && '' !== $custom ) {
				return $custom;
			}
		}
		$fallback = get_avatar_url( $user_id, array( 'size' => 176 ) );
		return is_string( $fallback ) ? $fallback : '';
	}

	/**
	 * Extracts 1–2 uppercase initials from a display name for avatar fallback.
	 *
	 * @param string $name Display name.
	 */
	public static function build_initials( string $name ): string {
		$clean = trim( $name );
		if ( '' === $clean ) {
			return 'A';
		}
		$parts = preg_split( '/\s+/u', $clean );
		if ( ! is_array( $parts ) ) {
			return mb_strtoupper( mb_substr( $clean, 0, 1 ) );
		}
		$first = mb_substr( (string) $parts[0], 0, 1 );
		$next  = isset( $parts[1] ) ? mb_substr( (string) $parts[1], 0, 1 ) : '';
		return mb_strtoupper( $first . $next );
	}

	/**
	 * Returns empty profile shape when a user does not exist.
	 *
	 * @param int $user_id User ID.
	 * @return array<string, mixed>
	 * @phpstan-return AuthorProfile
	 */
	private static function empty_profile( int $user_id ): array {
		return array(
			'user_id'         => $user_id,
			'wp_display_name' => '',
			'custom_name'     => '',
			'display_name'    => '',
			'avatar_id'       => 0,
			'avatar_url'      => '',
			'initials'        => 'A',
			'title'           => '',
			'bio'             => '',
			'social_url'      => '',
			'social_label'    => self::DEFAULT_SOCIAL_LABEL,
			'links'           => array(),
			'enabled'         => false,
			'has_content'     => false,
			'is_visible'      => false,
		);
	}

	/**
	 * Reads and re-validates extra social links stored in user meta.
	 *
	 * @param int $user_id User ID.
	 * @return array<string, string>
	 */
	private static function read_extra_links( int $user_id ): array {
		$stored = get_user_meta( $user_id, self::META_SOCIAL_LINKS, true );
		$links  = array();
		if ( ! is_array( $stored ) ) {
			return $links;
		}
		foreach ( array_keys( self::EXTRA_SOCIALS ) as $network ) {
			$raw = isset( $stored[ $network ] ) && is_scalar( $stored[ $network ] ) ? (string) $stored[ $network ] : '';
			$url = self::safe_stored_url( $raw, $network );
			if ( '' !== $url ) {
				$links[ $network ] = $url;
			}
		}
		return $links;
	}

	/**
	 * Checks whether at least one author profile field is populated.
	 *
	 * @param int                   $avatar_id  Avatar attachment ID.
	 * @param string                $title      Author title.
	 * @param string                $bio        Author bio.
	 * @param string                $social_url Primary social URL.
	 * @param array<string, string> $links      Extra social links.
	 */
	private static function has_profile_content( int $avatar_id, string $title, string $bio, string $social_url, array $links ): bool {
		return $avatar_id > 0 || '' !== $title || '' !== $bio || '' !== $social_url || ! empty( $links );
	}

	/**
	 * Validates an optional URL field and records a localized error if invalid.
	 *
	 * @param string                $raw     Raw URL input.
	 * @param string                $network Network identifier.
	 * @param string                $field   Error key name.
	 * @param array<string, string> $errors  Error map (by reference).
	 */
	private static function validate_optional_url( string $raw, string $network, string $field, array &$errors ): string {
		if ( '' === $raw ) {
			return '';
		}
		$valid = self::validate_url( $raw, $network );
		if ( null === $valid ) {
			$errors[ $field ] = 'primary' === $network
				? 'Укажите корректную ссылку https:// (Telegram, Twitch, YouTube, VK, X, Boosty, Discord или личный сайт).'
				: sprintf( 'Укажите корректную https:// ссылку для %s.', self::EXTRA_SOCIALS[ $network ] ?? $network );
			return $raw;
		}
		return $valid;
	}

	/**
	 * Sanitizes and validates the extra social links map.
	 *
	 * @param mixed                 $raw_links Raw links input.
	 * @param array<string, string> $errors    Error map (by reference).
	 * @return array<string, string>
	 */
	private static function validate_extra_links( $raw_links, array &$errors ): array {
		$input = is_array( $raw_links ) ? $raw_links : array();
		$links = array();
		foreach ( array_keys( self::EXTRA_SOCIALS ) as $network ) {
			$raw               = isset( $input[ $network ] ) && is_scalar( $input[ $network ] ) ? trim( (string) $input[ $network ] ) : '';
			$links[ $network ] = self::validate_optional_url( $raw, $network, 'link_' . $network, $errors );
		}
		return $links;
	}

	/**
	 * Validates maximum multibyte string length and adds an error when exceeded.
	 *
	 * @param string                $value  Sanitized value.
	 * @param int                   $max    Maximum length.
	 * @param string                $field  Error field key.
	 * @param string                $label  Human-readable field name.
	 * @param array<string, string> $errors Error map (by reference).
	 */
	private static function validate_length( string $value, int $max, string $field, string $label, array &$errors ): void {
		if ( mb_strlen( $value ) > $max ) {
			$errors[ $field ] = sprintf( '%s не должно превышать %d символов.', $label, $max );
		}
	}

	/**
	 * Re-validates a stored URL and returns empty string when invalid.
	 *
	 * @param string $raw     Stored URL.
	 * @param string $network Network identifier.
	 */
	private static function safe_stored_url( string $raw, string $network ): string {
		$valid = self::validate_url( $raw, $network );
		return null !== $valid ? $valid : '';
	}

	/**
	 * Sanitizes a single-line text input.
	 *
	 * @param mixed $value Raw input.
	 */
	private static function clean_single_line( $value ): string {
		return is_scalar( $value ) ? trim( sanitize_text_field( (string) $value ) ) : '';
	}

	/**
	 * Sanitizes a multiline text input.
	 *
	 * @param mixed $value Raw input.
	 */
	private static function clean_multiline( $value ): string {
		return is_scalar( $value ) ? trim( sanitize_textarea_field( (string) $value ) ) : '';
	}

	/**
	 * Writes a string user meta value or deletes the key when empty.
	 *
	 * @param int    $user_id User ID.
	 * @param string $key     Meta key.
	 * @param string $value   Meta value.
	 */
	private static function write_string_meta( int $user_id, string $key, string $value ): void {
		if ( '' !== $value ) {
			update_user_meta( $user_id, $key, $value );
		} else {
			delete_user_meta( $user_id, $key );
		}
	}
}
