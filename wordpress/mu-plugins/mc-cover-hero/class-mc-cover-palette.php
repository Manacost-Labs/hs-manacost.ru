<?php
/**
 * Цвета кнопок шапки статьи по рамке обложки.
 *
 * @package Manacost
 */

/** Только GD, без внешних зависимостей. На входе путь к файлу, на выходе массив HEX. */
final class MC_Cover_Palette {
	const VERSION = 1;
	const W       = 768;
	const H       = 390;
	const T       = 9; // Толщина анализируемого края в пикселях при ширине 768.

	/**
	 * Считает палитру обложки. Если файл не картинка, возвращает null.
	 *
	 * @param string $path Путь к файлу обложки.
	 * @return array{top:string,bot:string,line:string,icon:string,on_top:string,on_bot:string,source:string,v:int}|null
	 */
	public static function from_file( string $path ): ?array {
		if ( ! is_readable( $path ) ) {
			return null;
		}
		// phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- Локальный файл, битая картинка означает «палитры нет».
		$raw = @imagecreatefromstring( (string) file_get_contents( $path ) );
		if ( ! $raw ) {
			return null;
		}
		$im = imagecreatetruecolor( self::W, self::H );
		imagecopyresampled( $im, $raw, 0, 0, 0, 0, self::W, self::H, imagesx( $raw ), imagesy( $raw ) );
		imagedestroy( $raw );

		$t = self::T;
		// x0, y0, x1, y1 (конец не включается). Углы и место логотипа сверху намеренно пропущены.
		$zones = array(
			array( 2, 60, $t, 330 ),
			array( self::W - $t, 60, self::W - 2, 330 ),
			array( 100, 2, 320, $t ),
			array( 450, 2, 670, $t ),
			array( 100, self::H - $t, 670, self::H - 2 ),
		);
		$all   = array();
		foreach ( $zones as $z ) {
			for ( $y = $z[1]; $y < $z[3]; $y++ ) {
				for ( $x = $z[0]; $x < $z[2]; $x++ ) {
					$c     = imagecolorat( $im, $x, $y );
					$all[] = self::oklab( ( $c >> 16 ) & 255, ( $c >> 8 ) & 255, $c & 255 );
				}
			}
		}
		imagedestroy( $im );

		$vivid = array();
		$calm  = array();
		foreach ( $all as $p ) {
			if ( hypot( $p[1], $p[2] ) > 0.12 && $p[0] > 0.5 ) {
				$vivid[] = $p;
			} else {
				$calm[] = $p;
			}
		}
		$share = count( $vivid ) / count( $all );

		// Фон кнопок: медианный цвет спокойной части рамки.
		$m      = self::median( $share > 0.4 ? $all : $calm );
		$base_h = atan2( $m[2], $m[1] );
		$base_c = min( 0.085, max( 0.025, hypot( $m[1], $m[2] ) * 1.35 ) );

		// Обводка и иконки: самый насыщенный оттенок рамки, иначе золото.
		$acc_c  = 0.115;
		$acc_h  = 1.40;
		$source = 'default-gold';
		if ( $share > 0.004 ) {
			$bins = array_fill( 0, 36, 0.0 );
			$step = 2 * M_PI / 36;
			foreach ( $vivid as $p ) {
				$i           = min( 35, (int) floor( ( atan2( $p[2], $p[1] ) + M_PI ) / $step ) );
				$bins[ $i ] += hypot( $p[1], $p[2] );
			}
			$k      = array_search( max( $bins ), $bins, true );
			$from   = -M_PI + $k * $step - 0.17;
			$to     = -M_PI + ( $k + 1 ) * $step + 0.17;
			$near   = array_filter(
				$vivid,
				static function ( $p ) use ( $from, $to ) {
					$h = atan2( $p[2], $p[1] );
					return $h >= $from && $h <= $to;
				}
			);
			$n      = self::median( array_values( $near ) );
			$acc_c  = min( 0.175, max( 0.11, hypot( $n[1], $n[2] ) ) );
			$acc_h  = atan2( $n[2], $n[1] );
			$source = 'frame';
		}

		return array(
			'top'    => self::hex( 0.37, $base_c, $base_h ),
			'bot'    => self::hex( 0.25, $base_c * 0.85, $base_h ),
			'line'   => self::hex( 0.65, $acc_c * 0.95, $acc_h ),
			'icon'   => self::hex( 0.78, $acc_c, $acc_h ),
			'on_top' => self::hex( 0.86, $acc_c * 0.9, $acc_h ),
			'on_bot' => self::hex( 0.74, $acc_c, $acc_h ),
			'source' => $source,
			'v'      => self::VERSION,
		);
	}

