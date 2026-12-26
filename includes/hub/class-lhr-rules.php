<?php
/**
 * One rules engine for blocking, mocking, rewriting and mutating requests.
 *
 * A rule matches on host, path, URL, method, calling component and context,
 * then does one action:
 *
 *   block            pre_http_request returns a WP_Error, no network call
 *   mock             pre_http_request returns a canned response
 *   rewrite          pre_http_request sends the request to another URL
 *   mutate_request   http_request_args changes headers or args
 *   mutate_response  http_response changes status, headers or body
 *   tag              changes nothing; the row carries the rule id
 *
 * Rules come from the lhr_rules option (edited on the Rules tab) and the
 * lhr_rules filter (code). Every matched rule is stored on the log row, so
 * rule:<id> and action:<action> work in search, webhooks and the read API.
 * With dry run on (globally or per rule) nothing changes and the row says
 * what would have happened, e.g. "dry-run:block".
 *
 * WordPress.org update and download requests are never touched unless the
 * rule names the exact host.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Rules engine.
 */
class LHR_Rules {

	const ACTIONS = array( 'block', 'mock', 'rewrite', 'mutate_request', 'mutate_response', 'tag' );

	const TERMINAL = array( 'block', 'mock', 'rewrite' );

	const CONTEXTS = array( 'admin', 'front', 'cron', 'rest', 'ajax', 'cli' );

	/**
	 * Request args a mutate_request rule may set.
	 */
	const MUTABLE_ARGS = array( 'timeout', 'user-agent', 'redirection', 'body', 'httpversion', 'compress', 'decompress' );

	/**
	 * Hook priority, just before the recorder's own last hooks.
	 */
	const PRIORITY = PHP_INT_MAX - 100;

	/**
	 * Singleton.
	 *
	 * @var LHR_Rules|null
	 */
	private static $instance = null;

	/**
	 * Validated rules for this PHP request.
	 *
	 * @var array[]|null
	 */
	private $rules = null;

	/**
	 * Matching rules, keyed by request id.
	 *
	 * @var array[]
	 */
	private $matches = array();

	/**
	 * Rewrite nesting depth (recursion guard).
	 *
	 * @var int
	 */
	private $depth = 0;

	/**
	 * Get the instance.
	 *
	 * @return LHR_Rules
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
		add_filter( 'http_request_args', array( $this, 'mutate_request' ), self::PRIORITY, 2 );
		add_filter( 'pre_http_request', array( $this, 'short_circuit' ), self::PRIORITY, 3 );
		add_filter( 'http_response', array( $this, 'mutate_response' ), self::PRIORITY, 3 );
		add_action( 'update_option_lhr_rules', array( $this, 'reset' ) );
		add_action( 'lhr_request_finished', array( $this, 'forget' ) );
	}

	/**
	 * Drop the cached matches for a finished request.
	 *
	 * @param string $id Request id.
	 */
	public function forget( $id ) {
		unset( $this->matches[ $id ] );
	}

	/**
	 * Forget cached rules (after the option changes).
	 */
	public function reset() {
		$this->rules = null;
	}

	/**
	 * All active, valid rules: stored ones first, then code-defined ones.
	 *
	 * @return array[]
	 */
	public function rules() {
		if ( null !== $this->rules ) {
			return $this->rules;
		}

		$stored = get_option( 'lhr_rules', array() );
		$stored = is_array( $stored ) ? $stored : array();
		foreach ( $stored as &$rule ) {
			$rule['origin'] = 'settings';
		}
		unset( $rule );

		/**
		 * Code-defined rules. Same shape as the Rules tab.
		 *
		 * Example:
		 *     add_filter( 'lhr_rules', function ( $rules ) {
		 *         $rules[] = [
		 *             'id'     => 'no-telemetry',
		 *             'match'  => [ 'host' => '*.telemetry.example' ],
		 *             'action' => 'block',
		 *         ];
		 *         return $rules;
		 *     } );
		 *
		 * @param array[] $rules Rules from settings.
		 */
		$all = (array) apply_filters( 'lhr_rules', $stored );

		$this->rules = array();
		foreach ( $all as $rule ) {
			$rule = self::validate( is_array( $rule ) ? $rule : array() );
			if ( ! is_wp_error( $rule ) && $rule['enabled'] ) {
				$this->rules[] = $rule;
			}
		}

		return $this->rules;
	}

	/**
	 * Check and normalize a rule.
	 *
	 * @param array $rule Raw rule.
	 * @return array|WP_Error
	 */
	public static function validate( array $rule ) {
		$id = isset( $rule['id'] ) ? sanitize_key( $rule['id'] ) : '';
		if ( '' === $id ) {
			return new WP_Error( 'lhr_rule_id', __( 'Every rule needs an id (letters, numbers, dashes).', 'log-http-requests' ) );
		}

		$action = $rule['action'] ?? '';
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			/* translators: 1: rule id, 2: list of actions */
			return new WP_Error( 'lhr_rule_action', sprintf( __( 'Rule "%1$s": action must be one of %2$s.', 'log-http-requests' ), $id, implode( ', ', self::ACTIONS ) ) );
		}

