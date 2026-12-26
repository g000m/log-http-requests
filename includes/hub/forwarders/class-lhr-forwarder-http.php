<?php
/**
 * Generic HTTP/JSON forwarder: {"site": ..., "entries": [...]}.
 *
 * Point it at anything that takes JSON, including a Cloudflare Worker that
 * fans out to other services or writes to R2/D1.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Generic JSON sink.
 */
class LHR_Forwarder_Http extends LHR_Forwarder {

	/**
	 * Type slug.
	 *
	 * @return string
	 */
	public static function type() {
		return 'http';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public static function label() {
		return __( 'Generic HTTP (JSON)', 'log-http-requests' );
	}

	/**
	 * Build the request.
	 *
	 * @param array[] $entries Entries.
	 * @return array
	 */
	protected function build( array $entries ) {
		$body    = (string) wp_json_encode(
			array(
				'site'    => wp_parse_url( home_url(), PHP_URL_HOST ),
				'entries' => $entries,
			)
		);
		$headers = array();
		if ( '' !== $this->token() ) {
			$headers['Authorization'] = 'Bearer ' . $this->token();
		}
		if ( ! empty( $this->config['secret'] ) ) {
			$headers['X-LHR-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, (string) $this->config['secret'] );
		}
		return array(
			'url'     => $this->url(),
			'body'    => $body,
			'headers' => $headers,
		);
	}
}
