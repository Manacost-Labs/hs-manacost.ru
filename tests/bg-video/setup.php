<?php
/**
 * Integration fixture: the real import job against a copy of the channel feed and generated covers.
 *
 * Runs through `wp eval-file` inside the disposable integration WordPress. YouTube is answered by
 * pre_http_request, so the job, the image editor and the uploads directory are the real ones.
 *
 * @package HSManacost
 */

$fixtures = '/var/www/html/.integration/bg-video';
$feed_xml = (string) file_get_contents( $fixtures . '/feed.xml' );

$cover = static function ( string $id ): string {
	$image = imagecreatetruecolor( 1280, 720 );
	$hue   = 'YnfRZP5tvXY' === $id ? array( 22, 74, 104 ) : array( 92, 46, 112 );
	for ( $row = 0; $row < 720; $row += 8 ) {
		$shade = (int) ( $row / 720 * 90 );
		imagefilledrectangle( $image, 0, $row, 1279, $row + 7, imagecolorallocate( $image, min( 255, $hue[0] + $shade ), min( 255, $hue[1] + $shade ), min( 255, $hue[2] + $shade ) ) );
	}
	imagefilledellipse( $image, 960, 360, 420, 420, imagecolorallocate( $image, 224, 189, 110 ) );
	ob_start();
	imagejpeg( $image, null, 82 );
	return (string) ob_get_clean();
};

$requests = array();
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( $feed_xml, $cover, &$requests ) {
		$requests[] = $url;
		if ( HS_BG_Video_Feed::FEED_URL === $url ) {
			return array(
				'headers'  => array( 'content-type' => 'application/atom+xml' ),
				'body'     => $feed_xml,
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		if ( 1 === preg_match( '#^https://i\.ytimg\.com/vi/([A-Za-z0-9_-]{11})/maxresdefault\.jpg$#', $url, $match ) ) {
			return array(
				'headers'  => array( 'content-type' => 'image/jpeg' ),
				'body'     => $cover( $match[1] ),
				'response' => array(
					'code'    => 200,
					'message' => 'OK',
				),
				'cookies'  => array(),
				'filename' => null,
			);
		}
		return new WP_Error( 'http_request_blocked', 'No network in the integration fixture.' );
	},
	10,
	3
);

delete_option( HS_BG_Video_Page::DISABLE_OPTION );
delete_option( HS_BG_Video_Sync::OPTION );
$stats  = HS_BG_Video_Sync::run();
$videos = HS_BG_Video_Sync::feed()['videos'];

echo wp_json_encode(
	array(
		'stats'    => $stats,
		'videos'   => array_column( $videos, 'id' ),
		'thumbs'   => array_map( static fn( array $video ): array => $video['thumb'], $videos ),
		'chapters' => array_map( static fn( array $video ): int => count( $video['chapters'] ), $videos ),
		'requests' => $requests,
		'url'      => HS_BG_Video_Page::url(),
	)
);
