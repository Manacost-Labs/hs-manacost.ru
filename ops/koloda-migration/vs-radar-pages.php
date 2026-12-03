<?php
/**
 * Creates the Vicious Syndicate radar pages on hs-manacost.ru (run on hs-manacost).
 *
 *   sudo -u koloda wp --path=/var/www/koloda/data/www/hs-manacost.ru --skip-themes \
 *     eval-file ops/koloda-migration/vs-radar-pages.php \
 *     report=/var/www/koloda/data/.koloda-migration/report-radar.json [author=<login>] \
 *     [menu_parent=<nav menu item id of «Гайды»>] [dry_run=1] [undo=1]
 *
 * Koloda had one page (/vicious-syndicate-radar/) with a banner and a locked
 * [hs_vs_radar_chart] per class. hs-manacost gets an index page /vs-radar/
 * and one child page per class, e.g. /vs-radar/shaman/. Class banners are
 * copied from the Koloda uploads folder on this server into the media
 * library once (marker `_koloda_source_url`). Pages carry the marker
 * `_koloda_radar_page`; a rerun updates only pages with that marker and
 * undo=1 deletes exactly them. report= receives the Koloda slug -> URL map
 * for koloda-redirects.php.
 *
 * menu_parent= adds «VS Радар» with the 11 classes under that menu item, right
 * after its first child (later items move down); items carry the marker
 * `_koloda_radar_menu` and are added once.
 *
 * Needs the hs-parses-graphs-wp plugin active for the chart shortcode.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

$radar_opt = array(
	'uploads' => '/var/www/koloda/data/www/kolodahearthstone.ru/wp-content/uploads',
	'author'  => '',
	'report'  => '',
);
foreach ( $args as $radar_arg ) {
	[ $radar_key, $radar_value ] = array_pad( explode( '=', $radar_arg, 2 ), 2, '' );
	$radar_opt[ $radar_key ]     = $radar_value;
}
$radar_dry    = ! empty( $radar_opt['dry_run'] );
$radar_marker = '_koloda_radar_page';
$radar_menu_marker = '_koloda_radar_menu';

if ( ! empty( $radar_opt['undo'] ) ) {
	$radar_ids = get_posts(
		array(
			'post_type'   => 'page',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
			'meta_key'    => $radar_marker, // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);
	$radar_items = get_posts(
		array(
			'post_type'   => 'nav_menu_item',
			'post_status' => 'any',
			'numberposts' => -1,
			'fields'      => 'ids',
			'meta_key'    => $radar_menu_marker, // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);
	if ( ! $radar_dry ) {
		foreach ( array_merge( $radar_items, $radar_ids ) as $radar_id ) {
			wp_delete_post( (int) $radar_id, true );
		}
	}
	WP_CLI::success( ( $radar_dry ? 'DRY RUN ' : '' ) . 'removed ' . count( $radar_ids ) . ' radar pages and ' . count( $radar_items ) . ' menu items (banners stay in the media library)' );
	return;
}

if ( ! shortcode_exists( 'hs_vs_radar_chart' ) ) {
	WP_CLI::error( 'Activate the hs-parses-graphs-wp plugin first: [hs_vs_radar_chart] is not registered.' );
}

// Koloda order of the original page: slug, shortcode class, Russian name, banner file.
$radar_classes = array(
	array( 'death-knight', 'DeathKnight', 'Рыцарь смерти', '2025/12/dk-banner.jpg' ),
	array( 'demon-hunter', 'DemonHunter', 'Охотник на демонов', '2025/12/demon-hunter-banner.jpg' ),
	array( 'druid', 'Druid', 'Друид', '2025/12/druid-banner.jpg' ),
	array( 'hunter', 'Hunter', 'Охотник', '2025/12/hunter-banner.jpg' ),
	array( 'mage', 'Mage', 'Маг', '2025/12/mag-banner.jpg' ),
	array( 'paladin', 'Paladin', 'Паладин', '2025/12/paladin-banner.jpg' ),
	array( 'priest', 'Priest', 'Жрец', '2025/12/priest-banner.jpg' ),
	array( 'rogue', 'Rogue', 'Разбойник', '2025/12/rouge-banner.jpg' ),
	array( 'shaman', 'Shaman', 'Шаман', '2025/12/shaman-banner.jpg' ),
	array( 'warlock', 'Warlock', 'Чернокнижник', '2025/12/lock-banner.jpg' ),
	array( 'warrior', 'Warrior', 'Воин', '2025/12/voin_banner.jpg' ),
);

$radar_author = 0;
if ( '' !== $radar_opt['author'] ) {
	$radar_user = get_user_by( 'login', $radar_opt['author'] );
	if ( ! $radar_user ) {
		WP_CLI::error( "author={$radar_opt['author']} not found" );
	}
	$radar_author = (int) $radar_user->ID;
}

/**
 * The hs-manacost attachment for a Koloda banner, imported once.
 */
