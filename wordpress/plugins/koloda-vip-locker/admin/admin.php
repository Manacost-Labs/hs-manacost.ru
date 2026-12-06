<?php
/**
 * VIP admin: the «VIP» menu, one layout for every screen, assets and the dashboard widget.
 *
 * Loaded only in wp-admin (see simple-vip-locker.php). Page slugs, option names, nonces and
 * capabilities are the ones the plugin always used, so bookmarks and saved data keep working.
 *
 * @package KolodaVipLocker
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/stats.php';
require_once __DIR__ . '/stats-details.php';
require_once __DIR__ . '/links.php';
require_once __DIR__ . '/bot.php';
require_once __DIR__ . '/settings.php';

/** Capability for every VIP screen and every write on them. */
const SVL_ADMIN_CAP = 'manage_options';

/**
 * VIP screens in menu order: slug => menu label, page heading, one-line explanation, renderer, POST handler.
 *
 * @return array<string, array{menu: string, title: string, lead: string, render: callable-string, handle: callable-string|''}>
 */
function svl_admin_pages(): array {
	$pages = array(
		'svl-stats'    => array(
			'menu'   => 'Статистика',
			'title'  => 'Статистика',
			'lead'   => 'Сколько раз читатели открыли закрытые материалы по коду и где они ошибаются при вводе.',
			'render' => 'svl_stats_page_html',
			'handle' => 'svl_stats_handle_post',
		),
		'svl-magic'    => array(
			'menu'   => 'Ссылки доступа',
			'title'  => 'Ссылки доступа',
			'lead'   => 'Одноразовые ссылки открывают закрытый материал без ввода кода. Каждая срабатывает один раз.',
			'render' => 'svl_magic_admin_page',
			'handle' => 'svl_magic_handle_post',
		),
		'svl-bot'      => array(
			'menu'   => 'Telegram-бот',
			'title'  => 'Telegram-бот',
			'lead'   => 'Бот выдаёт подписчикам одноразовые ссылки доступа через API сайта.',
			'render' => 'svl_bot_admin_page',
			'handle' => 'svl_bot_handle_post',
		),
		'svl-settings' => array(
			'menu'   => 'Настройки',
			'title'  => 'Настройки',
			'lead'   => 'Значения по умолчанию для всех VIP-замков. В отдельной статье их можно изменить в самом замке.',
			'render' => 'svl_settings_page_html',
			'handle' => 'svl_settings_handle_post',
		),
	);
	if ( function_exists( 'svl_seo_output_enabled' ) && svl_seo_output_enabled() ) {
		$pages['svl-seo'] = array(
			'menu'   => 'SEO',
			'title'  => 'SEO',
			'lead'   => 'Заголовки, описания и разметка закрытых статей для поиска и соцсетей.',
			'render' => 'svl_seo_settings_page',
			'handle' => '',
		);
	}
	return $pages;
}

/**
 * Remembers the hook suffix of each VIP screen; with no argument returns the map.
 *
 * @param string $hook_suffix Hook suffix returned by add_*_page().
 * @param string $slug        Page slug.
 * @return array<string, string> hook suffix => slug
 */
function svl_admin_screens( $hook_suffix = '', $slug = '' ): array {
	static $screens = array();
	if ( '' !== $hook_suffix && '' !== $slug ) {
		$screens[ $hook_suffix ] = $slug;
	}
	return $screens;
}

add_action( 'admin_menu', 'svl_add_admin_menu' );

/**
 * Registers the «VIP» menu and its screens in one place, in reading order.
 */
function svl_add_admin_menu(): void {
	add_menu_page( 'VIP', 'VIP', SVL_ADMIN_CAP, 'svl-stats', 'svl_stats_page_html', 'dashicons-lock', 90 );
	foreach ( svl_admin_pages() as $slug => $page ) {
		$hook_suffix = add_submenu_page( 'svl-stats', 'VIP — ' . $page['title'], $page['menu'], SVL_ADMIN_CAP, $slug, $page['render'] );
		if ( ! $hook_suffix ) {
			continue;
		}
		svl_admin_screens( $hook_suffix, $slug );
		if ( '' !== $page['handle'] ) {
			add_action( 'load-' . $hook_suffix, $page['handle'] );
		}
	}
}

add_action( 'admin_enqueue_scripts', 'svl_admin_assets' );

/**
 * Styles and script only on VIP screens (and the stylesheet for the dashboard widget).
 *
 * @param string $hook_suffix Current admin page hook.
 */