	/**
	 * Линейная яркость канала sRGB.
	 *
	 * @param int $v Канал, 0–255.
	 */
	private static function lin( int $v ): float {
		$c = $v / 255;
		return $c <= 0.04045 ? $c / 12.92 : pow( ( $c + 0.055 ) / 1.055, 2.4 );
	}

	/**
	 * Цвет в OKLab: светлота, a и b.
	 *
	 * @param int $r Красный.
	 * @param int $g Зелёный.
	 * @param int $b Синий.
	 * @return array{float,float,float}
	 */
	private static function oklab( int $r, int $g, int $b ): array {
		static $cache = array();
		$key          = ( $r << 16 ) | ( $g << 8 ) | $b;
		if ( isset( $cache[ $key ] ) ) {
			return $cache[ $key ];
		}
		if ( count( $cache ) > 50000 ) {
			$cache = array(); // Партия из 500 обложек иначе занимает сотни мегабайт.
		}
		$r             = self::lin( $r );
		$g             = self::lin( $g );
		$b             = self::lin( $b );
		$l             = pow( 0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b, 1 / 3 );
		$m             = pow( 0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b, 1 / 3 );
		$s             = pow( 0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b, 1 / 3 );
		$cache[ $key ] = array(
			0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s,
			1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s,
			0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s,
		);
		return $cache[ $key ];
	}

	/**
	 * Медиана по каждой оси.
	 *
	 * @param list<array{float,float,float}> $pts Точки OKLab.
	 * @return array{float,float,float}
	 */
	private static function median( array $pts ): array {
		$out = array();
		foreach ( array( 0, 1, 2 ) as $i ) {
			$v = array_column( $pts, $i );
			sort( $v );
			$n     = count( $v );
			$out[] = $n ? ( $v[ intdiv( $n - 1, 2 ) ] + $v[ intdiv( $n, 2 ) ] ) / 2 : 0.0;
		}
		return $out;
	}

	// phpcs:disable WordPress.NamingConventions.ValidVariableName -- L, C и h: обычные обозначения OKLCH.
	/**
	 * Переводит OKLCH в HEX.
	 *
	 * @param float $L Светлота.
	 * @param float $C Насыщенность.
	 * @param float $h Тон в радианах.
	 */
	private static function hex( float $L, float $C, float $h ): string {
		for ( $i = 0; $i < 80; $i++ ) {
			$a   = $C * cos( $h );
			$b   = $C * sin( $h );
			$l   = pow( $L + 0.3963377774 * $a + 0.2158037573 * $b, 3 );
			$m   = pow( $L - 0.1055613458 * $a - 0.0638541728 * $b, 3 );
			$s   = pow( $L - 0.0894841775 * $a - 1.2914855480 * $b, 3 );
			$rgb = array(
				4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s,
				-1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s,
				-0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s,
			);
			if ( min( $rgb ) >= -0.001 && max( $rgb ) <= 1.001 ) {
				break;
			}
			$C *= 0.95; // Уменьшаем насыщенность, пока цвет не поместится в sRGB.
		}
		$out = '#';
		foreach ( $rgb as $c ) {
			$c    = min( 1, max( 0, $c ) );
			$c    = $c <= 0.0031308 ? 12.92 * $c : 1.055 * pow( $c, 1 / 2.4 ) - 0.055;
			$out .= sprintf( '%02X', (int) round( $c * 255 ) );
		}
		return $out;
	}
}
