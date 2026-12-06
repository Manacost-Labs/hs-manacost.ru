<?php
/**
 * Admin view renderer for «Пользователи → Публичный профиль».
 *
 * @package HS_Manacost
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Renders the public author profile form and live card preview.
 */
final class HS_Author_Profile_View {

	/**
	 * Prints the admin screen markup.
	 *
	 * @param array<string, mixed> $ctx Render context.
	 * @phpstan-param array{
	 *     profile: array<string, mixed>,
	 *     errors: array<string, string>,
	 *     saved: bool,
	 *     can_switch_users: bool,
	 *     can_upload_files: bool,
	 *     users: list<WP_User>,
	 *     action_url: string,
	 *     switch_base_url: string
	 * } $ctx
	 */
	public static function render( array $ctx ): void {
		/**
		 * Normalized profile array.
		 *
		 * @var array{
		 *     user_id: int,
		 *     wp_display_name: string,
		 *     custom_name: string,
		 *     display_name: string,
		 *     avatar_id: int,
		 *     avatar_url: string,
		 *     initials: string,
		 *     title: string,
		 *     bio: string,
		 *     social_url: string,
		 *     social_label: string,
		 *     links: array<string, string>,
		 *     enabled: bool,
		 *     has_content: bool,
		 *     is_visible: bool
		 * } $profile
		 */
		$profile = $ctx['profile'];
		$errors  = $ctx['errors'];
		?>
		<div class="wrap hs-author-profile-admin" data-wp-display-name="<?php echo esc_attr( $profile['wp_display_name'] ); ?>">
			<div class="hs-author-profile-admin__header">
				<div>
					<h1>Публичный профиль автора</h1>
					<p class="hs-author-profile-admin__lead">Карточка отображается под опубликованными статьями автора. Если поля не заполнены или показ отключён, блок на сайте не выводится.</p>
				</div>
				<?php if ( $ctx['can_switch_users'] && ! empty( $ctx['users'] ) ) : ?>
					<?php self::render_user_switcher( $ctx['users'], $profile['user_id'], $ctx['switch_base_url'] ); ?>
				<?php endif; ?>
			</div>

			<?php self::render_notices( $ctx['saved'], $errors ); ?>

			<div class="hs-author-profile-admin__grid">
				<form method="post" action="<?php echo esc_url( $ctx['action_url'] ); ?>" class="hs-author-profile-admin__form" novalidate>
					<?php wp_nonce_field( HS_Author_Profile_Admin::NONCE_ACTION, HS_Author_Profile_Admin::NONCE_FIELD ); ?>
					<input type="hidden" name="target_user_id" value="<?php echo esc_attr( (string) $profile['user_id'] ); ?>" />

					<?php self::render_identity_fields( $profile, $errors, $ctx['can_upload_files'] ); ?>
					<?php self::render_bio_and_social_fields( $profile, $errors ); ?>

					<div class="hs-author-profile-admin__section">
						<label class="hs-author-profile-admin__toggle">
							<input type="checkbox" name="card_enabled" value="1" id="hs-author-card-enabled" <?php checked( $profile['enabled'] ); ?> />
							<span>
								<strong>Показывать карточку под статьями</strong>
								<small>Карточка автоматически появится в конце каждой опубликованной статьи этого автора.</small>
							</span>
						</label>
					</div>

					<div class="hs-author-profile-admin__submit">
						<button type="submit" class="button button-primary button-large">Сохранить профиль</button>
						<span class="hs-author-profile-admin__dirty" data-hs-dirty-status aria-live="polite"></span>
					</div>
				</form>

				<section class="hs-author-profile-admin__preview-panel" aria-labelledby="hs-author-preview-heading">
					<div class="hs-author-profile-admin__preview-head">
						<h2 id="hs-author-preview-heading">Предпросмотр карточки</h2>
						<?php self::render_visibility_badge( $profile ); ?>
					</div>
					<div class="hs-author-profile-admin__preview-stage">
						<?php
						echo wp_kses(
							HS_Author_Profile_Render::render_card( $profile, true ),
							self::allowed_preview_html()
						);
						?>
					</div>
					<p class="hs-author-profile-admin__hint">
						Шорткод для ручной вставки в статью:
						<code>[hs_author_card user="<?php echo esc_html( (string) $profile['user_id'] ); ?>"]</code>
					</p>
				</section>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders the administrator user selector form.
	 *
	 * @param array<int, WP_User> $users           Selectable editorial users.
	 * @param int                 $selected_id     Selected user ID.
	 * @param string              $switch_base_url Base admin URL (`users.php`).
	 */
	private static function render_user_switcher( array $users, int $selected_id, string $switch_base_url ): void {
		?>
		<form method="get" action="<?php echo esc_url( $switch_base_url ); ?>" class="hs-author-profile-admin__switcher">
			<input type="hidden" name="page" value="<?php echo esc_attr( HS_Author_Profile_Admin::PAGE_SLUG ); ?>" />
			<label for="hs-author-user-select">Редактировать автора:</label>
			<select id="hs-author-user-select" name="user_id">
				<?php foreach ( $users as $user ) : ?>
					<option value="<?php echo esc_attr( (string) $user->ID ); ?>" <?php selected( $selected_id, (int) $user->ID ); ?>>
						<?php echo esc_html( $user->display_name . ' (' . $user->user_login . ')' ); ?>
					</option>
				<?php endforeach; ?>
			</select>
			<button type="submit" class="button">Открыть</button>
		</form>
		<?php
	}

	/**
	 * Renders saved or error notices.
	 *
	 * @param bool                  $saved  Whether the profile was just saved.
	 * @param array<string, string> $errors Validation errors map.
	 */
	private static function render_notices( bool $saved, array $errors ): void {
		if ( $saved ) {
			echo '<div class="notice notice-success is-dismissible"><p>Публичный профиль сохранён.</p></div>';
		}
		if ( ! empty( $errors ) ) {
			echo '<div class="notice notice-error" role="alert"><p><strong>Проверьте поля формы:</strong> исправьте ошибки ниже и сохраните повторно.</p></div>';
		}
	}

	/**
	 * Renders display name, avatar picker and title fields.
	 *
	 * @param array<string, mixed>  $profile          Normalized profile.
	 * @param array<string, string> $errors           Validation errors.
	 * @param bool                  $can_upload_files Whether media library picker is available.
	 */
	private static function render_identity_fields( array $profile, array $errors, bool $can_upload_files ): void {
		$avatar_id       = (int) $profile['avatar_id'];
		$avatar_url      = (string) $profile['avatar_url'];
		$wp_display_name = (string) $profile['wp_display_name'];
		$custom_name     = (string) $profile['custom_name'];
		$title           = (string) $profile['title'];
		?>
		<div class="hs-author-profile-admin__section">
			<h2>Основная информация</h2>

			<div class="hs-author-profile-admin__field<?php echo isset( $errors['avatar_id'] ) ? ' is-error' : ''; ?>">
				<span class="hs-author-profile-admin__label">Аватарка</span>
				<div class="hs-author-profile-admin__avatar-control">
					<div class="hs-author-profile-admin__avatar-thumb">
						<img id="hs-author-avatar-thumb" src="<?php echo esc_url( $avatar_url ); ?>" alt="" width="72" height="72"<?php echo '' === $avatar_url ? ' hidden' : ''; ?> />
						<span id="hs-author-avatar-fallback"<?php echo '' !== $avatar_url ? ' hidden' : ''; ?>><?php echo esc_html( (string) $profile['initials'] ); ?></span>
					</div>
					<div class="hs-author-profile-admin__avatar-actions">
						<input type="hidden" id="hs-author-avatar-id" name="avatar_id" value="<?php echo esc_attr( (string) $avatar_id ); ?>" />
						<?php if ( $can_upload_files ) : ?>
							<button type="button" class="button" id="hs-author-avatar-pick">Выбрать фото</button>
						<?php endif; ?>
						<button type="button" class="button-link button-link-delete" id="hs-author-avatar-remove"<?php echo $avatar_id <= 0 ? ' hidden' : ''; ?>>Удалить фото</button>
						<p class="description">Рекомендуемый размер: квадратное изображение от 180×180 px. Без фото используется Gravatar или инициалы.</p>
					</div>
				</div>
				<?php self::render_field_error( $errors, 'avatar_id' ); ?>
			</div>

			<div class="hs-author-profile-admin__field<?php echo isset( $errors['custom_name'] ) ? ' is-error' : ''; ?>">
				<label class="hs-author-profile-admin__label" for="hs-author-custom-name">Отображаемое имя</label>
				<input type="text" id="hs-author-custom-name" name="custom_name" class="regular-text" maxlength="<?php echo esc_attr( (string) HS_Author_Profile_Store::MAX_NAME_LENGTH ); ?>" value="<?php echo esc_attr( $custom_name ); ?>" placeholder="<?php echo esc_attr( $wp_display_name ); ?>" />
				<p class="description">Необязательно. По умолчанию используется имя профиля WordPress: <?php echo esc_html( $wp_display_name ); ?>.</p>
				<?php self::render_field_error( $errors, 'custom_name' ); ?>
			</div>

			<div class="hs-author-profile-admin__field<?php echo isset( $errors['title'] ) ? ' is-error' : ''; ?>">
				<label class="hs-author-profile-admin__label" for="hs-author-title">Титул / роль</label>
				<input type="text" id="hs-author-title" name="title" class="regular-text" maxlength="<?php echo esc_attr( (string) HS_Author_Profile_Store::MAX_TITLE_LENGTH ); ?>" value="<?php echo esc_attr( $title ); ?>" placeholder="Например: Стример, игрок" />
				<div class="hs-author-profile-admin__chips" role="group" aria-label="Быстрый выбор титула">
					<?php foreach ( HS_Author_Profile_Store::TITLE_PRESETS as $preset ) : ?>
						<button type="button" class="hs-author-profile-admin__chip" aria-pressed="false" data-hs-title-chip="<?php echo esc_attr( $preset ); ?>"><?php echo esc_html( $preset ); ?></button>
					<?php endforeach; ?>
				</div>
				<p class="description">Можно нажать на несколько подсказок или ввести свой вариант (до <?php echo esc_html( (string) HS_Author_Profile_Store::MAX_TITLE_LENGTH ); ?> символов).</p>
				<?php self::render_field_error( $errors, 'title' ); ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Renders bio, primary subscribe CTA and extra social links fields.
	 *
	 * @param array<string, mixed>  $profile Normalized profile.
	 * @param array<string, string> $errors  Validation errors.
	 */
	private static function render_bio_and_social_fields( array $profile, array $errors ): void {
		$bio          = (string) $profile['bio'];
		$social_url   = (string) $profile['social_url'];
		$social_label = (string) $profile['social_label'];
		$links        = is_array( $profile['links'] ) ? $profile['links'] : array();
		$bio_len      = mb_strlen( $bio );
		?>
		<div class="hs-author-profile-admin__section">
			<h2>О себе и ссылки</h2>

			<div class="hs-author-profile-admin__field<?php echo isset( $errors['bio'] ) ? ' is-error' : ''; ?>">
				<div class="hs-author-profile-admin__label-row">
					<label class="hs-author-profile-admin__label" for="hs-author-bio">О себе</label>
					<span class="hs-author-profile-admin__counter" id="hs-author-bio-counter"><?php echo esc_html( $bio_len . ' / ' . HS_Author_Profile_Store::MAX_BIO_LENGTH ); ?></span>
				</div>
				<textarea id="hs-author-bio" name="bio" rows="4" class="large-text" maxlength="<?php echo esc_attr( (string) HS_Author_Profile_Store::MAX_BIO_LENGTH ); ?>" placeholder="Коротко о достижениях, любимых классах или опыте в Hearthstone"><?php echo esc_textarea( $bio ); ?></textarea>
				<?php self::render_field_error( $errors, 'bio' ); ?>
			</div>

			<div class="hs-author-profile-admin__two-col">
				<div class="hs-author-profile-admin__field<?php echo isset( $errors['social_url'] ) ? ' is-error' : ''; ?>">
					<label class="hs-author-profile-admin__label" for="hs-author-social-url">Основная ссылка («Подписаться»)</label>
					<input type="url" id="hs-author-social-url" name="social_url" class="regular-text" value="<?php echo esc_attr( $social_url ); ?>" placeholder="https://t.me/username" />
					<p class="description">Только https:// (Telegram, Twitch, YouTube, VK, X, Boosty, Discord или личный сайт).</p>
					<?php self::render_field_error( $errors, 'social_url' ); ?>
				</div>

				<div class="hs-author-profile-admin__field<?php echo isset( $errors['social_label'] ) ? ' is-error' : ''; ?>">
					<label class="hs-author-profile-admin__label" for="hs-author-social-label">Текст кнопки</label>
					<input type="text" id="hs-author-social-label" name="social_label" class="regular-text" maxlength="<?php echo esc_attr( (string) HS_Author_Profile_Store::MAX_LABEL_LENGTH ); ?>" value="<?php echo esc_attr( $social_label ); ?>" placeholder="<?php echo esc_attr( HS_Author_Profile_Store::DEFAULT_SOCIAL_LABEL ); ?>" />
					<p class="description">По умолчанию: «<?php echo esc_html( HS_Author_Profile_Store::DEFAULT_SOCIAL_LABEL ); ?>».</p>
					<?php self::render_field_error( $errors, 'social_label' ); ?>
				</div>
			</div>

			<fieldset class="hs-author-profile-admin__fieldset">
				<legend>Дополнительные соцсети (необязательно)</legend>
				<div class="hs-author-profile-admin__two-col">
					<?php foreach ( HS_Author_Profile_Store::EXTRA_SOCIALS as $network => $label ) : ?>
						<?php
						$field_key = 'link_' . $network;
						$val       = isset( $links[ $network ] ) && is_scalar( $links[ $network ] ) ? (string) $links[ $network ] : '';
						?>
						<div class="hs-author-profile-admin__field<?php echo isset( $errors[ $field_key ] ) ? ' is-error' : ''; ?>">
							<label class="hs-author-profile-admin__label" for="hs-author-social-<?php echo esc_attr( $network ); ?>"><?php echo esc_html( $label ); ?></label>
							<input type="url" id="hs-author-social-<?php echo esc_attr( $network ); ?>" name="social_<?php echo esc_attr( $network ); ?>" data-hs-extra-social="<?php echo esc_attr( $network ); ?>" class="regular-text" value="<?php echo esc_attr( $val ); ?>" placeholder="https://..." />
							<?php self::render_field_error( $errors, $field_key ); ?>
						</div>
					<?php endforeach; ?>
				</div>
			</fieldset>
		</div>
		<?php
	}

	/**
	 * Renders the visibility status badge above the preview card.
	 *
	 * @param array<string, mixed> $profile Normalized profile.
	 */
	private static function render_visibility_badge( array $profile ): void {
		$enabled     = ! empty( $profile['enabled'] );
		$has_content = ! empty( $profile['has_content'] );

		if ( $enabled && $has_content ) {
			$state = 'visible';
			$text  = 'Показывается под статьями';
		} elseif ( ! $enabled ) {
			$state = 'hidden';
			$text  = 'Показ отключён';
		} else {
			$state = 'empty';
			$text  = 'Заполните хотя бы одно поле';
		}

		echo '<span class="hs-author-profile-admin__badge hs-author-profile-admin__badge--' . esc_attr( $state ) . '" data-hs-preview-status>' . esc_html( $text ) . '</span>';
	}

	/**
	 * Prints an inline field validation message when present.
	 *
	 * @param array<string, string> $errors Validation errors map.
	 * @param string                $key    Error key.
	 */
	private static function render_field_error( array $errors, string $key ): void {
		if ( ! empty( $errors[ $key ] ) ) {
			echo '<p class="hs-author-profile-admin__error" role="alert">' . esc_html( $errors[ $key ] ) . '</p>';
		}
	}

	/**
	 * Allowed HTML tags and attributes for wp_kses() on the preview card markup.
	 *
	 * @return array<string, array<string, bool>>
	 */
	private static function allowed_preview_html(): array {
		return array(
			'aside' => array(
				'class'                  => true,
				'aria-label'             => true,
				'data-hs-author-preview' => true,
			),
			'div'   => array(
				'class'                 => true,
				'data-hs-preview-field' => true,
				'hidden'                => true,
			),
			'p'     => array(
				'class'                 => true,
				'data-hs-preview-field' => true,
				'hidden'                => true,
			),
			'br'    => array(),
			'img'   => array(
				'class'                 => true,
				'data-hs-preview-field' => true,
				'src'                   => true,
				'alt'                   => true,
				'width'                 => true,
				'height'                => true,
				'loading'               => true,
				'decoding'              => true,
				'hidden'                => true,
			),
			'span'  => array(
				'class'                 => true,
				'data-hs-preview-field' => true,
				'aria-hidden'           => true,
				'hidden'                => true,
			),
			'a'     => array(
				'class'                  => true,
				'data-hs-preview-field'  => true,
				'data-hs-preview-social' => true,
				'href'                   => true,
				'target'                 => true,
				'rel'                    => true,
				'aria-label'             => true,
				'hidden'                 => true,
			),
			'svg'   => array(
				'class'       => true,
				'width'       => true,
				'height'      => true,
				'viewbox'     => true,
				'fill'        => true,
				'aria-hidden' => true,
				'focusable'   => true,
			),
			'path'  => array(
				'd' => true,
			),
		);
	}
}
