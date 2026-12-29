<?php
/**
 * Old page texts without the decoration of 2015–2019: display only, the stored content stays as it is.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rebuilds a text from an allowlist of elements.
 *
 * @phpstan-type Block array{level: int, html: string, text: string}
 */
final class HS_Text_Pages_Clean {

	/** Dropped together with everything inside: forms and widgets that no longer answer, pictures that are lost. */
	private const DROPPED = array( 'script', 'style', 'iframe', 'form', 'input', 'button', 'img', 'object', 'embed', 'noscript', 'video', 'audio' );

	/** Kept elements and their names in the output; everything else is unwrapped. */
	private const INLINE = array(
		'strong' => 'strong',
		'b'      => 'strong',
		'em'     => 'em',
		'i'      => 'em',
		'code'   => 'code',
		's'      => 's',
		'del'    => 's',
	);

	/** A bold line of this length on its own is a heading; a longer one is a sentence. */
	private const HEADING_LENGTH = 90;

	/**
	 * Clean text of a page.
	 *
	 * @param string   $raw   Stored content.
	 * @param string   $title Page title: a heading that repeats it is dropped.
	 * @param string[] $lost      Link addresses that no longer answer, as they are written in the text.
	 */
	public static function html( string $raw, string $title, array $lost = array() ): string {
		$blocks = array();
		$buffer = '';
		self::collect( self::body( wpautop( self::shortcodes( $raw ) ) ), $lost, $blocks, $buffer );
		self::paragraph( $buffer, $blocks );
		return self::sections( $blocks, $title );
	}

	/**
	 * Shortcodes of the removed plugins give way to plain markup; card names stay for their own plugin.
	 *
	 * @param string $raw Stored content.
	 */
	private static function shortcodes( string $raw ): string {
		$raw = (string) preg_replace( '~\[(vc_raw_html|vc_raw_js|caption)\b[^\]]*\].*?\[/\1\]~s', '', $raw );
		$raw = (string) preg_replace( '~\[twitch-status\s+channel="([\w-]+)"\s*\]~', "\n\n<h5>$1</h5>\n\n", $raw );
		$raw = (string) preg_replace( '~\[su_button\s[^\]]*?url="([^"\]]+)"[^\]]*\](.*?)\[/su_button\]~s', "\n\n<a href=\"$1\">$2</a>\n\n", $raw );
		// Composer buttons between the pages of a section repeat its links; the others lead outside.
		$raw = (string) preg_replace( '~\[vc_button\s[^\]]*?title="([^"\]]+)"[^\]]*?href="(?!https?://hs-manacost\.)([^"\]]+)"[^\]]*\]~', "\n\n<a href=\"$2\">$1</a>\n\n", $raw );
		$raw = (string) preg_replace( '~\[su_spoiler\s[^\]]*?title="([^"\]]+)"[^\]]*\]~', "\n\n<h3>$1</h3>\n\n", $raw );
		return (string) preg_replace( '~\[/?(?!hs_card\b)[a-z][a-z0-9_-]*(?:\s[^\]]*)?\]~', "\n\n", $raw );
	}

	/**
	 * Parsed markup.
	 *
	 * @param string $html Markup.
	 */
	public static function body( string $html ): DOMElement {
		$document = new DOMDocument();
		$previous = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="utf-8"?><html><body><div>' . $html . '</div></body></html>', LIBXML_NONET );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		$body = $document->getElementsByTagName( 'body' )->item( 0 );
		return $body instanceof DOMElement ? $body : $document->createElement( 'body' );
	}

