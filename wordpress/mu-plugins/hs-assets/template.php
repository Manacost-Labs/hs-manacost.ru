<?php
/**
 * Downloads inside the Newspaper content frame.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

$hs_assets_groups = require __DIR__ . '/catalog.php';
get_header();
?>
<div class="td-main-content-wrap td-container-wrap">
	<div class="td-container">
		<div class="td-pb-row">
			<main class="td-pb-span12 td-main-content hs-assets">
				<div class="hs-assets-hero">
					<h1>Ассеты Hearthstone</h1>
					<p>Выберите изображение, чтобы скачать оригинал в PNG или WebP.</p>
					<div class="hs-assets-search" hidden>
						<input type="search" aria-label="Поиск по названию, разделу или файлу" placeholder="Например, Алмаз 5">
						<output aria-live="polite"></output>
					</div>
				</div>
				<nav aria-label="Разделы каталога">
					<?php foreach ( $hs_assets_groups as $hs_assets_key => $hs_assets_group ) : ?>
						<a href="#hs-assets-<?php echo esc_attr( $hs_assets_key ); ?>"><?php echo esc_html( $hs_assets_group['title'] ); ?></a>
					<?php endforeach; ?>
				</nav>
				<?php foreach ( $hs_assets_groups as $hs_assets_key => $hs_assets_group ) : ?>
					<section id="hs-assets-<?php echo esc_attr( $hs_assets_key ); ?>">
						<h2><?php echo esc_html( $hs_assets_group['title'] ); ?></h2>
						<div class="hs-assets-grid">
							<?php foreach ( $hs_assets_group['items'] as $hs_assets_file => $hs_assets_item ) : ?>
								<?php
								$hs_assets_url     = '/wp-content/mu-plugins/hs-assets/images/' . $hs_assets_file;
								$hs_assets_preview = ! empty( $hs_assets_group['preview'] )
									? '/wp-content/mu-plugins/hs-assets/previews/' . basename( $hs_assets_file, '.png' ) . '.webp'
									: $hs_assets_url;
								?>
								<a download="<?php echo esc_attr( $hs_assets_file ); ?>" href="<?php echo esc_url( $hs_assets_url ); ?>">
									<img src="<?php echo esc_url( $hs_assets_preview ); ?>" width="64" height="64" alt="" loading="lazy">
									<strong><?php echo esc_html( $hs_assets_item[0] ); ?></strong>
									<small><?php echo esc_html( $hs_assets_item[1] ); ?></small>
									<span>Скачать</span>
								</a>
							<?php endforeach; ?>
						</div>
					</section>
				<?php endforeach; ?>
				<p>Графика Hearthstone © Blizzard Entertainment · Источники — <a href="https://hsreplay.net/">HSReplay.net</a> и <a href="https://huggingface.co/datasets/Zulut/hearthstone-assets">Zulut</a></p>
			</main>
		</div>
	</div>
</div>
<?php
get_footer();
