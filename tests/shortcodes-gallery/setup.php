<?php
/**
 * Integration fixture for the shortcode gallery: an article with pictures, a deck, a writer who
 * can only edit posts, a subscriber, and data no example may use — files of another user's
 * draft, of a scheduled and a private post and of a paid part, a deck from the hidden pool and
 * a menu the theme does not show. Those are created last, so they are the newest of their kind.
 *
 * Run through `wp eval-file`; prints the fixture JSON consumed by browser.mjs.
 *
 * @package Manacost
 */

global $shortcode_tags, $wpdb;

require_once ABSPATH . 'wp-admin/includes/image.php';

$mcs_admin = get_user_by( 'login', getenv( 'WP_TEST_ADMIN_USER' ) ? getenv( 'WP_TEST_ADMIN_USER' ) : 'integration-admin' );
$mcs_owner = $mcs_admin ? $mcs_admin->ID : 1;

/**
 * Upload a core image under a new name and register it in the media library.
 *
 * @param string $source    Core image in wp-includes/images.
 * @param string $name      File name in the uploads.
 * @param int    $parent_id Post the file is attached to.
 * @param int    $author    Uploader.
 * @return int Attachment ID, 0 on failure.
 */
function mcs_gallery_fixture_image( string $source, string $name, int $parent_id, int $author ): int {
	$path   = ABSPATH . 'wp-includes/images/' . $source;
	$upload = is_readable( $path ) ? wp_upload_bits( $name, null, (string) file_get_contents( $path ) ) : array( 'error' => 'missing' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local core image.
	if ( ! empty( $upload['error'] ) ) {
		return 0;
	}
	$type = wp_check_filetype( $upload['file'] );
	$id   = wp_insert_attachment(
		array(
			'post_mime_type' => (string) $type['type'],
			'post_title'     => pathinfo( $name, PATHINFO_FILENAME ),
			'post_status'    => 'inherit',
			'post_author'    => $author,
		),
		$upload['file'],
		$parent_id
	);
	if ( $id ) {
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, (string) get_attached_file( $id ) ) );
	}
	return (int) $id;
}

/**
 * Image markup the way the editor inserts it.
 *
 * @param int $id Attachment ID.
 */
function mcs_gallery_fixture_img( int $id ): string {
	return '<img class="alignnone size-full wp-image-' . $id . '" src="' . esc_url( (string) wp_get_attachment_url( $id ) ) . '" alt="" />';
}

// Pictures the published article shows: two inside the text, one as its featured image.
$mcs_images = array();
foreach ( array( 'w-logo-blue.png', 'w-logo-blue-white-bg.png', 'wpspin-2x.gif' ) as $mcs_index => $mcs_file ) {
	$mcs_id = mcs_gallery_fixture_image( $mcs_file, 'gallery-' . $mcs_index . '-' . $mcs_file, 0, $mcs_owner );
	if ( $mcs_id ) {
		$mcs_images[] = $mcs_id;
	}
}

// A published article with a YouTube link, the pictures and a real [hs_card] usage for the examples.
$mcs_article = wp_insert_post(
	array(
		'post_title'   => 'Колоды недели',
		'post_content' => "Лучшая колода недели.\n\n" . implode( "\n\n", array_map( 'mcs_gallery_fixture_img', array_slice( $mcs_images, 0, 2 ) ) )
			. "\n\nhttps://www.youtube.com/watch?v=hsMetaDemo1\n\n[hs_card id=\"EX1_116\"]Лирой[/hs_card] снова в мете.",
		'post_status'  => 'publish',
		'post_author'  => $mcs_owner,
		'post_date'    => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
	)
);
if ( isset( $mcs_images[2] ) ) {
	set_post_thumbnail( $mcs_article, $mcs_images[2] );
}

// A deck for [hs_deck], [hs_deck_group] and the deck code examples.
if ( post_type_exists( 'hs_deck' ) ) {
	$mcs_deck = wp_insert_post(
		array(
			'post_title'  => 'Контроль-жрец',
			'post_type'   => 'hs_deck',
			'post_status' => 'publish',
			'post_author' => $mcs_owner,
			'post_date'   => gmdate( 'Y-m-d H:i:s', time() - HOUR_IN_SECONDS ),
		)
	);
	update_post_meta( $mcs_deck, '_deck_code', 'AAECAa0GBsUEyQbLBPvIBK7SBObSBAyhBNMK0wrnC9MV' );
}

// The Arena feed already holds a deck, as on production and staging. On an empty feed the card
// stays static: the shortcode would first download decks from the API and write them.
if ( class_exists( 'Manacost_Arena_Feed' ) && isset( $mcs_images[0] ) ) {
	$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Test fixture row in the plugin's own table.
		$wpdb->prefix . 'manacost_arena_images',
		array(
			'hash'            => md5( 'mcs-gallery-arena' ),
			'api_id'          => 1,
			'title'           => 'Маг 12-1',
			'class_slug'      => 'mage',
			'main_class'      => 'Маг',
			'main_class_slug' => 'mage',
			'record_label'    => '12-1',
			'created_at'      => time() - HOUR_IN_SECONDS,
			'done_at'         => time() - HOUR_IN_SECONDS,
			'image_url'       => (string) wp_get_attachment_url( $mcs_images[0] ),
			'synced_at'       => current_time( 'mysql' ),
		)
	);
}

