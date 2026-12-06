<?php
/**
 * Integration fixture for «Картинка в тексте»: an author without unfiltered_html, real pictures in the
 * media library, a draft to edit and published articles with every layout the panel can store.
 *
 * Runs through `wp eval-file` inside the disposable integration WordPress (never production).
 *
 * @package HSManacost
 */

$fail = static function ( string $message ): void {
	fwrite( STDERR, $message . "\n" );
	exit( 1 );
};

$password = (string) getenv( 'WP_IMAGES_AUTHOR_PASSWORD' );
if ( strlen( $password ) < 20 ) {
	$fail( 'WP_IMAGES_AUTHOR_PASSWORD is missing' );
}
$user   = get_user_by( 'login', 'images-author' );
$author = $user ? $user->ID : wp_insert_user(
	array(
		'user_login' => 'images-author',
		'user_pass'  => $password,
		'user_email' => 'images-author@example.invalid',
		'role'       => 'author',
	)
);
if ( is_wp_error( $author ) ) {
	$fail( $author->get_error_message() );
}
wp_set_password( $password, (int) $author );
if ( user_can( (int) $author, 'unfiltered_html' ) ) {
	$fail( 'The author must save through KSES' );
}

// Real pictures: a card-shaped portrait, a wide screenshot and a small icon.
require_once ABSPATH . 'wp-admin/includes/image.php';
$pictures = array();
foreach ( array(
	'card'   => array( 400, 560, array( 64, 96, 160 ) ),
	'wide'   => array( 1200, 600, array( 170, 110, 40 ) ),
	'icon'   => array( 96, 96, array( 30, 140, 80 ) ),
	'square' => array( 600, 600, array( 120, 60, 150 ) ),
) as $name => list( $width, $height, $rgb ) ) {
	$uploads = wp_upload_dir();
	$file    = trailingslashit( $uploads['path'] ) . 'hs-article-images-' . $name . '.png';
	$image   = imagecreatetruecolor( $width, $height );
	imagefill( $image, 0, 0, imagecolorallocate( $image, $rgb[0], $rgb[1], $rgb[2] ) );
	imagefilledrectangle( $image, (int) ( $width / 4 ), (int) ( $height / 4 ), (int) ( $width * 3 / 4 ), (int) ( $height * 3 / 4 ), imagecolorallocate( $image, 240, 200, 90 ) );
	imagepng( $image, $file );
	$id = wp_insert_attachment(
		array(
			'post_title'     => 'Картинка ' . $name,
			'post_mime_type' => 'image/png',
			'post_status'    => 'inherit',
			'post_author'    => (int) $author,
		),
		$file
	);
	wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $file ) );
	$pictures[ $name ] = array(
		'id'     => (int) $id,
		'url'    => (string) wp_get_attachment_url( $id ),
		'width'  => $width,
		'height' => $height,
	);
}

$img = static function ( string $name, string $classes, ?int $width = null ) use ( $pictures ): string {
	$picture = $pictures[ $name ];
	$width   = $width ?? $picture['width'];
	$height  = (int) round( $width * $picture['height'] / $picture['width'] );
	return sprintf(
		'<img class="%1$s wp-image-%2$d" src="%3$s" alt="%4$s" width="%5$d" height="%6$d" />',
		trim( $classes ),
		$picture['id'],
		$picture['url'],
		'Картинка ' . $name,
		$width,
		$height
	);
};

$text = 'Мурлоки — самая гибкая стратегия Полей сражений: синергии складываются с первого хода, а правильный порядок покупок даёт сильный стол уже к шестому ходу. Разберём каждый уровень таверны и ключевые карты, без которых сборка не работает.';

// What an author may store: the panel's classes pass KSES, inside and outside a caption.
$sample = '<p>' . $img( 'card', 'alignright hs-img-w33 hs-img-m-stack' ) . $text . '</p>'
	. '[caption id="attachment_' . $pictures['wide']['id'] . '" align="alignleft" width="600"]' . $img( 'wide', 'hs-img-w50 hs-img-m-keep', 600 ) . ' Подпись[/caption]';
