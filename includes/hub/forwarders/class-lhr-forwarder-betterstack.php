<?php
/**
 * Better Stack (Logtail) HTTP source. Token is the source token; url is the
 * ingesting host shown on the source page.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Better Stack sink.
 */
class LHR_Forwarder_Betterstack extends LHR_Forwarder {

	/**
	 * Type slug.
	 *
	 * @return string
	 */
	public static function type() {
		return 'betterstack';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public static function label() {
		return __( 'Better Stack', 'log-http-requests' );
	}

	/**
	 * Default endpoint.
	 *
	 * @return string
	 */
	public static function default_url() {
		return 'https://in.logs.betterstack.com';
	}

	/**
	 * Build the request.
	 *
	 * @param array[] $entries Entries.
	 * @return array
	 */
	protected function build( array $entries ) {
		$logs = array();
		foreach ( $entries as $entry ) {
			$logs[] = array_merge( array( 'dt' => $entry['time'] ), $entry );
		}
		return array(
			'url'     => $this->url(),
			'body'    => (string) wp_json_encode( $logs ),
			'headers' => array( 'Authorization' => 'Bearer ' . $this->token() ),
		);
	}
}
