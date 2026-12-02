<?php
// Feedback plugin: upload sanitizing with real GD, private storage rules and field validation.
// Only WordPress boundaries are substituted; the image work runs through the real GD extension.
$web_root = sys_get_temp_dir() . '/hs-feedback-fixture-' . getmypid() . '/www/site';
$private  = dirname( $web_root, 2 ) . '/private';
@mkdir( $web_root, 0700, true );
define( 'ABSPATH', $web_root . '/' );
define( 'MB_IN_BYTES', 1048576 );
define( 'GB_IN_BYTES', 1073741824 );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );
define( 'DB_NAME', 'fixture' );
$GLOBALS['wpdb']   = (object) array( 'prefix' => 'wp_' );
$GLOBALS['filter'] = null;
function apply_filters( $hook, $value ) { return null !== $GLOBALS['filter'] ? $GLOBALS['filter'] : $value; }
function wp_raise_memory_limit( $context ) { return true; }
function wp_delete_file( $path ) { @unlink( $path ); }
function sanitize_text_field( $v ) { return trim( preg_replace( '/\s+/u', ' ', strip_tags( (string) $v ) ) ); }
function sanitize_textarea_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_parse_url( $url, $part = -1 ) { return parse_url( $url, $part ); }
function esc_url_raw( $v ) { return (string) $v; }
function check( $ok, $message ) { if ( ! $ok ) { throw new RuntimeException( $message ); } }

$root = dirname( __DIR__, 2 ) . '/wordpress/mu-plugins/hs-manacost-feedback';
require $root . '/reject.php';
require $root . '/files.php';
require $root . '/records.php';
require $root . '/rate.php';
require $root . '/store.php';

$work = dirname( $web_root, 2 ) . '/uploads';
@mkdir( $work, 0700, true );
/** Write a temporary «upload». */
function upload( string $name, string $bytes ): array {
	$path = $GLOBALS['work'] . '/' . bin2hex( random_bytes( 6 ) );
	file_put_contents( $path, $bytes );
	return array( 'name' => $name, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => strlen( $bytes ) );
}
/** Expect a rejection whose message contains $part. */
function rejects( array $file, string $part, string $why ): void {
	try {
		HS_Feedback_Files::prepare( $file, false );
	} catch ( HS_Feedback_Reject $e ) {
		check( str_contains( $e->getMessage(), $part ), $why . ': ' . $e->getMessage() );
		return;
	}
	throw new RuntimeException( 'Accepted: ' . $why );
}
function png( int $w = 40, int $h = 30 ): string {
	$img = imagecreatetruecolor( $w, $h );
	imagefilledrectangle( $img, 0, 0, 10, 10, imagecolorallocate( $img, 200, 10, 10 ) );
	ob_start();
	imagepng( $img );
	return (string) ob_get_clean();
}

// 1. A PNG with PHP and HTML appended comes back as a clean PNG without the payload.
$payload = "<?php system(\$_GET['c']); ?><script>alert(1)</script>";
$clean   = HS_Feedback_Files::prepare( upload( 'shot.png', png() . $payload ), false );
check( 'image' === $clean['kind'] && 'image/png' === $clean['mime'], 'png kind' );
check( ! str_contains( $clean['data'], '<?php' ) && ! str_contains( $clean['data'], '<script' ), 'payload survives re-encoding' );
check( str_starts_with( $clean['data'], "\x89PNG" ) && 40 === $clean['w'] && 30 === $clean['h'], 'png re-encoded' );
check( 'shot.png' === $clean['name'], 'png name' );

