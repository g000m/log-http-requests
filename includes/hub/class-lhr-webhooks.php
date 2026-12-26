<?php
/**
 * Webhook actions: when a new entry matches a webhook's search, POST it.
 *
 * Config (lhr_webhooks option, Hub tab):
 *   [ { "id": "rate-limits", "when": "status:429", "url": "https://...",
 *       "secret": "...", "throttle": 60, "bodies": false, "enabled": true } ]
 *
 * "when" uses the admin search syntax, so rule:<id> fires on a rule's
 * matches and source:shop level:error on ingested errors. Matching happens
 * in PHP on insert (no query); delivery is queued in the outbox and sent by
 * the hub worker, never on the request that produced the entry. Each
 * delivery is signed: X-LHR-Signature: sha256=HMAC(body, secret).
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Webhook triggers and delivery.
 */
class LHR_Webhooks {

	const OPTION = 'lhr_webhooks';

	/**
	 * Parsed "when" terms, keyed by webhook id.
	 *
	 * @var array[]|null
	 */
	private $compiled = null;

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'lhr_entry_inserted', array( $this, 'on_insert' ), 10, 2 );
		add_action( 'update_option_' . self::OPTION, array( $this, 'reset' ) );
	}

	/**
	 * Forget compiled triggers.
	 */
	public function reset() {
		$this->compiled = null;
	}

	/**
	 * Configured webhooks.
	 *
	 * @return array[]
	 */
	public static function all() {
		$hooks = get_option( self::OPTION, array() );
		return is_array( $hooks ) ? $hooks : array();
	}

	/**
	 * Check and normalize one webhook.
	 *
	 * @param array $hook Raw config.
	 * @return array|WP_Error
	 */
	public static function validate( array $hook ) {
		$id = isset( $hook['id'] ) ? sanitize_key( $hook['id'] ) : '';
		if ( '' === $id ) {
			return new WP_Error( 'lhr_webhook_id', __( 'Every webhook needs an id.', 'log-http-requests' ) );
		}
		if ( empty( $hook['when'] ) || ! is_string( $hook['when'] ) ) {
			/* translators: %s: webhook id */
			return new WP_Error( 'lhr_webhook_when', sprintf( __( 'Webhook "%s" needs a "when" search, e.g. status:429.', 'log-http-requests' ), $id ) );
		}
		if ( empty( $hook['url'] ) || ! preg_match( '#^https?://[^/\s]+#i', (string) $hook['url'] ) ) {
			/* translators: %s: webhook id */
			return new WP_Error( 'lhr_webhook_url', sprintf( __( 'Webhook "%s" needs an http(s) url.', 'log-http-requests' ), $id ) );
		}

		return array(
			'id'       => $id,
			'when'     => sanitize_text_field( $hook['when'] ),
			'url'      => esc_url_raw( $hook['url'] ),
			'secret'   => isset( $hook['secret'] ) ? (string) $hook['secret'] : '',
			'throttle' => isset( $hook['throttle'] ) ? absint( $hook['throttle'] ) : 60,
			'bodies'   => ! empty( $hook['bodies'] ),
			'enabled'  => ! isset( $hook['enabled'] ) || (bool) $hook['enabled'],
		);
	}

	/**
	 * Enabled webhooks with parsed triggers.
	 *
	 * @return array[]
	 */
	private function compiled() {
		if ( null === $this->compiled ) {
			$this->compiled = array();
			foreach ( self::all() as $hook ) {
				$hook = self::validate( (array) $hook );
				if ( ! is_wp_error( $hook ) && $hook['enabled'] ) {
					$hook['terms']    = LHR_Matcher::parse( $hook['when'] );
					$this->compiled[] = $hook;
				}
			}
		}
		return $this->compiled;
	}

	/**
	 * Queue deliveries for webhooks whose search matches a new entry.
	 *
	 * @param int   $id    Row id.
	 * @param array $entry Stored columns.
	 */
	public function on_insert( $id, $entry ) {
		if ( false !== strpos( (string) ( $entry['rule_action'] ?? '' ), 'hub' ) ) {
			return; // The hub's own deliveries never trigger webhooks.
		}

		foreach ( $this->compiled() as $hook ) {
			if ( ! $hook['terms'] || ! LHR_Matcher::entry_matches( $hook['terms'], $entry ) ) {
				continue;
			}

			// Throttle: one delivery per window; count what was skipped.
			$gate = 'lhr_wh_gate_' . $hook['id'];
			if ( $hook['throttle'] && get_transient( $gate ) ) {
				$skipped = (int) get_transient( $gate . '_skipped' );
				set_transient( $gate . '_skipped', $skipped + 1, DAY_IN_SECONDS );
				continue;
			}
			if ( $hook['throttle'] ) {
				set_transient( $gate, 1, $hook['throttle'] );
			}
			$skipped = (int) get_transient( $gate . '_skipped' );
			delete_transient( $gate . '_skipped' );

			LHR_Outbox::push(
				'webhook',
				$hook['id'],
				array(
					'entry_id' => (int) $id,
					'skipped'  => $skipped,
				)
			);
			LHR_Hub::instance()->nudge();
		}
	}

	/**
	 * Send one queued delivery.
	 *
	 * @param string $hook_id Webhook id.
	 * @param array  $job     Queued payload.
	 * @return true|WP_Error
	 */
	public static function deliver( $hook_id, array $job ) {
		$hook = null;
		foreach ( self::all() as $candidate ) {
			$candidate = self::validate( (array) $candidate );
			if ( ! is_wp_error( $candidate ) && $candidate['id'] === $hook_id ) {
				$hook = $candidate;
			}
		}
		if ( ! $hook || ! $hook['enabled'] ) {
			return new WP_Error( 'lhr_webhook_gone', 'Webhook removed or disabled.' );
		}

		$row = LHR_Store::instance()->get( (int) $job['entry_id'] );
		if ( ! $row ) {
			return new WP_Error( 'lhr_entry_gone', 'Entry no longer stored.' );
		}

		$body = (string) wp_json_encode(
			array(
				'event'           => 'lhr.match',
				'webhook'         => $hook['id'],
				'when'            => $hook['when'],
				'skipped_matches' => (int) ( $job['skipped'] ?? 0 ),
				'entry'           => LHR_Store::instance()->export( $row, $hook['bodies'] ),
			)
		);

		$headers = array(
			'Content-Type' => 'application/json',
			'User-Agent'   => 'LogHTTPRequests-Hub/' . LHR_VERSION,
			'X-LHR-Event'  => 'lhr.match',
		);
		if ( '' !== $hook['secret'] ) {
			$headers['X-LHR-Signature'] = 'sha256=' . hash_hmac( 'sha256', $body, $hook['secret'] );
		}

		return LHR_Hub::post( $hook['url'], $body, $headers );
	}
}