	/**
	 * Flatten the tree into blocks. Loose inline content becomes a paragraph.
	 *
	 * @param DOMNode     $element Parsed element.
	 * @param string[]    $lost       Lost addresses.
	 * @param list<array> $blocks Collected blocks.
	 * @param string      $buffer Inline content before the next block.
	 * @phpstan-param list<Block> $blocks
	 */
	private static function collect( DOMNode $element, array $lost, array &$blocks, string &$buffer ): void {
		foreach ( $element->childNodes as $node ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			$tag = $node instanceof DOMElement ? $node->tagName : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( $node instanceof DOMElement && preg_match( '~^h([1-6])$~', $tag, $match ) ) {
				self::paragraph( $buffer, $blocks );
				$text = self::text( $node );
				if ( '' !== $text ) {
					$html = self::inline( $node, $lost );
					// Large type was also used for ordinary lines: a sentence, a line with an address or with a card is not a heading.
					$line     = mb_strlen( $text ) > self::HEADING_LENGTH || str_contains( $text, '[' ) || self::has_link( $node );
					$blocks[] = array(
						'level' => $line ? 0 : (int) $match[1],
						'html'  => $line ? $html : esc_html( rtrim( $text, ': ' ) ),
						'text'  => $text,
					);
				}
			} elseif ( $node instanceof DOMElement && 'p' === $tag ) {
				self::paragraph( $buffer, $blocks );
				self::collect( $node, $lost, $blocks, $buffer );
				self::paragraph( $buffer, $blocks );
			} elseif ( $node instanceof DOMElement && in_array( $tag, array( 'ul', 'ol', 'table', 'blockquote' ), true ) ) {
				self::paragraph( $buffer, $blocks );
				$html = 'table' === $tag ? self::table( $node, $lost ) : self::listing( $node, $lost );
				if ( '' !== $html ) {
					$blocks[] = array(
						'level' => -1,
						'html'  => $html,
						'text'  => '',
					);
				}
			} elseif ( $node instanceof DOMElement && in_array( $tag, array( 'div', 'section', 'article', 'center', 'body' ), true ) ) {
				self::paragraph( $buffer, $blocks );
				self::collect( $node, $lost, $blocks, $buffer );
				self::paragraph( $buffer, $blocks );
			} else {
				$buffer .= self::node( $node, $lost );
			}
		}
	}

