<?php
/**
 * Advertising slots: the «Реклама» insert button and the per-article panel in the Classic Editor.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/../common-static-assets/version.php';

/**
 * The button opens a list of places that go inside an article and inserts
 * [hs_ad slot="…"] at the cursor; the side panel switches automatic ads off
 * for one article. Both are shown only to those who manage advertising.
 *
 * @phpstan-import-type SlotDef from HS_Ad_Slots_Catalog
 */
final class HS_Ad_Slots_Editor {

	/** Nonce action and field of the side panel. */
	private const NONCE = 'hs_ad_slots_article';

	/** Automatic places of an article that the side panel can switch off. */
	public const ARTICLE_AUTO = array(
		'article_top'   => 'Баннер над текстом статьи',
		'patch_summary' => '«Патч за 30 секунд» от спонсора',
		'article_lead'  => 'Баннер после вступления',
		'article_end'   => 'Карточка в конце статьи',
		'read_also'     => 'Реклама в блоке «Читайте также»',
	);

	/** Hook registration (admin only). */
	public static function register(): void {
		add_action( 'media_buttons', array( self::class, 'button' ), 14 );
		add_action( 'admin_enqueue_scripts', array( self::class, 'assets' ) );
		add_action( 'add_meta_boxes_post', array( self::class, 'meta_box' ) );
		add_action( 'save_post_post', array( self::class, 'save' ), 10, 2 );
	}

	/**
	 * Places an editor may put by hand: shortcode places and the movable article blocks.
	 *
	 * @return array<string, SlotDef>
	 */
	public static function places(): array {
		$out = array();
		foreach ( HS_Ad_Slots_Catalog::all() as $slot => $def ) {
			$movable = in_array( $slot, HS_Ad_Slots_Places::MOVABLE, true );
			if ( $def['wired'] && ( 'shortcode' === $def['placement'] || $movable ) ) {
				$out[ $slot ] = $def;
			}
		}
		return $out;
	}

	/**
	 * Button in the «Вставить» menu above the article editor.
	 *
	 * @param mixed $editor_id Editor id.
	 */
	public static function button( $editor_id = 'content' ): void {
		if ( 'content' !== $editor_id || ! self::allowed() ) {
			return;
		}
		echo '<button type="button" class="button hs-ad-pick-open"><span class="dashicons dashicons-megaphone" aria-hidden="true"></span> Рекламное место</button>';
	}

	/**
	 * Picker script, its data and the editor preview of the shortcode.
	 *
	 * @param mixed $hook Admin screen.
	 */
	public static function assets( $hook ): void {
		if ( ! in_array( $hook, array( 'post.php', 'post-new.php' ), true ) || 'post' !== get_current_screen()?->post_type || ! self::allowed() ) {
			return;
		}
		wp_enqueue_style( 'hs-ad-slots-editor', plugins_url( 'editor.css', __FILE__ ), array(), hs_static_asset_version( __DIR__ . '/editor.css', HS_Ad_Slots_Render::VERSION ) );
		wp_enqueue_script( 'hs-ad-slots-editor', plugins_url( 'editor.js', __FILE__ ), array( 'jquery', 'mce-view' ), hs_static_asset_version( __DIR__ . '/editor.js', HS_Ad_Slots_Render::VERSION ), true );
		wp_localize_script( 'hs-ad-slots-editor', 'hsAdSlotsEditor', array( 'places' => self::picker_data() ) );
	}

	/**
	 * What the picker shows for each place.
	 *
	 * @return list<array<string, string>>
	 */
	public static function picker_data(): array {
		$out = array();
		foreach ( self::places() as $slot => $def ) {
			$live  = HS_Ad_Slots_Model::live( $slot );
			$files = HS_Ad_Slots_Catalog::mockups( $def );
			$thumb = $files['mobile'] ?? reset( $files );
			$out[] = array(
				'slot'   => $slot,
				'title'  => $def['title'],
				'where'  => in_array( $slot, HS_Ad_Slots_Places::MOVABLE, true ) ? 'Сам встаёт в каждую статью. Вставьте сюда, чтобы в этой статье он стоял здесь.' : $def['where'],
				'thumb'  => false !== $thumb ? HS_Ad_Slots_Showcase::mockup_url( (string) $thumb ) : '',
				'status' => null !== $live ? 'Показывается: ' . HS_Ad_Slots_Model::site_name( $live['link'] ) : 'Свободно — пока не поставите рекламу, читатели блок не увидят',
				'live'   => null !== $live ? '1' : '',
				'edit'   => admin_url( 'admin.php?page=hs-ad-slots&slot=' . $slot ),
			);
		}
		return $out;
	}

