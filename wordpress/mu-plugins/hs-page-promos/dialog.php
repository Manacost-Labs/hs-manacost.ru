<?php
/**
 * Picker dialog: section list, layout choice, live preview and the block templates.
 * Printed in admin_footer, outside the post form; no control here is submitted with the post.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

$hs_pp_pages  = HS_Page_Promos_Pages::available();
$hs_pp_first  = (string) array_key_first( $hs_pp_pages );
$hs_pp_groups = array_unique( array_column( $hs_pp_pages, 'group' ) );
?>
<dialog id="hs-page-promos-dialog" aria-labelledby="hs-pp-title" aria-describedby="hs-pp-lead">
	<div class="hs-pp-header">
		<div>
			<h2 id="hs-pp-title"><?php esc_html_e( 'Баннер раздела', 'hs-page-promos' ); ?></h2>
			<p id="hs-pp-lead"><?php esc_html_e( 'Рекламный блок страницы сайта внутри статьи: выберите раздел и вид.', 'hs-page-promos' ); ?></p>
		</div>
		<button type="button" class="button" id="hs-pp-close"><?php esc_html_e( 'Закрыть', 'hs-page-promos' ); ?></button>
	</div>
	<div class="hs-pp-body">
		<fieldset class="hs-pp-pages">
			<legend><?php esc_html_e( 'Раздел', 'hs-page-promos' ); ?></legend>
			<?php
			foreach ( HS_Page_Promos_Pages::GROUPS as $hs_pp_group => $hs_pp_group_label ) :
				if ( ! in_array( $hs_pp_group, $hs_pp_groups, true ) ) {
					continue;
				}
				?>
				<p class="hs-pp-group"><?php echo esc_html( $hs_pp_group_label ); ?></p>
				<?php
				foreach ( $hs_pp_pages as $hs_pp_key => $hs_pp_page ) :
					if ( $hs_pp_group !== $hs_pp_page['group'] ) {
						continue;
					}
					$hs_pp_art = HS_Page_Promos_Pages::art( $hs_pp_key, false );
					?>
					<label class="hs-pp-page">
						<input type="radio" name="hs-pp-page" value="<?php echo esc_attr( $hs_pp_key ); ?>" <?php checked( $hs_pp_first, $hs_pp_key ); ?> />
						<?php if ( null !== $hs_pp_art ) : ?>
							<img src="<?php echo esc_url( $hs_pp_art['url'] ); ?>" alt="" width="56" height="40" loading="lazy" style="object-position: <?php echo (int) $hs_pp_page['focus']; ?>% 50%;" />
						<?php endif; ?>
						<span><?php echo esc_html( $hs_pp_page['label'] ); ?><small><?php echo esc_html( $hs_pp_page['path'] ); ?></small></span>
					</label>
				<?php endforeach; ?>
			<?php endforeach; ?>
		</fieldset>
		<div class="hs-pp-side">
			<fieldset class="hs-pp-layouts">
				<legend><?php esc_html_e( 'Вид блока', 'hs-page-promos' ); ?></legend>
				<label class="hs-pp-layout">
					<input type="radio" name="hs-pp-layout" value="banner" checked />
					<span><strong><?php esc_html_e( 'A · Баннер', 'hs-page-promos' ); ?></strong><?php esc_html_e( 'Большой блок с артом раздела, описанием и кнопкой', 'hs-page-promos' ); ?></span>
				</label>
				<label class="hs-pp-layout">
					<input type="radio" name="hs-pp-layout" value="plaque" />
					<span><strong><?php esc_html_e( 'Б · Плашка', 'hs-page-promos' ); ?></strong><?php esc_html_e( 'Компактная строка с артом и кнопкой', 'hs-page-promos' ); ?></span>
				</label>
			</fieldset>
			<h3 id="hs-pp-preview-title"><?php esc_html_e( 'Предпросмотр', 'hs-page-promos' ); ?></h3>
			<div id="hs-pp-preview" class="hs-pp-preview" role="region" aria-labelledby="hs-pp-preview-title" inert></div>
			<p class="description"><?php esc_html_e( 'На телефоне блок перестраивается в колонку. Ссылка откроет раздел в новой вкладке. Текст внутри блока можно поправить прямо в редакторе.', 'hs-page-promos' ); ?></p>
		</div>
	</div>
	<div class="hs-pp-footer">
		<span id="hs-pp-status" role="status" aria-live="polite"><?php esc_html_e( 'Блок вставится в выбранное место текста.', 'hs-page-promos' ); ?></span>
		<button type="button" class="button button-primary" id="hs-pp-insert"><?php esc_html_e( 'Вставить блок', 'hs-page-promos' ); ?></button>
	</div>
	<div hidden>
		<?php foreach ( array_keys( $hs_pp_pages ) as $hs_pp_key ) : ?>
			<?php foreach ( array_keys( HS_Page_Promos_Render::LAYOUTS ) as $hs_pp_layout ) : ?>
				<template data-page="<?php echo esc_attr( $hs_pp_key ); ?>" data-layout="<?php echo esc_attr( $hs_pp_layout ); ?>"><?php echo HS_Page_Promos_Render::html( $hs_pp_key, $hs_pp_layout ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- the renderer escapes every value. ?></template>
			<?php endforeach; ?>
		<?php endforeach; ?>
	</div>
</dialog>
