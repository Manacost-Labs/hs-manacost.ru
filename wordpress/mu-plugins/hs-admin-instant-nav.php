<?php
/**
 * Plugin Name: HS Admin Instant Navigation
 * Description: Переходы по разделам админки быстрее: браузер заранее загружает страницу списка, когда на ссылку навели курсор.
 * Version: 1.0.0
 * Requires at least: 6.9
 * Requires PHP: 8.2
 * Text Domain: manacost
 *
 * Только безопасные GET-экраны: консоль, списки записей и медиатеки, комментарии,
 * метки, пользователи и настройки. Редактор статьи (post.php ставит блокировку и
 * может показать устаревший текст), новая статья (создаёт черновик) и любые ссылки
 * с nonce или action никогда не загружаются заранее.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/** Speculation-rules prefetch for wp-admin list and menu screens. */
final class HS_Admin_Instant_Nav {

	/** Core screens whose GET has no side effects. */
	private const SAFE_SCREENS = array(
		'/wp-admin/',
		'/wp-admin/index.php',
		'/wp-admin/edit.php*',
		'/wp-admin/upload.php*',
		'/wp-admin/edit-comments.php*',
		'/wp-admin/edit-tags.php*',
		'/wp-admin/users.php*',
		'/wp-admin/profile.php',
		'/wp-admin/options-*.php',
		'/wp-admin/tools.php',
	);

	/** Links that act, open elsewhere or download — never fetched ahead. */
	private const UNSAFE_LINKS = 'a[href*="_wpnonce"], a[href*="action="], a[href*="logout"], a[target], a[download], .submitdelete, .row-actions .trash a, .row-actions .delete a';

	/** Register hooks. */
	public static function register(): void {
		add_action( 'admin_print_footer_scripts', array( self::class, 'print_rules' ) );
	}

	/**
	 * Speculation rules for the current admin page.
	 *
	 * @return array<string, mixed>
	 */
	public static function rules(): array {
		$safe = array_map(
			static fn( string $pattern ): array => array( 'href_matches' => $pattern ),
			self::SAFE_SCREENS
		);

		return array(
			'prefetch' => array(
				array(
					'source'    => 'document',
					'where'     => array(
						'and' => array(
							array( 'or' => $safe ),
							array( 'not' => array( 'selector_matches' => self::UNSAFE_LINKS ) ),
						),
					),
					// Hover for ~200 ms or pointerdown: no request for links the editor never points at.
					'eagerness' => 'moderate',
				),
			),
		);
	}

	/** Print the rules on admin pages of logged-in users. */
	public static function print_rules(): void {
		if ( ! is_user_logged_in() ) {
			return;
		}
		$rules = wp_json_encode( self::rules(), JSON_UNESCAPED_SLASHES );
		if ( is_string( $rules ) ) {
			wp_print_inline_script_tag( $rules, array( 'type' => 'speculationrules' ) );
		}
	}
}

HS_Admin_Instant_Nav::register();
