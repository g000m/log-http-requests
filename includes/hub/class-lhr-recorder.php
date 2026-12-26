<?php
/**
 * Records WP HTTP API requests, including ones another plugin short-circuits.
 *
 * Hook order inside WP_Http::request():
 *   http_request_args  PHP_INT_MIN  assign an id, note caller/context/page
 *   http_request_args  PHP_INT_MAX  start this request's timer
 *   pre_http_request   PHP_INT_MAX  a non-false value means someone answered
 *                                   without a network call: log it here
 *   http_api_debug     10           response arrived: errors are written now,
 *                                   other responses wait for http_response
 *   http_response      PHP_INT_MAX  write with the final (possibly mutated)
 *                                   response
 *   shutdown                        write anything still waiting
 *
 * Timers are kept per request id, so a request made while another one is in
 * flight no longer overwrites the outer request's start time.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * HTTP API recorder.
 */
class LHR_Recorder {

	/**
	 * Arg key that carries the request id through the HTTP API filters.
	 */
	const ID_KEY = '_lhr_id';

	/**
	 * Singleton.
	 *
	 * @var LHR_Recorder|null
	 */
	private static $instance = null;

	/**
	 * Per-request state, keyed by request id.
	 *
	 * @var array[]
	 */
	private $requests = array();

	/**
	 * Responses waiting for http_response, keyed by request id.
	 *
	 * @var array[]
	 */
	private $waiting = array();

