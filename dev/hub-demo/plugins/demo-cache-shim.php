<?php
/**
 * Plugin Name: Demo Cache Shim (short-circuits requests)
 * Description: Answers requests to cache.local.test from a fake cache via pre_http_request. Local test only.
 */
add_filter( 'pre_http_request', function ( $pre, $args, $url ) {
	if ( false === $pre && 'cache.local.test' === wp_parse_url( $url, PHP_URL_HOST ) ) {
		return array( 'headers' => array(), 'body' => '{"cached":true}', 'response' => array( 'code' => 200, 'message' => 'OK' ), 'cookies' => array(), 'filename' => null );
	}
	return $pre;
}, 10, 3 );
add_action( 'template_redirect', function () {
	if ( isset( $_GET['demo_sync'] ) ) { wp_remote_get( 'http://cache.local.test/feed' ); }
} );
