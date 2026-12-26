<?php
/**
 * Rules tab.
 *
 * @package Log_HTTP_Requests
 */

defined( 'ABSPATH' ) || exit;

$lhr_rules  = LHR_Rules::instance()->rules();
$lhr_stored = get_option( 'lhr_rules', array() );
$lhr_dry    = LHR_Rules::instance()->global_dry_run();
$lhr_sample = array(
	array(
		'id'          => 'block-telemetry',
		'description' => 'Stop a plugin phoning home',
		'match'       => array(
			'host'   => '*.telemetry.example',
			'caller' => 'plugin:some-plugin',
		),
		'action'      => 'block',
	),
	array(
		'id'     => 'mock-crm',
		'match'  => array(
			'host'    => 'api.crm.example',
			'path'    => '/v1/contacts*',
			'context' => array( 'admin', 'cron' ),
		),
		'action' => 'mock',
		'params' => array(
			'status' => 200,
			'body'   => array( 'ok' => true ),
		),
	),
	array(
		'id'     => 'staging-api',
		'match'  => array( 'host' => 'api.payments.example' ),
		'action' => 'rewrite',
		'params' => array( 'host' => 'sandbox.payments.example' ),
	),
	array(
		'id'      => 'add-header',
		'match'   => array( 'host' => 'api.example.com' ),
		'action'  => 'mutate_request',
		'params'  => array(
			'set_headers' => array( 'X-Env' => 'staging' ),
			'set'         => array( 'timeout' => 30 ),
		),
		'dry_run' => true,
	),
);
?>
<div class="lhr-hub-tab">
	<p class="description">
		<?php esc_html_e( 'Rules act on outgoing WP HTTP API requests: block, mock, rewrite to another URL, change the request or response, or just tag. Each rule needs at least one match condition. Matched rows carry the rule id, so rule:<id> and action:blocked work in search, webhooks and the API. WordPress.org update requests are only touched by a rule that names the exact host.', 'log-http-requests' ); ?>
	</p>

	<h3><?php esc_html_e( 'Active rules', 'log-http-requests' ); ?></h3>
	<table class="widefat striped lhr-rules-table">
		<thead>
			<tr>
				<th><?php esc_html_e( 'Rule', 'log-http-requests' ); ?></th>
				<th><?php esc_html_e( 'Action', 'log-http-requests' ); ?></th>
				<th><?php esc_html_e( 'Matches', 'log-http-requests' ); ?></th>
				<th><?php esc_html_e( 'Mode', 'log-http-requests' ); ?></th>
				<th><?php esc_html_e( 'Defined in', 'log-http-requests' ); ?></th>
				<th><?php esc_html_e( 'Log', 'log-http-requests' ); ?></th>
			</tr>
		</thead>
		<tbody>
		<?php if ( ! $lhr_rules ) : ?>
			<tr><td colspan="6"><?php esc_html_e( 'No rules yet.', 'log-http-requests' ); ?></td></tr>
		<?php endif; ?>
		<?php foreach ( $lhr_rules as $lhr_rule ) : ?>
			<tr>
				<td><strong><?php echo esc_html( $lhr_rule['id'] ); ?></strong><br><span class="description"><?php echo esc_html( $lhr_rule['description'] ); ?></span></td>
				<td><code><?php echo esc_html( $lhr_rule['action'] ); ?></code></td>
				<td>
					<?php foreach ( $lhr_rule['match'] as $lhr_key => $lhr_values ) : ?>
						<div><?php echo esc_html( $lhr_key ); ?>: <code><?php echo esc_html( implode( ', ', $lhr_values ) ); ?></code></div>
					<?php endforeach; ?>
				</td>
				<td><?php echo ( $lhr_rule['dry_run'] || $lhr_dry ) ? esc_html__( 'Dry run', 'log-http-requests' ) : esc_html__( 'Live', 'log-http-requests' ); ?></td>
				<td><?php echo 'code' === $lhr_rule['origin'] ? esc_html__( 'Code (lhr_rules filter)', 'log-http-requests' ) : esc_html__( 'Settings', 'log-http-requests' ); ?></td>
				<td><a href="<?php echo esc_url( add_query_arg( 's', 'rule:' . $lhr_rule['id'], LHR_Admin::url( 'log' ) ) ); ?>"><?php esc_html_e( 'View matches', 'log-http-requests' ); ?></a></td>
			</tr>
		<?php endforeach; ?>
		</tbody>
	</table>

	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="lhr_save_rules">
		<?php wp_nonce_field( 'lhr_save_rules' ); ?>
		<h3><?php esc_html_e( 'Edit rules (JSON)', 'log-http-requests' ); ?></h3>
		<p>
			<label><input type="checkbox" name="dry_run" value="1" <?php checked( $lhr_dry ); ?>> <?php esc_html_e( 'Dry run for every rule: change nothing, only log what each rule would have done.', 'log-http-requests' ); ?></label>
		</p>
		<textarea name="rules" class="large-text code lhr-json" rows="16" spellcheck="false"><?php echo esc_textarea( $lhr_stored ? (string) wp_json_encode( $lhr_stored, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) : '' ); ?></textarea>
		<?php submit_button( __( 'Save rules', 'log-http-requests' ) ); ?>
	</form>

	<details>
		<summary><?php esc_html_e( 'Rule reference and examples', 'log-http-requests' ); ?></summary>
		<p><?php esc_html_e( 'match: host, path, url, method, caller (e.g. plugin:woocommerce), context (admin, front, cron, rest, ajax, cli). Values can be lists; * is a wildcard.', 'log-http-requests' ); ?></p>
		<p><?php esc_html_e( 'action and params: block {message} · mock {status, headers, body} · rewrite {host} or {url, ending in /* to keep the path} · mutate_request {set_headers, remove_headers, set: timeout, user-agent, redirection, body} · mutate_response {status, set_headers, remove_headers, body, body_replace} · tag.', 'log-http-requests' ); ?></p>
		<pre class="lhr-code"><?php echo esc_html( (string) wp_json_encode( $lhr_sample, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); ?></pre>
	</details>
</div>
