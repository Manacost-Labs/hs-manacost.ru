<?php
/**
 * Integration fixture: IndexPilot's schema graph. Like IndexPilot on a page it cannot place, it starts from the
 * home page's WebSite and WebPage nodes, lets modules extend the graph through indexpilot_schema_graph and prints one
 * JSON-LD block, so the library's breadcrumbs, image and list or card nodes reach the rendered page.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/** Minimal graph with IndexPilot's nodes()/add() interface; add() replaces a node with the same @id. */
final class Card_Library_Fixture_Graph {
	/** @var array<string, array<string, mixed>> */
	private array $nodes = array();

	/** @return list<array<string, mixed>> */
	public function nodes(): array {
		return array_values( $this->nodes );
	}

	/** @param array<string, mixed> $node Node. */
	public function add( array $node ): void {
		$this->nodes[ (string) ( $node['@id'] ?? count( $this->nodes ) ) ] = $node;
	}
}

add_action(
	'wp_head',
	static function (): void {
		$home  = home_url( '/' );
		$graph = new Card_Library_Fixture_Graph();
		$graph->add( array( '@type' => 'WebSite', '@id' => $home . '#website', 'url' => $home, 'name' => 'Fixture site' ) );
		$graph->add( array( '@type' => 'WebPage', '@id' => $home . '#webpage', 'url' => $home, 'name' => 'Fixture site', 'isPartOf' => array( '@id' => $home . '#website' ) ) );
		do_action( 'indexpilot_schema_graph', $graph, null );
		echo '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@graph' => $graph->nodes() ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
	},
	2
);