function svl_admin_assets( $hook_suffix ): void {
	$screens = svl_admin_screens();
	$slug    = isset( $screens[ $hook_suffix ] ) ? $screens[ $hook_suffix ] : '';
	$on_home = 'index.php' === $hook_suffix && current_user_can( SVL_ADMIN_CAP );
	if ( '' === $slug && ! $on_home ) {
		return;
	}
	$root = plugin_dir_path( __DIR__ );
	$url  = plugin_dir_url( __DIR__ );
	wp_enqueue_style( 'svl-admin', $url . 'assets/css/admin.css', array(), (string) filemtime( $root . 'assets/css/admin.css' ) );
	if ( '' === $slug ) {
		return;
	}
	if ( in_array( $slug, array( 'svl-settings', 'svl-seo' ), true ) ) {
		wp_enqueue_media();
	}
	wp_enqueue_script(
		'svl-admin',
		$url . 'assets/js/admin.js',
		array(),
		(string) filemtime( $root . 'assets/js/admin.js' ),
		array(
			'in_footer' => true,
			'strategy'  => 'defer',
		)
	);
}

/**
 * Whether the current request is a form submission.
 */
function svl_admin_is_post(): bool {
	return isset( $_SERVER['REQUEST_METHOD'] ) && 'post' === sanitize_key( wp_unslash( $_SERVER['REQUEST_METHOD'] ) );
}

/**
 * Stops a request without the VIP capability (every handler calls this before writing).
 */