$radar_banner = static function ( string $rel ) use ( $radar_opt, $radar_dry ): int {
	global $wpdb;
	$source = 'https://kolodahearthstone.com/wp-content/uploads/' . $rel;
	$found  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_koloda_source_url' AND meta_value = %s LIMIT 1", $source ) ); // phpcs:ignore WordPress.DB
	if ( $found && 'attachment' === get_post_type( $found ) ) {
		return $found;
	}
	$file = rtrim( $radar_opt['uploads'], '/' ) . '/' . $rel;
	if ( ! is_readable( $file ) ) {
		WP_CLI::error( "Banner not found: $file" );
	}
	if ( $radar_dry ) {
		return 0;
	}
	$tmp = wp_tempnam( basename( $file ) );
	copy( $file, $tmp );
	$id = media_handle_sideload( array( 'name' => basename( $file ), 'tmp_name' => $tmp ), 0, '' );
	if ( is_wp_error( $id ) ) {
		wp_delete_file( $tmp );
		WP_CLI::error( "Banner $rel: " . $id->get_error_message() );
	}
	update_post_meta( (int) $id, '_koloda_source_url', $source );
	return (int) $id;
};

$radar_img = static function ( int $id, string $alt ): string {
	if ( ! $id ) {
		return '';
	}
	return sprintf(
		'<img class="aligncenter size-full wp-image-%1$d" src="%2$s" alt="%3$s" width="660" height="79" />',
		$id,
		esc_url( (string) wp_get_attachment_url( $id ) ),
		esc_attr( $alt )
	);
};

/**
 * Creates or updates one marked page; refuses to touch an unmarked page at that path.
 */
$radar_save = static function ( string $path, int $parent, array $fields ) use ( $radar_marker, $radar_dry, $radar_author ): int {
	$existing = get_page_by_path( $path, OBJECT, 'page' );
	if ( $existing && ! get_post_meta( $existing->ID, $radar_marker, true ) ) {
		WP_CLI::error( "/$path/ already exists (page {$existing->ID}) and was not created by this script." );
	}
	$slug = basename( $path );
	$data = array(
		'post_type'    => 'page',
		'post_status'  => 'publish',
		'post_name'    => $slug,
		'post_parent'  => $parent,
		'post_title'   => $fields['title'],
		'post_content' => $fields['content'],
		'comment_status' => 'closed',
	);
	if ( $radar_author ) {
		$data['post_author'] = $radar_author;
	}
	if ( $radar_dry ) {
		WP_CLI::log( ( $existing ? 'update' : 'create' ) . " /$path/ — {$fields['title']}" );
		return $existing ? (int) $existing->ID : 0;
	}
	if ( $existing ) {
		$data['ID'] = $existing->ID;
		$id         = wp_update_post( wp_slash( $data ), true );
	} else {
		$id = wp_insert_post( wp_slash( $data ), true );
	}
	if ( is_wp_error( $id ) ) {
		WP_CLI::error( "/$path/: " . $id->get_error_message() );
	}
	update_post_meta( (int) $id, $radar_marker, 1 );
	update_post_meta( (int) $id, '_indexpilot_title', $fields['seo_title'] );
	update_post_meta( (int) $id, '_indexpilot_description', $fields['seo_description'] );
	if ( ! empty( $fields['thumbnail'] ) ) {
		set_post_thumbnail( (int) $id, (int) $fields['thumbnail'] );
	}
	return (int) $id;
};

