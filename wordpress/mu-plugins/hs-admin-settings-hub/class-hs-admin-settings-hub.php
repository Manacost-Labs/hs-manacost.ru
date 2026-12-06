<?php
/**
 * «Настройки → Сервисы сайта»: one page with a card for every plugin settings page.
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the hub from the Settings submenu the current user actually has, then keeps only the
 * WordPress sections in that submenu. Plugin pages stay registered under their own URLs.
 */
final class HS_Admin_Settings_Hub {
	public const SLUG = 'hs-site-services';

	private const PARENT = 'options-general.php';

	/** WordPress's own sections, which stay in the «Настройки» menu. */
	private const CORE_ITEMS = array(
		'options-general.php',
		'options-writing.php',
		'options-reading.php',
		'options-discussion.php',
		'options-media.php',
		'options-permalink.php',
		'options-privacy.php',
	);

	/**
	 * Plugin settings pages of the current user, in display order.
	 *
	 * @var array<int, array{slug: string, title: string, url: string, group: string, description: string, order: int}>
	 */
	private static array $cards = array();

	/**
	 * Hook suffix of the hub screen.
	 *
	 * @var string
	 */
	private static string $hook_suffix = '';

	/**
	 * Hook into the admin menu.
	 */
	public static function register(): void {
		// Last, so every plugin has registered its page; inactive plugins simply never appear.
		add_action( 'admin_menu', array( self::class, 'collect' ), PHP_INT_MAX );
		// After the access check and the page title, before the menu is printed.
		add_action( 'admin_head', array( self::class, 'hide_moved_items' ) );
		add_filter( 'submenu_file', array( self::class, 'highlight_hub' ), 10, 2 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue_assets' ) );
	}

	/**
	 * Read the plugin pages from the Settings submenu and register the hub when there are any.
	 */
	public static function collect(): void {
		global $submenu;

		self::$cards = array();
		$items       = is_array( $submenu ) && isset( $submenu[ self::PARENT ] ) ? (array) $submenu[ self::PARENT ] : array();
		foreach ( array_values( $items ) as $position => $item ) {
			$card = self::card( $item, (int) $position );
			if ( null !== $card ) {
				self::$cards[] = $card;
			}
		}
		if ( ! self::$cards ) {
			return;
		}

		usort(
			self::$cards,
			static function ( array $a, array $b ): int {
				return $a['order'] <=> $b['order'];
			}
		);

		// The submenu above holds only pages this user may open, so «read» is the right gate here.
		self::$hook_suffix = (string) add_options_page(
			'Сервисы сайта',
			'Сервисы сайта',
			'read',
			self::SLUG,
			array( self::class, 'render' )
		);
	}

	/**
	 * Card for one Settings submenu entry, or null for WordPress's own sections.
	 *
	 * @param mixed $item     Submenu entry: [menu title, capability, slug, page title].
	 * @param int   $position Place in the menu, the order for pages the catalog does not know.
	 * @return array{slug: string, title: string, url: string, group: string, description: string, order: int}|null
	 */
	private static function card( $item, int $position ): ?array {
		if ( ! is_array( $item ) || ! isset( $item[0], $item[1], $item[2] ) ) {
			return null;
		}

		$slug = (string) $item[2];
		if ( in_array( $slug, self::CORE_ITEMS, true ) || self::SLUG === $slug || ! current_user_can( (string) $item[1] ) ) {
			return null;
		}

		$title = trim( wp_strip_all_tags( (string) $item[0] ) );
		if ( '' === $title ) {
			$title = $slug;
		}
		$text = HS_Admin_Settings_Hub_Catalog::describe( $slug, $title );

		return array(
			'slug'        => $slug,
			'title'       => $title,
			'url'         => self::page_url( $slug ),
			'group'       => $text['group'],
			'description' => $text['description'],
			'order'       => null !== $text['order'] ? $text['order'] : 1000 + $position,
		);
	}

	/**
	 * The same address the Settings menu links to.
	 *
	 * @param string $slug Submenu slug.
	 */
	private static function page_url( string $slug ): string {
		if ( null !== get_plugin_page_hook( $slug, self::PARENT ) ) {
			return admin_url( self::PARENT . '?page=' . rawurlencode( $slug ) );
		}
		if ( str_contains( $slug, '://' ) ) {
			return $slug;
		}
		return admin_url( $slug );
	}

	/**
	 * Drop the plugin pages from the printed Settings submenu. They stay registered, so their
	 * URLs, capability checks and redirects are unchanged.
	 */
	public static function hide_moved_items(): void {
		foreach ( self::$cards as $card ) {
			remove_submenu_page( self::PARENT, $card['slug'] );
		}
	}

	/**
	 * On a moved plugin page, mark «Сервисы сайта» as the current Settings item.
	 *
	 * @param string|null $submenu_file Current submenu item.
	 * @param string      $parent_file  Current top-level item.
	 * @return string|null
	 */
	public static function highlight_hub( $submenu_file, $parent_file = '' ) {
		global $plugin_page;

		if ( self::PARENT !== $parent_file || ! is_string( $plugin_page ) ) {
			return $submenu_file;
		}
		return in_array( $plugin_page, array_column( self::$cards, 'slug' ), true ) ? self::SLUG : $submenu_file;
	}

	/**
	 * Styles for the hub screen only.
	 *
	 * @param string $hook_suffix Current admin screen hook.
	 */
	public static function enqueue_assets( $hook_suffix ): void {
		if ( '' === self::$hook_suffix || self::$hook_suffix !== $hook_suffix ) {
			return;
		}
		$file = __DIR__ . '/hub.css';
		wp_enqueue_style( 'hs-admin-settings-hub', plugins_url( 'hub.css', __FILE__ ), array(), (string) filemtime( $file ) );
	}

	/**
	 * Print the hub.
	 */
	public static function render(): void {
		if ( ! self::$cards ) {
			wp_die( esc_html( 'Нет настроек, доступных вашей учётной записи.' ), '', array( 'response' => 403 ) );
		}

		$by_group = array();
		foreach ( self::$cards as $card ) {
			$by_group[ $card['group'] ][] = $card;
		}
		?>
		<div class="wrap hs-settings-hub">
			<h1>Сервисы сайта</h1>
			<p class="hs-settings-hub__lead">Настройки подключённых плагинов собраны здесь, чтобы в меню «Настройки» остались только разделы WordPress. Адреса страниц прежние: закладки и ссылки из уведомлений плагинов работают как раньше.</p>
			<?php foreach ( HS_Admin_Settings_Hub_Catalog::groups() as $group => $heading ) : ?>
				<?php
				if ( empty( $by_group[ $group ] ) ) {
					continue;
				}
				?>
				<section class="hs-settings-hub__group" aria-labelledby="hs-settings-hub-<?php echo esc_attr( $group ); ?>">
					<h2 id="hs-settings-hub-<?php echo esc_attr( $group ); ?>"><?php echo esc_html( $heading ); ?></h2>
					<ul class="hs-settings-hub__cards">
						<?php foreach ( $by_group[ $group ] as $card ) : ?>
							<li class="hs-settings-hub__card">
								<a class="hs-settings-hub__link" href="<?php echo esc_url( $card['url'] ); ?>"><?php echo esc_html( $card['title'] ); ?></a>
								<p><?php echo esc_html( $card['description'] ); ?></p>
							</li>
						<?php endforeach; ?>
					</ul>
				</section>
			<?php endforeach; ?>
		</div>
		<?php
	}
}