if ( wp_kses_post( $sample ) !== $sample ) {
	$fail( 'KSES changes the panel classes' );
}

// The draft the browser edits: a picture to place, a captioned picture and a legacy pixel float.
$draft = wp_insert_post(
	array(
		'post_author'  => (int) $author,
		'post_status'  => 'draft',
		'post_title'   => 'Черновик с картинками',
		'post_content' => '<p>' . $img( 'wide', 'aligncenter size-large', 800 ) . '</p>' . "\n\n"
			. '<p>' . $text . '</p>' . "\n\n"
			. '[caption id="attachment_' . $pictures['square']['id'] . '" align="aligncenter" width="300"]' . $img( 'square', 'size-medium', 300 ) . ' Подпись к картинке[/caption]' . "\n\n"
			. '<p>' . $text . '</p>' . "\n\n"
			. '<p>' . $img( 'icon', 'alignleft', 48 ) . $text . '</p>' . "\n\n"
			. '<p style="text-align: center;">' . $img( 'card', 'aligncenter', 200 ) . ' ' . $img( 'card', 'aligncenter', 200 ) . ' ' . $img( 'card', 'aligncenter', 200 ) . '</p>' . "\n\n"
			. '<p>' . $img( 'square', 'alignnone', 120 ) . ' ' . $img( 'square', 'alignnone', 120 ) . '</p>',
	)
);
if ( ! $draft || is_wp_error( $draft ) ) {
	$fail( 'Draft created' );
}
// The original text as an earlier save, so restoring it can be checked after the author's edit.
if ( ! wp_save_post_revision( (int) $draft ) ) {
	$fail( 'Original revision saved' );
}

// An article of the author without the new classes: a heading after a float keeps the theme's layout in
// the editor until a picture gets a share.
$gate = wp_insert_post(
	array(
		'post_author'  => (int) $author,
		'post_status'  => 'draft',
		'post_title'   => 'Старая статья с заголовком',
		'post_content' => '<p>' . $img( 'card', 'alignleft', 220 ) . 'Короткий абзац.</p>' . "\n\n" . '<h3>Следующий раздел</h3>' . "\n\n" . '<p>' . $text . '</p>',
	)
);
if ( ! $gate || is_wp_error( $gate ) ) {
	$fail( 'Gate draft created' );
}

// Published layouts, one block each, read by the browser at every width.
$blocks = array(
	'left33'     => '<p>' . $img( 'card', 'alignleft hs-img-w33' ) . $text . ' ' . $text . '</p>',
	'right25'    => '<p>' . $img( 'icon', 'alignright hs-img-w25', 96 ) . $text . '</p>',
	'center50'   => '<p>' . $img( 'wide', 'aligncenter hs-img-w50' ) . '</p>',
	'row'        => '<p style="text-align: center;">' . $img( 'card', 'alignnone hs-img-w33' ) . ' ' . $img( 'card', 'alignnone hs-img-w33' ) . ' ' . $img( 'card', 'alignnone hs-img-w33' ) . '</p>',
	'right50'    => '<p>' . $img( 'square', 'alignright hs-img-w50' ) . $text . '</p>',
	'keep50'     => '<p>' . $img( 'square', 'alignleft hs-img-w50 hs-img-m-keep' ) . $text . '</p>',
	'stack25'    => '<p>' . $img( 'card', 'alignright hs-img-w25 hs-img-m-stack' ) . $text . '</p>',
	'caption33'  => '[caption id="attachment_' . $pictures['wide']['id'] . '" align="alignright" width="600"]' . $img( 'wide', 'hs-img-w33', 600 ) . ' Подпись под картинкой[/caption]<p>' . $text . ' ' . $text . '</p>',
	'full'       => '<p>' . $img( 'wide', 'aligncenter hs-img-w100', 600 ) . '</p>',
	'row50'      => '<p>' . $img( 'square', 'alignnone hs-img-w50' ) . ' ' . $img( 'square', 'alignnone hs-img-w50' ) . '</p>',
	'row75'      => '<p>' . $img( 'wide', 'alignnone hs-img-w75' ) . '</p>',
	'captionrow' => '[caption id="attachment_' . $pictures['square']['id'] . '" align="alignnone" width="600"]' . $img( 'square', 'hs-img-w50' ) . ' Подпись к картинке в ряду[/caption]',
	'legacy'     => '<p>' . $img( 'card', 'alignright', 220 ) . $text . '</p>',
	'keeppixels' => '<p>' . $img( 'card', 'alignleft hs-img-m-keep', 120 ) . $text . '</p>',
);
$content = '';
foreach ( $blocks as $key => $html ) {
	$content .= '<div class="hs-test-block" data-block="' . $key . '">' . "\n" . $html . "\n" . '<p style="clear: both;">Конец блока.</p></div>' . "\n\n";
}
// Section headings are top-level in articles: this one follows a short paragraph beside a picture.
$content .= '<p class="hs-heading-case">' . $img( 'card', 'alignleft hs-img-w33' ) . 'Короткий абзац рядом с картинкой.</p>' . "\n\n" . '<h3 id="hs-heading-after">Следующий раздел</h3>' . "\n\n" . '<p>' . $text . '</p>';
$layouts = wp_insert_post(
	array(
		'post_author'  => 1,
		'post_status'  => 'publish',
		'post_title'   => 'Картинки в тексте: все варианты',
		'post_content' => $content,
	)
);

