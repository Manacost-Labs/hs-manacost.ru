<?php
/**
 * Battlegrounds games: drawing of the 1200×630 share picture.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * GD drawing that follows the page: Battlegrounds art behind, the hero with rating and minion type,
 * the final board from the same frame sprites (300×350, oval portrait under the frame, Belwe stats),
 * the chronomal picks and the address of the game page.
 */
final class HS_BG_Games_Share_Image {

	private const WIDTH  = 1200;
	private const HEIGHT = 630;
	private const PAD    = 48;

	/** Token drawn at sprite size, then scaled onto the picture. */
	private const TOKEN_W = 300;
	private const TOKEN_H = 350;
	private const SCALE   = 0.6;
	private const STEP    = 158;

	/**
	 * Loaded local sprites.
	 *
	 * @var array<string, GdImage|false>
	 */
	private static $sprites = array();

	/**
	 * The picture of a game, or null when GD cannot draw it.
	 *
	 * @param array<string, mixed> $game Stored game.
	 * @return GdImage|null
	 */
	public static function draw( array $game ) {
		$image = imagecreatetruecolor( self::WIDTH, self::HEIGHT );
		if ( false === $image ) {
			return null;
		}
		imagealphablending( $image, true );
		self::background( $image );
		self::header( $image, $game );
		self::board( $image, is_array( $game['final'] ?? null ) ? $game['final'] : array() );
		self::picks( $image, is_array( $game['timewarp'] ?? null ) ? $game['timewarp'] : array() );
		self::text( $image, 'medium', 17, self::PAD, 606, self::color( $image, 0xb9c6ce ), wp_parse_url( HS_BG_Games_Page::game_url( (string) $game['id'] ), PHP_URL_HOST ) . HS_BG_Games_Page::PATH . substr( (string) $game['id'], 0, 8 ) . '/' );
		return $image;
	}

	/**
	 * Battlegrounds art, darkened toward the text.
	 *
	 * @param GdImage $image Picture.
	 */
	private static function background( $image ): void {
		imagefill( $image, 0, 0, self::color( $image, 0x0c1a22 ) );
		$art = self::sprite( 'masthead-1640.webp' );
		if ( false !== $art ) {
			// Scaled down and back up: a soft blur, so the board stands out.
			$small = imagecreatetruecolor( 480, 252 );
			imagecopyresampled( $small, $art, 0, 0, (int) ( ( imagesx( $art ) - self::WIDTH ) * 0.6 ), 0, 480, 252, self::WIDTH, self::HEIGHT );
			imagefilter( $small, IMG_FILTER_GAUSSIAN_BLUR );
			imagefilter( $small, IMG_FILTER_GAUSSIAN_BLUR );
			imagecopyresampled( $image, $small, 0, 0, 0, 0, self::WIDTH, self::HEIGHT, 480, 252 );
			imagedestroy( $small );
		}
		imagefilledrectangle( $image, 0, 0, self::WIDTH, self::HEIGHT, self::color( $image, 0x06121a, 50 ) );
		for ( $x = 0; $x < 760; $x += 4 ) {
			imagefilledrectangle( $image, $x, 0, $x + 3, self::HEIGHT, self::color( $image, 0x06121a, (int) ( 30 + 97 * $x / 760 ) ) );
		}
		for ( $y = 420; $y < self::HEIGHT; $y += 4 ) {
			imagefilledrectangle( $image, 0, $y, self::WIDTH, $y + 3, self::color( $image, 0x06121a, (int) ( 127 - 70 * ( $y - 420 ) / 210 ) ) );
		}
	}

	/**
	 * Hero portrait, name, rating, minion type, date and the site name.
	 *
	 * @param GdImage              $image Picture.
	 * @param array<string, mixed> $game  Stored game.
	 */
	private static function header( $image, array $game ): void {
		$hero = HS_BG_Games_Filters::hero_of( $game );
		imagefilledellipse( $image, self::PAD + 60, 104, 128, 128, self::color( $image, 0xe0bd6e ) );
		$art = HS_BG_Games_Share::art( $hero, 256 );
		if ( null !== $art ) {
			$round = self::oval( $art, 116, 116, 1.25, 0.5 );
			imagecopy( $image, $round, self::PAD + 2, 46, 0, 0, 116, 116 );
		}
		$white = self::color( $image, 0xffffff );
		self::text( $image, 'bold', 40, 188, 98, $white, HS_BG_Games_Render::hero_name( $game ), 640 );
		$x     = 188;
		$crown = self::sprite( 'crown.webp' );
		if ( (int) $game['rating'] > 0 && false !== $crown ) {
			imagecopyresampled( $image, $crown, $x, 116, 0, 0, 28, 28, imagesx( $crown ), imagesy( $crown ) );
			$x += 34 + self::text( $image, 'bold', 26, $x + 34, 140, self::color( $image, 0xe0bd6e ), number_format( (int) $game['rating'], 0, ',', ' ' ) ) + 14;
		}
		$facts = array_filter( array( HS_BG_Games_Render::TRIBES[ (string) $game['tribe'] ][0] ?? '', self::turns( (int) $game['turns'] ), (string) wp_date( 'j F Y', (int) $game['played_at'] ) ) );
		self::text( $image, 'medium', 22, $x, 139, self::color( $image, 0xd6dee2 ), implode( '  ·  ', $facts ), self::WIDTH - $x - 300 );
		self::text( $image, 'bold', 28, self::WIDTH - self::PAD, 84, $white, 'MANACOST', 0, 'right' );
		self::text( $image, 'medium', 18, self::WIDTH - self::PAD, 112, self::color( $image, 0xb9c6ce ), 'Поля сражений · итоговый стол', 0, 'right' );
	}

