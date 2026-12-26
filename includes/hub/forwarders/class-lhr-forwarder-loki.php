<?php
/**
 * Grafana Loki push API (/loki/api/v1/push). Streams are labeled by job,
 * site, source and level; each line is the exported entry as JSON.
 *
 * Token: "user:password" for basic auth (Grafana Cloud), or a bearer token.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Loki sink.
 */
class LHR_Forwarder_Loki extends LHR_Forwarder {

	/**
	 * Type slug.
	 *
	 * @return string
	 */
	public static function type() {
		return 'loki';
	}

	/**
	 * Label.
	 *
	 * @return string
	 */
	public static function label() {
		return __( 'Grafana Loki', 'log-http-requests' );
	}

	/**
	 * Build the request.
	 *
	 * @param array[] $entries Entries.
	 * @return array
	 */
	protected function build( array $entries ) {
		$streams = array();
		foreach ( $entries as $entry ) {
			$labels = array(
				'job'    => 'wordpress',
				'site'   => (string) $entry['site'],
				'source' => (string) $entry['source'],
				'level'  => (string) $entry['level'],
			);
			$key    = implode( '|', $labels );
			if ( ! isset( $streams[ $key ] ) ) {
				$streams[ $key ] = array(
					'stream' => $labels,
					'values' => array(),
				);
			}
			$ns                          = (string) strtotime( $entry['time'] ) . '000000000';
			$streams[ $key ]['values'][] = array( $ns, (string) wp_json_encode( $entry ) );
		}

		$headers = array();
		$token   = $this->token();
		if ( false !== strpos( $token, ':' ) ) {
			$headers['Authorization'] = 'Basic ' . base64_encode( $token ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- HTTP basic auth.
		} elseif ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		if ( ! empty( $this->config['tenant'] ) ) {
			$headers['X-Scope-OrgID'] = (string) $this->config['tenant'];
		}

		return array(
			'url'     => rtrim( $this->url(), '/' ) . ( false === strpos( $this->url(), '/loki/api/v1/push' ) ? '/loki/api/v1/push' : '' ),
			'body'    => (string) wp_json_encode( array( 'streams' => array_values( $streams ) ) ),
			'headers' => $headers,
		);
	}
}
