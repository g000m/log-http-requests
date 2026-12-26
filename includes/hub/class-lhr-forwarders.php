<?php
/**
 * Forwarding pipeline: batches new entries to each configured sink.
 *
 * Config (lhr_forwarders option, Hub tab):
 *   [ { "id": "loki", "type": "loki", "url": "https://...", "token": "...",
 *       "filter": "-context:cli level:warning", "batch": 100,
 *       "bodies": false, "enabled": true } ]
 *
 * Each forwarder keeps its own cursor (last id sent), so sinks don't block
 * each other and a failing sink catches up after backoff. Runs from the hub
 * worker (cron or Action Scheduler), never on the request path.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Forwarder registry and worker.
 */
class LHR_Forwarders {

	const OPTION = 'lhr_forwarders';

	/**
	 * Type slug => class.
	 *
	 * @return string[]
	 */
	public static function types() {
		return (array) apply_filters(
			'lhr_forwarder_types',
			array(
				'http'        => 'LHR_Forwarder_Http',
				'loki'        => 'LHR_Forwarder_Loki',
				'datadog'     => 'LHR_Forwarder_Datadog',
				'betterstack' => 'LHR_Forwarder_Betterstack',
			)
		);
	}

	/**
	 * Configured forwarders.
	 *
	 * @return array[]
	 */
	public static function all() {
		$list = get_option( self::OPTION, array() );
		return is_array( $list ) ? $list : array();
	}

	/**
	 * Check and normalize one forwarder.
	 *
	 * @param array $config Raw config.
	 * @return array|WP_Error
	 */
	public static function validate( array $config ) {
		$id    = isset( $config['id'] ) ? sanitize_key( $config['id'] ) : '';
		$types = self::types();
		if ( '' === $id ) {
			return new WP_Error( 'lhr_fwd_id', __( 'Every forwarder needs an id.', 'log-http-requests' ) );
		}
		if ( empty( $config['type'] ) || ! isset( $types[ $config['type'] ] ) ) {
			/* translators: 1: forwarder id, 2: list of types */
			return new WP_Error( 'lhr_fwd_type', sprintf( __( 'Forwarder "%1$s": type must be one of %2$s.', 'log-http-requests' ), $id, implode( ', ', array_keys( $types ) ) ) );
		}
		$class = $types[ $config['type'] ];
		$url   = ! empty( $config['url'] ) ? (string) $config['url'] : $class::default_url();
		if ( ! preg_match( '#^https?://[^/\s]+#i', $url ) ) {
			/* translators: %s: forwarder id */
			return new WP_Error( 'lhr_fwd_url', sprintf( __( 'Forwarder "%s" needs an http(s) url.', 'log-http-requests' ), $id ) );
		}

		return array_merge(
			$config,
			array(
				'id'      => $id,
				'type'    => $config['type'],
				'url'     => esc_url_raw( $url ),
				'filter'  => isset( $config['filter'] ) ? sanitize_text_field( $config['filter'] ) : '',
				'batch'   => min( 500, max( 1, absint( $config['batch'] ?? 100 ) ) ),
				'bodies'  => ! empty( $config['bodies'] ),
				'enabled' => ! isset( $config['enabled'] ) || (bool) $config['enabled'],
			)
		);
	}

	/**
	 * Forwarder object for a config.
	 *
	 * @param array $config Validated config.
	 * @return LHR_Forwarder
	 */
	public static function make( array $config ) {
		$class = self::types()[ $config['type'] ];
		return new $class( $config );
	}

	/**
	 * Per-forwarder state: cursor, last result, backoff.
	 *
	 * @param string $id Forwarder id.
	 * @return array
	 */
	public static function state( $id ) {
		$state = get_option( 'lhr_fwd_state_' . $id, array() );
		return wp_parse_args(
			is_array( $state ) ? $state : array(),
			array(
				'cursor'     => null,
				'sent'       => 0,
				'last_ok'    => 0,
				'last_error' => '',
				'failures'   => 0,
				'retry_at'   => 0,
			)
		);
	}

	/**
	 * Send one batch per forwarder.
	 *
	 * @return array Results keyed by forwarder id.
	 */
	public static function process() {
		$store   = LHR_Store::instance();
		$results = array();

		foreach ( self::all() as $config ) {
			$config = self::validate( (array) $config );
			if ( is_wp_error( $config ) || ! $config['enabled'] ) {
				continue;
			}

			$id    = $config['id'];
			$state = self::state( $id );

			// New forwarders start at the current end of the log unless backfill is on.
			if ( null === $state['cursor'] ) {
				$state['cursor'] = empty( $config['backfill'] ) ? $store->max_id() : 0;
				update_option( 'lhr_fwd_state_' . $id, $state, false );
			}

			if ( $state['retry_at'] > time() ) {
				$results[ $id ] = 'backoff';
				continue;
			}

			$rows = $store->after( (int) $state['cursor'], $config['batch'], $config['filter'] );
			if ( ! $rows ) {
				$results[ $id ] = 0;
				continue;
			}

			$entries = array();
			foreach ( $rows as $row ) {
				$entries[] = $store->export( $row, $config['bodies'] );
			}

			$sent = self::make( $config )->send( $entries );
			if ( true === $sent ) {
				$state['cursor']   = (int) end( $rows )['id'];
				$state['sent']    += count( $entries );
				$state['last_ok']  = time();
				$state['failures'] = 0;
				$state['retry_at'] = 0;
				$results[ $id ]    = count( $entries );
			} else {
				++$state['failures'];
				$state['last_error'] = substr( $sent->get_error_message(), 0, 300 );
				// 1, 2, 4 ... up to 30 minutes.
				$state['retry_at'] = time() + min( 1800, 60 * ( 2 ** ( $state['failures'] - 1 ) ) );
				$results[ $id ]    = $sent->get_error_message();
			}
			update_option( 'lhr_fwd_state_' . $id, $state, false );
		}

		return $results;
	}
}
