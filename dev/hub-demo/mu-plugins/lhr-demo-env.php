<?php
// Demo only: let hub deliveries reach the local mock aggregator on port 9100.
add_filter( 'http_allowed_safe_ports', function ( $ports ) { $ports[] = 9100; return $ports; } );
// Demo only: the mock aggregator is on localhost, which wp_safe_remote_post blocks by default.
add_filter( 'http_request_host_is_external', function ( $external, $host ) { return 'localhost' === $host ? true : $external; }, 10, 2 );
// Demo only: a code-defined rule, to show rules from the lhr_rules filter.
add_filter( 'lhr_rules', function ( $rules ) {
	$rules[] = array( 'id' => 'tag-updater', 'description' => 'Tag fork update checks', 'match' => array( 'host' => 'github.com', 'caller' => 'plugin:log-http-requests' ), 'action' => 'tag' );
	return $rules;
} );
