<?php
/**
 * Local HTTP router for the archive shortcode tests.
 *
 * Serves the CAP feed and an oEmbed discovery document. The test binds this
 * process to a non-local address so WordPress's public-URL check can accept it
 * without the request leaving the machine.
 */

$probeLog = getenv( 'RAVE_PROBE_LOG' );
$capFile  = getenv( 'RAVE_CAP_FILE' );
$path     = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );

if ( is_string( $probeLog ) && '' !== $probeLog ) {
	file_put_contents( $probeLog, $path . PHP_EOL, FILE_APPEND );
}

if ( '/cap.xml' === $path ) {
	header( 'Content-Type: application/xml; charset=UTF-8' );
	readfile( $capFile );
	return true;
}

if ( '/health' === $path ) {
	header( 'Content-Type: text/plain; charset=UTF-8' );
	echo 'local-embed-probe';
	return true;
}

if ( str_starts_with( $path, '/embed/' ) ) {
	$provider = 'http://embed-probe.test:8080/oembed?target=' . rawurlencode( $path );
	header( 'Content-Type: text/html; charset=UTF-8' );
	echo '<!DOCTYPE html><html><head><link rel="alternate" type="application/json+oembed" href="'
		. htmlspecialchars( $provider, ENT_QUOTES )
		. '" /></head><body>embed</body></html>';
	return true;
}

if ( '/oembed' === $path ) {
	header( 'Content-Type: application/json; charset=UTF-8' );
	echo json_encode(
		array(
			'version' => '1.0',
			'type'    => 'rich',
			'width'   => 400,
			'height'  => 300,
			'title'   => 'Probe',
			'html'    => '<blockquote>RAVE_EMBED_MARKER</blockquote><iframe src="http://embed-probe.test:8080/frame" width="400" height="300"></iframe>',
		)
	);
	return true;
}

http_response_code( 404 );
echo 'missing';
return true;