function svl_admin_require_cap(): void {
	if ( ! current_user_can( SVL_ADMIN_CAP ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to access this page.' ), 403 );
	}
}

/**
 * Queues a notice for the next screen the current user opens (Post/Redirect/Get).
 *
 * @param string               $type    success|error|warning|info.
 * @param string               $message Plain text.
 * @param array<string, mixed> $extra   Data the next screen needs (new links, entered values).
 */
function svl_admin_flash( $type, $message, $extra = array() ): void {
	$key   = 'svl_admin_flash_' . get_current_user_id();
	$queue = get_transient( $key );
	$queue = is_array( $queue ) ? $queue : array();

	$queue[] = array(
		'type'    => $type,
		'message' => $message,
		'extra'   => $extra,
	);
	set_transient( $key, $queue, 5 * MINUTE_IN_SECONDS );
}

/**
 * Takes the queued notices of the current user (once).
 *
 * @return array<int, array{type: string, message: string, extra: array<string, mixed>}>
 */
function svl_admin_take_flash(): array {
	static $taken = null;
	if ( null !== $taken ) {
		return $taken;
	}
	$key   = 'svl_admin_flash_' . get_current_user_id();
	$queue = get_transient( $key );
	delete_transient( $key );
	$taken = is_array( $queue ) ? $queue : array();
	return $taken;
}

/**
 * Data a handler attached to a queued notice, for example the links it just created.
 *
 * @param string $name Key in the notice extras.
 * @return mixed|null
 */
function svl_admin_flash_extra( $name ): mixed {
	foreach ( svl_admin_take_flash() as $item ) {
		if ( isset( $item['extra'][ $name ] ) ) {
			return $item['extra'][ $name ];
		}
	}
	return null;
}

/**
 * Redirects back to a VIP screen after a write.
 *
 * @param string               $slug Page slug.
 * @param array<string, mixed> $args Extra query arguments.
 */
function svl_admin_redirect( $slug, $args = array() ): void {
	wp_safe_redirect( add_query_arg( array_merge( array( 'page' => $slug ), $args ), admin_url( 'admin.php' ) ) );
	exit;
}

/**
 * Opens a VIP screen: navy header, section links and the WordPress notice anchor.
 *
 * @param string $slug   Current page slug.
 * @param string $action Optional HTML of the header action (already escaped).
 */
function svl_admin_open( $slug, $action = '' ): void {
	$pages = svl_admin_pages();
	$page  = isset( $pages[ $slug ] ) ? $pages[ $slug ] : array(
		'title' => 'VIP',
		'lead'  => '',
	);
	?>
	<div class="wrap svl-admin" data-svl-screen="<?php echo esc_attr( $slug ); ?>">
		<header class="svl-admin__head">
			<div class="svl-admin__heading">
				<p class="svl-admin__eyebrow">VIP</p>
				<h1 class="svl-admin__title"><?php echo esc_html( $page['title'] ); ?></h1>
				<?php if ( '' !== $page['lead'] ) : ?>
					<p class="svl-admin__lead"><?php echo esc_html( $page['lead'] ); ?></p>
				<?php endif; ?>
			</div>
			<?php if ( '' !== $action ) : ?>
				<div class="svl-admin__action"><?php echo $action; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts by the caller. ?></div>
			<?php endif; ?>
		</header>
		<nav class="svl-admin__nav" aria-label="Разделы VIP">
			<ul>
				<?php foreach ( $pages as $item_slug => $item ) : ?>
					<li>
						<a href="<?php echo esc_url( admin_url( 'admin.php?page=' . $item_slug ) ); ?>"<?php echo $item_slug === $slug ? ' aria-current="page"' : ''; ?>><?php echo esc_html( $item['menu'] ); ?></a>
					</li>
				<?php endforeach; ?>
			</ul>
		</nav>
		<hr class="wp-header-end">
		<p id="svl-live" class="screen-reader-text" role="status" aria-live="polite"></p>
		<?php
		foreach ( svl_admin_take_flash() as $notice ) {
			svl_admin_notice( $notice['type'], $notice['message'] );
		}
}

/**
 * Closes a VIP screen.
 */
function svl_admin_close(): void {
	echo '</div>';
}

/**
 * Prints one WordPress admin notice.
 *
 * @param string $type    success|error|warning|info.
 * @param string $message Plain text.
 */
function svl_admin_notice( $type, $message ): void {
	$type = in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ? $type : 'info';
	printf( '<div class="notice notice-%1$s is-dismissible svl-notice"><p>%2$s</p></div>', esc_attr( $type ), esc_html( $message ) );
}

/**
 * Opens a content section with a heading, a one-line explanation and an optional action.
 *
 * @param string $id     Section id (also the heading id).
 * @param string $title  Heading.
 * @param string $desc   One-line explanation (plain text).
 * @param string $action Optional HTML on the right of the heading (already escaped).
 */
function svl_admin_section_open( $id, $title, $desc = '', $action = '' ): void {
	?>
	<section class="svl-section" id="<?php echo esc_attr( $id ); ?>" aria-labelledby="<?php echo esc_attr( $id ); ?>-title">
		<div class="svl-section__head">
			<div>
				<h2 class="svl-section__title" id="<?php echo esc_attr( $id ); ?>-title"><?php echo esc_html( $title ); ?></h2>
				<?php if ( '' !== $desc ) : ?>
					<p class="svl-section__desc"><?php echo esc_html( $desc ); ?></p>
				<?php endif; ?>
			</div>
			<?php if ( '' !== $action ) : ?>
				<div class="svl-section__action"><?php echo $action; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- built from escaped parts by the caller. ?></div>
			<?php endif; ?>
		</div>
	<?php
}

/**
 * Closes a content section.
 */
function svl_admin_section_close(): void {
	echo '</section>';
}

/**
 * Prints a row of key numbers.
 *
 * @param array<int, array{label: string, value: string, note?: string}> $items Numbers already formatted.
 */
function svl_admin_kpis( $items ): void {
	echo '<dl class="svl-kpis">';
	foreach ( $items as $item ) {
		echo '<div class="svl-kpi"><dt class="svl-kpi__label">' . esc_html( $item['label'] ) . '</dt>';
		echo '<dd class="svl-kpi__value">' . esc_html( $item['value'] ) . '</dd>';
		if ( ! empty( $item['note'] ) ) {
			echo '<dd class="svl-kpi__note">' . esc_html( $item['note'] ) . '</dd>';
		}
		echo '</div>';
	}
	echo '</dl>';
}

/**
 * Prints labelled horizontal bars (share of a total) as a list.
 *
 * @param array<int, array{label: string, n: int}> $rows  Rows, largest first.
 * @param string                                   $unit  Unit after the count, e.g. «раз».
 */
function svl_admin_bars( $rows, $unit = '' ): void {
	$total = 0;
	$max   = 0;
	foreach ( $rows as $row ) {
		$total += (int) $row['n'];
		$max    = max( $max, (int) $row['n'] );
	}
	if ( $total <= 0 ) {
		return;
	}
	echo '<ul class="svl-bars">';
	foreach ( $rows as $row ) {
		$n     = (int) $row['n'];
		$share = (int) round( $n * 100 / $total );
		$width = (int) round( $n * 100 / max( 1, $max ) );
		echo '<li><span class="svl-bars__label">' . esc_html( $row['label'] ) . '</span>';
		echo '<span class="svl-bars__value">' . esc_html( number_format_i18n( $n ) . ( '' !== $unit ? ' ' . $unit : '' ) . ' · ' . $share . '%' ) . '</span>';
		echo '<span class="svl-bars__track" aria-hidden="true"><span class="svl-bars__fill" style="width:' . esc_attr( (string) $width ) . '%"></span></span></li>';
	}
	echo '</ul>';
}

/**
 * Russian plural form: 1 ссылка, 2 ссылки, 5 ссылок.
 *
 * @param int                                    $n     Number.
 * @param array{0: string, 1: string, 2: string} $forms Forms for 1, 2–4 and 5+.
 * @return string
 */
function svl_admin_plural( $n, $forms ): string {
	$n   = abs( (int) $n );
	$mod = $n % 100;
	if ( $mod >= 11 && $mod <= 14 ) {
		return $forms[2];
	}
	$mod = $n % 10;
	if ( 1 === $mod ) {
		return $forms[0];
	}
	return ( $mod >= 2 && $mod <= 4 ) ? $forms[1] : $forms[2];
}

/**
 * Server-side pagination links in the WordPress list-table style.
 *
 * @param int                                    $current Current page (1-based).
 * @param int                                    $pages   Number of pages.
 * @param int                                    $total   Number of items.
 * @param array{0: string, 1: string, 2: string} $forms   Noun forms for the item count.
 */
function svl_admin_pagination( $current, $pages, $total, $forms ): void {
	echo '<div class="svl-pager"><span class="svl-pager__count">' . esc_html( number_format_i18n( $total ) . ' ' . svl_admin_plural( $total, $forms ) ) . '</span>';
	if ( $pages > 1 ) {
		$links = paginate_links(
			array(
				'base'      => add_query_arg( 'paged', '%#%' ),
				'format'    => '',
				'current'   => $current,
				'total'     => $pages,
				'prev_text' => 'Назад',
				'next_text' => 'Дальше',
				'type'      => 'plain',
			)
		);
		echo '<nav class="svl-pager__links" aria-label="Страницы">' . wp_kses_post( (string) $links ) . '</nav>';
	}
	echo '</div>';
}

/**
 * Current page number from the URL.
 */
function svl_admin_paged(): int {
	return isset( $_GET['paged'] ) ? max( 1, absint( wp_unslash( $_GET['paged'] ) ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view state.
}

/**
 * Formats a Unix time in the site time zone.
 *
 * @param int    $timestamp Unix time (UTC).
 * @param string $format    wp_date() format.
 */
function svl_admin_date( $timestamp, $format = 'd.m.Y H:i' ): string {
	$timestamp = (int) $timestamp;
	return $timestamp > 0 ? (string) wp_date( $format, $timestamp ) : '—';
}

add_action( 'wp_dashboard_setup', 'svl_register_dashboard_widget' );

/**
 * Small VIP summary on the dashboard for administrators.
 */
function svl_register_dashboard_widget(): void {
	if ( ! current_user_can( SVL_ADMIN_CAP ) ) {
		return;
	}
	wp_add_dashboard_widget( 'svl_dashboard_widget', 'VIP — кратко', 'svl_dashboard_widget_html' );
}

/**
 * Dashboard widget: three numbers and the way into the VIP screens.
 */
function svl_dashboard_widget_html(): void {
	$stats  = get_option( 'svl_locker_stats', array() );
	$stats  = is_array( $stats ) ? $stats : array();
	$fails  = get_option( 'svl_failed_attempts', array() );
	$fails  = is_array( $fails ) ? $fails : array();
	$opened = array_sum( array_map( 'intval', $stats ) );
	?>
	<dl class="svl-widget__nums">
		<div><dt>Открыто по коду</dt><dd><?php echo esc_html( number_format_i18n( $opened ) ); ?></dd></div>
		<div><dt>Ошибок ввода</dt><dd><?php echo esc_html( number_format_i18n( count( $fails ) ) ); ?></dd></div>
		<div><dt>Кодов вводили</dt><dd><?php echo esc_html( number_format_i18n( count( $stats ) ) ); ?></dd></div>
	</dl>
	<p class="svl-widget__links">
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=svl-stats' ) ); ?>">Статистика</a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=svl-magic' ) ); ?>">Ссылки доступа</a>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=svl-settings' ) ); ?>">Настройки</a>
	</p>
	<?php
}