// A menu the theme shows in the header for [su_menu].
$mcs_menu = wp_create_nav_menu( 'Главное меню' );
if ( ! is_wp_error( $mcs_menu ) ) {
	wp_update_nav_menu_item(
		$mcs_menu,
		0,
		array(
			'menu-item-title'  => 'Колоды',
			'menu-item-url'    => home_url( '/decks/' ),
			'menu-item-status' => 'publish',
		)
	);
	set_theme_mod( 'nav_menu_locations', array_merge( (array) get_theme_mod( 'nav_menu_locations', array() ), array( 'header-menu' => $mcs_menu ) ) );
}

// ---------- Data no example may use (each marker must never reach the gallery or a preview) ----------

$mcs_secrets = array(
	'files' => array(),
	'ids'   => array(),
	'texts' => array(),
);

// Another author's unpublished posts with their own pictures: draft, scheduled and private.
$mcs_other        = wp_insert_user(
	array(
		'user_login' => 'gallery-other-author',
		'user_pass'  => wp_generate_password( 24, false ),
		'user_email' => 'gallery-other-author@example.invalid',
		'role'       => 'author',
	)
);
$mcs_other        = is_wp_error( $mcs_other ) ? $mcs_owner : (int) $mcs_other;
$mcs_hidden_posts = array(
	'draft'   => array( 'post_status' => 'draft' ),
	'future'  => array(
		'post_status' => 'future',
		'post_date'   => gmdate( 'Y-m-d H:i:s', time() + 30 * DAY_IN_SECONDS ),
	),
	'private' => array( 'post_status' => 'private' ),
);
foreach ( $mcs_hidden_posts as $mcs_status => $mcs_fields ) {
	$mcs_post = wp_insert_post(
		array_merge(
			array(
				'post_title'   => 'Эмбарго ' . $mcs_status,
				'post_content' => 'mcs-embargo-' . $mcs_status . '-text',
				'post_author'  => $mcs_other,
			),
			$mcs_fields
		)
	);
	$mcs_file = 'mcs-embargo-' . $mcs_status . '.png';
	$mcs_id   = mcs_gallery_fixture_image( 'w-logo-blue.png', $mcs_file, (int) $mcs_post, $mcs_other );
	if ( $mcs_id ) {
		// Inserted into its own unpublished post, the way the editor does it.
		wp_update_post(
			array(
				'ID'           => $mcs_post,
				'post_content' => mcs_gallery_fixture_img( $mcs_id ) . "\n\n[gallery ids=\"" . $mcs_id . '"]',
			)
		);
		$mcs_secrets['files'][] = 'mcs-embargo-' . $mcs_status;
		$mcs_secrets['ids'][]   = $mcs_id;
	}
}

// A published article whose picture and code sit only behind the VIP lock.
$mcs_paid       = wp_insert_post(
	array(
		'post_title'  => 'Закрытый гайд',
		'post_status' => 'publish',
		'post_author' => $mcs_owner,
	)
);
$mcs_paid_image = mcs_gallery_fixture_image( 'w-logo-blue.png', 'mcs-embargo-paid.png', (int) $mcs_paid, $mcs_owner );
wp_update_post(
	array(
		'ID'           => $mcs_paid,
		'post_content' => "Открытая часть.\n\n[vip_locker code=\"secret\"][hs_deck_copy code=\"AAECAZ8FBPaidSecret\"]\n\n"
			. mcs_gallery_fixture_img( $mcs_paid_image ) . "\n\n[gallery ids=\"" . $mcs_paid_image . '"][/vip_locker]',
	)
);
$mcs_secrets['files'][] = 'mcs-embargo-paid';
$mcs_secrets['ids'][]   = $mcs_paid_image;
$mcs_secrets['texts'][] = 'AAECAZ8FBPaidSecret';

// The same behind the VIP plugin's Gutenberg block: the locked text lives in the block's attributes.
$mcs_block       = wp_insert_post(
	array(
		'post_title'  => 'Закрытый гайд в блоке',
		'post_status' => 'publish',
		'post_author' => $mcs_owner,
	)
);
$mcs_block_image = mcs_gallery_fixture_image( 'w-logo-blue.png', 'mcs-embargo-block.png', (int) $mcs_block, $mcs_owner );
wp_update_post(
	array(
		'ID'           => $mcs_block,
		// Slashed like the block editor's request: wp_update_post() unslashes, the stored \u0022 stays.
		'post_content' => wp_slash(
			"<!-- wp:paragraph --><p>Открытая часть.</p><!-- /wp:paragraph -->\n\n"
			. '<!-- wp:svl/locker ' . serialize_block_attributes(
				array(
					'code'    => 'secret',
					'content' => '[hs_deck_copy code="AAECAZ8FBlockSecret"] ' . mcs_gallery_fixture_img( $mcs_block_image ),
				)
			) . ' /-->'
		),
	)
);
$mcs_secrets['files'][] = 'mcs-embargo-block';
$mcs_secrets['ids'][]   = $mcs_block_image;
$mcs_secrets['texts'][] = 'AAECAZ8FBlockSecret';

