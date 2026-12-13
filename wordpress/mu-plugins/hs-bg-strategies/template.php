<?php
/**
 * Strategy masthead, shared controls and content frame.
 *
 * @package HSManacost
 */

namespace Manacost\BGStrategies;

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/components.php';

get_header();
render();
get_footer();

/** Render inside a local scope, independent of global theme variables. */
function render(): void {
	$data = \HS_BG_Strategies::catalog();
	$rows = $data['rows'];
	$slug = \HS_BG_Strategies::slug();
	$row  = $rows[ $slug ] ?? null;
	$root = \HS_BG_Strategies::PATH;
	?>
	<main id="hs-bg-strategies" class="<?php echo $row ? 'is-detail' : 'is-list'; ?>">
		<div class="hs-cat td-container-wrap">
			<section class="hs-cat-head hs-cat-head--wide">
				<img alt="" class="hs-cat-head__art" decoding="async" fetchpriority="high" height="630" src="<?php echo esc_url( \HS_BG_Strategies::banner( 1640 ) ); ?>" width="1640"
					srcset="<?php echo esc_url( \HS_BG_Strategies::banner( 820 ) ); ?> 820w, <?php echo esc_url( \HS_BG_Strategies::banner( 1240 ) ); ?> 1240w, <?php echo esc_url( \HS_BG_Strategies::banner( 1640 ) ); ?> 1640w" sizes="(max-width: 767px) 100vw, 78vw">
				<div class="td-container hs-cat-head__in"><div class="hs-cat-head__text">
				<?php if ( $row ) : ?>
					<a class="return" data-home href="<?php echo esc_url( $root ); ?>"><?php icon( 'left' ); ?> Тир-лист стратегий</a>
					<div class="topic">
						<span class="cover"><img alt="" src="<?php echo esc_url( asset( $data['cards'][ $row['portrait'] ]['art'] ) ); ?>"></span>
						<div>
							<?php foreach ( $row['sources'] as $source => $info ) : ?>
								<div class="eyebrow" data-provider="<?php echo esc_attr( $source ); ?>" <?php hidden_source( $source, $row ); ?>>
									<?php rank_badge( $info['tier'] ); ?> <?php echo esc_html( $row['tribe'] ); ?> <i></i> <?php echo esc_html( DIFFICULTY[ $info['diff'] ] ); ?> сложность
								</div>
							<?php endforeach; ?>
							<h1 class="hs-cat-head__title"><?php echo esc_html( $row['title'] ); ?></h1>
						</div>
					</div>
				<?php else : ?>
					<nav aria-label="Вы здесь" class="hs-cat-head__crumbs">
						<a href="/">Главная</a><span aria-hidden="true" class="hs-cat-head__sep">›</span>
						<a href="/category/polya-srazhenij/">Поля сражений</a><span aria-hidden="true" class="hs-cat-head__sep">›</span>
						<span aria-current="page">Тир-лист стратегий</span>
					</nav>
					<div class="hs-cat-head__titlerow"><h1 class="hs-cat-head__title">Тир-лист стратегий Полей сражений</h1></div>
					<ul class="hs-cat-head__stats">
						<?php foreach ( array( 'hs', 'patch', 3, 7 ) as $period ) : ?>
							<li data-stamp="<?php echo esc_attr( (string) $period ); ?>" <?php echo 'hs' === $period ? '' : 'hidden'; ?>>
								<?php echo esc_html( 'hs' === $period ? 'HSReplay' : 'Firestone' ); ?> · <?php echo esc_html( isset( $data['dates'][ $period ] ) ? 'обновлено ' . wp_date( 'd.m.Y H:i', $data['dates'][ $period ] ) : 'данные на 13.12.2026' ); ?>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php endif; ?>
				</div></div>
			</section>
		</div>
		<div class="td-main-content-wrap td-container-wrap hs-cat-body"><div class="td-container">
			<section id="hs-bg-catalog" aria-label="Стратегии">
				<?php
				if ( $row ) {
					require_once __DIR__ . '/detail.php';
					detail();
				} else {
					require_once __DIR__ . '/group.php';
					require_once __DIR__ . '/listing.php';
					listing();
				}
				?>
				<dialog id="zoom" class="one" aria-label="Карта"><button aria-label="Закрыть"><?php icon( 'close' ); ?></button><img alt=""></dialog>
				<div hidden id="tip" aria-hidden="true"></div>
			</section>
		</div></div>
	</main>
	<?php
}
