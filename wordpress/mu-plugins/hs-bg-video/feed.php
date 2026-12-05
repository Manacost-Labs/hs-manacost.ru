<?php
/**
 * Battlegrounds videos: reading the channel feed into compact video records.
 *
 * @package HSManacost
 */

defined( 'ABSPATH' ) || exit;

/**
 * Pure functions: the YouTube Atom feed of the channel's long videos in, stored records out.
 * Nothing here makes a request or touches WordPress state.
 */
final class HS_BG_Video_Feed {

	/** Long videos of the Manacost channel: the uploads playlist without Shorts and live streams. */
	public const CHANNEL_ID = 'UC4lGxBUu6EoVtzeE1q2lI1g';
	public const FEED_URL   = 'https://www.youtube.com/feeds/videos.xml?playlist_id=UULF4lGxBUu6EoVtzeE1q2lI1g';
	public const CHANNEL    = 'https://www.youtube.com/@ManacostRu';

	/** The feed lists this many newest videos; a shorter list is the whole channel. */
	public const FEED_SIZE = 15;

	private const ID_PATTERN   = '/^[A-Za-z0-9_-]{11}$/D';
	private const TOPIC        = '/пол(?:е|я|ей|ям|ями|ях)\s+сражени|полясражений|battlegrounds/iu';
	private const MAX_CHAPTERS = 40;
	private const MAX_TEXT     = 1200;

	/**
	 * Videos of a feed document, newest first, or null when it is not a channel feed.
	 *
	 * @param string $xml Feed body.
	 * @return list<array{id: string, title: string, description: string, published: int, views: int}>|null
	 */
	public static function parse( string $xml ): ?array {
		if ( '' === trim( $xml ) || str_contains( $xml, '<!DOCTYPE' ) ) {
			return null;
		}
		$previous = libxml_use_internal_errors( true );
		$document = simplexml_load_string( $xml, 'SimpleXMLElement', LIBXML_NONET | LIBXML_NOCDATA );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );
		if ( false === $document || 'feed' !== $document->getName() ) {
			return null;
		}
		$videos = array();
		foreach ( $document->children( 'http://www.w3.org/2005/Atom' )->entry as $entry ) {
			$yt        = $entry->children( 'http://www.youtube.com/xml/schemas/2015' );
			$group     = $entry->children( 'http://search.yahoo.com/mrss/' )->group;
			$id        = trim( (string) $yt->videoId ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- feed element name.
			$published = strtotime( (string) $entry->published );
			if ( 1 !== preg_match( self::ID_PATTERN, $id ) || false === $published ) {
				continue;
			}
			$views = 0;
			if ( null !== $group ) {
				$statistics = $group->children( 'http://search.yahoo.com/mrss/' )->community->statistics;
				$views      = null === $statistics ? 0 : (int) $statistics->attributes()->views;
			}
			$videos[] = array(
				'id'          => $id,
				'title'       => trim( (string) $entry->title ),
				'description' => null === $group ? '' : (string) $group->children( 'http://search.yahoo.com/mrss/' )->description,
				'published'   => $published,
				'views'       => max( 0, $views ),
			);
		}
		usort( $videos, static fn( array $a, array $b ): int => $b['published'] <=> $a['published'] );
		return $videos;
	}

	/**
	 * Whether a video is about Battlegrounds: the title or description names the mode.
	 *
	 * @param array{title: string, description: string} $video Parsed video.
	 */
	public static function is_battlegrounds( array $video ): bool {
		return 1 === preg_match( self::TOPIC, $video['title'] . "\n" . $video['description'] );
	}

	/**
	 * Stored record of a parsed video.
	 *
	 * @param array{id: string, title: string, description: string, published: int, views: int} $video Parsed video.
	 * @return array{id: string, title: string, published: int, views: int, summary: string, chapters: list<array{at: int, label: string}>, original: array{author: string, url: string}}
	 */
	public static function record( array $video ): array {
		return array(
			'id'        => $video['id'],
			'title'     => self::clean_title( $video['title'] ),
			'published' => $video['published'],
			'views'     => $video['views'],
			'summary'   => self::summary( $video['description'] ),
			'chapters'  => self::chapters( $video['description'] ),
			'original'  => self::original( $video['description'] ),
		);
	}

	/**
	 * Title without hashtags.
	 *
	 * @param string $title Video title.
	 */
	public static function clean_title( string $title ): string {
		$title = (string) preg_replace( '/(?:^|\s)#[\p{L}\p{N}_]+/u', ' ', $title );
		$title = (string) preg_replace( '/\s+/u', ' ', $title );
		// The whole page is about the mode: a trailing «| Поля сражений» adds nothing. A plain hyphen
		// counts only with spaces around it («Анти-поля сражений» stays), and a title is never emptied.
		$short = (string) preg_replace( '/(?:\s*[|—–]|\s+-)\s*(?:hearthstone\s+)?пол[яе]\s+сражений\s*$/iu', '', $title );
		$title = '' === trim( $short, " \t\n\r" ) ? $title : $short;
		// A Unicode-aware trim: trim() strips bytes and would cut «р» (D1 80) after an em dash (E2 80 94).
		return mb_substr( (string) preg_replace( '/^[\s\x{00A0}|—–-]+|[\s\x{00A0}|—–-]+$/u', '', $title ), 0, 200 );
	}