	/** Side panel «Реклама в статье». */
	public static function meta_box(): void {
		if ( self::allowed() ) {
			add_meta_box( 'hs-ad-slots-article', 'Реклама в статье', array( self::class, 'panel' ), 'post', 'side' );
		}
	}

	/**
	 * Panel content: automatic places with switches and the places put by hand.
	 *
	 * @param WP_Post $post Article.
	 */
	public static function panel( WP_Post $post ): void {
		$off = self::off( $post->ID );
		wp_nonce_field( self::NONCE, self::NONCE );
		echo '<p class="hs-ad-panel__hint">Автоматическая реклама в этой статье:</p><ul class="hs-ad-panel__list">';
		foreach ( self::ARTICLE_AUTO as $slot => $label ) {
			printf(
				'<li><label><input type="checkbox" name="hs_ad_on[]" value="%1$s"%2$s> %3$s</label></li>',
				esc_attr( $slot ),
				checked( ! in_array( $slot, $off, true ), true, false ),
				esc_html( $label )
			);
		}
		echo '</ul><input type="hidden" name="hs_ad_panel" value="1">';
		$placed = self::placed( $post->post_content );
		echo '<p class="hs-ad-panel__hint">' . esc_html( array() === $placed ? 'Вручную ничего не вставлено. Кнопка «Вставить → Рекламное место» ставит рекламу в нужное место текста.' : 'Вставлено вручную: ' . implode( ', ', $placed ) . '.' ) . '</p>';
		printf( '<p><a href="%s">Все рекламные места →</a></p>', esc_url( admin_url( 'admin.php?page=hs-ad-slots' ) ) );
	}

	/**
	 * Saves the switches of the panel.
	 *
	 * @param int     $post_id Article id.
	 * @param WP_Post $post    Article.
	 */
	public static function save( int $post_id, WP_Post $post ): void {
		unset( $post );
		if ( ! isset( $_POST['hs_ad_panel'], $_POST[ self::NONCE ] ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! self::allowed() || ! current_user_can( 'edit_post', $post_id ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE ] ) ), self::NONCE ) ) {
			return;
		}
		$on  = isset( $_POST['hs_ad_on'] ) && is_array( $_POST['hs_ad_on'] ) ? array_map( 'sanitize_key', wp_unslash( $_POST['hs_ad_on'] ) ) : array();
		$off = array_values( array_diff( array_keys( self::ARTICLE_AUTO ), $on ) );
		if ( array() === $off ) {
			delete_post_meta( $post_id, HS_Ad_Slots_Places::OFF_META );
			return;
		}
		update_post_meta( $post_id, HS_Ad_Slots_Places::OFF_META, $off );
	}

	/**
	 * Automatic places switched off for one article.
	 *
	 * @param int $post_id Article id.
	 * @return list<string>
	 */
	private static function off( int $post_id ): array {
		$off = get_post_meta( $post_id, HS_Ad_Slots_Places::OFF_META, true );
		return is_array( $off ) ? array_values( array_filter( $off, 'is_string' ) ) : array();
	}

	/**
	 * Names of the places inserted into the text by hand.
	 *
	 * @param string $content Article text.
	 * @return list<string>
	 */
	private static function placed( string $content ): array {
		if ( ! preg_match_all( '/\[hs_ad\s+slot=["\']?([a-z0-9_]+)/i', $content, $matches ) ) {
			return array();
		}
		$names = array();
		foreach ( array_unique( $matches[1] ) as $slot ) {
			$def     = HS_Ad_Slots_Catalog::get( strtolower( $slot ) );
			$names[] = null !== $def ? $def['title'] : $slot;
		}
		return $names;
	}

	/** Only those who manage advertising see the button and the panel. */
	private static function allowed(): bool {
		return current_user_can( HS_Ad_Slots_Model::CAP );
	}
}