// 2. A PHP file renamed to .png has no image signature: refused.
rejects( upload( 'avatar.png', '<?php echo 1;' ), 'не подходит', 'php renamed to png' );
// 3. A GIF/PHP polyglot has the signature but no decodable image: refused.
rejects( upload( 'x.gif', "GIF89a\x01\x00\x01\x00\x80\x00\x00<?php system('id'); ?>" ), 'не удалось открыть', 'gif polyglot' );
rejects( upload( 'y.gif', "GIF89a<?php system('id'); ?>" ), 'Картинк', 'gif polyglot with junk size' );
// 4. SVG, HTML, archives and executables are not on the list, whatever the extension.
rejects( upload( 'logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>' ), 'не подходит', 'svg' );
rejects( upload( 'page.html', '<html><script>alert(1)</script></html>' ), 'не подходит', 'html' );
rejects( upload( 'a.zip', "PK\x03\x04" . str_repeat( 'x', 40 ) ), 'не подходит', 'zip' );
rejects( upload( 'setup.exe', 'MZ' . str_repeat( "\0", 60 ) ), 'не подходит', 'exe' );
rejects( upload( 'shell.php.txt', "<?php\0 binary" ), 'не похож на текст', 'binary disguised as text' );
// 5. A «pixel bomb»: a valid header announcing 100000×100000 is refused before decoding.
$bomb = png( 1, 1 );
$ihdr = 'IHDR' . pack( 'NN', 100000, 100000 ) . substr( $bomb, 24, 5 );
$bomb = substr( $bomb, 0, 12 ) . $ihdr . pack( 'N', crc32( $ihdr ) ) . substr( $bomb, 33 );
rejects( upload( 'bomb.png', $bomb ), 'слишком большая', 'pixel bomb' );
// 6. The browser's MIME type and the extension do not decide: a JPEG named .webp is stored as JPEG.
$img = imagecreatetruecolor( 20, 20 );
ob_start();
imagejpeg( $img );
$jpeg = (string) ob_get_clean();
// EXIF APP1 segment with a GPS marker right after SOI.
$exif  = "Exif\0\0MM\0*\0\0\0\x08\0\0GPSLatitude 55.75";
$jpeg  = "\xFF\xD8\xFF\xE1" . pack( 'n', strlen( $exif ) + 2 ) . $exif . substr( $jpeg, 2 );
$clean = HS_Feedback_Files::prepare( upload( 'photo.webp', $jpeg ), false );
check( 'image/jpeg' === $clean['mime'] && 'photo.jpg' === $clean['name'], 'jpeg detected by content' );
check( ! str_contains( $clean['data'], 'GPSLatitude' ) && ! str_contains( $clean['data'], 'Exif' ), 'exif stripped' );
// 7. Oversized photos are scaled down to MAX_SIDE.
$clean = HS_Feedback_Files::prepare( upload( 'big.png', png( 7000, 100 ) ), false );
check( HS_Feedback_Files::MAX_SIDE === $clean['w'], 'scaled down' );
// 8. GIF becomes PNG (first frame), WebP stays WebP.
$gif = imagecreate( 5, 5 );
imagecolorallocate( $gif, 0, 0, 0 );
ob_start();
imagegif( $gif );
$clean = HS_Feedback_Files::prepare( upload( 'anim.gif', (string) ob_get_clean() ), false );
check( 'image/png' === $clean['mime'] && 'anim.png' === $clean['name'], 'gif to png' );
if ( function_exists( 'imagewebp' ) ) {
	ob_start();
	imagewebp( imagecreatetruecolor( 8, 8 ) );
	$clean = HS_Feedback_Files::prepare( upload( 'w.webp', (string) ob_get_clean() ), false );
	check( 'image/webp' === $clean['mime'], 'webp kept' );
}

// 9. Videos by signature only; text as UTF-8.
$mp4   = "\0\0\0\x20ftypisom\0\0\x02\0isomiso2avc1mp41" . str_repeat( "\0", 64 );
$clean = HS_Feedback_Files::prepare( upload( 'rec.bin', $mp4 ), false );
check( 'video' === $clean['kind'] && 'video/mp4' === $clean['mime'] && 'rec.mp4' === $clean['name'] && isset( $clean['source'] ), 'mp4' );
$mov = "\0\0\0\x14ftypqt  \0\0\0\0qt  " . str_repeat( "\0", 64 );
check( 'video/quicktime' === HS_Feedback_Files::prepare( upload( 'IMG_1.MOV', $mov ), false )['mime'], 'mov' );
$webm = "\x1A\x45\xDF\xA3\x9F\x42\x86\x81\x01\x42\xF7\x81\x01\x42\xF2\x81\x04\x42\xF3\x81\x08\x42\x82\x84webm" . str_repeat( "\0", 40 );
check( 'video/webm' === HS_Feedback_Files::prepare( upload( 'r.webm', $webm ), false )['mime'], 'webm' );
rejects( upload( 'r.mkv', "\x1A\x45\xDF\xA3\x9F\x42\x82\x88matroska" . str_repeat( "\0", 40 ) ), 'не подходит', 'matroska is not webm' );
$clean = HS_Feedback_Files::prepare( upload( 'console.log', "\xEF\xBB\xBFОшибка <script>x</script>" ), false );
check( 'text/plain' === $clean['mime'] && 'Ошибка <script>x</script>' === $clean['data'] && 'console.txt' === $clean['name'], 'utf-8 text' );
$clean = HS_Feedback_Files::prepare( upload( 'win.txt', mb_convert_encoding( 'Привет', 'Windows-1251', 'UTF-8' ) ), false );
check( 'Привет' === $clean['data'], 'cp1251 converted' );
rejects( upload( 'empty.txt', '' ), 'пустой', 'empty' );
rejects( array( 'name' => 'x.png', 'tmp_name' => '', 'error' => UPLOAD_ERR_INI_SIZE, 'size' => 0 ), 'слишком большой', 'php size limit' );
rejects( upload( 'huge.log', str_repeat( 'a', HS_Feedback_Files::TEXT_MAX + 1 ) ), 'больше 1 МБ', 'text limit' );
// Real requests must come from PHP's upload handling.
try {
	HS_Feedback_Files::prepare( upload( 'a.png', png() ) );
	throw new RuntimeException( 'non-uploaded file accepted' );
} catch ( HS_Feedback_Reject $e ) {
	check( str_contains( $e->getMessage(), 'не загрузился' ), 'is_uploaded_file required' );
}

