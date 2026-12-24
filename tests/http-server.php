<?php
/** Kleiner Server für integration.php: r = weiterleiten, n = Bytes, z = wie oft komprimiert. */
if ( isset( $_GET['r'] ) ) {
	header( 'Location: /' );
	http_response_code( 302 );
	return;
}
$body = str_repeat( 'A', (int) $_GET['n'] );
$zip  = isset( $_GET['z'] ) ? (int) $_GET['z'] : 0;
for ( $i = 0; $i < $zip; $i++ ) {
	$body = gzencode( $body );
}
if ( $zip ) {
	header( 'Content-Encoding: gzip' );
}
echo $body;
