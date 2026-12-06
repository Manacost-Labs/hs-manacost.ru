<?php
/**
 * Plugin Name: Integration fixture — IndexPilot list additions
 * Description: Production runs IndexPilot, which is not in this repository. It adds a «SEO» column
 * and three row actions to every public post type, including decks; this reproduces their markup
 * so the deck list is measured with the same load as on hs-manacost.ru.
 */

add_filter(
	'post_row_actions',
	static function ( $actions, $post ) {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			return $actions;
		}
		$url                             = home_url( '/s/' . $post->ID );
		$actions['indexpilot_shortlink'] = sprintf( '<button type="button" class="button-link" data-indexpilot-copy="%1$s" title="%1$s">Короткая ссылка</button>', esc_attr( $url ) );
		return $actions;
	},
	10,
	2
);

add_filter(
	'post_row_actions',
	static function ( $actions, $post ) {
		if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
			return $actions;
		}
		$query                        = rawurlencode( 'url:' . get_permalink( $post ) );
		$actions['indexpilot_google'] = sprintf( '<a href="%s" target="_blank" rel="noopener" aria-label="Проверить, есть ли страница в Google">Google</a>', esc_url( 'https://www.google.com/search?q=' . $query ) );
		$actions['indexpilot_yandex'] = sprintf( '<a href="%s" target="_blank" rel="noopener" aria-label="Проверить, есть ли страница в Яндексе">Яндекс</a>', esc_url( 'https://yandex.ru/search/?text=' . $query ) );
		return $actions;
	},
	20,
	2
);

add_filter(
	'manage_hs_deck_posts_columns',
	static function ( $columns ) {
		$result = array();
		foreach ( (array) $columns as $key => $label ) {
			if ( 'date' === $key ) {
				$result['indexpilot'] = 'SEO';
			}
			$result[ $key ] = $label;
		}
		return $result;
	}
);

add_action(
	'manage_hs_deck_posts_custom_column',
	static function ( $column ) {
		if ( 'indexpilot' === $column ) {
			echo '<span class="indexpilot-score">—</span> <span class="indexpilot-flag">нет описания</span>';
		}
	},
	10,
	1
);

// A settings page the hub has no text for (generic card), open to editors: they must see this card only.
add_action(
	'admin_menu',
	static function () {
		add_options_page(
			'Fixture Service',
			'Fixture Service',
			'edit_others_posts',
			'hs-fixture-service',
			static function () {
				echo '<div class="wrap"><h1>Fixture Service</h1></div>';
			}
		);
	}
);
