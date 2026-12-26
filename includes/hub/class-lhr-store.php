<?php
/**
 * Log storage shared by HTTP API requests and ingested events.
 *
 * One table (wp_lhr_log) holds both, so one search, one read API and one
 * forwarding pipeline cover everything. HTTP rows keep the original columns;
 * hub columns (source, level, caller, ...) were added in schema version 3.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Entry model and repository.
 */
class LHR_Store {

	/**
	 * Column => wpdb format, for every writable column.
	 */
	const COLUMNS = array(
		'url'              => '%s',
		'request_args'     => '%s',
		'response'         => '%s',
		'response_headers' => '%s',
		'runtime'          => '%f',
		'date_added'       => '%s',
		'source'           => '%s',
		'level'            => '%s',
		'method'           => '%s',
		'status_code'      => '%d',
		'host'             => '%s',
		'caller'           => '%s',
		'context'          => '%s',
		'page'             => '%s',
		'rule_id'          => '%s',
		'rule_action'      => '%s',
		'message'          => '%s',
		'meta'             => '%s',
	);

	/**
	 * Columns that only exist from schema version 3.
	 */
	const HUB_COLUMNS = array( 'source', 'level', 'method', 'status_code', 'host', 'caller', 'context', 'page', 'rule_id', 'rule_action', 'message', 'meta' );

	/**
	 * Levels an entry can have.
	 */
	const LEVELS = array( 'debug', 'info', 'notice', 'warning', 'error', 'critical' );

	/**
	 * Singleton.
	 *
	 * @var LHR_Store|null
	 */
	private static $instance = null;

	/**
	 * Search parser and SQL builder.
	 *
	 * @var LHR_Query|null
	 */
	private $query = null;

	/**
	 * Get the instance.
	 *
	 * @return LHR_Store
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * The LHR_Query instance used for search parsing and SQL conditions.
	 *
	 * @return LHR_Query
	 */
	public function query() {
		if ( null === $this->query ) {
			require_once LHR_DIR . '/includes/class-query.php';
			$this->query = new LHR_Query();
		}
		return $this->query;
	}

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public function table() {
		global $wpdb;
		return $wpdb->prefix . 'lhr_log';
	}

	/**
	 * Whether the hub columns exist yet.
	 *
	 * @return bool
	 */
	public function has_hub_schema() {
		return 3 <= (int) get_option( 'lhr_db_version', 1 );
	}