	/**
	 * The final board, centred.
	 *
	 * @param GdImage           $image   Picture.
	 * @param array<int, mixed> $minions Stored minions.
	 */
	private static function board( $image, array $minions ): void {
		$minions = array_values( array_filter( $minions, 'is_array' ) );
		$count   = count( $minions );
		if ( 0 === $count ) {
			return;
		}
		$width  = (int) round( self::TOKEN_W * self::SCALE );
		$height = (int) round( self::TOKEN_H * self::SCALE );
		$left   = (int) ( ( self::WIDTH - ( ( $count - 1 ) * self::STEP + $width ) ) / 2 );
		foreach ( $minions as $index => $minion ) {
			$token = self::token( $minion );
			imagecopyresampled( $image, $token, $left + $index * self::STEP, 186, 0, 0, $width, $height, self::TOKEN_W, self::TOKEN_H );
			imagedestroy( $token );
		}
	}

	/**
	 * One minion token at sprite size, layered like the page: taunt, portrait, frame, legendary, shield,
	 * keyword icon and stats.
	 *
	 * @param array<string, mixed> $minion Stored minion.
	 * @return GdImage
	 */
	private static function token( array $minion ) {
		$flags = (string) ( $minion['f'] ?? '' );
		$gold  = false !== strpos( $flags, 'g' );
		$token = imagecreatetruecolor( self::TOKEN_W, self::TOKEN_H );
		imagealphablending( $token, false );
		imagesavealpha( $token, true );
		imagefill( $token, 0, 0, self::color( $token, 0, 127 ) );
		imagealphablending( $token, true );
		$layers = array( false !== strpos( $flags, 't' ) ? ( $gold ? 'taunt-golden.webp' : 'taunt.webp' ) : '' );
		self::layers( $token, $layers );
		imagefilledellipse( $token, 151, 163, 171, 228, self::color( $token, 0x2a2622 ) );
		$art = HS_BG_Games_Share::art( (string) $minion['id'], 256 );
		if ( null !== $art ) {
			imagecopy( $token, self::oval( $art, 171, 228, 1.12, 0.4 ), 66, 49, 0, 0, 171, 228 );
		}
		$icon = '';
		foreach ( array(
			'd' => 'deathrattle.webp',
			'v' => 'poisonous.webp',
			'x' => 'trigger.webp',
		) as $flag => $file ) {
			if ( '' === $icon && false !== strpos( $flags, $flag ) ) {
				$icon = $file;
			}
		}
		self::layers(
			$token,
			array(
				$gold ? 'frame-golden.webp' : 'frame.webp',
				false !== strpos( $flags, 'l' ) ? ( $gold ? 'legendary-golden.webp' : 'legendary.webp' ) : '',
				false !== strpos( $flags, 's' ) ? 'shield.webp' : '',
				$icon,
			)
		);
		self::stats( $token, $minion );
		return $token;
	}

	/**
	 * Attack and health in Belwe digits with a dark outline; buffed stats green, damaged health red.
	 *
	 * @param GdImage              $token  Token at sprite size.
	 * @param array<string, mixed> $minion Stored minion.
	 */
	private static function stats( $token, array $minion ): void {
		$base   = HS_BG_Games_Catalog::stats( (string) $minion['id'] );
		$attack = (int) $minion['a'];
		$health = (int) $minion['h'];
		$hurt   = false !== strpos( (string) ( $minion['f'] ?? '' ), 'm' );
		$colors = array(
			null !== $base && $attack > $base[0] ? 0x38f424 : 0xffffff,
			$hurt ? 0xf43131 : ( null !== $base && $health > $base[1] ? 0x38f424 : 0xffffff ),
		);
		foreach ( array( array( 79, $attack, $colors[0] ), array( 221, $health, $colors[1] ) ) as list( $center, $value, $color ) ) {
			$label = HS_BG_Games_Token::stat( $value );
			self::outlined( $token, strlen( $label ) > 3 ? 45.9 : 52.8, $center, 247, $label, $color );
		}
	}