	/**
	 * First paragraph of the description, without links.
	 *
	 * @param string $description Video description.
	 */
	public static function summary( string $description ): string {
		$paragraph = preg_split( '/\R\s*\R/u', trim( $description ) )[0] ?? '';
		if ( 1 === preg_match( '#https?://#i', $paragraph ) || 1 === preg_match( '/^(?:\d{1,2}:)?\d{1,2}:\d{2}\s/u', $paragraph ) ) {
			return '';
		}
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $paragraph ) );
		if ( mb_strlen( $text ) <= self::MAX_TEXT ) {
			return $text;
		}
		$cut = mb_substr( $text, 0, self::MAX_TEXT );
		$end = mb_strrpos( $cut, ' ' );
		return (string) preg_replace( '/[\s,.;:—–-]+$/u', '', false === $end ? $cut : mb_substr( $cut, 0, $end ) ) . '…';
	}

	/**
	 * Chapters from «00:00 — Label» lines; YouTube needs at least two, starting at zero.
	 *
	 * @param string $description Video description.
	 * @return list<array{at: int, label: string}>
	 */
	public static function chapters( string $description ): array {
		$chapters = array();
		foreach ( self::lines( $description ) as $line ) {
			if ( 1 !== preg_match( '/^\s*(?:(\d{1,2}):)?([0-5]?\d):([0-5]\d)\s*[—–-]\s*(\S.*)$/u', $line, $match ) ) {
				continue;
			}
			$at    = (int) $match[1] * 3600 + (int) $match[2] * 60 + (int) $match[3];
			$label = mb_substr( trim( $match[4] ), 0, 120 );
			if ( array() !== $chapters && $at <= end( $chapters )['at'] ) {
				continue;
			}
			$chapters[] = array(
				'at'    => $at,
				'label' => $label,
			);
			if ( count( $chapters ) >= self::MAX_CHAPTERS ) {
				break;
			}
		}
		return count( $chapters ) >= 2 && 0 === $chapters[0]['at'] ? $chapters : array();
	}

	/**
	 * Author and link of the original video of a dub: «Оригинальный разбор — Name:» and «Оригинал видео — URL».
	 *
	 * @param string $description Video description.
	 * @return array{author: string, url: string}
	 */
	public static function original( string $description ): array {
		$author = '';
		$url    = '';
		foreach ( self::lines( $description ) as $line ) {
			if ( '' === $url && 1 === preg_match( '#^\s*Оригинал видео\s*[—–-]\s*(https://(?:www\.)?youtube\.com/watch\?v=[A-Za-z0-9_-]{11})\s*$#u', $line, $match ) ) {
				$url = $match[1];
			} elseif ( '' === $author && 1 === preg_match( '/^\s*Оригинальн\p{L}+\s+\p{L}+\s*[—–-]\s*([^:\/]{2,60}?):?\s*$/u', $line, $match ) ) {
				$author = trim( $match[1] );
			}
		}
		return array(
			'author' => $author,
			'url'    => $url,
		);
	}

	/**
	 * Merge a fresh feed reading into the stored videos.
	 *
	 * Records of videos that were listed are refreshed. A reading covers the time from its oldest
	 * entry on; a stored video inside that window but missing from three readings in a row was
	 * deleted or hidden on YouTube and is dropped. Older videos are never judged by a reading, so a
	 * short or glitchy reading cannot delete the archive.
	 *
	 * @param list<array<string, mixed>>                                                              $stored Stored videos.
	 * @param list<array{id: string, title: string, description: string, published: int, views: int}> $fresh  Every video of the reading, newest first.
	 * @return array{videos: list<array<string, mixed>>, added: int, removed: int, changed: bool}
	 */
	public static function merge( array $stored, array $fresh ): array {
		$listed = array();
		foreach ( $fresh as $video ) {
			$listed[ $video['id'] ] = $video;
		}
		$since   = array() === $fresh ? PHP_INT_MAX : min( array_column( $fresh, 'published' ) );
		$videos  = array();
		$added   = 0;
		$removed = 0;
		$changed = false;
		foreach ( $stored as $video ) {
			$id = (string) $video['id'];
			if ( isset( $listed[ $id ] ) ) {
				$reading = $listed[ $id ];
				unset( $listed[ $id ] );
				if ( ! self::is_battlegrounds( $reading ) ) {
					// The video was retitled away from Battlegrounds.
					$changed = true;
					++$removed;
					continue;
				}
				$record = self::record( $reading );
				foreach ( array( 'title', 'summary', 'chapters', 'original', 'published' ) as $key ) {
					$changed = $changed || ( $video[ $key ] ?? null ) !== $record[ $key ];
				}
				$videos[] = array_merge( $video, $record, array( 'missing' => 0 ) );
				continue;
			}
			if ( (int) $video['published'] < $since ) {
				$video['missing'] = 0;
				$videos[]         = $video;
				continue;
			}
			$video['missing'] = (int) ( $video['missing'] ?? 0 ) + 1;
			if ( $video['missing'] >= 3 ) {
				$changed = true;
				++$removed;
				continue;
			}
			$videos[] = $video;
		}
		foreach ( $listed as $video ) {
			if ( ! self::is_battlegrounds( $video ) ) {
				continue;
			}
			$videos[] = array_merge(
				self::record( $video ),
				array(
					'thumb'   => array(),
					'missing' => 0,
				)
			);
			++$added;
			$changed = true;
		}
		usort( $videos, static fn( array $a, array $b ): int => (int) $b['published'] <=> (int) $a['published'] );
		return array(
			'videos'  => $videos,
			'added'   => $added,
			'removed' => $removed,
			'changed' => $changed,
		);
	}

	/**
	 * Stored record with the expected shape, or null when it cannot be a video.
	 *
	 * @param mixed $video Stored value.
	 * @return array{id: string, title: string, published: int, views: int, summary: string, chapters: list<array{at: int, label: string}>, original: array{author: string, url: string}, thumb: array<string, mixed>, thumb_attempts: int, thumb_retry: int, missing: int}|null
	 */
	public static function normalize( $video ): ?array {
		if ( ! is_array( $video ) || ! is_string( $video['id'] ?? null ) || 1 !== preg_match( self::ID_PATTERN, $video['id'] ) ) {
			return null;
		}
		return array(
			'id'             => $video['id'],
			'title'          => self::text( $video['title'] ?? null ),
			'published'      => self::number( $video['published'] ?? null ),
			'views'          => self::number( $video['views'] ?? null ),
			'summary'        => self::text( $video['summary'] ?? null ),
			'chapters'       => self::stored_chapters( $video['chapters'] ?? null ),
			'original'       => self::stored_original( $video['original'] ?? null ),
			'thumb'          => self::stored_thumb( $video['thumb'] ?? null ),
			'thumb_attempts' => self::number( $video['thumb_attempts'] ?? null ),
			'thumb_retry'    => self::number( $video['thumb_retry'] ?? null ),
			'missing'        => self::number( $video['missing'] ?? null ),
		);
	}

	/**
	 * Valid stored chapters.
	 *
	 * @param mixed $chapters Stored value.
	 * @return list<array{at: int, label: string}>
	 */
	private static function stored_chapters( $chapters ): array {
		$valid = array();
		foreach ( is_array( $chapters ) ? $chapters : array() as $chapter ) {
			if ( is_array( $chapter ) && is_int( $chapter['at'] ?? null ) && is_string( $chapter['label'] ?? null ) ) {
				$valid[] = array(
					'at'    => $chapter['at'],
					'label' => $chapter['label'],
				);
			}
		}
		return $valid;
	}

	/**
	 * Stored credits of the original video.
	 *
	 * @param mixed $original Stored value.
	 * @return array{author: string, url: string}
	 */
	private static function stored_original( $original ): array {
		$original = is_array( $original ) ? $original : array();
		return array(
			'author' => self::text( $original['author'] ?? null ),
			'url'    => self::text( $original['url'] ?? null ),
		);
	}

	/**
	 * Valid stored cover, or an empty array.
	 *
	 * @param mixed $thumb Stored value.
	 * @return array<string, mixed>
	 */
	private static function stored_thumb( $thumb ): array {
		if ( ! is_array( $thumb ) || ! is_string( $thumb['name'] ?? null ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{11}-[0-9a-f]{10}$/D', $thumb['name'] ) ) {
			return array();
		}
		$widths = array_values( array_intersect( array_map( 'intval', is_array( $thumb['widths'] ?? null ) ? $thumb['widths'] : array() ), HS_BG_Video_Thumbs::WIDTHS ) );
		if ( array() === $widths ) {
			return array();
		}
		return array(
			'name'   => $thumb['name'],
			'ext'    => 'jpg' === ( $thumb['ext'] ?? '' ) ? 'jpg' : 'webp',
			'widths' => $widths,
			'source' => self::text( $thumb['source'] ?? null ),
			'at'     => self::number( $thumb['at'] ?? null ),
		);
	}

	/**
	 * Stored string or ''.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function text( $value ): string {
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Stored integer or 0.
	 *
	 * @param mixed $value Stored value.
	 */
	private static function number( $value ): int {
		return is_int( $value ) ? $value : 0;
	}

	/**
	 * Lines of a description.
	 *
	 * @param string $description Video description.
	 * @return list<string>
	 */
	private static function lines( string $description ): array {
		$lines = preg_split( '/\R/u', $description );
		return false === $lines ? array() : $lines;
	}
}
