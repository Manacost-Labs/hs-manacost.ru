<?php
/**
 * Author card on the edit screen of a post tag.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** «Записи → Метки → Изменить»: switches a tag to an author and edits the card. */
final class HS_Authors_Admin {

	private const FIELD  = 'hs_author_card';
	private const NONCE  = 'hs_author_card_nonce';
	private const ERRORS = 'hs_author_card_errors_';

	/** Hook registration. */
	public static function register(): void {
		add_action( 'post_tag_edit_form_fields', array( self::class, 'fields' ) );
		add_action( 'edited_post_tag', array( self::class, 'save' ) );
		add_action( 'admin_enqueue_scripts', array( self::class, 'enqueue' ) );
		add_action( 'admin_notices', array( self::class, 'notice' ) );
	}

	/** Why the last card was refused: WordPress returns either to the tag or to the list of tags. */
	public static function notice(): void {
		$screen = get_current_screen();
		if ( ! $screen instanceof WP_Screen || 'post_tag' !== $screen->taxonomy ) {
			return;
		}
		$errors = get_transient( self::ERRORS . get_current_user_id() );
		if ( is_array( $errors ) && $errors ) {
			delete_transient( self::ERRORS . get_current_user_id() );
			wp_admin_notice(
				'Карточка автора не сохранена. ' . esc_html( implode( ' ', array_filter( $errors, 'is_string' ) ) ),
				array( 'type' => 'error' )
			);
		}
	}

	/**
	 * Media library on the tag screen only.
	 *
	 * @param mixed $hook Screen.
	 */
	public static function enqueue( $hook ): void {
		$screen = get_current_screen();
		if ( 'term.php' !== $hook || ! $screen instanceof WP_Screen || 'post_tag' !== $screen->taxonomy ) {
			return;
		}
		if ( current_user_can( 'upload_files' ) ) {
			wp_enqueue_media();
		}
		wp_enqueue_script( 'hs-authors-admin', plugin_dir_url( __FILE__ ) . 'admin.js', array(), hs_static_asset_version( __DIR__ . '/admin.js', '1' ), array( 'in_footer' => true ) );
	}

	/**
	 * Rows of the form.
	 *
	 * @param mixed $term Edited tag.
	 */
	public static function fields( $term ): void {
		if ( ! $term instanceof WP_Term || ! current_user_can( 'edit_term', $term->term_id ) ) {
			return;
		}
		$card  = HS_Authors_Profile::get( $term->term_id );
		$photo = $card['avatar_id'] ? (string) wp_get_attachment_image_url( $card['avatar_id'], 'thumbnail' ) : '';

		echo '<tr class="form-field"><th scope="row">Автор</th><td>';
		wp_nonce_field( self::NONCE . $term->term_id, self::NONCE );
		echo '<label><input type="checkbox" name="' . esc_attr( self::FIELD ) . '[enabled]" value="1"' . checked( $card['enabled'], true, false ) . '> Это автор</label>'
			. '<p class="description">Карточка появится на странице <a href="' . esc_url( home_url( HS_Authors_Page::PATH ) ) . '">«Авторы»</a>, как только у метки будет опубликованная статья.</p></td></tr>';

		echo '<tr class="form-field"><th scope="row">Фото</th><td data-hs-author-photo>'
			. '<img src="' . esc_url( $photo ) . '" width="76" height="76" alt="" style="border-radius:50%;object-fit:cover"' . ( '' === $photo ? ' hidden' : '' ) . '>'
			. '<input type="hidden" name="' . esc_attr( self::FIELD ) . '[avatar_id]" value="' . esc_attr( (string) $card['avatar_id'] ) . '">'
			. '<p><button type="button" class="button" data-pick>Выбрать фото</button> <button type="button" class="button-link button-link-delete" data-clear' . ( '' === $photo ? ' hidden' : '' ) . '>Убрать</button></p></td></tr>';

		self::row( 'title', 'Кто это', '<input type="text" id="hs-author-title" name="' . esc_attr( self::FIELD ) . '[title]" maxlength="' . HS_Author_Profile_Store::MAX_TITLE_LENGTH . '" value="' . esc_attr( $card['title'] ) . '">', 'Например «Стример, игрок Полей сражений».' );
		self::row( 'bio', 'О себе', '<textarea id="hs-author-bio" name="' . esc_attr( self::FIELD ) . '[bio]" rows="4" maxlength="' . HS_Author_Profile_Store::MAX_BIO_LENGTH . '">' . esc_textarea( $card['bio'] ) . '</textarea>', 'На карточке видны первые четыре строки.' );

		$options = '<option value="">Подобрать автоматически</option>';
		foreach ( HS_Authors_Profile::ARTS as $key => $label ) {
			$options .= '<option value="' . esc_attr( $key ) . '"' . selected( $card['art'], $key, false ) . '>' . esc_html( $label ) . '</option>';
		}
		self::row( 'art', 'Картинка карточки', '<select id="hs-author-art" name="' . esc_attr( self::FIELD ) . '[art]">' . $options . '</select>' );
		foreach ( HS_Author_Profile_Store::EXTRA_SOCIALS as $network => $label ) {
			self::row( $network, $label, '<input type="url" id="hs-author-' . esc_attr( $network ) . '" name="' . esc_attr( self::FIELD ) . '[links][' . esc_attr( $network ) . ']" maxlength="' . HS_Author_Profile_Url::MAX_URL_LENGTH . '" placeholder="https://" value="' . esc_attr( $card['links'][ $network ] ?? '' ) . '">' );
		}
	}

	/**
	 * One row of the core form table.
	 *
	 * @param string $key     Field.
	 * @param string $label   Label.
	 * @param string $control Escaped control.
	 * @param string $help    Optional help.
	 */
	private static function row( string $key, string $label, string $control, string $help = '' ): void {
		echo '<tr class="form-field"><th scope="row"><label for="hs-author-' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>'
			. $control // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by the callers above.
			. ( '' === $help ? '' : '<p class="description">' . esc_html( $help ) . '</p>' ) . '</td></tr>';
	}

	/**
	 * Save from the edit screen only: quick edit, REST and WP-CLI requests carry no nonce and leave the card alone.
	 *
	 * @param mixed $term_id Saved tag.
	 */
	public static function save( $term_id ): void {
		$term_id = (int) $term_id;
		$nonce   = isset( $_POST[ self::NONCE ] ) && is_string( $_POST[ self::NONCE ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE ] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE . $term_id ) || ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}
		$raw = isset( $_POST[ self::FIELD ] ) && is_array( $_POST[ self::FIELD ] ) ? wp_unslash( $_POST[ self::FIELD ] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- every field goes through HS_Authors_Profile::validate().

		$result = HS_Authors_Profile::validate( $raw );
		if ( $result['errors'] ) {
			set_transient( self::ERRORS . get_current_user_id(), $result['errors'], MINUTE_IN_SECONDS );
			return;
		}
		$card = $result['card'];
		if ( array( false, 0, '', '', '', array() ) === array_values( $card ) ) {
			delete_term_meta( $term_id, HS_Authors_Profile::META );
			return;
		}
		update_term_meta( $term_id, HS_Authors_Profile::META, wp_slash( $card ) );
	}
}