		$match = array();
		foreach ( array( 'host', 'path', 'url', 'method', 'caller', 'context' ) as $key ) {
			if ( isset( $rule['match'][ $key ] ) && '' !== $rule['match'][ $key ] && array() !== $rule['match'][ $key ] ) {
				$match[ $key ] = array_map( 'strval', (array) $rule['match'][ $key ] );
			}
		}
		if ( ! $match ) {
			/* translators: %s: rule id */
			return new WP_Error( 'lhr_rule_match', sprintf( __( 'Rule "%s" needs at least one match condition, so it cannot catch every request by accident.', 'log-http-requests' ), $id ) );
		}
		if ( isset( $match['context'] ) && array_diff( $match['context'], self::CONTEXTS ) ) {
			/* translators: 1: rule id, 2: list of contexts */
			return new WP_Error( 'lhr_rule_context', sprintf( __( 'Rule "%1$s": context must be among %2$s.', 'log-http-requests' ), $id, implode( ', ', self::CONTEXTS ) ) );
		}

		$params = isset( $rule['params'] ) && is_array( $rule['params'] ) ? $rule['params'] : array();
		if ( 'rewrite' === $action && empty( $params['url'] ) && empty( $params['host'] ) ) {
			/* translators: %s: rule id */
			return new WP_Error( 'lhr_rule_rewrite', sprintf( __( 'Rule "%s": rewrite needs params.url or params.host.', 'log-http-requests' ), $id ) );
		}
		if ( 'rewrite' === $action && ! empty( $params['url'] ) && ! preg_match( '#^https?://[^/\s]+#i', (string) $params['url'] ) ) {
			/* translators: %s: rule id */
			return new WP_Error( 'lhr_rule_rewrite_url', sprintf( __( 'Rule "%s": params.url must be an http(s) URL.', 'log-http-requests' ), $id ) );
		}

