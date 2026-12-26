<?php
/**
 * REST API: ingest endpoint and read API.
 *
 *   POST /wp-json/lhr/v1/ingest      log events from anything (token or app password)
 *   GET  /wp-json/lhr/v1/logs        search, same syntax as the admin screen
 *   GET  /wp-json/lhr/v1/logs/<id>   one entry, with bodies
 *   GET  /wp-json/lhr/v1/stats       counts by source, level, status, host, caller
 *   GET  /wp-json/lhr/v1/rules       active rules (read only)
 *   POST /wp-json/lhr/v1/mcp         MCP server (see LHR_MCP)
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * REST routes.
 */
class LHR_REST {

	const NS = 'lhr/v1';

	const MAX_BODY_BYTES = 262144;

	const MAX_EVENTS = 100;

	const MAX_META_BYTES = 32768;

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'routes' ) );
		add_filter( 'rest_allowed_cors_headers', array( $this, 'cors_headers' ) );
	}

	/**
	 * Let browsers send the ingest token header.
	 *
	 * @param string[] $headers Allowed headers.
	 * @return string[]
	 */
	public function cors_headers( $headers ) {
		$headers[] = 'X-LHR-Token';
		return $headers;
	}

	/**
	 * Capability needed to read logs over REST and MCP.
	 *
	 * @return string
	 */
	public static function read_capability() {
		return (string) apply_filters( 'lhr_read_capability', 'manage_options' );
	}

	/**
	 * Permission callback for read routes.
	 *
	 * @return bool|WP_Error
	 */
	public static function can_read() {
		if ( current_user_can( self::read_capability() ) ) {
			return true;
		}
		return new WP_Error( 'lhr_forbidden', __( 'You are not allowed to read logs.', 'log-http-requests' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Register routes.
	 */
	public function routes() {
		register_rest_route(
			self::NS,
			'/ingest',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'ingest' ),
				'permission_callback' => array( $this, 'can_ingest' ),
			)
		);

		register_rest_route(
			self::NS,
			'/logs',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'logs' ),
				'permission_callback' => array( __CLASS__, 'can_read' ),
				'args'                => array(
					'search'   => array(
						'type'    => 'string',
						'default' => '',
					),
					'page'     => array(
						'type'    => 'integer',
						'default' => 1,
						'minimum' => 1,
					),
					'per_page' => array(
						'type'    => 'integer',
						'default' => 25,
						'minimum' => 1,
						'maximum' => 200,
					),
					'since_id' => array(
						'type'    => 'integer',
						'default' => 0,
					),
					'order'    => array(
						'type'    => 'string',
						'enum'    => array( 'asc', 'desc', 'ASC', 'DESC' ),
						'default' => 'desc',
					),
					'bodies'   => array(
						'type'    => 'boolean',
						'default' => false,
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/logs/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'log' ),
				'permission_callback' => array( __CLASS__, 'can_read' ),
			)
		);

		register_rest_route(
			self::NS,
			'/stats',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'stats' ),
				'permission_callback' => array( __CLASS__, 'can_read' ),
				'args'                => array(
					'hours'  => array(
						'type'    => 'integer',
						'default' => 24,
					),
					'search' => array(
						'type'    => 'string',
						'default' => '',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/rules',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'rules' ),
				'permission_callback' => array( __CLASS__, 'can_read' ),
			)
		);

		( new LHR_MCP() )->route();
	}

	/**
	 * Ingest auth: a source token (Authorization: Bearer lhr_..., or
	 * X-LHR-Token), or a logged-in user (application password) with the
	 * read capability. The source is stored on every event.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function can_ingest( WP_REST_Request $request ) {
		$token  = (string) $request->get_header( 'x_lhr_token' );
		$header = (string) $request->get_header( 'authorization' );
		if ( '' === $token && 0 === stripos( $header, 'Bearer ' ) ) {
			$token = substr( $header, 7 );
		}

		if ( '' !== $token ) {
			$slug = LHR_Sources::authenticate( $token );
			if ( '' === $slug ) {
				return new WP_Error( 'lhr_bad_token', __( 'Unknown or revoked ingest token.', 'log-http-requests' ), array( 'status' => 401 ) );
			}
			$request->set_param( '_lhr_source', $slug );
			return true;
		}

		if ( current_user_can( self::read_capability() ) ) {
			$request->set_param( '_lhr_source', 'user-' . get_current_user_id() );
			return true;
		}

		return new WP_Error( 'lhr_no_token', __( 'Send an ingest token as "Authorization: Bearer lhr_..."', 'log-http-requests' ), array( 'status' => 401 ) );
	}

	/**
	 * POST /ingest. Body: one event object, an array of events, or
	 * {"events": [...]}. Also accepts NDJSON (one event per line).
	 *
	 * Event fields (all optional except message or url):
	 *   message, level, time (ISO 8601 or unix), url, method, status,
	 *   duration (seconds), meta (object), channel
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function ingest( WP_REST_Request $request ) {
		$raw = (string) $request->get_body();
		if ( strlen( $raw ) > self::MAX_BODY_BYTES ) {
			return new WP_Error( 'lhr_too_large', __( 'Body too large (256 KB max).', 'log-http-requests' ), array( 'status' => 413 ) );
		}

		$type   = $request->get_content_type();
		$events = $this->decode_events( $raw, (string) ( $type['value'] ?? '' ) );
		if ( is_wp_error( $events ) ) {
			return $events;
		}
		if ( count( $events ) > self::MAX_EVENTS ) {
			/* translators: %d: max events */
			return new WP_Error( 'lhr_too_many', sprintf( __( 'At most %d events per request.', 'log-http-requests' ), self::MAX_EVENTS ), array( 'status' => 413 ) );
		}

		$source = (string) $request->get_param( '_lhr_source' );
		$taken  = LHR_Sources::take( $source, count( $events ) );
		if ( is_wp_error( $taken ) ) {
			$data     = $taken->get_error_data();
			$response = rest_convert_error_to_response( $taken );
			$response->header( 'Retry-After', (string) (int) ( $data['retry_after'] ?? 60 ) );
			return $response;
		}

		$ids    = array();
		$errors = array();
		foreach ( $events as $i => $event ) {
			$entry = $this->entry( $event, $source );
			if ( is_wp_error( $entry ) ) {
				$errors[] = array(
					'index' => $i,
					'error' => $entry->get_error_message(),
				);
				continue;
			}
			$ids[] = LHR_Store::instance()->insert( $entry );
		}

		LHR_Hub::instance()->nudge();

		return new WP_REST_Response(
			array(
				'accepted' => count( array_filter( $ids ) ),
				'ids'      => array_values( array_filter( $ids ) ),
				'rejected' => $errors,
			),
			$errors && ! $ids ? 400 : 202
		);
	}

	/**
	 * Parse the body into a list of event arrays.
	 *
	 * @param string $raw          Body.
	 * @param string $content_type Content type.
	 * @return array[]|WP_Error
	 */
	private function decode_events( $raw, $content_type ) {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return new WP_Error( 'lhr_empty', __( 'Empty body.', 'log-http-requests' ), array( 'status' => 400 ) );
		}

		$data = json_decode( $raw, true );
		if ( null === $data && ( false !== strpos( $content_type, 'ndjson' ) || false !== strpos( $raw, "\n" ) ) ) {
			$data = array();
			foreach ( preg_split( '/\r?\n/', $raw ) as $line ) {
				if ( '' !== trim( $line ) ) {
					$data[] = json_decode( $line, true );
				}
			}
		}

		if ( ! is_array( $data ) ) {
			return new WP_Error( 'lhr_bad_json', __( 'Body must be JSON or NDJSON.', 'log-http-requests' ), array( 'status' => 400 ) );
		}
		if ( isset( $data['events'] ) && is_array( $data['events'] ) ) {
			$data = $data['events'];
		} elseif ( ! wp_is_numeric_array( $data ) ) {
			$data = array( $data );
		}

		return array_values( $data );
	}

	/**
	 * Turn one event into a store entry.
	 *
	 * @param mixed  $event  Decoded event.
	 * @param string $source Source slug.
	 * @return array|WP_Error
	 */
	private function entry( $event, $source ) {
		if ( ! is_array( $event ) ) {
			return new WP_Error( 'lhr_event', 'Event must be an object.' );
		}

		$message = isset( $event['message'] ) && is_scalar( $event['message'] ) ? sanitize_textarea_field( (string) $event['message'] ) : '';
		$url     = isset( $event['url'] ) && is_string( $event['url'] ) ? esc_url_raw( $event['url'] ) : '';
		if ( '' === $message && '' === $url ) {
			return new WP_Error( 'lhr_event', 'Event needs a message or a url.' );
		}

		$level = isset( $event['level'] ) ? strtolower( sanitize_key( $event['level'] ) ) : 'info';
		$level = 'warn' === $level ? 'warning' : $level;

		$meta = isset( $event['meta'] ) && is_array( $event['meta'] ) ? $event['meta'] : array();
		if ( isset( $event['channel'] ) && is_scalar( $event['channel'] ) ) {
			$meta['channel'] = sanitize_text_field( (string) $event['channel'] );
		}
		$meta_json = $meta ? wp_json_encode( $meta ) : null;
		if ( $meta_json && strlen( $meta_json ) > self::MAX_META_BYTES ) {
			return new WP_Error( 'lhr_event', 'meta is larger than 32 KB.' );
		}

		return array(
			'source'      => $source,
			'level'       => $level,
			'message'     => $message,
			'url'         => $url ? $url : null,
			'method'      => isset( $event['method'] ) ? strtoupper( sanitize_key( $event['method'] ) ) : null,
			'status_code' => isset( $event['status'] ) ? absint( $event['status'] ) : null,
			'runtime'     => isset( $event['duration'] ) ? (float) $event['duration'] : null,
			'date_added'  => $this->event_time( $event['time'] ?? null ),
			'context'     => 'ingest',
			'meta'        => $meta_json,
		);
	}

	/**
	 * Event time in UTC, clamped to the last week and a minute ahead, or now.
	 *
	 * @param mixed $time ISO 8601 string or unix seconds.
	 * @return string
	 */
	private function event_time( $time ) {
		$ts = is_numeric( $time ) ? (int) $time : ( is_string( $time ) ? strtotime( $time ) : false );
		if ( ! $ts || $ts < time() - WEEK_IN_SECONDS || $ts > time() + MINUTE_IN_SECONDS ) {
			$ts = time();
		}
		return gmdate( 'Y-m-d H:i:s', $ts );
	}

	/**
	 * GET /logs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function logs( WP_REST_Request $request ) {
		$result = LHR_Store::instance()->search(
			array(
				'search'   => (string) $request['search'],
				'page'     => (int) $request['page'],
				'per_page' => (int) $request['per_page'],
				'since_id' => (int) $request['since_id'],
				'order'    => (string) $request['order'],
			)
		);

		$bodies = (bool) $request['bodies'];
		$rows   = array();
		foreach ( $result['rows'] as $row ) {
			$rows[] = LHR_Store::instance()->export( $row, $bodies );
		}

		$response = new WP_REST_Response( $rows );
		$response->header( 'X-WP-Total', (string) $result['total'] );
		$response->header( 'X-WP-TotalPages', (string) (int) ceil( $result['total'] / $result['per_page'] ) );

		return $response;
	}

	/**
	 * GET /logs/<id>.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function log( WP_REST_Request $request ) {
		$row = LHR_Store::instance()->get( (int) $request['id'] );
		if ( ! $row ) {
			return new WP_Error( 'lhr_not_found', __( 'No such log entry.', 'log-http-requests' ), array( 'status' => 404 ) );
		}
		return new WP_REST_Response( LHR_Store::instance()->export( $row, true ) );
	}

	/**
	 * GET /stats.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function stats( WP_REST_Request $request ) {
		return new WP_REST_Response( LHR_Store::instance()->stats( (int) $request['hours'], (string) $request['search'] ) );
	}

	/**
	 * GET /rules.
	 *
	 * @return WP_REST_Response
	 */
	public function rules() {
		return new WP_REST_Response(
			array(
				'dry_run' => LHR_Rules::instance()->global_dry_run(),
				'rules'   => self::public_rules(),
			)
		);
	}

	/**
	 * Active rules with secret header values replaced, for REST and MCP.
	 *
	 * @return array[]
	 */
	public static function public_rules() {
		$redacted = LHR()->redacted_headers();
		$rules    = LHR_Rules::instance()->rules();
		foreach ( $rules as &$rule ) {
			if ( ! empty( $rule['params']['set_headers'] ) ) {
				$rule['params']['set_headers'] = LHR()->redact_headers( (array) $rule['params']['set_headers'], $redacted );
			}
		}
		return $rules;
	}
}