// 10. Display names never carry paths or markup.
check( 'passwd.txt' === HS_Feedback_Files::display_name( '../../etc/passwd', 'txt' ), 'path stripped' );
$name = HS_Feedback_Files::display_name( 'Скрин <img src=x onerror=alert(1)>.jpg', 'png' );
check( 'Скрин _img src_x onerror_alert(1).png' === $name && strpbrk( $name, '<>"\'=' ) === false, 'markup replaced: ' . $name );
check( 'file.png' === HS_Feedback_Files::display_name( '...', 'png' ), 'empty name' );

// 11. Storage lives outside the web root; anything inside it is refused.
$GLOBALS['filter'] = $private;
check( $private === HS_Feedback_Files::dir(), 'private dir' );
$GLOBALS['filter'] = $web_root . '/wp-content/uploads/feedback';
check( '' === HS_Feedback_Files::dir(), 'web root refused' );
$GLOBALS['filter'] = null;
check( str_ends_with( dirname( HS_Feedback_Files::dir() ), '/private-uploads' ) && ! str_starts_with( HS_Feedback_Files::dir(), $web_root ), 'default outside the site' );
$GLOBALS['filter'] = $private;
$saved = HS_Feedback_Files::save( HS_Feedback_Files::prepare( upload( 'a.png', png() ), false ) );
check( (bool) preg_match( '#^\d{4}/\d{2}/[a-f0-9]{32}$#', $saved['key'] ) && 'a.png' === $saved['name'], 'random key' );
check( '0600' === substr( sprintf( '%o', fileperms( $private . '/' . $saved['key'] ) ), -4 ), 'private file mode' );
check( null !== HS_Feedback_Files::path( $saved['key'] ), 'stored path' );
foreach ( array( '../' . $saved['key'], $saved['key'] . '/..', '2026/12/../../../etc/passwd', substr( $saved['key'], 0, -1 ) . 'G' ) as $bad ) {
	check( null === HS_Feedback_Files::path( $bad ), 'traversal: ' . $bad );
}
HS_Feedback_Files::delete( array( $saved ) );
check( null === HS_Feedback_Files::path( $saved['key'] ), 'deleted' );
check( ! HS_Feedback_Files::has_room( 10, HS_Feedback_Files::QUOTA ), 'quota' );

// 12. $_FILES layout for files[].
$list = HS_Feedback_Files::normalize(
	array(
		'files' => array(
			'name'     => array( 'a.png', 'b.txt', '' ),
			'tmp_name' => array( '/tmp/a', '/tmp/b', '' ),
			'error'    => array( 0, 0, UPLOAD_ERR_NO_FILE ),
			'size'     => array( 1, 2, 0 ),
		),
	)
);
check( 2 === count( $list ) && 'b.txt' === $list[1]['name'] && '/tmp/b' === $list[1]['tmp_name'], 'normalize' );
check( array() === HS_Feedback_Files::normalize( array( 'files' => 'x' ) ), 'normalize junk' );

// 13. Fields.
$ok = array(
	'kind'        => 'bug',
	'title'       => 'Не открывается колода',
	'body'        => 'Нажимаю на колоду — белый экран.',
	'page_url'    => 'https://hs-manacost.ru/deck/1/',
	'telegram'    => 'https://t.me/Some_User/',
	'with_client' => '1',
	'screen'      => '390x844@3',
	'agree'       => '1',
);
list( $data, $errors ) = HS_Feedback::validate( $ok, 'Mozilla/5.0 <b>Test</b>' );
check( array() === $errors, 'valid: ' . implode( ',', $errors ) );
check( 'Some_User' === $data['telegram'] && 'Mozilla/5.0 Test · экран 390x844@3' === $data['client'], 'normalized' );
list( $data, $errors ) = HS_Feedback::validate( array_merge( $ok, array( 'kind' => 'idea', 'telegram' => '' ) ), 'UA' );
check( array() === $errors && '' === $data['client'] && '' === $data['telegram'], 'idea without contact and without client data' );
list( , $errors ) = HS_Feedback::validate(
	array(
		'kind'     => 'other',
		'title'    => 'abc',
		'body'     => array( 'x' ),
		'page_url' => 'javascript:alert(1)',
		'telegram' => '@ab',
	),
	''
);
check( array( 'kind', 'title', 'body', 'page_url', 'telegram', 'agree' ) === $errors, 'invalid: ' . implode( ',', $errors ) );
list( $data, ) = HS_Feedback::validate( array_merge( $ok, array( 'screen' => '1x1"><script>' ) ), 'UA' );
check( 'UA' === $data['client'], 'screen pattern' );
check( '20010db885a30000::/64' === HS_Feedback::network( '2001:db8:85a3::8a2e:370:7334' ), 'ipv6 /64' );

echo "PASS\n";
