<?php
/**
 * Integration fixture: a small stand-in for the four videos, which are uploaded to the live site apart from the code.
 *
 * @package HSManacost
 */

$folder = wp_get_upload_dir()['basedir'] . '/' . HS_Site_Trailer::FOLDER;
wp_mkdir_p( $folder );
foreach ( HS_Site_Trailer::FILES as $files ) {
	foreach ( $files as $file ) {
		copy( '/var/www/html/.integration/site-trailer-film.webm', "$folder/$file" );
	}
}
delete_option( HS_Site_Trailer::DISABLE_OPTION );
echo wp_json_encode( HS_Site_Trailer::FILES );