	/**
	 * Chronomal picks as art tiles with names.
	 *
	 * @param GdImage           $image Picture.
	 * @param array<int, mixed> $picks Stored picks.
	 */
	private static function picks( $image, array $picks ): void {
		$picks = array_slice( array_values( array_filter( $picks, static fn( $pick ): bool => is_array( $pick ) && is_string( $pick['id'] ?? null ) ) ), 0, 3 );
		if ( array() === $picks ) {
			return;
		}
		self::text( $image, 'medium', 17, self::PAD, 470, self::color( $image, 0xb9c6ce ), 'Хрономальные карты' );
		$width = (int) ( ( self::WIDTH - 2 * self::PAD - 2 * 16 ) / 3 );
		foreach ( $picks as $index => $pick ) {
			$x = self::PAD + $index * ( $width + 16 );
			imagefilledrectangle( $image, $x, 484, $x + $width, 560, self::color( $image, 0xffffff, 112 ) );
			imagerectangle( $image, $x, 484, $x + $width, 560, self::color( $image, 0x4fb6cf, 60 ) );
			imagefilledrectangle( $image, $x + 8, 490, $x + 72, 554, self::color( $image, 0x4fb6cf ) );
			$art = HS_BG_Games_Share::art( (string) $pick['id'], 256 );
			if ( null !== $art ) {
				imagecopy( $image, self::oval( $art, 60, 60, 1.25, 0.5, false ), $x + 10, 492, 0, 0, 60, 60 );
			}
			self::lines( $image, $x + 86, $width - 98, HS_BG_Games_Render::chrono_name( (string) $pick['id'] ) );
		}
	}

	/**
	 * A name on one line, or two lines when it does not fit.
	 *
	 * @param GdImage $image Picture.
	 * @param int     $x     Left.
	 * @param int     $max   Width.
	 * @param string  $name  Name.
	 */
	private static function lines( $image, int $x, int $max, string $name ): void {
		$white = self::color( $image, 0xffffff );
		$path  = __DIR__ . '/assets/fonts/roboto-bold.ttf';
		if ( self::width( $path, 15, $name ) <= $max ) {
			self::text( $image, 'bold', 20, $x, 530, $white, $name, $max );
			return;
		}
		$words = explode( ' ', $name );
		$first = '';
		while ( array() !== $words && self::width( $path, 13.5, trim( $first . ' ' . $words[0] ) ) <= $max ) {
			$first = trim( $first . ' ' . array_shift( $words ) );
		}
		if ( '' === $first ) {
			$first = (string) array_shift( $words );
		}
		if ( array() === $words ) {
			self::text( $image, 'bold', 18, $x, 529, $white, $first, $max );
			return;
		}
		self::text( $image, 'bold', 18, $x, 517, $white, $first, $max );
		self::text( $image, 'bold', 18, $x, 541, $white, implode( ' ', $words ), $max );
	}

	/**
	 * Art cropped like the page (cover, zoomed past white margins) into an oval, a circle or a square.
	 *
	 * @param GdImage $art   Square art.
	 * @param int     $width Width.
	 * @param int     $height Height.
	 * @param float   $zoom  Zoom past the cover fit.
	 * @param float   $focus Vertical focus 0–1.
	 * @param bool    $round Oval mask.
	 * @return GdImage
	 */
	private static function oval( $art, int $width, int $height, float $zoom, float $focus, bool $round = true ) {
		$side  = imagesx( $art );
		$scale = max( $width / $side, $height / $side ) * $zoom;
		$out   = imagecreatetruecolor( max( 1, $width ), max( 1, $height ) );
		imagealphablending( $out, false );
		imagesavealpha( $out, true );
		imagecopyresampled( $out, $art, 0, 0, (int) ( ( $side - $width / $scale ) / 2 ), (int) ( ( $side - $height / $scale ) * $focus ), $width, $height, (int) ( $width / $scale ), (int) ( $height / $scale ) );
		if ( ! $round ) {
			return $out;
		}
		$clear = self::color( $out, 0, 127 );
		for ( $y = 0; $y < $height; $y++ ) {
			$dy   = ( $y + 0.5 - $height / 2 ) / ( $height / 2 );
			$half = $dy * $dy >= 1 ? 0 : (int) round( sqrt( 1 - $dy * $dy ) * $width / 2 );
			imageline( $out, 0, $y, (int) ( $width / 2 - $half ), $y, $clear );
			imageline( $out, (int) ( $width / 2 + $half ), $y, $width, $y, $clear );
		}
		return $out;
	}