	/**
	 * Write an entry. Unknown keys are dropped, long values are cut, and
	 * listeners (webhooks) get the stored row.
	 *
	 * @param array $entry Column => value.
	 * @return int Row id, or 0 on failure.
	 */
	public function insert( array $entry ) {
		global $wpdb;

		$entry = $this->normalize( $entry );

		$data    = array();
		$formats = array();
		foreach ( self::COLUMNS as $column => $format ) {
			if ( ! array_key_exists( $column, $entry ) || null === $entry[ $column ] ) {
				continue;
			}
			if ( ! $this->has_hub_schema() && in_array( $column, self::HUB_COLUMNS, true ) ) {
				continue;
			}
			$data[ $column ] = $entry[ $column ];
			$formats[]       = $format;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom log table.
		if ( ! $wpdb->insert( $this->table(), $data, $formats ) ) {
			return 0;
		}

		$id          = (int) $wpdb->insert_id;
		$entry['id'] = $id;

		/**
		 * An entry was stored.
		 *
		 * @param int   $id    Row id.
		 * @param array $entry Stored columns.
		 */
		do_action( 'lhr_entry_inserted', $id, $entry );

		return $id;
	}

	/**
	 * Fill defaults and enforce sizes.
	 *
	 * @param array $entry Entry.
	 * @return array
	 */
	private function normalize( array $entry ) {
		$entry = wp_parse_args(
			$entry,
			array(
				'source'     => 'http',
				'level'      => 'info',
				'date_added' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		if ( ! in_array( $entry['level'], self::LEVELS, true ) ) {
			$entry['level'] = 'info';
		}

		if ( empty( $entry['host'] ) && ! empty( $entry['url'] ) ) {
			$entry['host'] = strtolower( (string) wp_parse_url( $entry['url'], PHP_URL_HOST ) );
		}

		$limits = array(
			'source'      => 64,
			'level'       => 16,
			'method'      => 10,
			'host'        => 191,
			'caller'      => 191,
			'context'     => 16,
			'page'        => 255,
			'rule_id'     => 191,
			'rule_action' => 191,
			'message'     => 8192,
		);
		foreach ( $limits as $column => $max ) {
			if ( isset( $entry[ $column ] ) && is_string( $entry[ $column ] ) && strlen( $entry[ $column ] ) > $max ) {
				$entry[ $column ] = substr( $entry[ $column ], 0, $max );
			}
		}

		if ( isset( $entry['meta'] ) && ! is_string( $entry['meta'] ) ) {
			$entry['meta'] = empty( $entry['meta'] ) ? null : wp_json_encode( $entry['meta'] );
		}

		if ( isset( $entry['status_code'] ) ) {
			$entry['status_code'] = $entry['status_code'] ? (int) $entry['status_code'] : null;
		}

		return $entry;
	}

	/**
	 * SQL WHERE clause and values for a search string.
	 *
	 * @param string $search Search string.
	 * @param array  $args   Values for prepare(), appended to.
	 * @return string[] SQL conditions.
	 */
	public function conditions( $search, array &$args ) {
		$conditions = array();
		foreach ( $this->query()->parse_search( (string) $search ) as $term ) {
			$conditions[] = $this->query()->search_condition( $term, $args );
		}
		return $conditions;
	}

	/**
	 * Search entries for the read API and MCP.
	 *
	 * @param array $args {
	 *     Search arguments.
	 *
	 *     @type string $search   Search string (admin syntax).
	 *     @type int    $page     Page, from 1.
	 *     @type int    $per_page Rows per page, max 200.
	 *     @type int    $since_id Only rows with a higher id.
	 *     @type string $order    ASC or DESC (by id).
	 * }
	 * @return array{rows: array[], total: int, page: int, per_page: int}
	 */
	public function search( array $args ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'search'   => '',
				'page'     => 1,
				'per_page' => 25,
				'since_id' => 0,
				'order'    => 'DESC',
			)
		);

		$page     = max( 1, absint( $args['page'] ) );
		$per_page = min( 200, max( 1, absint( $args['per_page'] ) ) );
		$order    = 'ASC' === strtoupper( (string) $args['order'] ) ? 'ASC' : 'DESC';
		$values   = array();

		$conditions = $this->conditions( $args['search'], $values );
		if ( $args['since_id'] ) {
			$conditions[] = 'id > %d';
			$values[]     = absint( $args['since_id'] );
		}
		$where = $conditions ? 'WHERE ' . implode( ' AND ', $conditions ) : '';

		$count_sql = "SELECT COUNT(*) FROM {$this->table()} $where";
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery -- conditions are built with placeholders.
		$total = (int) $wpdb->get_var( $values ? $wpdb->prepare( $count_sql, ...$values ) : $count_sql );

		$values[] = ( $page - 1 ) * $per_page;
		$values[] = $per_page;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- conditions are built with placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table()} $where ORDER BY id $order LIMIT %d, %d", ...$values ), ARRAY_A );

		return array(
			'rows'     => array_map( array( $this, 'hydrate' ), (array) $rows ),
			'total'    => $total,
			'page'     => $page,
			'per_page' => $per_page,
		);
	}

	/**
	 * Rows after an id, for forwarders.
	 *
	 * @param int    $after_id Cursor.
	 * @param int    $limit    Max rows.
	 * @param string $search   Optional filter in search syntax.
	 * @return array[]
	 */
	public function after( $after_id, $limit, $search = '' ) {
		global $wpdb;

		$values     = array( absint( $after_id ) );
		$conditions = array_merge( array( 'id > %d' ), $this->conditions( $search, $values ) );
		if ( $this->has_hub_schema() ) {
			// Never forward the hub's own deliveries.
			$conditions[] = "COALESCE(rule_action, '') <> 'hub'";
		}
		$values[] = max( 1, absint( $limit ) );

		$where = implode( ' AND ', $conditions );
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- conditions are built with placeholders.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE $where ORDER BY id ASC LIMIT %d", ...$values ), ARRAY_A );

		return array_map( array( $this, 'hydrate' ), (array) $rows );
	}

	/**
	 * One entry.
	 *
	 * @param int $id Row id.
	 * @return array|null
	 */
	public function get( $id ) {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- table name only.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$this->table()} WHERE id = %d", absint( $id ) ), ARRAY_A );
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Highest id, or 0.
	 *
	 * @return int
	 */
	public function max_id() {
		global $wpdb;
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- table name only.
		return (int) $wpdb->get_var( "SELECT MAX(id) FROM {$this->table()}" );
	}

	/**
	 * Counts over the last hours, grouped by source, level, status, host,
	 * caller and rule action.
	 *
	 * @param int    $hours  Window.
	 * @param string $search Optional filter.
	 * @return array
	 */
	public function stats( $hours = 24, $search = '' ) {
		global $wpdb;

		$hours  = min( 24 * 30, max( 1, absint( $hours ) ) );
		$values = array( gmdate( 'Y-m-d H:i:s', time() - $hours * HOUR_IN_SECONDS ) );
		$where  = 'WHERE ' . implode( ' AND ', array_merge( array( 'date_added >= %s' ), $this->conditions( $search, $values ) ) );

		$stats = array(
			'hours' => $hours,
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
			'total' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$this->table()} $where", ...$values ) ),
		);

