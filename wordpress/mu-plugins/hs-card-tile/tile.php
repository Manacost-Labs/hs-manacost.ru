<?php
/**
 * Card tile: one card as a deck-list row.
 *
 * The markup and class names are the ones the Arena legendary groups introduced (hs-alg-tile…):
 * scripts of the Arena hub read them, so they stay as they are.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tile markup and its style.
 */
final class HS_Card_Tile {

	public const HANDLE = 'hs-card-tile';

	public const RENDER = 'https://art.hearthstonejson.com/v1/render/latest/ruRU/512x/';
	public const TILE   = 'https://art.hearthstonejson.com/v1/tiles/';

	/** Rarities with their own gem colour. */
	private const RARITIES = array( 'free', 'common', 'rare', 'epic', 'legendary' );

	/** Hooks. */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_style' ) );
	}

	/** Register the style; a page that prints tiles enqueues it. */
	public static function register_style(): void {
		$file = __DIR__ . '/tile.css';
		wp_register_style( self::HANDLE, plugin_dir_url( $file ) . 'tile.css', array(), is_file( $file ) ? substr( md5( (string) filemtime( $file ) . filesize( $file ) ), 0, 8 ) : '1' );
	}

	/** Enqueue the style (registers it first when called before init). */
	public static function enqueue(): void {
		if ( ! wp_style_is( self::HANDLE, 'registered' ) ) {
			self::register_style();
		}
		wp_enqueue_style( self::HANDLE );
	}

	/**
	 * One tile.
	 *
	 * @param string               $id     Card id.
	 * @param string               $name   Card name ('' shows the id).
	 * @param int|null             $cost   Mana cost, null when unknown.
	 * @param string               $rarity Rarity (any case).
	 * @param int                  $count  Copies; shown from two.
	 * @param array<string, mixed> $args   href (default: the 512 px render), lightbox (default true),
	 *                                     art (default: the strip stored by the card library's art job,
	 *                                     else its HearthstoneJSON source), fallback (default none: a
	 *                                     page of tiles never falls back to the rate-limited proxy),
	 *                                     deck (use a framed portrait), eager (default false), attrs (extra attributes of the link,
	 *                                     name => value).
	 */
	public static function html( string $id, string $name, ?int $cost, string $rarity, int $count = 1, array $args = array() ): string {
		$name     = '' !== $name ? $name : $id;
		$rarity   = strtolower( $rarity );
		$href     = (string) ( $args['href'] ?? self::RENDER . rawurlencode( $id ) . '.png' );
		$art      = (string) ( $args['art'] ?? self::art( $id ) );
		$fallback = (string) ( $args['fallback'] ?? '' );
		// A fixed crop of the square art often cuts off faces. Deck rows have room for the
		// individually framed strip. Keep the existing crop if that strip is unavailable.
		if ( ! empty( $args['deck'] ) && ! isset( $args['art'] ) && class_exists( 'HS_Card_Library_Art' ) ) {
			$fallback = $art;
			$art      = HS_Card_Library_Art::url( self::TILE . rawurlencode( $id ) . '.webp', false )[0];
		}
		$lightbox = (bool) ( $args['lightbox'] ?? true );
		$attrs    = '';
		foreach ( (array) ( $args['attrs'] ?? array() ) as $attr => $value ) {
			if ( 1 === preg_match( '/^[a-z][a-z0-9-]*$/D', (string) $attr ) ) {
				$attrs .= ' ' . $attr . '="' . esc_attr( (string) $value ) . '"';
			}
		}
		return '<a class="hs-alg-tile' . ( in_array( $rarity, self::RARITIES, true ) ? ' hs-alg-tile--' . $rarity : '' ) . '" href="' . esc_url( $href ) . '"'
			. ( $lightbox ? ' rel="nofollow" data-hs-lightbox' : '' ) . ' data-card="' . esc_attr( $id ) . '"' . ( $lightbox ? ' data-caption="' . esc_attr( $name ) . '"' : '' ) . $attrs . '>'
			. self::cost( $cost )
			. '<span class="hs-alg-tile__name">' . esc_html( $name ) . '</span>'
			. self::count( $count, 'legendary' === $rarity )
			. ( '' === $art ? '' : '<img class="hs-alg-tile__art" src="' . esc_url( $art ) . '" alt="" width="256" height="59" decoding="async"'
				. ( empty( $args['eager'] ) ? ' loading="lazy"' : ' loading="eager" data-no-lazy="1"' ) . self::fallback( $fallback ) . '>' )
			. '</a>';
	}

	/**
	 * Art strip of a card: the file the card library stores (its art job also keeps the tiles of the
	 * Arena pages), else the HearthstoneJSON source, queued for download.
	 *
	 * @param string $id Card id.
	 */
	private static function art( string $id ): string {
		return class_exists( 'HS_Card_Library_Art' ) ? HS_Card_Library_Art::tile( $id )[0] : self::TILE . rawurlencode( $id ) . '.webp';
	}

	/**
	 * Cost box: a three-digit cost (The Ceaseless Expanse: 100) gets a narrower numeral.
	 *
	 * @param int|null $cost Mana cost, null when the card has none.
	 */
	private static function cost( ?int $cost ): string {
		if ( null === $cost ) {
			return '<span class="hs-alg-tile__cost"></span>';
		}
		return '<span class="hs-alg-tile__cost' . ( $cost > 99 ? ' hs-alg-tile__cost--wide' : '' ) . '">' . $cost . '</span>';
	}

	/**
	 * Copies box: the number from two copies, a star for a single legendary, nothing for one copy.
	 *
	 * @param int  $count     Copies.
	 * @param bool $legendary Legendary card.
	 */
	private static function count( int $count, bool $legendary ): string {
		if ( $count > 1 ) {
			return '<span class="hs-alg-tile__count"><span class="screen-reader-text">, копий: </span>' . $count . '</span>';
		}
		return $legendary ? '<span class="hs-alg-tile__count" aria-hidden="true">★</span>' : '';
	}

	/**
	 * Swap a failed strip to its fallback once, then hide it: the tile's own background stays.
	 *
	 * @param string $fallback Fallback URL or ''.
	 */
	public static function fallback( string $fallback ): string {
		$hide = "this.onerror=null;this.style.visibility='hidden'";
		if ( '' === $fallback ) {
			return ' onerror="' . esc_attr( $hide ) . '"';
		}
		return ' data-fallback="' . esc_url( $fallback ) . '" onerror="' . esc_attr( "var f=this.getAttribute('data-fallback');if(f){this.removeAttribute('data-fallback');this.src=f}else{" . $hide . '}' ) . '"';
	}
}