		return array(
			'id'          => $id,
			'description' => isset( $rule['description'] ) ? sanitize_text_field( $rule['description'] ) : '',
			'enabled'     => ! isset( $rule['enabled'] ) || (bool) $rule['enabled'],
			'dry_run'     => ! empty( $rule['dry_run'] ),
			'match'       => $match,
			'action'      => $action,
			'params'      => $params,
			'origin'      => $rule['origin'] ?? 'code',
		);
	}

	/**
	 * Whether dry run is on for every rule.
	 *
	 * @return bool
	 */
	public function global_dry_run() {
		return (bool) get_option( 'lhr_rules_dry_run', false );
	}

	/**
	 * Rules that match a request, cached per request id.
	 *
	 * @param string $url  URL.
	 * @param array  $args Request args.
	 * @return array[]
	 */
	private function matching( $url, $args ) {
		$id = LHR_Recorder::id( $args );
		if ( '' !== $id && isset( $this->matches[ $id ] ) ) {
			return $this->matches[ $id ];
		}

		$found = array();
		if ( empty( $args['_lhr_internal'] ) && empty( $args['_lhr_skip_rules'] ) ) {
			$state = LHR_Recorder::instance()->state( $id );
			foreach ( $this->rules() as $rule ) {
				if ( $this->rule_matches( $rule, $url, $args, $state ) ) {
					$found[] = $rule;
				}
			}
		}

		if ( '' !== $id ) {
			$this->matches[ $id ] = $found;
		}

		return $found;
	}

	/**
	 * Whether one rule matches.
	 *
	 * @param array  $rule  Rule.
	 * @param string $url   URL.
	 * @param array  $args  Args.
	 * @param array  $state Recorder state (caller, context).
	 * @return bool
	 */
	public function rule_matches( array $rule, $url, $args, array $state ) {
		$match = $rule['match'];
		$host  = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path  = (string) wp_parse_url( $url, PHP_URL_PATH );
		$path  = '' === $path ? '/' : $path;

		if ( $this->is_protected( $host ) && ! in_array( $host, array_map( 'strtolower', $match['host'] ?? array() ), true ) ) {
			return false;
		}

		$checks = array(
			'host'    => $host,
			'path'    => $path,
			'url'     => $url,
			'method'  => strtoupper( (string) ( $args['method'] ?? 'GET' ) ),
			'caller'  => $state['caller'] ?? LHR_Context::caller(),
			'context' => $state['context'] ?? LHR_Context::context(),
		);

		foreach ( $match as $key => $patterns ) {
			if ( 'url' === $key ) {
				// URL patterns without a wildcard match as a substring.
				$patterns = array_map(
					function ( $p ) {
						return false === strpos( $p, '*' ) ? '*' . $p . '*' : $p;
					},
					$patterns
				);
			}
			if ( ! LHR_Matcher::wildcard( $checks[ $key ], $patterns ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Hosts that only a rule naming them exactly can touch.
	 *
	 * @param string $host Host.
	 * @return bool
	 */
	private function is_protected( $host ) {
		$hosts = (array) apply_filters( 'lhr_protected_hosts', array( 'api.wordpress.org', 'downloads.wordpress.org', '*.wordpress.org', '*.w.org' ) );
		return LHR_Matcher::wildcard( $host, $hosts );
	}

	/**
	 * Whether a rule runs in dry-run mode.
	 *
	 * @param array $rule Rule.
	 * @return bool
	 */
	private function dry( array $rule ) {
		return $rule['dry_run'] || $this->global_dry_run();
	}

	/**
	 * Record what a rule did on the request's log row.
	 *
	 * @param array  $args   Args.
	 * @param array  $rule   Rule.
	 * @param string $action Past-tense action.
	 * @param array  $meta   Extra meta.
	 */
	private function note( $args, array $rule, $action, array $meta = array() ) {
		LHR_Recorder::instance()->annotate( LHR_Recorder::id( $args ), $rule['id'], $action, $meta );
	}

	/**
	 * Apply tag and mutate_request rules (http_request_args).
	 *
	 * @param array  $args Args.
	 * @param string $url  URL.
	 * @return array
	 */
	public function mutate_request( $args, $url ) {
		if ( ! is_array( $args ) ) {
			return $args;
		}

		foreach ( $this->matching( $url, $args ) as $rule ) {
			if ( 'tag' === $rule['action'] ) {
				$this->note( $args, $rule, 'tagged' );
				continue;
			}
			if ( 'mutate_request' !== $rule['action'] ) {
				continue;
			}
			if ( $this->dry( $rule ) ) {
				$this->note( $args, $rule, 'dry-run:mutate_request' );
				continue;
			}

			$p = $rule['params'];
			if ( ! empty( $p['set_headers'] ) && is_array( $p['set_headers'] ) ) {
				$args['headers'] = array_merge( (array) ( $args['headers'] ?? array() ), array_map( 'strval', $p['set_headers'] ) );
			}
			if ( ! empty( $p['remove_headers'] ) && ! empty( $args['headers'] ) && is_array( $args['headers'] ) ) {
				foreach ( array_keys( $args['headers'] ) as $name ) {
					if ( LHR_Matcher::wildcard( $name, (array) $p['remove_headers'] ) ) {
						unset( $args['headers'][ $name ] );
					}
				}
			}
			if ( ! empty( $p['set'] ) && is_array( $p['set'] ) ) {
				foreach ( array_intersect_key( $p['set'], array_flip( self::MUTABLE_ARGS ) ) as $key => $value ) {
					$args[ $key ] = $value;
				}
			}

			$this->note( $args, $rule, 'mutated' );
		}

		return $args;
	}

	/**
	 * Apply block, mock and rewrite rules (pre_http_request). The first matching
	 * one wins. Another plugin's earlier short-circuit is left alone.
	 *
	 * @param false|array|WP_Error $pre  Short-circuit value.
	 * @param array                $args Args.
	 * @param string               $url  URL.
	 * @return false|array|WP_Error
	 */
	public function short_circuit( $pre, $args, $url ) {
		if ( false !== $pre || ! is_array( $args ) ) {
			return $pre;
		}

		foreach ( $this->matching( $url, $args ) as $rule ) {
			if ( ! in_array( $rule['action'], self::TERMINAL, true ) ) {
				continue;
			}

			if ( $this->dry( $rule ) ) {
				$this->note( $args, $rule, 'dry-run:' . $rule['action'] );
				return $pre;
			}

			switch ( $rule['action'] ) {
				case 'block':
					$this->note( $args, $rule, 'blocked' );
					$message = ! empty( $rule['params']['message'] ) ? (string) $rule['params']['message'] : sprintf( 'Blocked by Log HTTP Requests rule "%s".', $rule['id'] );
					return new WP_Error( 'lhr_blocked', $message, array( 'rule' => $rule['id'] ) );

				case 'mock':
					$this->note( $args, $rule, 'mocked' );
					return $this->mock_response( $rule['params'] );

				case 'rewrite':
					return $this->rewrite( $rule, $args, $url );
			}
		}

		return $pre;
	}

	/**
	 * Canned response in WP_Http's shape.
	 *
	 * @param array $p Params: status, headers, body (string, or array/object sent as JSON).
	 * @return array
	 */
	private function mock_response( array $p ) {
		$status  = isset( $p['status'] ) ? (int) $p['status'] : 200;
		$headers = isset( $p['headers'] ) && is_array( $p['headers'] ) ? array_change_key_case( array_map( 'strval', $p['headers'] ), CASE_LOWER ) : array();
		$body    = $p['body'] ?? '';
		if ( ! is_string( $body ) ) {
			$body = (string) wp_json_encode( $body );
			if ( ! isset( $headers['content-type'] ) ) {
				$headers['content-type'] = 'application/json';
			}
		}
		$headers['x-lhr-mock'] = '1';

		if ( class_exists( '\WpOrg\Requests\Utility\CaseInsensitiveDictionary' ) ) {
			$headers = new \WpOrg\Requests\Utility\CaseInsensitiveDictionary( $headers );
		}

		return array(
			'headers'       => $headers,
			'body'          => $body,
			'response'      => array(
				'code'    => $status,
				'message' => get_status_header_desc( $status ),
			),
			'cookies'       => array(),
			'filename'      => null,
			'http_response' => null,
		);
	}

	/**
	 * Send the request to another URL and return that response. The inner
	 * request is logged as its own row (action rewrite-target) and skips the
	 * rules, so a rewrite can never loop.
	 *
	 * @param array  $rule Rule.
	 * @param array  $args Args.
	 * @param string $url  Original URL.
	 * @return array|WP_Error
	 */
	private function rewrite( array $rule, array $args, $url ) {
		$p = $rule['params'];

		if ( ! empty( $p['url'] ) ) {
			$target = (string) $p['url'];
			// Keep the original path and query when the target ends with "/*".
			if ( '/*' === substr( $target, -2 ) ) {
				$parts  = wp_parse_url( $url );
				$target = substr( $target, 0, -2 ) . ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
			}
		} else {
			$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
			$target = preg_replace( '#^(https?://)' . preg_quote( $host, '#' ) . '#i', '${1}' . $p['host'], $url );
		}

		if ( $this->depth > 2 ) {
			return new WP_Error( 'lhr_rewrite_loop', 'Rewrite nested too deeply.' );
		}

		$this->note( $args, $rule, 'rewritten', array( 'rewritten_to' => esc_url_raw( $target ) ) );

		$inner = $args;
		unset( $inner[ LHR_Recorder::ID_KEY ] );
		$inner['_lhr_skip_rules'] = true;
		$inner['_lhr_parent']     = LHR_Recorder::id( $args );

		++$this->depth;
		$response = wp_remote_request( $target, $inner );
		--$this->depth;

		return $response;
	}

	/**
	 * Apply mutate_response rules (http_response).
	 *
	 * @param array  $response Response.
	 * @param array  $args     Args.
	 * @param string $url      URL.
	 * @return array
	 */
	public function mutate_response( $response, $args, $url ) {
		if ( ! is_array( $response ) || ! is_array( $args ) ) {
			return $response;
		}

		if ( ! empty( $args['_lhr_parent'] ) ) {
			LHR_Recorder::instance()->annotate( LHR_Recorder::id( $args ), '', 'rewrite-target', array( 'rewritten_from' => $args['_lhr_parent'] ) );
		}

		foreach ( $this->matching( $url, $args ) as $rule ) {
			if ( 'mutate_response' !== $rule['action'] ) {
				continue;
			}
			if ( $this->dry( $rule ) ) {
				$this->note( $args, $rule, 'dry-run:mutate_response' );
				continue;
			}

			$p    = $rule['params'];
			$meta = array( 'original_status' => (int) ( $response['response']['code'] ?? 0 ) );

			if ( isset( $p['status'] ) ) {
				$response['response']['code']    = (int) $p['status'];
				$response['response']['message'] = get_status_header_desc( (int) $p['status'] );
			}
			if ( ! empty( $p['set_headers'] ) && is_array( $p['set_headers'] ) ) {
				foreach ( $p['set_headers'] as $name => $value ) {
					$response['headers'][ strtolower( $name ) ] = (string) $value;
				}
			}
			if ( ! empty( $p['remove_headers'] ) && isset( $response['headers'] ) ) {
				foreach ( (array) $p['remove_headers'] as $name ) {
					unset( $response['headers'][ strtolower( $name ) ] );
				}
			}
			if ( isset( $p['body'] ) ) {
				$response['body'] = is_string( $p['body'] ) ? $p['body'] : (string) wp_json_encode( $p['body'] );
			}
			if ( ! empty( $p['body_replace'] ) && is_array( $p['body_replace'] ) ) {
				$response['body'] = str_replace( array_keys( $p['body_replace'] ), array_values( $p['body_replace'] ), (string) $response['body'] );
			}

			$this->note( $args, $rule, 'mutated-response', $meta );
		}

		return $response;
	}
}
