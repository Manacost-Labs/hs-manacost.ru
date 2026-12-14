<?php
/**
 * Integration fixture: an SEO plugin with IndexPilot's production timing and output. Its head is hooked on
 * template_redirect at the default priority. It prints the title, description and canonical that its filters
 * return, and the home page's social tags, as IndexPilot does on a page it cannot place. It also prints the
 * JSON-LD graph that the `indexpilot_schema_graph` listeners build from the home page's WebSite and WebPage nodes.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Minimal IndexPilot graph: nodes keyed by @id, a later node with the same id replaces the earlier one.
 */
final class HS_Archetypes_Fixture_Graph {
	/** @var array<string, array<string, mixed>> */
	private array $nodes = array();

	/** @return list<array<string, mixed>> */
	public function nodes(): array {
		return array_values( $this->nodes );
	}

	/** @param array<string, mixed> $node Schema node. */
	public function add( array $node ): void {
		$this->nodes[ (string) ( $node['@id'] ?? count( $this->nodes ) ) ] = $node;
	}
}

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
				$home = home_url( '/' );
				printf( '<meta property="og:title" content="Fixture site">' . "\n" . '<meta property="og:description" content="Home description">' . "\n" . '<meta property="og:url" content="%s">' . "\n", esc_url( $home ) );
				echo '<meta name="twitter:title" content="Fixture site">' . "\n";
				$graph = new HS_Archetypes_Fixture_Graph();
				$graph->add( array( '@type' => 'WebSite', '@id' => $home . '#website', 'url' => $home, 'name' => 'Fixture site' ) );
				$graph->add( array( '@type' => 'WebPage', '@id' => $home . '#webpage', 'url' => $home, 'name' => 'Fixture site', 'isPartOf' => array( '@id' => $home . '#website' ) ) );
				do_action( 'indexpilot_schema_graph', $graph, null );
				echo '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@graph' => $graph->nodes() ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "</script>\n";
				echo "<!-- /IndexPilot fixture -->\n";
			},
			1
		);
	}
);