$radar_intro = '<p>Радар Vicious Syndicate показывает, из каких карт собраны популярные архетипы класса и какие карты играют вместе. Данные обновляются вместе с мета-отчётами Vicious Syndicate.</p>';

// 1. Index page (content filled after the class pages exist).
$radar_index = $radar_save(
	'vs-radar',
	0,
	array(
		'title'           => 'Радар Vicious Syndicate',
		'content'         => $radar_intro,
		'seo_title'       => 'Радар Vicious Syndicate: карты архетипов всех классов Hearthstone',
		'seo_description' => 'Интерактивный радар Vicious Syndicate для каждого класса Hearthstone: из каких карт собраны популярные архетипы и какие карты играют вместе.',
	)
);

// 2. One page per class.
$radar_links  = array();
$radar_report = array();
foreach ( $radar_classes as [ $slug, $class, $name, $banner_rel ] ) {
	$banner = $radar_banner( $banner_rel );
	$radar_links[ $slug ] = array( $name, $banner );
}
foreach ( $radar_classes as [ $slug, $class, $name, $banner_rel ] ) {
	$banner = $radar_links[ $slug ][1];
	$others = array();
	foreach ( $radar_classes as [ $other_slug, , $other_name ] ) {
		if ( $other_slug !== $slug ) {
			$others[] = sprintf( '<a href="%s">%s</a>', esc_url( home_url( "/vs-radar/$other_slug/" ) ), esc_html( $other_name ) );
		}
	}
	$content = $radar_img( $banner, "Радар Vicious Syndicate: $name" ) . "\n\n"
		. sprintf( '[hs_vs_radar_chart class="%s" lock_class="yes"]', $class ) . "\n\n"
		. '<p>Другие классы: ' . implode( ' · ', $others ) . '. <a href="' . esc_url( home_url( '/vs-radar/' ) ) . '">Все радары</a>.</p>';
	$id = $radar_save(
		"vs-radar/$slug",
		$radar_index,
		array(
			'title'           => "Радар Vicious Syndicate: $name",
			'content'         => $content,
			'seo_title'       => "$name — радар Vicious Syndicate: карты архетипов",
			'seo_description' => "Интерактивный радар Vicious Syndicate для класса $name в Hearthstone: какие карты входят в популярные архетипы и как часто их играют вместе.",
			'thumbnail'       => $banner,
		)
	);
	$radar_report[] = array(
		'slug' => "vs-radar/$slug",
		'url'  => $id ? get_permalink( $id ) : home_url( "/vs-radar/$slug/" ),
	);
}

// 3. Index content: a linked banner per class.
$radar_grid = '';
foreach ( $radar_classes as [ $slug ] ) {
	[ $name, $banner ] = $radar_links[ $slug ];
	$radar_grid .= sprintf( '<p><a href="%s">%s</a></p>', esc_url( home_url( "/vs-radar/$slug/" ) ), $banner ? $radar_img( $banner, "Радар Vicious Syndicate: $name" ) : esc_html( $name ) ) . "\n";
}
$radar_index = $radar_save(
	'vs-radar',
	0,
	array(
		'title'           => 'Радар Vicious Syndicate',
		'content'         => $radar_intro . "\n\n" . $radar_grid,
		'seo_title'       => 'Радар Vicious Syndicate: карты архетипов всех классов Hearthstone',
		'seo_description' => 'Интерактивный радар Vicious Syndicate для каждого класса Hearthstone: из каких карт собраны популярные архетипы и какие карты играют вместе.',
	)
);
array_unshift(
	$radar_report,
	array(
		'slug' => 'vicious-syndicate-radar',
		'url'  => $radar_index ? get_permalink( $radar_index ) : home_url( '/vs-radar/' ),
	)
);

