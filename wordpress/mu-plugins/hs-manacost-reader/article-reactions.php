<?php
/**
 * The row of reactions at the end of an article.
 *
 * @package Manacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Kinds of reactions with their names; services/reader/comment-reactions.js holds the same keys.
 *
 * @return array<string, string>
 */
function hs_reader_reaction_kinds(): array {
	return array(
		'like'    => 'Нравится',
		'thanks'  => 'Обожаю',
		'fire'    => 'Огонь',
		'laugh'   => 'Смешно',
		'wow'     => 'Ого',
		'sad'     => 'Грустно',
		'angry'   => 'Злит',
		'dislike' => 'Не нравится',
	);
}

/**
 * Cache-safe markup: the counts and the reader's own choice come from the Reader service.
 *
 * @param int $post_id Published article.
 */
function hs_reader_article_reactions_shell( int $post_id ): string {
	$buttons = '';
	foreach ( hs_reader_reaction_kinds() as $kind => $label ) {
		$buttons .= '<button type="button" data-kind="' . esc_attr( $kind ) . '" title="' . esc_attr( $label ) . '" aria-label="' . esc_attr( $label ) . '" aria-pressed="false">'
			. '<span class="mc-emoji mc-emoji--' . esc_attr( $kind ) . '"></span><span class="mc-article-reactions__count"></span></button>';
	}
	return '<aside class="mc-reader-ui mc-article-reactions" data-article-reactions data-post-id="' . esc_attr( (string) $post_id ) . '" aria-label="Реакции на статью">'
		. '<div class="mc-article-reactions__row">' . $buttons . '</div>'
		. '<p class="mc-article-reactions__problem" data-article-reactions-problem role="alert" hidden></p></aside>';
}

/**
 * Add the row after the text of an open article, once.
 *
 * @param string $content Article content.
 */
function hs_reader_article_reactions_content( string $content ): string {
	if ( is_admin() || is_feed() || defined( 'MANACOST_GUIDE_PDF_RENDERING' ) || ! is_singular( 'post' ) || ! in_the_loop() || ! is_main_query() ) {
		return $content;
	}
	$post_id = (int) get_the_ID();
	return true === hs_reader_comment_article( $post_id )['allowed'] ? $content . hs_reader_article_reactions_shell( $post_id ) : $content;
}
