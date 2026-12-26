<?php
/**
 * WP-CLI: wp lhr ...
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Manage the Log HTTP Requests hub.
 */
class LHR_CLI {

	/**
	 * Manage ingest sources.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : create, list or revoke.
	 *
	 * [<slug>]
	 * : Source name (stored in the source column).
	 *
	 * [--label=<label>]
	 * : Display name.
	 *
	 * [--rate=<per-minute>]
	 * : Events per minute. Default 600.
	 *
	 * ## EXAMPLES
	 *
	 *     wp lhr source create shop --label="Shop worker"
	 *     wp lhr source list
	 *     wp lhr source revoke shop
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Assoc args.
	 */
	public function source( $args, $assoc ) {
		$action = $args[0] ?? 'list';
		$slug   = $args[1] ?? '';

		if ( 'create' === $action ) {
			$token = LHR_Sources::create( $slug, $assoc['label'] ?? '', (int) ( $assoc['rate'] ?? 600 ) );
			if ( is_wp_error( $token ) ) {
				WP_CLI::error( $token->get_error_message() );
			}
			WP_CLI::success( "Source \"$slug\" created. Token (shown once):" );
			WP_CLI::line( $token );
			return;
		}

		if ( 'revoke' === $action ) {
			LHR_Sources::revoke( $slug ) ? WP_CLI::success( "Revoked $slug." ) : WP_CLI::error( "No source $slug." );
			return;
		}

		$rows = array();
		foreach ( LHR_Sources::all() as $key => $source ) {
			$rows[] = array(
				'source'     => $key,
				'label'      => $source['label'],
				'token'      => $source['hint'],
				'rate_limit' => $source['rate_limit'],
				'last_seen'  => $source['last_seen'] ? gmdate( 'c', $source['last_seen'] ) : '-',
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'source', 'label', 'token', 'rate_limit', 'last_seen' ) );
	}

	/**
	 * Run the hub worker now, or show its status.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : run or status.
	 *
	 * @param array $args Positional args.
	 */
	public function hub( $args ) {
		if ( 'run' === ( $args[0] ?? 'status' ) ) {
			$result = LHR_Hub::instance()->tick();
			if ( false === $result ) {
				WP_CLI::warning( 'Another worker run is in progress.' );
				return;
			}
			WP_CLI::line( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		$status = array(
			'last_tick'  => (int) get_option( 'lhr_hub_last_tick', 0 ),
			'next_tick'  => (int) wp_next_scheduled( LHR_Hub::TICK ),
			'outbox'     => LHR_Outbox::summary(),
			'forwarders' => array(),
		);
		foreach ( LHR_Forwarders::all() as $config ) {
			$id                          = sanitize_key( $config['id'] ?? '' );
			$status['forwarders'][ $id ] = LHR_Forwarders::state( $id );
		}
		WP_CLI::line( (string) wp_json_encode( $status, JSON_PRETTY_PRINT ) );
	}

	/**
	 * Search the log.
	 *
	 * ## OPTIONS
	 *
	 * [<query>]
	 * : Search string, same syntax as the admin screen.
	 *
	 * [--limit=<n>]
	 * : Rows. Default 20.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Assoc args.
	 */
	public function search( $args, $assoc ) {
		$result = LHR_Store::instance()->search(
			array(
				'search'   => $args[0] ?? '',
				'per_page' => (int) ( $assoc['limit'] ?? 20 ),
			)
		);
		$rows   = array();
		foreach ( $result['rows'] as $row ) {
			$rows[] = array(
				'id'      => $row['id'],
				'source'  => $row['source'] ?? 'http',
				'status'  => $row['status_code'] ?? '-',
				'action'  => $row['rule_action'] ?? '',
				'caller'  => $row['caller'] ?? '',
				'message' => LHR_Store::instance()->message( $row ),
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'source', 'status', 'action', 'caller', 'message' ) );
		WP_CLI::line( $result['total'] . ' total' );
	}

	/**
	 * List rules, or test which rules match a URL.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list or test.
	 *
	 * [<url>]
	 * : URL to test.
	 *
	 * [--method=<method>]
	 * : Method for test. Default GET.
	 *
	 * [--caller=<caller>]
	 * : Caller for test, e.g. plugin:woocommerce.
	 *
	 * [--in=<context>]
	 * : Context for test (admin, front, cron, rest, ajax, cli). Default cli.
	 *
	 * @param array $args  Positional args.
	 * @param array $assoc Assoc args.
	 */
	public function rules( $args, $assoc ) {
		$rules = LHR_Rules::instance()->rules();

		if ( 'test' === ( $args[0] ?? 'list' ) ) {
			$url   = $args[1] ?? '';
			$state = array(
				'caller'  => $assoc['caller'] ?? 'core',
				'context' => $assoc['in'] ?? 'cli',
			);
			$hit   = array();
			foreach ( $rules as $rule ) {
				if ( LHR_Rules::instance()->rule_matches( $rule, $url, array( 'method' => $assoc['method'] ?? 'GET' ), $state ) ) {
					$hit[] = $rule['id'] . ' (' . $rule['action'] . ( $rule['dry_run'] ? ', dry run' : '' ) . ')';
				}
			}
			WP_CLI::line( $hit ? implode( "\n", $hit ) : 'No rule matches.' );
			return;
		}

		$rows = array();
		foreach ( $rules as $rule ) {
			$rows[] = array(
				'id'      => $rule['id'],
				'action'  => $rule['action'],
				'match'   => wp_json_encode( $rule['match'] ),
				'dry_run' => $rule['dry_run'] ? 'yes' : 'no',
				'origin'  => $rule['origin'],
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'id', 'action', 'match', 'dry_run', 'origin' ) );
	}

	/**
	 * Install or remove a must-use loader, so the logger starts before other
	 * plugins and records requests they make while loading.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : install or uninstall.
	 *
	 * @param array $args Positional args.
	 */
	public function mu( $args ) {
		$file = WPMU_PLUGIN_DIR . '/lhr-loader.php';

		if ( 'uninstall' === ( $args[0] ?? '' ) ) {
			if ( file_exists( $file ) ) {
				wp_delete_file( $file );
			}
			WP_CLI::success( 'Loader removed.' );
			return;
		}

		$basename = LHR_BASENAME;
		$code     = "<?php\n/**\n * Plugin Name: Log HTTP Requests (early loader)\n * Description: Loads Log HTTP Requests before other plugins. Remove with: wp lhr mu uninstall\n */\n\n"
			. "defined( 'ABSPATH' ) || exit;\n\n"
			. '$lhr_main = WP_PLUGIN_DIR . ' . var_export( '/' . $basename, true ) . ";\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export -- writing PHP source.
			. 'if ( file_exists( $lhr_main ) && in_array( ' . var_export( $basename, true ) . ", (array) get_option( 'active_plugins', array() ), true ) ) {\n" // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_var_export
			. "\trequire_once \$lhr_main;\n}\nunset( \$lhr_main );\n";

		wp_mkdir_p( WPMU_PLUGIN_DIR );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI only.
		if ( false === file_put_contents( $file, $code ) ) {
			WP_CLI::error( 'Could not write ' . $file );
		}
		WP_CLI::success( 'Loader installed at ' . $file );
	}
}
