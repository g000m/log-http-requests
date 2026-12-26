<?php
/**
 * Plugin Name: Demo CRM Sync (test traffic)
 * Description: Makes outgoing requests for the log hub demo. Local test only.
 */
function demo_crm_sync() {
	$h = array( 'X-Api-Key' => 'demo-key-123', 'Accept' => 'application/json' );
	wp_remote_get( 'http://localhost:9000/ok?page=1&per_page=50', array( 'headers' => $h ) );
	wp_remote_get( 'http://localhost:9000/rate', array( 'headers' => $h ) );
	wp_remote_post( 'http://localhost:9000/echo', array( 'headers' => $h, 'body' => wp_json_encode( array( 'contact' => 42 ) ) ) );
	wp_remote_get( 'https://telemetry.vendor.test/ping?site=demo' );
	wp_remote_get( 'https://api.crm.test/v1/contacts?updated_since=2026-12-01' );
	wp_remote_post( 'https://api.payments.test/v1/charge', array( 'body' => array( 'amount' => 1200 ) ) );
	wp_remote_get( 'http://localhost:9000/flags' );
	wp_remote_get( 'http://localhost:9000/slow' );
	wp_remote_get( 'http://localhost:9000/500' );
}
add_action( 'template_redirect', function () {
	if ( isset( $_GET['demo_sync'] ) ) { demo_crm_sync(); }
} );
add_action( 'admin_init', function () {
	if ( isset( $_GET['demo_sync'] ) ) { wp_remote_get( 'http://localhost:9000/ok?from=admin' ); }
} );