// 4. Optional submenu under «Гайды».
if ( '' !== (string) ( $radar_opt['menu_parent'] ?? '' ) ) {
	$parent_item = get_post( (int) $radar_opt['menu_parent'] );
	$menu_terms  = $parent_item ? wp_get_object_terms( $parent_item->ID, 'nav_menu', array( 'fields' => 'ids' ) ) : array();
	if ( ! $parent_item || 'nav_menu_item' !== $parent_item->post_type || ! $menu_terms ) {
		WP_CLI::error( "menu_parent={$radar_opt['menu_parent']} is not a nav menu item." );
	}
	$menu_id  = (int) $menu_terms[0];
	$existing = get_posts(
		array(
			'post_type'   => 'nav_menu_item',
			'post_status' => 'any',
			'numberposts' => 1,
			'fields'      => 'ids',
			'meta_key'    => $radar_menu_marker, // phpcs:ignore WordPress.DB.SlowDBQuery
		)
	);
	if ( $existing ) {
		WP_CLI::log( 'Menu items already added; left as is.' );
	} elseif ( $radar_dry ) {
		WP_CLI::log( 'would add «VS Радар» + ' . count( $radar_classes ) . " classes under menu item {$parent_item->ID}" );
	} else {
		$items    = wp_get_nav_menu_items( $menu_id, array( 'post_status' => 'any' ) );
		$children = array_values( array_filter( $items, static fn( $i ) => (int) $i->menu_item_parent === (int) $parent_item->ID ) );
		$after    = $children ? (int) $children[0]->menu_order : (int) $parent_item->menu_order;
		$needed   = 1 + count( $radar_classes );
		foreach ( $items as $item ) {
			if ( (int) $item->menu_order > $after ) {
				wp_update_post( array( 'ID' => $item->ID, 'menu_order' => (int) $item->menu_order + $needed ) );
			}
		}
		$add = static function ( int $page_id, string $title, int $parent, int $position ) use ( $menu_id, $radar_menu_marker ): int {
			$id = wp_update_nav_menu_item(
				$menu_id,
				0,
				array(
					'menu-item-object-id' => $page_id,
					'menu-item-object'    => 'page',
					'menu-item-type'      => 'post_type',
					'menu-item-title'     => $title,
					'menu-item-parent-id' => $parent,
					'menu-item-position'  => $position,
					'menu-item-status'    => 'publish',
				)
			);
			if ( is_wp_error( $id ) ) {
				WP_CLI::error( 'Menu item: ' . $id->get_error_message() );
			}
			update_post_meta( (int) $id, $radar_menu_marker, 1 );
			return (int) $id;
		};
		$position = $after + 1;
		$root     = $add( $radar_index, 'VS Радар', (int) $parent_item->ID, $position );
		foreach ( $radar_classes as [ $slug, , $name ] ) {
			$page = get_page_by_path( "vs-radar/$slug", OBJECT, 'page' );
			$add( (int) $page->ID, $name, $root, ++$position );
		}
		WP_CLI::log( 'Added «VS Радар» + ' . count( $radar_classes ) . " classes under menu item {$parent_item->ID}" );
	}
}

if ( ! $radar_dry && '' !== $radar_opt['report'] ) {
	$old = umask( 0077 );
	file_put_contents( $radar_opt['report'], wp_json_encode( array( 'dry_run' => false, 'posts' => $radar_report ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
	umask( $old );
}
WP_CLI::success( ( $radar_dry ? 'DRY RUN ' : '' ) . 'radar index + ' . count( $radar_classes ) . ' class pages' . ( $radar_dry ? '' : ' -> ' . $radar_opt['report'] ) );
