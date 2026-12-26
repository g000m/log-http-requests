<?php
/**
 * Read-only MCP server for the log, over Streamable HTTP.
 *
 *   POST /wp-json/lhr/v1/mcp   JSON-RPC 2.0: initialize, ping, tools/list, tools/call
 *
 * Auth is WordPress's own: an application password (HTTP Basic) for a user
 * with the read capability (manage_options by default, filter
 * lhr_read_capability). Every tool only reads. The same tools are also
 * registered as WordPress Abilities (LHR_Abilities), so the official MCP
 * Adapter can expose them too.
 *
 * Prototype limits: JSON responses only (no SSE stream), no sessions, no
 * OAuth discovery.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * MCP endpoint and tool definitions.
 */
class LHR_MCP {

	const PROTOCOL_VERSIONS = array( '2025-06-18', '2025-03-26', '2024-11-05' );

	/**
	 * Register the route (called from rest_api_init).
	 */
	public function route() {
		register_rest_route(
			LHR_REST::NS,
			'/mcp',
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'handle' ),
					'permission_callback' => array( 'LHR_REST', 'can_read' ),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => function () {
						return new WP_REST_Response( array( 'error' => 'Use POST (this server does not offer an SSE stream).' ), 405 );
					},
					'permission_callback' => array( 'LHR_REST', 'can_read' ),
				),
			)
		);
	}

	/**
	 * Tool definitions: name => [ title, description, input schema, callback ].
	 *
	 * @return array[]
	 */
	public static function tools() {
		$search_help = 'Search syntax (AND between terms): word, url:, req:, res:, header:name:value, status:404 or status:5 (any 5xx), method:post, source:<ingest source or "http">, level:error, host:*.example.com, caller:plugin:woocommerce, context:cron|admin|front|rest|ajax|cli|ingest, rule:<rule id>, action:blocked|mocked|rewritten|mutated|short-circuited|dry-run, msg:text, -term to exclude, "quoted phrase".';

		return array(
			'search_logs'   => array(
				'title'       => 'Search logs',
				'description' => 'Search the WordPress HTTP request log and ingested events, newest first. ' . $search_help,
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'query'    => array(
							'type'        => 'string',
							'description' => 'Search string, e.g. "status:5 host:api.stripe.com".',
						),
						'limit'    => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 100,
							'default' => 20,
						),
						'page'     => array(
							'type'    => 'integer',
							'minimum' => 1,
							'default' => 1,
						),
						'since_id' => array(
							'type'        => 'integer',
							'description' => 'Only entries with a higher id (for polling).',
						),
					),
				),
				'callback'    => array( __CLASS__, 'tool_search' ),
			),
			'get_log'       => array(
				'title'       => 'Get log entry',
				'description' => 'One log entry by id, with request args, response and response headers (secrets are redacted at capture).',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'id' => array( 'type' => 'integer' ),
					),
					'required'   => array( 'id' ),
				),
				'callback'    => array( __CLASS__, 'tool_get' ),
			),
			'log_stats'     => array(
				'title'       => 'Log stats',
				'description' => 'Counts over the last N hours by source, level, status, host, caller and rule action, plus the slowest requests. Optional query narrows it.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => array(
						'hours' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 720,
							'default' => 24,
						),
						'query' => array( 'type' => 'string' ),
					),
				),
				'callback'    => array( __CLASS__, 'tool_stats' ),
			),
			'list_rules'    => array(
				'title'       => 'List rules',
				'description' => 'Active block, mock, rewrite and mutate rules, read only.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => new stdClass(),
				),
				'callback'    => array( __CLASS__, 'tool_rules' ),
			),
			'search_syntax' => array(
				'title'       => 'Search syntax',
				'description' => 'How to write search queries for search_logs and log_stats.',
				'schema'      => array(
					'type'       => 'object',
					'properties' => new stdClass(),
				),
				'callback'    => function () use ( $search_help ) {
					return array( 'syntax' => $search_help );
				},
			),
		);
	}

	/**
	 * Tool: search_logs.
	 *
	 * @param array $args Arguments.
	 * @return array
	 */
	public static function tool_search( $args ) {
		$args   = is_array( $args ) ? $args : array();
		$result = LHR_Store::instance()->search(
			array(
				'search'   => (string) ( $args['query'] ?? '' ),
				'per_page' => min( 100, max( 1, (int) ( $args['limit'] ?? 20 ) ) ),
				'page'     => max( 1, (int) ( $args['page'] ?? 1 ) ),
				'since_id' => (int) ( $args['since_id'] ?? 0 ),
			)
		);

		$entries = array();
		foreach ( $result['rows'] as $row ) {
			$entries[] = LHR_Store::instance()->export( $row );
		}

		return array(
			'total'   => $result['total'],
			'page'    => $result['page'],
			'entries' => $entries,
		);
	}

	/**
	 * Tool: get_log.
	 *
	 * @param array $args Arguments.
	 * @return array|WP_Error
	 */
	public static function tool_get( $args ) {
		$row = LHR_Store::instance()->get( (int) ( $args['id'] ?? 0 ) );
		if ( ! $row ) {
			return new WP_Error( 'lhr_not_found', 'No log entry with that id.' );
		}
		return LHR_Store::instance()->export( $row, true );
	}

	/**
	 * Tool: log_stats.
	 *
	 * @param array $args Arguments.
	 * @return array
	 */
	public static function tool_stats( $args ) {
		$args = is_array( $args ) ? $args : array();
		return LHR_Store::instance()->stats( (int) ( $args['hours'] ?? 24 ), (string) ( $args['query'] ?? '' ) );
	}

	/**
	 * Tool: list_rules.
	 *
	 * @return array
	 */
	public static function tool_rules() {
		return array(
			'dry_run' => LHR_Rules::instance()->global_dry_run(),
			'rules'   => LHR_REST::public_rules(),
		);
	}

	/**
	 * Handle one JSON-RPC message.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle( WP_REST_Request $request ) {
		$message = json_decode( (string) $request->get_body(), true );

		if ( ! is_array( $message ) || ( $message['jsonrpc'] ?? '' ) !== '2.0' || empty( $message['method'] ) ) {
			return $this->error( null, -32600, 'Invalid JSON-RPC request.' );
		}

		$id     = $message['id'] ?? null;
		$params = isset( $message['params'] ) && is_array( $message['params'] ) ? $message['params'] : array();

		// Notifications (no id) get an empty 202.
		if ( ! array_key_exists( 'id', $message ) ) {
			return new WP_REST_Response( null, 202 );
		}

		switch ( $message['method'] ) {
			case 'initialize':
				$asked = (string) ( $params['protocolVersion'] ?? '' );
				return $this->result(
					$id,
					array(
						'protocolVersion' => in_array( $asked, self::PROTOCOL_VERSIONS, true ) ? $asked : self::PROTOCOL_VERSIONS[0],
						'capabilities'    => array( 'tools' => array( 'listChanged' => false ) ),
						'serverInfo'      => array(
							'name'    => 'log-http-requests',
							'title'   => 'Log HTTP Requests',
							'version' => LHR_VERSION,
						),
						'instructions'    => 'Read-only access to this WordPress site\'s outgoing HTTP request log and ingested events. Start with log_stats, then search_logs, then get_log for detail.',
					)
				);

			case 'ping':
				return $this->result( $id, new stdClass() );

			case 'tools/list':
				$tools = array();
				foreach ( self::tools() as $name => $tool ) {
					$tools[] = array(
						'name'        => $name,
						'title'       => $tool['title'],
						'description' => $tool['description'],
						'inputSchema' => $tool['schema'],
						'annotations' => array(
							'readOnlyHint'   => true,
							'idempotentHint' => true,
						),
					);
				}
				return $this->result( $id, array( 'tools' => $tools ) );

			case 'tools/call':
				$tools = self::tools();
				$name  = (string) ( $params['name'] ?? '' );
				if ( ! isset( $tools[ $name ] ) ) {
					return $this->error( $id, -32602, 'Unknown tool: ' . $name );
				}
				$output = call_user_func( $tools[ $name ]['callback'], isset( $params['arguments'] ) && is_array( $params['arguments'] ) ? $params['arguments'] : array() );
				if ( is_wp_error( $output ) ) {
					return $this->result(
						$id,
						array(
							'content' => array(
								array(
									'type' => 'text',
									'text' => $output->get_error_message(),
								),
							),
							'isError' => true,
						)
					);
				}
				return $this->result(
					$id,
					array(
						'content'           => array(
							array(
								'type' => 'text',
								'text' => (string) wp_json_encode( $output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ),
							),
						),
						'structuredContent' => $output,
						'isError'           => false,
					)
				);
		}

		return $this->error( $id, -32601, 'Method not found: ' . $message['method'] );
	}

	/**
	 * JSON-RPC result.
	 *
	 * @param mixed $id     Request id.
	 * @param mixed $result Result.
	 * @return WP_REST_Response
	 */
	private function result( $id, $result ) {
		return new WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'result'  => $result,
			)
		);
	}

	/**
	 * JSON-RPC error.
	 *
	 * @param mixed  $id      Request id.
	 * @param int    $code    Error code.
	 * @param string $message Message.
	 * @return WP_REST_Response
	 */
	private function error( $id, $code, $message ) {
		return new WP_REST_Response(
			array(
				'jsonrpc' => '2.0',
				'id'      => $id,
				'error'   => array(
					'code'    => $code,
					'message' => $message,
				),
			)
		);
	}
}
