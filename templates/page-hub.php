<?php
/**
 * Hub tab: endpoints, ingest sources, forwarders, webhooks.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

$lhr_ingest     = rest_url( LHR_REST::NS . '/ingest' );
$lhr_logs       = rest_url( LHR_REST::NS . '/logs' );
$lhr_mcp        = rest_url( LHR_REST::NS . '/mcp' );
$lhr_forwarders = array_values(
	array_filter(
		array_map(
			function ( $config ) {
				$config = LHR_Forwarders::validate( (array) $config );
				return is_wp_error( $config ) ? null : $config;
			},
			LHR_Forwarders::all()
		)
	)
);
$lhr_webhooks   = LHR_Webhooks::all();
$lhr_outbox     = LHR_Outbox::summary();
$lhr_last_tick  = (int) get_option( 'lhr_hub_last_tick', 0 );
?>
<div class="lhr-hub-tab">
	<h3><?php esc_html_e( 'Endpoints', 'log-http-requests' ); ?></h3>
	<table class="widefat striped lhr-endpoints">
		<tr>
			<td><strong><?php esc_html_e( 'Ingest', 'log-http-requests' ); ?></strong></td>
			<td><code>POST <?php echo esc_html( $lhr_ingest ); ?></code></td>
			<td><?php esc_html_e( 'Anything can log here with a source token. JSON event, list of events, or NDJSON. Max 100 events, 256 KB.', 'log-http-requests' ); ?></td>
		</tr>
		<tr>
			<td><strong><?php esc_html_e( 'Read API', 'log-http-requests' ); ?></strong></td>
			<td><code>GET <?php echo esc_html( $lhr_logs ); ?>?search=status:5</code></td>
			<td><?php esc_html_e( 'Same search syntax as the Log tab. Also /logs/<id>, /stats and /rules. Application password, read capability.', 'log-http-requests' ); ?></td>
		</tr>
		<tr>
			<td><strong><?php esc_html_e( 'MCP server', 'log-http-requests' ); ?></strong></td>
			<td><code>POST <?php echo esc_html( $lhr_mcp ); ?></code></td>
			<td><?php esc_html_e( 'Read-only tools: search_logs, get_log, log_stats, list_rules, search_syntax. Also registered as WordPress Abilities.', 'log-http-requests' ); ?></td>
		</tr>
	</table>
	<pre class="lhr-code">curl -X POST <?php echo esc_html( $lhr_ingest ); ?> \
	-H "Authorization: Bearer lhr_..." -H "Content-Type: application/json" \
	-d '{"message":"Order 1042 sync failed","level":"error","meta":{"order":1042}}'</pre>

	<h3><?php esc_html_e( 'Ingest sources', 'log-http-requests' ); ?></h3>
	<table class="widefat striped">
		<thead><tr>
			<th><?php esc_html_e( 'Source', 'log-http-requests' ); ?></th>
			<th><?php esc_html_e( 'Token', 'log-http-requests' ); ?></th>
			<th><?php esc_html_e( 'Limit / min', 'log-http-requests' ); ?></th>
			<th><?php esc_html_e( 'Last event', 'log-http-requests' ); ?></th>
			<th></th>
		</tr></thead>
		<tbody>
		<?php foreach ( LHR_Sources::all() as $lhr_slug => $lhr_source ) : ?>
			<tr>
				<td><strong><?php echo esc_html( $lhr_source['label'] ); ?></strong> <code>source:<?php echo esc_html( $lhr_slug ); ?></code></td>
				<td><code><?php echo esc_html( $lhr_source['hint'] ); ?></code></td>
				<td><?php echo esc_html( (string) $lhr_source['rate_limit'] ); ?></td>
				<td><?php echo $lhr_source['last_seen'] ? esc_html( human_time_diff( $lhr_source['last_seen'] ) . ' ago' ) : '-'; ?></td>
				<td>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="lhr_source">
						<input type="hidden" name="slug" value="<?php echo esc_attr( $lhr_slug ); ?>">
						<input type="hidden" name="revoke" value="1">
						<?php wp_nonce_field( 'lhr_source' ); ?>
						<button class="button-link button-link-delete"><?php esc_html_e( 'Revoke', 'log-http-requests' ); ?></button>
					</form>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="lhr-inline-form">
		<input type="hidden" name="action" value="lhr_source">
		<?php wp_nonce_field( 'lhr_source' ); ?>
		<input type="text" name="slug" placeholder="<?php esc_attr_e( 'name, e.g. shop-worker', 'log-http-requests' ); ?>" required>
		<input type="text" name="label" placeholder="<?php esc_attr_e( 'label', 'log-http-requests' ); ?>">
		<input type="number" name="rate" value="600" min="1" title="<?php esc_attr_e( 'Events per minute', 'log-http-requests' ); ?>">
		<button class="button"><?php esc_html_e( 'Create source', 'log-http-requests' ); ?></button>
	</form>

	<h3><?php esc_html_e( 'Forwarders', 'log-http-requests' ); ?></h3>
	<p class="description">
		<?php esc_html_e( 'Ship new entries to log services in batches from the background worker. Types: http (generic JSON, e.g. a Cloudflare Worker), loki, datadog, betterstack. Optional filter uses the search syntax. New forwarders start at the current end of the log.', 'log-http-requests' ); ?>
	</p>
	<?php if ( $lhr_forwarders ) : ?>
	<table class="widefat striped">
		<thead><tr>
			<th><?php esc_html_e( 'Forwarder', 'log-http-requests' ); ?></th>
			<th><?php esc_html_e( 'Filter', 'log-http-requests' ); ?></th>
			<th><?php esc_html_e( 'Sent', 'log-http-requests' ); ?></th>
			<th><?php esc_html_e( 'Cursor', 'log-http-requests' ); ?></th>
			<th><?php esc_html_e( 'Status', 'log-http-requests' ); ?></th>
		</tr></thead>
		<tbody>
		<?php foreach ( $lhr_forwarders as $lhr_fwd ) : ?>
			<?php $lhr_state = LHR_Forwarders::state( $lhr_fwd['id'] ); ?>
			<tr>
				<td><strong><?php echo esc_html( $lhr_fwd['id'] ); ?></strong> <code><?php echo esc_html( $lhr_fwd['type'] ); ?></code><br><span class="description"><?php echo esc_html( $lhr_fwd['url'] ); ?></span></td>
				<td><code><?php echo esc_html( $lhr_fwd['filter'] ? $lhr_fwd['filter'] : '-' ); ?></code></td>
				<td><?php echo esc_html( (string) $lhr_state['sent'] ); ?></td>
				<td><?php echo esc_html( null === $lhr_state['cursor'] ? '-' : '#' . $lhr_state['cursor'] ); ?></td>
				<td>
					<?php
					if ( $lhr_state['retry_at'] > time() ) {
						echo '<span class="lhr-bad">' . esc_html( $lhr_state['last_error'] ) . '</span>';
					} elseif ( $lhr_state['last_ok'] ) {
						echo '<span class="lhr-ok">' . esc_html( sprintf( /* translators: %s: time */ __( 'OK %s ago', 'log-http-requests' ), human_time_diff( $lhr_state['last_ok'] ) ) ) . '</span>';
					} else {
						esc_html_e( 'Waiting for entries', 'log-http-requests' );
					}
					?>
				</td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>
	<?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="lhr_save_hub">
		<input type="hidden" name="which" value="forwarders">
		<?php wp_nonce_field( 'lhr_save_hub' ); ?>
		<textarea name="forwarders" class="large-text code lhr-json" rows="8" spellcheck="false" placeholder='[{"id":"loki","type":"loki","url":"https://logs.example.com","token":"user:key","filter":"-action:hub"}]'><?php echo esc_textarea( LHR_Admin::masked_json( $lhr_forwarders ) ); ?></textarea>
		<p class="description"><?php esc_html_e( 'Stored tokens show as __keep__; leave that to keep them.', 'log-http-requests' ); ?></p>
		<?php submit_button( __( 'Save forwarders', 'log-http-requests' ), 'secondary' ); ?>
	</form>

	<h3><?php esc_html_e( 'Webhook actions', 'log-http-requests' ); ?></h3>
	<p class="description">
		<?php esc_html_e( 'POST a signed JSON payload when a new entry matches "when" (search syntax), e.g. status:429, rule:block-telemetry or source:shop level:error. Queued and retried with backoff; throttle is seconds between deliveries.', 'log-http-requests' ); ?>
	</p>
	<p>
		<?php
		printf(
			/* translators: 1: pending count, 2: failed count */
			esc_html__( 'Queue: %1$d pending, %2$d failed.', 'log-http-requests' ),
			(int) $lhr_outbox['pending'],
			(int) $lhr_outbox['failed']
		);
		echo ' ';
		echo $lhr_last_tick ? esc_html( sprintf( /* translators: %s: time */ __( 'Worker last ran %s ago.', 'log-http-requests' ), human_time_diff( $lhr_last_tick ) ) ) : esc_html__( 'Worker has not run yet.', 'log-http-requests' );
		?>
	</p>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="lhr_save_hub">
		<input type="hidden" name="which" value="webhooks">
		<?php wp_nonce_field( 'lhr_save_hub' ); ?>
		<textarea name="webhooks" class="large-text code lhr-json" rows="8" spellcheck="false" placeholder='[{"id":"rate-limits","when":"status:429","url":"https://hooks.example.com/lhr","secret":"...","throttle":60}]'><?php echo esc_textarea( LHR_Admin::masked_json( $lhr_webhooks ) ); ?></textarea>
		<?php submit_button( __( 'Save webhooks', 'log-http-requests' ), 'secondary' ); ?>
	</form>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="lhr_hub_run">
		<?php wp_nonce_field( 'lhr_hub_run' ); ?>
		<?php submit_button( __( 'Run worker now', 'log-http-requests' ), 'secondary', 'submit', false ); ?>
	</form>
</div>
