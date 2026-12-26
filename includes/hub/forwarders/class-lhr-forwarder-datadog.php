<?php
/**
 * Datadog Logs intake v2. Token is the API key; url picks the site
 * (default US1).
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Datadog sink.
 */
class LHR_Forwarder_Datadog extends LHR_Forwarder {

	/**
	 * Type slug.
	 *
	 * @return string
	 */
	public static function type() {
		return 'datadog';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public static function label() {
		return __( 'Datadog Logs', 'log-http-requests' );
	}

	/**
	 * Default endpoint.
	 *
	 * @return string
	 */
	public static function default_url() {
		return 'https://http-intake.logs.datadoghq.com/api/v2/logs';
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
			$logs[] = array_merge(
				$entry,
				array(
					'ddsource' => 'wordpress',
					'service'  => (string) ( $this->config['service'] ?? 'wordpress' ),
					'hostname' => (string) $entry['site'],
					'status'   => (string) $entry['level'],
					'ddtags'   => 'source:' . $entry['source'],
				)
			);
		}
		return array(
			'url'     => $this->url(),
			'body'    => (string) wp_json_encode( $logs ),
			'headers' => array( 'DD-API-KEY' => $this->token() ),
		);
	}
}