// An article without the classes does not load the stylesheet.
$plain = wp_insert_post(
	array(
		'post_author'  => 1,
		'post_status'  => 'publish',
		'post_title'   => 'Статья без новых картинок',
		'post_content' => '<p>' . $img( 'card', 'alignright', 220 ) . 'Короткий абзац.</p><h3 id="hs-plain-heading">Раздел старой статьи</h3><p>Класс hs-img- в тексте статьи не считается.</p>',
	)
);

// A migrated archive guide: a picture inside the first contents item.
$guide = wp_insert_post(
	array(
		'post_author'  => 1,
		'post_status'  => 'publish',
		'post_title'   => 'Архивный гайд с оглавлением',
		'post_content' => '<div class="hsog"><p><strong><i>Разделы гайда:</i></strong></p><ul class="hsog-list">'
			. '<li><i>—&nbsp;<img class="hsog-float-right" src="' . $pictures['card']['url'] . '" alt="" /><a href="#1">Какие мурлоки и синергии есть</a></i></li>'
			. '<li><i>— <a href="#2">1 уровень таверны</a></i></li><li><i>— <a href="#3">2 уровень таверны</a></i></li>'
			. '<li><i>— <a href="#4">3 уровень таверны</a></i></li><li><i>— <a href="#5">Стратегия игры</a></i></li></ul>'
			. '<p>' . $text . '</p>'
			. '<ul class="hsog-list hsog-cards"><li><img class="hsog-float-left" src="' . $pictures['card']['url'] . '" alt="" />Карта рядом со своим описанием: на телефоне она встаёт отдельной строкой, как раньше.</li></ul></div>',
	)
);

foreach ( array( $layouts, $plain, $guide ) as $id ) {
	if ( ! $id || is_wp_error( $id ) ) {
		$fail( 'Published fixture created' );
	}
}
if ( ! HS_Article_Images::uses_classes( (string) get_post( $layouts )->post_content ) || HS_Article_Images::uses_classes( (string) get_post( $plain )->post_content ) ) {
	$fail( 'Stylesheet detection by stored classes' );
}

echo wp_json_encode(
	array(
		'author'   => 'images-author',
		'draft'    => (int) $draft,
		'gate'     => (int) $gate,
		'layouts'  => (string) get_permalink( $layouts ),
		'plain'    => (string) get_permalink( $plain ),
		'guide'    => (string) get_permalink( $guide ),
		'pictures' => $pictures,
	),
	JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
) . "\n";