		if ( ! $this->has_hub_schema() ) {
			return $stats;
		}

		foreach ( array( 'source', 'level', 'status_code', 'host', 'caller', 'rule_action' ) as $column ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- column from a fixed list.
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT $column AS k, COUNT(*) AS n FROM {$this->table()} $where GROUP BY $column ORDER BY n DESC LIMIT 10", ...$values ), ARRAY_A );

			$stats[ 'by_' . $column ] = array();
			foreach ( (array) $rows as $row ) {
				$key                              = ( null === $row['k'] || '' === $row['k'] ) ? '-' : (string) $row['k'];
				$stats[ 'by_' . $column ][ $key ] = (int) $row['n'];
			}
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery
		$stats['slowest'] = $wpdb->get_results( $wpdb->prepare( "SELECT id, url, runtime FROM {$this->table()} $where AND url IS NOT NULL ORDER BY CAST(runtime AS DECIMAL(10,4)) DESC LIMIT 5", ...$values ), ARRAY_A );

		return $stats;
	}

	/**
	 * Decode a database row into API shape.
	 *
	 * @param array $row Raw row.
	 * @return array
	 */
	public function hydrate( array $row ) {
		$row['id']      = (int) $row['id'];
		$row['runtime'] = isset( $row['runtime'] ) ? round( (float) $row['runtime'], 4 ) : null;
		$row['time']    = gmdate( 'c', strtotime( $row['date_added'] . ' UTC' ) );

		if ( empty( $row['status_code'] ) && ! empty( $row['response'] ) ) {
			$response = json_decode( $row['response'], true );
			if ( ! empty( $response['response']['code'] ) ) {
				$row['status_code'] = (int) $response['response']['code'];
			}
		}
		$row['status_code'] = empty( $row['status_code'] ) ? null : (int) $row['status_code'];

		foreach ( array( 'meta', 'response_headers' ) as $column ) {
			if ( isset( $row[ $column ] ) && is_string( $row[ $column ] ) ) {
				$row[ $column ] = json_decode( $row[ $column ], true );
			}
		}

		return $row;
	}

	/**
	 * Compact, aggregator-friendly shape of an entry. Request and response
	 * bodies are left out unless asked for.
	 *
	 * @param array $row            Hydrated row.
	 * @param bool  $include_bodies Include request args and response.
	 * @return array
	 */
	public function export( array $row, $include_bodies = false ) {
		$out = array(
			'id'      => (int) $row['id'],
			'time'    => $row['time'] ?? gmdate( 'c' ),
			'site'    => wp_parse_url( home_url(), PHP_URL_HOST ),
			'source'  => $row['source'] ?? 'http',
			'level'   => $row['level'] ?? 'info',
			'message' => $this->message( $row ),
		);

		if ( ! empty( $row['url'] ) ) {
			$out['http'] = array(
				'method'  => $row['method'] ?? null,
				'url'     => $row['url'],
				'host'    => $row['host'] ?? null,
				'status'  => $row['status_code'] ?? null,
				'runtime' => $row['runtime'] ?? null,
			);
		}

		foreach ( array( 'caller', 'context', 'page' ) as $key ) {
			if ( ! empty( $row[ $key ] ) ) {
				$out[ $key ] = $row[ $key ];
			}
		}

		if ( ! empty( $row['rule_id'] ) || ! empty( $row['rule_action'] ) ) {
			$out['rule'] = array(
				'id'     => $row['rule_id'] ?? null,
				'action' => $row['rule_action'] ?? null,
			);
		}

		if ( ! empty( $row['meta'] ) ) {
			$out['meta'] = $row['meta'];
		}

		if ( $include_bodies ) {
			$out['request_args']     = isset( $row['request_args'] ) ? json_decode( (string) $row['request_args'], true ) : null;
			$out['response']         = isset( $row['response'] ) ? json_decode( (string) $row['response'], true ) : null;
			$out['response_headers'] = $row['response_headers'] ?? null;
		}

		return $out;
	}

	/**
	 * One-line message: the stored message, or "GET host/path 200 0.12s".
	 *
	 * @param array $row Hydrated row.
	 * @return string
	 */
	public function message( array $row ) {
		if ( ! empty( $row['message'] ) ) {
			return (string) $row['message'];
		}

		$parts = array_filter(
			array(
				$row['method'] ?? '',
				$row['url'] ?? '',
				$row['status_code'] ?? '',
				isset( $row['runtime'] ) ? round( (float) $row['runtime'], 3 ) . 's' : '',
				! empty( $row['rule_action'] ) ? '[' . $row['rule_action'] . ']' : '',
			),
			'strlen'
		);

		return implode( ' ', $parts );
	}
}