	/**
	 * Whether an element leads somewhere, even when the address is lost; bare anchors do not count.
	 *
	 * @param DOMElement $node Element.
	 */
	private static function has_link( DOMElement $node ): bool {
		foreach ( $node->getElementsByTagName( 'a' ) as $link ) {
			if ( $link->hasAttribute( 'href' ) && '' !== self::text( $link ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Close the collected paragraph. A short bold line on its own is a heading of its section.
	 *
	 * @param string      $buffer Inline markup, emptied here.
	 * @param list<array> $blocks Collected blocks.
	 * @phpstan-param list<Block> $blocks
	 */
	private static function paragraph( string &$buffer, array &$blocks ): void {
		$html   = (string) preg_replace( '~^(?:\s|<br>)+|(?:\s|<br>)+$~u', '', $buffer );
		$text   = trim( wp_strip_all_tags( $html ) );
		$buffer = '';
		if ( '' === $text ) {
			return;
		}
		$bold     = preg_match( '~^(?:<strong>[^<]*</strong>\s*)+:?$~u', $html ) && mb_strlen( $text ) <= self::HEADING_LENGTH && ! str_contains( $html, '[' );
		$blocks[] = array(
			'level' => $bold ? 7 : 0,
			'html'  => $bold ? esc_html( rtrim( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ), ': ' ) ) : $html,
			'text'  => $text,
		);
	}

	/**
	 * Markup of the blocks: at most two levels of headings, none with the title of the page.
	 *
	 * @param list<array> $blocks Collected blocks.
	 * @param string      $title  Page title.
	 * @phpstan-param list<Block> $blocks
	 */
	private static function sections( array $blocks, string $title ): string {
		$plain  = static fn( string $text ): string => trim( (string) preg_replace( '~[^\p{L}\p{N}]+~u', ' ', mb_strtolower( $text ) ) );
		$blocks = array_filter( $blocks, static fn( array $block ): bool => $block['level'] <= 0 || $plain( $block['text'] ) !== $plain( $title ) );
		$levels = array_filter( array_column( $blocks, 'level' ), static fn( int $level ): bool => $level > 0 && $level < 7 );
		$top    = array() === $levels ? 7 : min( $levels );
		$html   = '';
		foreach ( $blocks as $block ) {
			if ( $block['level'] <= 0 ) {
				$html .= ( 0 === $block['level'] ? '<p>' . $block['html'] . '</p>' : $block['html'] ) . "\n";
			} else {
				// A bold line stands for a heading of the top level: the old texts mix both on one page.
				$tag   = 7 === $block['level'] || $block['level'] <= $top ? 'h2' : 'h3';
				$html .= '<' . $tag . '>' . $block['html'] . '</' . $tag . ">\n";
			}
		}
		return trim( $html );
	}

	/**
	 * Inline markup of one node.
	 *
	 * @param DOMNode  $node Node.
	 * @param string[] $lost     Lost addresses.
	 */
	private static function node( DOMNode $node, array $lost ): string {
		if ( $node instanceof DOMText ) {
			// Quotes stay: card shortcodes in the text are expanded later.
			return htmlspecialchars( (string) preg_replace( '~[\s\x{00A0}]+~u', ' ', $node->data ), ENT_NOQUOTES, 'UTF-8' );
		}
		if ( ! $node instanceof DOMElement || in_array( $node->tagName, self::DROPPED, true ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			return '';
		}
		$tag = $node->tagName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		if ( 'br' === $tag ) {
			return '<br>';
		}
		if ( in_array( $tag, array( 'ul', 'ol' ), true ) ) {
			return self::listing( $node, $lost );
		}
		$inside = self::inline( $node, $lost );
		if ( '' === trim( wp_strip_all_tags( $inside ) ) ) {
			return '' === $inside ? '' : ' ';
		}
		if ( 'a' === $tag ) {
			return self::link( $node->getAttribute( 'href' ), $inside, $lost );
		}
		$name = self::INLINE[ $tag ] ?? '';
		return '' === $name || str_contains( $inside, '<' . $name . '>' ) ? $inside : '<' . $name . '>' . $inside . '</' . $name . '>';
	}

	/**
	 * Inline markup inside a node.
	 *
	 * @param DOMNode  $element Node.
	 * @param string[] $lost       Lost addresses.
	 */
	private static function inline( DOMNode $element, array $lost ): string {
		$html = '';
		foreach ( $element->childNodes as $node ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			$html .= self::node( $node, $lost );
		}
		return $html;
	}

	/**
	 * A link that leads somewhere; a lost one leaves its text.
	 *
	 * @param string   $href   Stored address.
	 * @param string   $inside Escaped text of the link.
	 * @param string[] $lost       Lost addresses.
	 */
	private static function link( string $href, string $inside, array $lost ): string {
		$href = trim( $href );
		if ( ! preg_match( '~^(?:https?://|/|mailto:|tel:)~i', $href ) || preg_match( '~\.(?:jpe?g|png|gif|webp)$~i', $href ) || in_array( $href, $lost, true ) ) {
			return $inside;
		}
		if ( preg_match( '~^(?:mailto|tel):~i', $href ) ) {
			return '<a href="' . esc_url( $href ) . '">' . $inside . '</a>';
		}
		if ( preg_match( '~^(?:(?:https?:)?//(?:www\.)?hs-manacost\.(?:ru|com)(?=[/?#]|$)|(?=/(?!/)))([^?#]*)(.*)$~is', $href, $own ) ) {
			// A section ends with a slash, a file does not.
			$path = '' === $own[1] ? '/' : $own[1];
			$path = preg_match( '~\.[a-z0-9]{2,5}$~i', $path ) ? $path : user_trailingslashit( $path );
			return '<a href="' . esc_url( home_url( $path . $own[2] ) ) . '">' . $inside . '</a>';
		}
		return '<a href="' . esc_url( $href ) . '" target="_blank" rel="nofollow noopener">' . $inside . '</a>';
	}

	/**
	 * A list or a quote without empty entries.
	 *
	 * @param DOMElement $node Element.
	 * @param string[]   $lost     Lost addresses.
	 */
	private static function listing( DOMElement $node, array $lost ): string {
		$tag = $node->tagName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
		if ( 'blockquote' === $tag ) {
			$html = self::inline( $node, $lost );
			return '' === trim( wp_strip_all_tags( $html ) ) ? '' : '<blockquote><p>' . trim( $html ) . '</p></blockquote>';
		}
		$items = '';
		foreach ( $node->childNodes as $item ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			$html   = $item instanceof DOMElement ? trim( self::inline( $item, $lost ) ) : '';
			$items .= '' === trim( wp_strip_all_tags( $html ) ) ? '' : '<li>' . $html . '</li>';
		}
		return '' === $items ? '' : '<' . $tag . '>' . $items . '</' . $tag . '>';
	}

	/**
	 * A table with rows of text stays a table. One that only placed lists side by side becomes columns.
	 *
	 * @param DOMElement $node Table.
	 * @param string[]   $lost     Lost addresses.
	 */
	private static function table( DOMElement $node, array $lost ): string {
		$columns = array();
		$rows    = '';
		foreach ( self::rows( $node ) as $row ) {
			$cells = '';
			foreach ( $row->childNodes as $cell ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
				if ( ! $cell instanceof DOMElement ) {
					continue;
				}
				$blocks = array();
				$buffer = '';
				self::collect( $cell, $lost, $blocks, $buffer );
				self::paragraph( $buffer, $blocks );
				$html = '';
				foreach ( $blocks as $block ) {
					$html .= $block['level'] > 0 ? '<h3>' . $block['html'] . '</h3>' : ( 0 === $block['level'] ? '<p>' . $block['html'] . '</p>' : $block['html'] );
				}
				$cells .= '<td>' . self::cell( $html ) . '</td>';
				if ( '' !== $html ) {
					$columns[] = $html;
				}
			}
			$rows .= '' === trim( wp_strip_all_tags( $cells ) ) ? '' : '<tr>' . $cells . '</tr>';
		}
		if ( array() === $columns ) {
			return '';
		}
		if ( 1 === count( $columns ) ) {
			return $columns[0];
		}
		$layout = str_contains( $rows, '<ul>' ) || str_contains( $rows, '<ol>' ) || 1 === substr_count( $rows, '<tr>' );
		return $layout
			? '<div class="hs-text-columns"><div>' . implode( '</div><div>', $columns ) . '</div></div>'
			: '<div class="hs-article-component hs-v-table"><table><tbody>' . $rows . '</tbody></table></div>';
	}

	/**
	 * Own rows of a table; a table inside a cell brings its rows with the cell.
	 *
	 * @param DOMElement $table Table.
	 * @return list<DOMElement>
	 */
	private static function rows( DOMElement $table ): array {
		$rows = array();
		foreach ( $table->childNodes as $node ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			$tag = $node instanceof DOMElement ? $node->tagName : ''; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
			if ( $node instanceof DOMElement && 'tr' === $tag ) {
				$rows[] = $node;
			} elseif ( $node instanceof DOMElement && in_array( $tag, array( 'thead', 'tbody', 'tfoot' ), true ) ) {
				array_push( $rows, ...self::rows( $node ) );
			}
		}
		return $rows;
	}

	/**
	 * A cell with one paragraph needs no paragraph.
	 *
	 * @param string $html Cell markup.
	 */
	private static function cell( string $html ): string {
		$single = (string) preg_replace( '~^<(p|h3)>(.*)</\1>$~s', '$2', $html, 1 );
		return str_contains( $single, '<p>' ) || str_contains( $single, '<h3>' ) ? $html : $single;
	}

	/**
	 * The rating of 2018 as one table: it was laid out as sixty beige plates with lost pictures.
	 *
	 * @param string $raw Stored content.
	 */
	public static function rating( string $raw ): string {
		$plates = explode( '<div class="tamlier-feature-margin"', $raw );
		$rows   = array();
		$guides = array();
		foreach ( array_slice( $plates, 1 ) as $plate ) {
			$title = self::body( (string) preg_replace( '~^.*?(<h2\b.*?</h2>).*$~s', '$1', $plate ) );
			$text  = self::text( self::body( '<div' . $plate ) );
			$cells = array( esc_html( self::text( $title ) ) );
			foreach ( array( 'Винрейт: ([\d.]+%)', 'Всего игр: (\d+)', 'Популярность: ?([\d.]+%)', 'Лучший противник: (.+?) \(Винрейт - ([\d.]+%)', 'Худший противник: (.+?) \(Винрейт - ([\d.]+%)' ) as $pattern ) {
				$found   = preg_match( '~' . $pattern . '~u', $text, $match );
				$value   = $found ? $match[1] . ( isset( $match[2] ) ? ', ' . $match[2] : '' ) : '—';
				$cells[] = esc_html( ctype_digit( $value ) ? number_format( (int) $value, 0, '', ' ' ) : str_replace( '.', ',', $value ) );
			}
			$rows[] = '<tr><th scope="row">' . $cells[0] . '</th><td>' . implode( '</td><td>', array_slice( $cells, 1 ) ) . '</td></tr>';
			foreach ( self::body( '<div' . $plate )->getElementsByTagName( 'a' ) as $link ) {
				$href = $link->getAttribute( 'href' );
				if ( ! str_contains( $href, '/top_deck_legend/' ) && '' !== self::text( $link ) ) {
					$guides[ untrailingslashit( $href ) ] = '<li>' . self::link( $href, esc_html( self::text( $link ) ), array() ) . '</li>';
				}
			}
		}
		if ( array() === $rows ) {
			return '';
		}
		$html = '<div class="hs-article-component hs-v-table hs-text-rating"><table><thead><tr><th scope="col">Архетип</th><th scope="col">Винрейт</th><th scope="col">Игр</th><th scope="col">Популярность в классе</th><th scope="col">Лучший противник</th><th scope="col">Худший противник</th></tr></thead><tbody>'
			. implode( '', array_unique( $rows ) ) . '</tbody></table></div>';
		return $html . ( array() === $guides ? '' : '<h2>Гайды 2018 года</h2><ul>' . implode( '', $guides ) . '</ul>' );
	}

	/**
	 * Text of a node on one line.
	 *
	 * @param DOMNode $node Node.
	 */
	public static function text( DOMNode $node ): string {
		return trim( (string) preg_replace( '~[\s\x{00A0}]+~u', ' ', $node->textContent ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
	}
}
