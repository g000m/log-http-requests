<?php
/**
 * Log hub bootstrap: loads the hub pieces and runs the background worker.
 *
 *   LHR_Recorder   WP HTTP API capture, incl. short-circuited requests
 *   LHR_Rules      block / mock / rewrite / mutate / tag, with dry run
 *   LHR_REST       ingest endpoint and read API
 *   LHR_MCP        read-only MCP server
 *   LHR_Webhooks   search-triggered webhook actions (queued in LHR_Outbox)
 *   LHR_Forwarders batched shipping to aggregators
 *
 * The worker (hook lhr_hub_tick) sends queued webhooks and forwarder
 * batches. It runs every minute on WP-Cron, as an Action Scheduler async
 * action when that library is present, or from `wp lhr hub run`.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Hub bootstrap and worker.
 */
class LHR_Hub {

	const TICK = 'lhr_hub_tick';

	/**
	 * Singleton.
	 *
	 * @var LHR_Hub|null
	 */
	private static $instance = null;

	/**
	 * Whether a nudge was already sent in this PHP request.
	 *
	 * @var bool
	 */
	private $nudged = false;

	/**
	 * Get the instance.
	 *
	 * @return LHR_Hub
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Load classes and register hooks.
	 */
	public function boot() {
		$dir = __DIR__;
		require_once $dir . '/class-lhr-matcher.php';
		require_once $dir . '/class-lhr-context.php';
		require_once $dir . '/class-lhr-store.php';
		require_once $dir . '/class-lhr-recorder.php';
		require_once $dir . '/class-lhr-rules.php';
		require_once $dir . '/class-lhr-sources.php';
		require_once $dir . '/class-lhr-outbox.php';
		require_once $dir . '/class-lhr-webhooks.php';
		require_once $dir . '/forwarders/class-lhr-forwarder.php';
		require_once $dir . '/forwarders/class-lhr-forwarder-http.php';
		require_once $dir . '/forwarders/class-lhr-forwarder-loki.php';
		require_once $dir . '/forwarders/class-lhr-forwarder-datadog.php';
		require_once $dir . '/forwarders/class-lhr-forwarder-betterstack.php';
		require_once $dir . '/class-lhr-forwarders.php';
		require_once $dir . '/class-lhr-mcp.php';
		require_once $dir . '/class-lhr-rest.php';
		require_once $dir . '/class-lhr-abilities.php';

		LHR_Recorder::instance()->register();
		LHR_Rules::instance()->register();
		( new LHR_Webhooks() )->register();
		( new LHR_REST() )->register();
		( new LHR_Abilities() )->register();

		if ( is_admin() ) {
			require_once $dir . '/class-lhr-admin.php';
			( new LHR_Admin() )->register();
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			require_once $dir . '/class-lhr-cli.php';
			WP_CLI::add_command( 'lhr', 'LHR_CLI' );
		}

		add_filter( 'cron_schedules', array( $this, 'schedules' ) ); // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- one-minute worker, only while something is configured.
		add_action( self::TICK, array( $this, 'tick' ) );
		add_action( 'init', array( $this, 'schedule' ) );
	}

	/**
	 * One-minute cron interval.
	 *
	 * @param array $schedules Schedules.
	 * @return array
	 */
	public function schedules( $schedules ) {
		$schedules['lhr_minute'] = array(
			'interval' => MINUTE_IN_SECONDS,
			'display'  => __( 'Every minute (Log HTTP Requests hub)', 'log-http-requests' ),
		);
		return $schedules;
	}

	/**
	 * Whether anything needs the worker.
	 *
	 * @return bool
	 */
	public function has_work() {
		return (bool) ( LHR_Forwarders::all() || LHR_Webhooks::all() );
	}

	/**
	 * Keep the recurring worker scheduled while forwarders or webhooks exist.
	 */
	public function schedule() {
		$next = wp_next_scheduled( self::TICK );
		if ( $this->has_work() && ! $next ) {
			wp_schedule_event( time() + MINUTE_IN_SECONDS, 'lhr_minute', self::TICK );
		} elseif ( ! $this->has_work() && $next ) {
			wp_clear_scheduled_hook( self::TICK );
		}
	}

	/**
	 * Ask for a worker run soon (new webhook job or ingested events).
	 */
	public function nudge() {
		if ( $this->nudged || ! $this->has_work() ) {
			return;
		}
		$this->nudged = true;

		if ( function_exists( 'as_enqueue_async_action' ) ) {
			as_enqueue_async_action( self::TICK, array(), 'lhr', true );
		}
		// Otherwise the every-minute event covers it.
	}

	/**
	 * Worker: send due webhooks, then one batch per forwarder. A short lock
	 * keeps overlapping cron runs from sending twice.
	 *
	 * @return array|false Results, or false if another run holds the lock.
	 */
	public function tick() {
		$lock = 'lhr_hub_lock';
		if ( ! add_option( $lock, time(), '', false ) ) {
			if ( time() - (int) get_option( $lock ) < 5 * MINUTE_IN_SECONDS ) {
				return false;
			}
			update_option( $lock, time(), false ); // Stale lock.
		}

		try {
			$results = array(
				'webhooks'   => LHR_Outbox::process(),
				'forwarders' => LHR_Forwarders::process(),
			);
		} finally {
			delete_option( $lock );
		}

		update_option( 'lhr_hub_last_tick', time(), false );

		return $results;
	}

	/**
	 * POST from the hub. Uses wp_safe_remote_post() so a webhook or
	 * forwarder URL can't reach private addresses (allow extra ports with
	 * the http_allowed_safe_ports filter). The request is flagged internal:
	 * it is logged with action "hub" and never triggers rules, webhooks or
	 * forwarding.
	 *
	 * @param string $url     URL.
	 * @param string $body    Body.
	 * @param array  $headers Headers.
	 * @return true|WP_Error
	 */
	public static function post( $url, $body, array $headers ) {
		$response = wp_safe_remote_post(
			$url,
			array(
				'body'          => $body,
				'headers'       => $headers,
				'timeout'       => (int) apply_filters( 'lhr_hub_timeout', 10 ),
				'redirection'   => 0,
				'_lhr_internal' => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'lhr_http_' . $code, sprintf( 'HTTP %d from %s', $code, wp_parse_url( $url, PHP_URL_HOST ) ) );
		}

		return true;
	}
}
