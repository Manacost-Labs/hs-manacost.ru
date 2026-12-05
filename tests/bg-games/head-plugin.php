<?php
/**
 * Integration fixture: an SEO plugin with IndexPilot's production timing. It hooks its head output on
 * template_redirect at the default priority, prints the title, description and canonical its filters return and the
 * home page's social tags, as IndexPilot does for a page it cannot place.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

add_action(
	'template_redirect',
	static function (): void {
		$meta  = static fn( string $key, string $value ): string => (string) apply_filters( 'indexpilot_' . $key, $value, null );
		$title = static fn(): string => esc_html( $meta( 'title', 'Fixture site' ) );
		add_filter( 'pre_get_document_title', $title, 20 );
		add_filter( 'wp_title', $title, 99999 );
		remove_action( 'wp_head', 'rel_canonical' );
		add_action(
			'wp_head',
			static function () use ( $meta ): void {
				echo "\n<!-- IndexPilot fixture -->\n";
				$description = $meta( 'description', '' );
				if ( '' !== $description ) {
					printf( '<meta name="description" content="%s">' . "\n", esc_attr( $description ) );
				}
				$canonical = $meta( 'canonical', '' );
				if ( '' !== $canonical ) {
					printf( '<link rel="canonical" href="%s">' . "\n", esc_url( $canonical ) );
				}
				// Like IndexPilot on a virtual page: social tags of the home page, which has no filter.
				echo '<meta property="og:title" content="Fixture site">' . "\n" . '<meta property="og:description" content="Home description">' . "\n";
				echo '<meta name="twitter:title" content="Fixture site">' . "\n";
				echo "<!-- /IndexPilot fixture -->\n";
			},
			1
		);
	}
);
