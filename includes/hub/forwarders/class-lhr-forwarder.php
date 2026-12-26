<?php
/**
 * Base class for log forwarders (aggregator sinks).
 *
 * A forwarder turns a batch of exported entries into one HTTP request.
 * Subclasses only build the request; batching, cursors, filtering and
 * backoff live in LHR_Forwarders.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Forwarder base.
 */
abstract class LHR_Forwarder {

	/**
	 * Validated config.
	 *
	 * @var array
	 */
	protected $config;

	/**
	 * Constructor.
	 *
	 * @param array $config Config from the lhr_forwarders option.
	 */
	public function __construct( array $config ) {
		$this->config = $config;
	}

	/**
	 * Type slug, e.g. "http".
	 *
	 * @return string
	 */
	abstract public static function type();

	/**
	 * Human label.
	 *
	 * @return string
	 */
	abstract public static function label();

	/**
	 * Default endpoint, if the service has one.
	 *
	 * @return string
	 */
	public static function default_url() {
		return '';
	}

	/**
	 * Build the request for a batch.
	 *
	 * @param array[] $entries Exported entries (LHR_Store::export()).
	 * @return array{url: string, body: string, headers: array}
	 */
	abstract protected function build( array $entries );

	/**
	 * Send a batch.
	 *
	 * @param array[] $entries Exported entries.
	 * @return true|WP_Error
	 */
	public function send( array $entries ) {
		$request = $this->build( $entries );
		$headers = array_merge(
			array(
				'Content-Type' => 'application/json',
				'User-Agent'   => 'LogHTTPRequests-Hub/' . LHR_VERSION,
			),
			$request['headers']
		);
		return LHR_Hub::post( $request['url'], $request['body'], $headers );
	}

	/**
	 * Configured URL, or the service default.
	 *
	 * @return string
	 */
	protected function url() {
		return ! empty( $this->config['url'] ) ? (string) $this->config['url'] : static::default_url();
	}

	/**
	 * Configured token.
	 *
	 * @return string
	 */
	protected function token() {
		return (string) ( $this->config['token'] ?? '' );
	}
}