	/**
	 * Get the instance.
	 *
	 * @return LHR_Recorder
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Register hooks.
	 */
	public function register() {
		add_filter( 'http_request_args', array( $this, 'begin' ), PHP_INT_MIN, 2 );
		add_filter( 'http_request_args', array( $this, 'start_timer' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_http_request', array( $this, 'capture_short_circuit' ), PHP_INT_MAX, 3 );
		add_action( 'http_api_debug', array( $this, 'capture_response' ), 10, 5 );
		add_filter( 'http_response', array( $this, 'capture_final_response' ), PHP_INT_MAX, 3 );
		add_action( 'shutdown', array( $this, 'flush' ), 0 );
	}

	/**
	 * Request id from args, or ''.
	 *
	 * @param array $args Request args.
	 * @return string
	 */
	public static function id( $args ) {
		return ( is_array( $args ) && isset( $args[ self::ID_KEY ] ) ) ? (string) $args[ self::ID_KEY ] : '';
	}

	/**
	 * State for a request id.
	 *
	 * @param string $id Request id.
	 * @return array
	 */
	public function state( $id ) {
		return $this->requests[ $id ] ?? array();
	}

	/**
	 * Record that a rule acted on a request.
	 *
	 * @param string $id      Request id.
	 * @param string $rule_id Rule id.
	 * @param string $action  blocked, mocked, rewritten, mutated, ...
	 * @param array  $meta    Extra details for the row's meta column.
	 */
	public function annotate( $id, $rule_id, $action, array $meta = array() ) {
		if ( ! isset( $this->requests[ $id ] ) ) {
			return;
		}
		$this->requests[ $id ]['rules'][]   = (string) $rule_id;
		$this->requests[ $id ]['actions'][] = (string) $action;
		if ( $meta ) {
			$this->requests[ $id ]['meta'] = array_merge( $this->requests[ $id ]['meta'], $meta );
		}
	}

	/**
	 * First filter on every request: give it an id and note where it came from.
	 *
	 * @param array  $args Request args.
	 * @param string $url  URL.
	 * @return array
	 */
	public function begin( $args, $url ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}

		$id = self::id( $args );
		if ( '' === $id ) {
			$id                   = wp_generate_uuid4();
			$args[ self::ID_KEY ] = $id;
		}

		if ( ! isset( $this->requests[ $id ] ) ) {
			$this->requests[ $id ] = array(
				'url'      => $url,
				'start'    => microtime( true ),
				'caller'   => empty( $args['_lhr_internal'] ) ? LHR_Context::caller() : 'plugin:' . basename( LHR_DIR ),
				'context'  => LHR_Context::context(),
				'page'     => LHR_Context::page(),
				'internal' => ! empty( $args['_lhr_internal'] ),
				'rules'    => array(),
				'actions'  => array(),
				'meta'     => array(),
			);
		}

		return $args;
	}

	/**
	 * Last filter before the transport: start the clock.
	 *
	 * @param array  $args Request args.
	 * @param string $url  URL.
	 * @return array
	 */
	public function start_timer( $args, $url ) {
		$id = self::id( $args );
		if ( isset( $this->requests[ $id ] ) ) {
			$this->requests[ $id ]['start'] = microtime( true );
		}
		return $args;
	}

	/**
	 * Log a request that a pre_http_request filter answered. Rules from this
	 * plugin say what they did; for anything else the components with a
	 * callback on the hook are recorded as the likely source.
	 *
	 * @param false|array|WP_Error $pre  Short-circuit value.
	 * @param array                $args Request args.
	 * @param string               $url  URL.
	 * @return false|array|WP_Error
	 */
	public function capture_short_circuit( $pre, $args, $url ) {
		if ( false === $pre ) {
			return $pre;
		}

		$id = self::id( $args );
		if ( ! isset( $this->requests[ $id ] ) ) {
			return $pre;
		}

		$terminal = array_intersect( $this->requests[ $id ]['actions'], array( 'blocked', 'mocked', 'rewritten' ) );
		if ( ! $terminal ) {
			$this->requests[ $id ]['actions'][]                  = 'short-circuited';
			$this->requests[ $id ]['meta']['short_circuited_by'] = LHR_Context::hook_callers( 'pre_http_request' );
		}

		$this->write( $id, $pre, $args, $url );

		return $pre;
	}

	/**
	 * Response from the transport (http_api_debug).
	 *
	 * @param array|WP_Error $response  Response.
	 * @param string         $context   Always "response".
	 * @param string         $transport Transport class.
	 * @param array          $args      Request args.
	 * @param string         $url       URL.
	 */
	public function capture_response( $response, $context, $transport, $args, $url ) {
		if ( 'response' !== $context ) {
			return;
		}

		$id = self::id( $args );
		if ( '' === $id ) {
			// Args lost our id (a filter replaced them): log with what we have.
			$id = wp_generate_uuid4();
			$this->begin( array( self::ID_KEY => $id ), $url );
		}

		$non_blocking = isset( $args['blocking'] ) && ! $args['blocking'];
		if ( is_wp_error( $response ) || $non_blocking ) {
			$this->write( $id, $response, $args, $url );
			return;
		}

		// http_response runs next and may change the response; log that version.
		$this->waiting[ $id ] = array( $response, $args, $url );
	}

	/**
	 * Final response, after any response rule.
	 *
	 * @param array  $response Response.
	 * @param array  $args     Request args.
	 * @param string $url      URL.
	 * @return array
	 */
	public function capture_final_response( $response, $args, $url ) {
		$id = self::id( $args );
		if ( isset( $this->waiting[ $id ] ) ) {
			unset( $this->waiting[ $id ] );
			$this->write( $id, $response, $args, $url );
		}
		return $response;
	}

	/**
	 * Write responses that never reached http_response.
	 */
	public function flush() {
		foreach ( $this->waiting as $id => $item ) {
			$this->write( $id, $item[0], $item[1], $item[2] );
		}
		$this->waiting = array();
	}

	/**
	 * Build and store the row for a request.
	 *
	 * @param string         $id       Request id.
	 * @param array|WP_Error $response Response or short-circuit value.
	 * @param array          $args     Request args.
	 * @param string         $url      URL.
	 */
	private function write( $id, $response, $args, $url ) {
		$state = $this->requests[ $id ] ?? array();
		unset( $this->requests[ $id ] );

		/**
		 * A request is done; per-request caches can be dropped.
		 *
		 * @param string $id Request id.
		 */
		do_action( 'lhr_request_finished', $id );

		if ( false !== strpos( $url, 'doing_wp_cron' ) ) {
			return;
		}

		if ( ! empty( $state['internal'] ) && ! apply_filters( 'lhr_log_internal_requests', true ) ) {
			return;
		}

		$lhr  = LHR();
		$args = is_array( $args ) ? $args : array();

		// Our private keys stay out of the log.
		foreach ( array_keys( $args ) as $key ) {
			if ( 0 === strpos( (string) $key, '_lhr_' ) ) {
				unset( $args[ $key ] );
			}
		}

		$args     = $lhr->redact_request( $args );
		$response = $lhr->filter_response_headers( $response, $url );
		$response = $lhr->redact_response( $response );

		$response_headers = null;
		if ( is_array( $response ) && isset( $response['headers'] ) ) {
			$response_headers = empty( $response['headers'] ) ? null : wp_json_encode( $response['headers'] );
			unset( $response['headers'] );
		}
		if ( is_array( $response ) ) {
			unset( $response['http_response'] );
		}

		$status = ( is_array( $response ) && ! empty( $response['response']['code'] ) ) ? (int) $response['response']['code'] : 0;
		$level  = 'info';
		if ( is_wp_error( $response ) || 500 <= $status ) {
			$level = 'error';
		} elseif ( 400 <= $status ) {
			$level = 'warning';
		}

		$actions = $state['actions'] ?? array();
		if ( ! empty( $state['internal'] ) ) {
			$actions[] = 'hub';
		}

		$start = $state['start'] ?? microtime( true );

		/**
		 * Row about to be logged. Return false to skip it. Keys from older
		 * versions (url, request_args, response, response_headers, runtime,
		 * date_added) are unchanged.
		 *
		 * @param array|false $log_data Row.
		 */
		$log_data = apply_filters(
			'lhr_log_data',
			array(
				'url'              => esc_url_raw( $url ),
				'request_args'     => wp_json_encode( $args ),
				'response'         => wp_json_encode( $response ),
				'response_headers' => $response_headers,
				'runtime'          => (float) ( microtime( true ) - $start ),
				'date_added'       => gmdate( 'Y-m-d H:i:s' ),
				'source'           => 'http',
				'level'            => $level,
				'method'           => strtoupper( (string) ( $args['method'] ?? 'GET' ) ),
				'status_code'      => $status ? $status : null,
				'caller'           => $state['caller'] ?? null,
				'context'          => $state['context'] ?? null,
				'page'             => $state['page'] ?? null,
				'rule_id'          => ! empty( $state['rules'] ) ? implode( ',', array_unique( array_filter( $state['rules'] ) ) ) : null,
				'rule_action'      => $actions ? implode( ',', array_unique( $actions ) ) : null,
				'meta'             => empty( $state['meta'] ) ? null : $state['meta'],
			)
		);

		if ( false !== $log_data ) {
			LHR_Store::instance()->insert( (array) $log_data );
		}
	}
}