// A restricted wrapper around the lock: its text before the lock is not public either.
$mcs_wrapped = wp_insert_post(
	array(
		'post_title'   => 'Закрытый гайд в обёртке',
		'post_status'  => 'publish',
		'post_author'  => $mcs_owner,
		'post_content' => "Открытая часть.\n\n[su_private]Только для редакции [hs_deck_copy code=\"AAECAZ8FPrivateSecret\"]\n\n"
			. "[vip_locker code=\"secret\"]Платное.[/vip_locker][/su_private]",
	)
);
// A closed wrapper with a lone restricted tag inside, and a closing tag in another case: WordPress
// pairing rules that a strip-and-pair approach would get wrong. The deck codes must stay hidden.
$mcs_nested = wp_insert_post(
	array(
		'post_title'   => 'Обёртка с вложенным тегом',
		'post_status'  => 'publish',
		'post_author'  => $mcs_owner,
		'post_content' => "Открыто.\n\n[su_private]Скрыто [hs_deck_copy code=\"AAECAZ8FNestedSecret\"] [access] ещё[/su_private] Открыто дальше.\n\n"
			. "[su_private]Тоже [hs_deck_copy code=\"AAECAZ8FCaseSecret\"] [/SU_PRIVATE] скрыто[/su_private]",
	)
);
$mcs_secrets['texts'][] = 'AAECAZ8FNestedSecret';
$mcs_secrets['texts'][] = 'AAECAZ8FCaseSecret';

// The deck code is the secret: post lists (tagDiv blocks) show the excerpt of this published post,
// which strips shortcodes but keeps plain text, exactly as the public site does.
$mcs_secrets['texts'][] = 'AAECAZ8FPrivateSecret';

// The newest deck is in the hidden pool: neither its code nor its text may become an example.
if ( post_type_exists( 'hs_deck' ) ) {
	$mcs_hidden_deck = wp_insert_post(
		array(
			'post_title'   => 'Скрытая колода',
			'post_type'    => 'hs_deck',
			'post_status'  => 'publish',
			'post_author'  => $mcs_owner,
			'post_content' => '[hs_card id="EX1_116"]mcs-hidden-deck-usage[/hs_card] https://www.youtube.com/watch?v=hiddenDeck1',
		)
	);
	update_post_meta( $mcs_hidden_deck, '_deck_code', 'AAECAZ8FHiddenPoolDeckCode' );
	update_post_meta( $mcs_hidden_deck, '_hide_from_feed', '1' );
	$mcs_secrets['ids'][]   = (int) $mcs_hidden_deck;
	$mcs_secrets['texts'][] = 'AAECAZ8FHiddenPoolDeckCode';
	$mcs_secrets['texts'][] = 'mcs-hidden-deck-usage';
	$mcs_secrets['texts'][] = 'hiddenDeck1';
}

// A menu no location shows; its name sorts before the header menu.
$mcs_service_menu = wp_create_nav_menu( 'Аа служебное меню' );
if ( ! is_wp_error( $mcs_service_menu ) ) {
	wp_update_nav_menu_item(
		$mcs_service_menu,
		0,
		array(
			'menu-item-title'  => 'mcs-hidden-menu-item',
			'menu-item-url'    => home_url( '/service/' ),
			'menu-item-status' => 'publish',
		)
	);
	$mcs_secrets['texts'][] = 'mcs-hidden-menu-item';
	$mcs_secrets['texts'][] = 'Аа служебное меню';
}

// ---------- Users ----------

// A writer who can only edit posts (contributor): sees the gallery, not the settings.
$mcs_password = wp_generate_password( 24, false );
$mcs_writer   = wp_insert_user(
	array(
		'user_login' => 'gallery-writer',
		'user_pass'  => $mcs_password,
		'user_email' => 'gallery-writer@example.invalid',
		'role'       => 'contributor',
	)
);

// A subscriber: logged in, but the preview endpoint must refuse them.
$mcs_subscriber_password = wp_generate_password( 24, false );
$mcs_subscriber          = wp_insert_user(
	array(
		'user_login' => 'gallery-subscriber',
		'user_pass'  => $mcs_subscriber_password,
		'user_email' => 'gallery-subscriber@example.invalid',
		'role'       => 'subscriber',
	)
);

wp_cache_flush();
echo wp_json_encode(
	array(
		'tags'       => array_values( array_map( 'strval', array_keys( (array) $shortcode_tags ) ) ),
		'writer'     => array(
			'login'    => 'gallery-writer',
			'password' => is_wp_error( $mcs_writer ) ? '' : $mcs_password,
		),
		'subscriber' => array(
			'login'    => 'gallery-subscriber',
			'password' => is_wp_error( $mcs_subscriber ) ? '' : $mcs_subscriber_password,
		),
		'images'     => $mcs_images,
		'menu'       => 'Главное меню',
		'secrets'    => $mcs_secrets,
	),
	JSON_UNESCAPED_UNICODE
);
