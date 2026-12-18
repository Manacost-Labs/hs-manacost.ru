<?php
/** A newly released owner and module are both missing from the tooltip dictionary. */
define( 'ABSPATH', __DIR__ );
function absint( $value ) { return abs( (int) $value ); }
function is_wp_error( $value ) { return false; }
function esc_html( $value ) { return htmlspecialchars( $value, ENT_QUOTES, 'UTF-8' ); }
function get_transient( $key ) { return array( 130677 => 0 ); }
class Unified_HS_Deckstring_Helper {
	public static function decode( $code ) {
		return array(
			'cards' => array( 130677 => 2 ),
			'sideboards' => array( 130677 => array( 130678 => 1 ) ),
		);
	}
}
require dirname( __DIR__, 2 ) . '/wordpress/plugins/wp-manacost-decks_old/hs-deck-manager/hs-decks-manager.php';
$class = new ReflectionClass( HS_Decks_Manager::class );
echo $class->getMethod( 'render_deck_composition' )->invoke( $class->newInstanceWithoutConstructor(), 'fixture' );