	/**
	 * Local sprites over a token, at full size.
	 *
	 * @param GdImage            $token Token.
	 * @param array<int, string> $files Sprite files, '' for none.
	 */
	private static function layers( $token, array $files ): void {
		foreach ( array_filter( $files ) as $file ) {
			$sprite = self::sprite( $file );
			if ( false !== $sprite ) {
				imagecopyresampled( $token, $sprite, 0, 0, 0, 0, self::TOKEN_W, self::TOKEN_H, imagesx( $sprite ), imagesy( $sprite ) );
			}
		}
	}

	/**
	 * A plugin sprite, loaded once.
	 *
	 * @param string $file File in assets/.
	 * @return GdImage|false
	 */
	private static function sprite( string $file ) {
		if ( ! array_key_exists( $file, self::$sprites ) ) {
			self::$sprites[ $file ] = @imagecreatefromwebp( __DIR__ . '/assets/' . $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a missing sprite is skipped.
		}
		return self::$sprites[ $file ];
	}

	/**
	 * Text in a bundled font; shrinks, then shortens with an ellipsis to fit a width.
	 *
	 * @param GdImage $image Picture.
	 * @param string  $font  bold|medium.
	 * @param float   $px    Size in pixels.
	 * @param int     $x     Left, or right edge when right-aligned.
	 * @param int     $y     Baseline.
	 * @param int     $color Allocated color.
	 * @param string  $text  Text.
	 * @param int     $max   Maximum width, 0 for none.
	 * @param string  $align left|right.
	 * @return int Drawn width.
	 */
	private static function text( $image, string $font, float $px, int $x, int $y, int $color, string $text, int $max = 0, string $align = 'left' ): int {
		$path = __DIR__ . '/assets/fonts/roboto-' . ( 'bold' === $font ? 'bold' : 'medium' ) . '.ttf';
		$size = $px * 0.75;
		while ( $max > 0 && self::width( $path, $size, $text ) > $max && $size > $px * 0.6 ) {
			--$size;
		}
		while ( $max > 0 && self::width( $path, $size, $text ) > $max && mb_strlen( $text ) > 4 ) {
			$text = rtrim( mb_substr( $text, 0, mb_strlen( $text ) - 2 ) ) . '…';
		}
		$width = self::width( $path, $size, $text );
		imagettftext( $image, $size, 0, 'right' === $align ? $x - $width : $x, $y, $color, $path, $text );
		return $width;
	}

	/**
	 * Centred Belwe digits with a dark outline.
	 *
	 * @param GdImage $token  Token.
	 * @param float   $px     Size in pixels.
	 * @param int     $center Horizontal centre.
	 * @param int     $middle Vertical centre.
	 * @param string  $label  Digits.
	 * @param int     $rgb    Fill color.
	 */
	private static function outlined( $token, float $px, int $center, int $middle, string $label, int $rgb ): void {
		$path   = __DIR__ . '/assets/fonts/belwe-digits.ttf';
		$size   = $px * 0.75;
		$box    = imagettfbbox( $size, 0, $path, $label );
		$left   = false === $box ? $center : (int) ( $center - ( $box[2] - $box[0] ) / 2 );
		$base   = false === $box ? $middle : (int) ( $middle - ( $box[1] + $box[7] ) / 2 );
		$dark   = self::color( $token, 0x0e120d );
		$radius = max( 2, (int) round( $px * 0.12 ) );
		for ( $angle = 0; $angle < 360; $angle += 30 ) {
			imagettftext( $token, $size, 0, $left + (int) round( cos( deg2rad( $angle ) ) * $radius ), $base + (int) round( sin( deg2rad( $angle ) ) * $radius ), $dark, $path, $label );
		}
		imagettftext( $token, $size, 0, $left, $base, self::color( $token, $rgb ), $path, $label );
	}

	/**
	 * Text width.
	 *
	 * @param string $path Font file.
	 * @param float  $size Size in points.
	 * @param string $text Text.
	 */
	private static function width( string $path, float $size, string $text ): int {
		$box = imagettfbbox( $size, 0, $path, $text );
		return false === $box ? 0 : (int) ( $box[2] - $box[0] );
	}

	/**
	 * Allocated color.
	 *
	 * @param GdImage $image Image.
	 * @param int     $rgb   0xRRGGBB.
	 * @param int     $alpha 0 opaque … 127 clear.
	 */
	private static function color( $image, int $rgb, int $alpha = 0 ): int {
		return (int) imagecolorallocatealpha( $image, ( $rgb >> 16 ) & 255, ( $rgb >> 8 ) & 255, $rgb & 255, max( 0, min( 127, $alpha ) ) );
	}

	/**
	 * «13 ходов».
	 *
	 * @param int $turns Turns.
	 */
	private static function turns( int $turns ): string {
		return $turns > 0 ? $turns . ' ' . HS_BG_Games_Figures::plural( $turns, 'ход', 'хода', 'ходов' ) : '';
	}
}
