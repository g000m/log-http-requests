<?php
/**
 * Durable queue for outgoing deliveries (webhooks), with retry and backoff.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

/**
 * Outbox table access.
 */
class LHR_Outbox {

	const MAX_ATTEMPTS = 5;

	/**
	 * Table name.
	 *
	 * @return string
	 */
	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'lhr_outbox';
	}

	/**
	 * Queue a job.
	 *
	 * @param string $kind    Job kind (webhook).
	 * @param string $target  Target id.
	 * @param array  $payload Payload.
	 * @return int Job id.
	 */
	public static function push( $kind, $target, array $payload ) {
		global $wpdb;

		$now = gmdate( 'Y-m-d H:i:s' );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- custom queue table.
		$wpdb->insert(
			self::table(),
			array(
				'kind'         => $kind,
				'target'       => $target,
				'payload'      => wp_json_encode( $payload ),
				'status'       => 'pending',
				'next_attempt' => $now,
				'date_added'   => $now,
			),
			array( '%s', '%s', '%s', '%s', '%s', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Send due jobs.
	 *
	 * @param int $limit Max jobs this run.
	 * @return array{sent: int, failed: int}
	 */
	public static function process( $limit = 25 ) {
		global $wpdb;

		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- table name only.
		$jobs = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE status = 'pending' AND next_attempt <= %s ORDER BY id ASC LIMIT %d", gmdate( 'Y-m-d H:i:s' ), absint( $limit ) ), ARRAY_A );

		$result = array(
			'sent'   => 0,
			'failed' => 0,
		);

		foreach ( (array) $jobs as $job ) {
			$payload = json_decode( (string) $job['payload'], true );
			$sent    = ( 'webhook' === $job['kind'] )
				? LHR_Webhooks::deliver( $job['target'], is_array( $payload ) ? $payload : array() )
				: new WP_Error( 'lhr_kind', 'Unknown job kind.' );

			if ( true === $sent ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$wpdb->delete( $table, array( 'id' => (int) $job['id'] ), array( '%d' ) );
				++$result['sent'];
				continue;
			}

			$attempts = (int) $job['attempts'] + 1;
			$gone     = in_array( $sent->get_error_code(), array( 'lhr_webhook_gone', 'lhr_entry_gone' ), true );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update(
				$table,
				array(
					'attempts'     => $attempts,
					'status'       => ( $gone || $attempts >= self::MAX_ATTEMPTS ) ? 'failed' : 'pending',
					// 1, 2, 4, 8 minutes.
					'next_attempt' => gmdate( 'Y-m-d H:i:s', time() + 60 * ( 2 ** ( $attempts - 1 ) ) ),
					'last_error'   => substr( $sent->get_error_message(), 0, 500 ),
				),
				array( 'id' => (int) $job['id'] ),
				array( '%d', '%s', '%s', '%s' ),
				array( '%d' )
			);
			++$result['failed'];
		}

		return $result;
	}

	/**
	 * Counts by status, and the latest failures.
	 *
	 * @return array
	 */
	public static function summary() {
		global $wpdb;
		$table = self::table();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- table name only.
		$counts = $wpdb->get_results( "SELECT status, COUNT(*) AS n FROM $table GROUP BY status", ARRAY_A );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery -- table name only.
		$failed = $wpdb->get_results( "SELECT id, target, attempts, last_error, date_added FROM $table WHERE status = 'failed' ORDER BY id DESC LIMIT 5", ARRAY_A );

		$out = array(
			'pending' => 0,
			'failed'  => 0,
			'recent'  => (array) $failed,
		);
		foreach ( (array) $counts as $row ) {
			$out[ $row['status'] ] = (int) $row['n'];
		}
		return $out;
	}
}
